<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use VentureDrake\LaravelCrm\Models\AddressType;
use VentureDrake\LaravelCrm\Models\Deal;
use VentureDrake\LaravelCrm\Models\Delivery;
use VentureDrake\LaravelCrm\Models\Feature;
use VentureDrake\LaravelCrm\Models\FeatureStatus;
use VentureDrake\LaravelCrm\Models\FeatureVote;
use VentureDrake\LaravelCrm\Models\Field;
use VentureDrake\LaravelCrm\Models\FieldModel;
use VentureDrake\LaravelCrm\Models\File;
use VentureDrake\LaravelCrm\Models\Invoice;
use VentureDrake\LaravelCrm\Models\Label;
use VentureDrake\LaravelCrm\Models\Lead;
use VentureDrake\LaravelCrm\Models\Note;
use VentureDrake\LaravelCrm\Models\Order;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Pipeline;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\ProductPrice;
use VentureDrake\LaravelCrm\Models\PurchaseOrder;
use VentureDrake\LaravelCrm\Models\Quote;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\TaxRate;
use VentureDrake\LaravelCrm\Tests\Stubs\User;

class FixtureProvider extends ServiceProvider
{
    public function register(): void
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('b', 32)),
            'app.debug' => true,
            'logging.default' => 'single',
            'logging.channels.single' => ['driver' => 'single', 'path' => base_path('storage/logs/laravel.log')],
            'app.url' => 'http://127.0.0.1:8765',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => base_path('database/database.sqlite'),
            'session.driver' => 'file', 'cache.default' => 'array', 'queue.default' => 'sync',
            'auth.providers.users.model' => User::class,
            'mary.prefix' => 'mary-',
            'laravel-crm.user_interface' => true, 'laravel-crm.teams' => false, 'laravel-crm.encrypt_db_fields' => false,
        ]);
    }

    public function boot(): void
    {
        $this->app->instance('xero', new class
        {
            public function isConnected(): bool
            {
                return false;
            }
        });
        // Fixture routes exist only in this loopback-only disposable host.
        Route::get('/health', fn () => 'ok');
        Route::middleware('web')->group(function () {
            Route::get('/fixture/start', function () {
                $user = User::firstOrCreate(['email' => 'browser@example.test'], ['name' => 'Browser', 'crm_access' => 1, 'password' => bcrypt('test')]);
                Auth::login($user);
                foreach (['currency' => 'USD', 'team' => 'related'] as $name => $value) {
                    Setting::updateOrCreate(compact('name'), compact('value'));
                }
                foreach (['Quote', 'Order', 'Invoice', 'PurchaseOrder', 'Delivery', 'Deal'] as $type) {
                    $pipeline = Pipeline::firstOrCreate(['model' => 'VentureDrake\\LaravelCrm\\Models\\'.$type], ['name' => $type]);
                    $pipeline->pipelineStages()->firstOrCreate(['name' => 'Draft'], ['order' => 0]);
                }
                app('laravel-crm.settings')->forgetCache();
                // A Project Code text field on quotes, as in issue #147. Made
                // before the quotes, so each one gets a value row for it.
                $projectCode = Field::firstOrCreate(['name' => 'Project Code'], ['type' => 'text']);
                FieldModel::firstOrCreate(['field_id' => $projectCode->id, 'model' => Quote::class]);
                $product = Product::create(['name' => 'Fractional product']);
                $order = Order::create(['currency' => 'USD']);
                $line = $order->orderProducts()->create(['product_id' => $product->id, 'quantity' => 2.5, 'price' => 10, 'amount' => 25]);
                $delivery = Delivery::create(['order_id' => $order->id]);
                $delivery->deliveryProducts()->create(['order_product_id' => $line->id, 'quantity' => 1.25]);
                $documents = [];
                foreach (self::families() as $family => [$type, $relation]) {
                    $class = 'VentureDrake\\LaravelCrm\\Models\\'.$type;
                    $attributes = ['currency' => 'USD', 'user_owner_id' => $user->id];
                    if (in_array($type, ['Quote', 'Order', 'Deal'])) {
                        $attributes['title'] = 'Browser document';
                    }
                    $document = $class::create($attributes);
                    $document->$relation()->create(['product_id' => $product->id, 'quantity' => 1.25, 'price' => 10, 'amount' => 12.5]);
                    $documents[$family] = $document->id;
                }

                // A $12.34 product taxed at 10% with a $19.99 Premium variation,
                // and per family a document holding 2.5 of it at the product price.
                $rate = TaxRate::firstOrCreate(['name' => 'GST'], ['rate' => 10]);
                $variationProduct = Product::create(['name' => 'Variation product', 'tax_rate_id' => $rate->id]);
                ProductPrice::create(['product_id' => $variationProduct->id, 'currency' => 'USD', 'unit_price' => 12.34]);
                $premium = $variationProduct->productVariations()->create(['name' => 'Premium']);
                ProductPrice::create(['product_id' => $variationProduct->id, 'product_variation_id' => $premium->id, 'currency' => 'USD', 'unit_price' => 19.99]);
                $variationDocuments = [];
                foreach (array_diff_key(self::families(), ['deal' => true]) as $family => [$type, $relation]) {
                    $class = 'VentureDrake\\LaravelCrm\\Models\\'.$type;
                    $attributes = ['currency' => 'USD', 'user_owner_id' => $user->id];
                    if (in_array($type, ['Quote', 'Order'])) {
                        $attributes['title'] = 'Browser variation document';
                    }
                    $document = $class::create($attributes);
                    $document->$relation()->create(['product_id' => $variationProduct->id, 'quantity' => 2.5, 'price' => 12.34, 'amount' => 30.85, 'tax_amount' => 3.09, 'tax_rate' => 10]);
                    $variationDocuments[$family] = $document->id;
                }

                // Issue #147: a quote with a Premium line at $19.99 and a
                // Standard line at $12.34, holding 0.125 and 1000, and a quote
                // with the Premium line alone. Their own product, so the
                // fixture routes that find a document by product never
                // return them.
                $precision = Product::create(['name' => 'Precision product', 'tax_rate_id' => $rate->id]);
                ProductPrice::create(['product_id' => $precision->id, 'currency' => 'USD', 'unit_price' => 12.34]);
                $precisionPremium = $precision->productVariations()->create(['name' => 'Premium']);
                ProductPrice::create(['product_id' => $precision->id, 'product_variation_id' => $precisionPremium->id, 'currency' => 'USD', 'unit_price' => 19.99]);
                $twoLineQuote = Quote::create(['currency' => 'USD', 'user_owner_id' => $user->id, 'title' => 'Browser two-line quote']);
                $twoLineQuote->quoteProducts()->create(['product_id' => $precision->id, 'product_variation_id' => $precisionPremium->id, 'quantity' => 0.125, 'price' => 19.99, 'amount' => 2.50, 'tax_amount' => 25, 'tax_rate' => 10, 'order' => 0]);
                $twoLineQuote->quoteProducts()->create(['product_id' => $precision->id, 'quantity' => 1000, 'price' => 12.34, 'amount' => 12340, 'tax_amount' => 123400, 'tax_rate' => 10, 'order' => 1]);
                $twoLineQuote->update(['subtotal' => 12342.50, 'tax' => 1234.25, 'total' => 13576.75]);
                $oneLineQuote = Quote::create(['currency' => 'USD', 'user_owner_id' => $user->id, 'title' => 'Browser one-line quote']);
                $oneLineQuote->quoteProducts()->create(['product_id' => $precision->id, 'product_variation_id' => $precisionPremium->id, 'quantity' => 0.125, 'price' => 19.99, 'amount' => 2.50, 'tax_amount' => 25, 'tax_rate' => 10, 'order' => 0]);
                $oneLineQuote->update(['subtotal' => 2.50, 'tax' => 0.25, 'total' => 2.75]);

                return [
                    'order' => $order->id, 'line' => $line->id, 'product' => $product->id, 'delivery' => $delivery->id, 'documents' => $documents,
                    'variationProduct' => $variationProduct->id, 'premium' => $premium->id, 'variationDocuments' => $variationDocuments,
                    'projectCode' => $projectCode->id, 'twoLineQuote' => $twoLineQuote->id, 'oneLineQuote' => $oneLineQuote->id,
                ];
            });
            Route::get('/fixture/delivery/{order}', function (Order $order) {
                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-delivery-create', 'parameters' => ['fromModelType' => 'order', 'fromModelId' => $order->id]]);
            });
            Route::get('/fixture/delivery-edit/{id}', function ($id) {
                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-delivery-edit', 'parameters' => ['delivery' => Delivery::findOrFail($id)]]);
            });
            Route::get('/fixture/form/{family}/{id?}', function ($family, $id = null) {
                [$type] = self::families()[$family];
                $class = 'VentureDrake\\LaravelCrm\\Models\\'.$type;
                $parameters = $id ? [lcfirst($type) => $class::findOrFail($id)] : [];

                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-'.$family.($id ? '-edit' : '-create'), 'parameters' => $parameters]);
            });
            // Issue #179: the other two forms with a money input whose mask
            // follows a currency.
            Route::get('/fixture/invoice-pay/{invoice}', function (Invoice $invoice) {
                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-invoice-pay', 'parameters' => ['invoice' => $invoice]]);
            });
            Route::get('/fixture/product-create', function () {
                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-product-create', 'parameters' => []]);
            });
            Route::get('/fixture/product-edit/{product}', function (Product $product) {
                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-product-edit', 'parameters' => ['product' => $product]]);
            });
            // A new product priced in $currency, with two priced variations.
            Route::get('/fixture/product-with-variations/{currency}', function ($currency) {
                $product = Product::create(['name' => 'Varied product '.Str::random(8), 'user_owner_id' => Auth::id()]);
                ProductPrice::create(['product_id' => $product->id, 'currency' => $currency, 'unit_price' => 10]);
                foreach (['Small' => 11, 'Large' => 21] as $name => $price) {
                    $variation = $product->productVariations()->create(['name' => $name, 'order' => $price]);
                    ProductPrice::create(['product_id' => $product->id, 'product_variation_id' => $variation->id, 'currency' => $currency, 'unit_price' => $price]);
                }

                return ['id' => $product->id, 'name' => $product->name];
            });
            Route::get('/fixture/product-result/{name}', function ($name) {
                $product = Product::where('name', $name)->latest('id')->first();

                return $product ? [
                    'price' => $product->getPrimaryPrice()?->getRawOriginal('unit_price'),
                    'variations' => $product->productVariations()->with('productPrices')->orderBy('order')->get()->map(fn ($variation) => [
                        'name' => $variation->name, 'code' => $variation->code, 'active' => (bool) $variation->active,
                        'price' => $variation->productPrices->first()?->getRawOriginal('unit_price'),
                    ]),
                ] : null;
            });
            Route::get('/fixture/document/{family}/{product}', function ($family, $product) {
                [$type, $relation] = self::families()[$family];
                $class = 'VentureDrake\\LaravelCrm\\Models\\'.$type;
                $document = $class::whereHas($relation, fn ($query) => $query->where('product_id', $product))->latest('id')->first();

                return ['document' => $document, 'lines' => $document->$relation()->get()];
            });
            Route::get('/fixture/product-created/{name}', function ($name) {
                return ['product' => Product::where('name', $name)->exists(), 'quotes' => Quote::count()];
            });
            Route::get('/fixture/quote-result/{quote}', function (Quote $quote) {
                $lines = $quote->quoteProducts()->orderBy('order')->orderBy('id')->get();

                return [
                    'quantities' => $lines->map(fn ($line) => (float) $line->quantity),
                    'amounts' => $lines->map(fn ($line) => $line->getRawOriginal('amount')),
                    'subtotal' => $quote->getRawOriginal('subtotal'), 'tax' => $quote->getRawOriginal('tax'), 'total' => $quote->getRawOriginal('total'),
                    'projectCode' => $quote->fields()->whereHas('field', fn ($query) => $query->where('name', 'Project Code'))->value('value'),
                    'updated' => $quote->updated_at->getTimestamp(),
                ];
            });
            // Issue #156: the annual revenue money input. Deliberately not in
            // families(), which /fixture/start walks to build documents.
            Route::get('/fixture/organization/{id?}', function ($id = null) {
                $parameters = $id ? ['organization' => Organization::findOrFail($id)] : [];

                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-organization-'.($id ? 'edit' : 'create'), 'parameters' => $parameters]);
            });
            Route::get('/fixture/organization-result/{name}', function ($name) {
                $organization = Organization::where('name', $name)->latest('id')->first();

                return [
                    'id' => $organization?->id, 'annualRevenue' => $organization?->getRawOriginal('annual_revenue'),
                    'addresses' => $organization?->addresses()->orderBy('id')->get(['line1', 'country']),
                ];
            });
            // An organization and an order whose stored country is not one of
            // the options, or is missing. On the order it is the address in
            // the tab that is not open.
            Route::get('/fixture/stored-country/{country?}', function ($country = null) {
                $organization = Organization::create(['name' => 'Stored country org']);
                $organization->addresses()->create(['external_id' => Str::uuid()->toString(), 'line1' => 'Old street', 'country' => $country]);
                $order = Order::create(['currency' => 'USD', 'organization_id' => $organization->id]);
                foreach (['Billing' => 'Australia', 'Shipping' => $country] as $type => $value) {
                    $order->addresses()->create([
                        'external_id' => Str::uuid()->toString(), 'line1' => 'Old street', 'country' => $value,
                        'address_type_id' => AddressType::firstOrCreate(['name' => $type])->id,
                    ]);
                }

                return ['organization' => $organization->id, 'order' => $order->id];
            });
            Route::get('/fixture/stored-country-result/{organization}/{order}', function (Organization $organization, Order $order) {
                return [
                    'description' => $organization->description, 'country' => $organization->addresses()->value('country'),
                    'reference' => $order->reference, 'countries' => $order->addresses()->orderBy('id')->pluck('country'),
                ];
            });
            // Issue #161: two files on a quote, each with the Activity row
            // FileRelated::save() logs, so the activity tabs list each file
            // in both the Activity and the Files tab.
            Route::get('/fixture/files', function () {
                $user = Auth::user();
                $quote = Quote::create(['currency' => 'USD', 'user_owner_id' => $user->id, 'title' => 'Browser files quote']);
                $files = [];
                foreach (['alpha', 'beta'] as $name) {
                    $file = $quote->files()->create([
                        'file' => 'laravel-crm/quote/'.$quote->id.'/files/'.$name.'.txt', 'name' => $name.'.txt',
                        'filesize' => 6, 'mime' => 'text/plain', 'disk' => 'local',
                    ]);
                    $quote->activities()->create([
                        'causeable_type' => $user->getMorphClass(), 'causeable_id' => $user->id,
                        'timelineable_type' => $quote->getMorphClass(), 'timelineable_id' => $quote->id,
                        'recordable_type' => $file->getMorphClass(), 'recordable_id' => $file->id,
                    ]);
                    $files[$name] = $file->id;
                }

                return ['quote' => $quote->id, 'files' => $files];
            });
            // Issue #166: a quote with a pinned note and the Activity row
            // NoteRelated::save() logs, so the activity tabs show the note in
            // the pinned panel, the Activity tab and the Notes tab.
            Route::get('/fixture/notes', function () {
                $user = Auth::user();
                $quote = Quote::create(['currency' => 'USD', 'user_owner_id' => $user->id, 'title' => 'Browser notes quote']);
                $note = $quote->notes()->create([
                    'content' => 'Pinned revision one', 'noted_at' => '2026-08-08 09:00:00',
                    'pinned' => 1, 'user_created_id' => $user->id,
                ]);
                $quote->activities()->create([
                    'causeable_type' => $user->getMorphClass(), 'causeable_id' => $user->id,
                    'timelineable_type' => $quote->getMorphClass(), 'timelineable_id' => $quote->id,
                    'recordable_type' => $note->getMorphClass(), 'recordable_id' => $note->id,
                ]);

                return ['quote' => $quote->id, 'note' => $note->id];
            });
            Route::get('/fixture/note-result/{id}', function ($id) {
                $note = Note::withTrashed()->findOrFail($id);

                return ['content' => $note->content, 'pinned' => (int) $note->pinned, 'deleted' => $note->trashed()];
            });
            // ?away= adds a wire:navigate link to that path (issue #162).
            Route::get('/fixture/activity-tabs/{id}', function ($id) {
                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-activity-tabs', 'parameters' => ['model' => Quote::findOrFail($id)], 'away' => request()->query('away')]);
            });
            // Issue #164: an organization and a person, each with a dated
            // task, call, meeting and lunch logged as activities, so the
            // show pages list them in Activity and in their own tabs.
            Route::get('/fixture/activity-narrow', function () {
                $user = Auth::user();
                $owner = User::firstOrCreate(['email' => 'owner@example.test'], ['name' => 'Bartholomew Montgomery-Fitzwilliam', 'crm_access' => 1, 'password' => bcrypt('test')]);
                $assignee = User::firstOrCreate(['email' => 'assignee@example.test'], ['name' => 'Anastasia Wolverhampton-Cholmondeley', 'crm_access' => 1, 'password' => bcrypt('test')]);
                $records = [
                    'organization' => Organization::create(['name' => 'Narrow Screen Holdings', 'user_owner_id' => $user->id]),
                    'person' => Person::create(['first_name' => 'Narrow', 'last_name' => 'Screen', 'user_owner_id' => $user->id]),
                ];
                foreach ($records as $model) {
                    $items = [
                        $model->tasks()->create([
                            'name' => 'Follow up on the quarterly pricing review with the procurement team',
                            'start_at' => '2026-08-08 09:00:00', 'due_at' => '2026-09-18 17:30:00',
                            'user_owner_id' => $owner->id, 'user_assigned_id' => $assignee->id,
                        ]),
                    ];
                    foreach (['calls', 'meetings', 'lunches'] as $relation) {
                        $items[] = $model->$relation()->create([
                            'name' => 'Quarterly pricing review '.$relation,
                            'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:30:00',
                        ]);
                    }
                    foreach ($items as $item) {
                        $model->activities()->create([
                            'causeable_type' => $user->getMorphClass(), 'causeable_id' => $user->id,
                            'timelineable_type' => $model->getMorphClass(), 'timelineable_id' => $model->id,
                            'recordable_type' => $item->getMorphClass(), 'recordable_id' => $item->id,
                        ]);
                    }
                }

                return array_map(fn ($model) => $model->id, $records);
            });
            // Issue #165: a product with a long unbroken name, SKU, barcode
            // and custom field value, prices in three currencies and three
            // long-named variations, so its show page is as wide as it gets.
            Route::get('/fixture/product-narrow', function () {
                $user = Auth::user();
                $product = Product::create([
                    'name' => 'Industrial-Grade-Stainless-Steel-Hydraulic-Pressure-Regulator-Assembly',
                    'code' => 'SKU-HYDRAULIC-REGULATOR-ASSEMBLY-0001234567',
                    'barcode' => '9780201379624978020137962497802013796249',
                    'description' => 'A regulator for the narrow screen test.',
                    'user_owner_id' => $user->id,
                ]);
                foreach (['USD' => 1249.99, 'EUR' => 1149.5, 'GBP' => 999] as $currency => $price) {
                    ProductPrice::create(['product_id' => $product->id, 'currency' => $currency, 'unit_price' => $price]);
                }
                foreach (['Small-Bore-Low-Pressure', 'Medium-Bore-Standard-Pressure', 'Large-Bore-High-Pressure'] as $order => $name) {
                    $product->productVariations()->create([
                        'name' => $name.'-Configuration', 'code' => 'SKU-HYDRAULIC-'.strtoupper($name),
                        'barcode' => '97802013796249'.$order.'97802013796249', 'order' => $order, 'active' => $order !== 2,
                    ]);
                }
                $field = Field::firstOrCreate(['name' => 'Datasheet'], ['type' => 'text']);
                $product->fields()->create(['field_id' => $field->id, 'value' => 'https://example.test/datasheets/industrial-grade-stainless-steel-hydraulic-pressure-regulator.pdf']);

                return ['product' => $product->id];
            });
            // Issue #169: the person and organization of narrowContacts().
            Route::get('/fixture/contact-narrow', fn () => array_map(fn ($model) => $model->id, self::narrowContacts(Auth::user())));
            // Issue #187: the person form, the people list and the three Send
            // drawers. person-result finds a person by first name, and
            // person-documents makes a quote, an invoice and a purchase order
            // for one.
            Route::get('/fixture/person/{person?}', function ($person = null) {
                $parameters = $person ? ['person' => Person::findOrFail($person)] : [];

                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-person-'.($person ? 'edit' : 'create'), 'parameters' => $parameters]);
            });
            Route::get('/fixture/people', fn () => view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-person-index', 'parameters' => []]));
            Route::get('/fixture/person-result/{name}', function ($name) {
                $person = Person::where('first_name', $name)->first();

                return ['id' => $person?->id, 'emails' => $person?->emails()->orderBy('id')->get(['address', 'primary'])];
            });
            Route::get('/fixture/person-documents/{person}', function (Person $person) {
                $attributes = ['currency' => 'USD', 'person_id' => $person->id, 'user_owner_id' => Auth::id()];

                return [
                    'quote' => Quote::create($attributes + ['title' => 'Browser send quote'])->id,
                    'invoice' => Invoice::create($attributes)->id,
                    'purchase-order' => PurchaseOrder::create($attributes)->id,
                ];
            });
            Route::get('/fixture/send/{family}/{id}', function ($family, $id) {
                [$type] = self::families()[$family];
                $class = 'VentureDrake\\LaravelCrm\\Models\\'.$type;

                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-'.$family.'-send', 'parameters' => [lcfirst($type) => $class::findOrFail($id)]]);
            });
            // Issue #187: the edit form of a new lead for a new person, with or
            // without an email and a phone, and the person the lead has now.
            Route::get('/fixture/lead-contact/{details}', function ($details) {
                Pipeline::firstOrCreate(['model' => Lead::class], ['name' => 'Lead'])->pipelineStages()->firstOrCreate(['name' => 'New'], ['order' => 0]);
                $person = Person::create(['first_name' => 'Pat']);
                if ($details === 'with') {
                    $person->emails()->create(['address' => 'pat@example.test', 'type' => 'home', 'primary' => 0]);
                    $person->phones()->create(['number' => '+61400000000', 'type' => 'work', 'primary' => 0]);
                }

                return ['id' => Lead::create(['title' => 'Browser lead', 'currency' => 'USD', 'person_id' => $person->id, 'user_owner_id' => Auth::id()])->id, 'person' => $person->id];
            });
            Route::get('/fixture/lead-edit/{lead}', fn (Lead $lead) => view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-lead-edit', 'parameters' => ['lead' => $lead]]));
            Route::get('/fixture/lead-person/{lead}', fn (Lead $lead) => [
                'name' => $lead->person?->name,
                'emails' => $lead->person?->emails()->get(['address', 'type']),
                'phones' => $lead->person?->phones()->get(['number', 'type']),
            ]);
            // Issue #180: one of each document, with every value as long as it
            // gets: a two-line quote with a product variation, the order made
            // from it with a billing and a shipping address, that order's part
            // invoice, delivery and purchase order (so it keeps its buttons
            // for the rest), a lead, a deal and a feature. The dashboard shows
            // the same records, plus an upcoming task and recent activity.
            Route::get('/fixture/record-narrow', function () {
                $user = Auth::user();
                ['organization' => $organization, 'person' => $person] = self::narrowContacts($user);
                $owner = User::firstOrCreate(['email' => 'long-owner@example.test'], ['name' => 'Bartholomew Montgomery-Fitzwilliam-Cholmondeley-Featherstonehaugh', 'crm_access' => 1, 'password' => bcrypt('test')]);
                $contacts = ['person_id' => $person->id, 'organization_id' => $organization->id, 'user_owner_id' => $owner->id, 'currency' => 'USD'];
                $title = 'Industrial-Grade-Stainless-Steel-Hydraulic-Pressure-Regulator-Replacement';
                $reference = 'PROCUREMENT-REFERENCE-HYDRAULIC-ENGINEERING-0001234567';
                $terms = 'Payment within 30 days: https://example.test/terms/consolidated-international-hydraulic-engineering-holdings';
                $description = 'Replacement of every regulator on the second production line, see https://example.test/specifications/industrial-grade-stainless-steel-hydraulic-pressure-regulator.pdf';

                $product = Product::create(['name' => 'Industrial-Grade-Stainless-Steel-Hydraulic-Pressure-Regulator', 'code' => 'SKU-HYDRAULIC-REGULATOR-0001234567']);
                $variation = $product->productVariations()->create(['name' => 'Large-Bore-High-Pressure-Configuration', 'code' => 'SKU-HYDRAULIC-LARGE-BORE-HIGH-PRESSURE']);
                // 10% tax. Quote and order lines take tax in stored cents,
                // invoice and purchase order lines in dollars.
                $lines = [
                    ['product_id' => $product->id, 'product_variation_id' => $variation->id, 'quantity' => 12, 'price' => 1249.99, 'amount' => 14999.88, 'tax_amount' => 149999, 'tax_rate' => 10, 'order' => 0, 'comments' => 'Pressure test certificates to be supplied with every unit.'],
                    ['product_id' => $product->id, 'quantity' => 3, 'price' => 19999.50, 'amount' => 59998.50, 'tax_amount' => 599985, 'tax_rate' => 10, 'order' => 1],
                ];
                $totals = ['subtotal' => 74998.38, 'discount' => 0, 'tax' => 7499.84, 'adjustments' => 0, 'total' => 82498.22];
                $part = ['product_id' => $product->id, 'product_variation_id' => $variation->id, 'quantity' => 2, 'price' => 1249.99, 'amount' => 2499.98, 'tax_amount' => 250.00, 'tax_rate' => 10, 'order' => 0, 'comments' => 'First shipment.'];
                $partTotals = ['subtotal' => 2499.98, 'tax' => 250.00, 'total' => 2749.98];

                $quote = Quote::create($contacts + $totals + ['title' => $title, 'reference' => $reference, 'description' => $description, 'issue_at' => now(), 'expire_at' => now()->addMonth()]);
                $quote->quoteProducts()->createMany($lines);
                $order = Order::create($contacts + $totals + ['quote_id' => $quote->id, 'reference' => $reference, 'description' => $description]);
                $orderLine = $order->orderProducts()->createMany($lines)->first();
                $invoice = Invoice::create($contacts + $partTotals + ['order_id' => $order->id, 'reference' => $reference, 'terms' => $terms, 'issue_date' => now(), 'due_date' => now()->addMonth(), 'amount_due' => 2749.98]);
                $invoice->invoiceLines()->create($part + ['order_product_id' => $orderLine->id]);
                $delivery = Delivery::create(['order_id' => $order->id, 'delivery_expected' => now()->addWeek(), 'user_owner_id' => $owner->id]);
                $delivery->deliveryProducts()->create(['order_product_id' => $orderLine->id, 'quantity' => 2]);
                $purchaseOrder = PurchaseOrder::create($contacts + $partTotals + ['order_id' => $order->id, 'reference' => $reference, 'terms' => $terms, 'issue_date' => now(), 'delivery_date' => now()->addWeek(), 'delivery_type' => 'deliver', 'delivery_instructions' => $description]);
                $purchaseOrder->purchaseOrderLines()->create($part + ['order_product_id' => $orderLine->id]);
                $lead = Lead::create($contacts + ['title' => $title, 'description' => $description, 'amount' => 82498.22]);
                $deal = Deal::create($contacts + ['title' => $title, 'description' => $description, 'amount' => 82498.22, 'expected_close' => now()->addMonth()]);
                $deal->dealProducts()->createMany(array_map(fn ($line) => array_diff_key($line, ['tax_amount' => 0, 'tax_rate' => 0]), $lines));

                $types = [];
                foreach ([5 => 'Billing', 6 => 'Shipping'] as $id => $name) {
                    $types[$id] = AddressType::unguarded(fn () => AddressType::firstOrCreate(['id' => $id], ['name' => $name]));
                }
                $billing = ['line1' => 'Accounts Payable, Level 42, International Towers Sydney', 'line2' => 'Tower Three, 300 Barangaroo Avenue', 'city' => 'Barangaroo', 'state' => 'NSW', 'code' => '2000', 'country' => 'Australia', 'address_type_id' => $types[5]->id];
                $shipping = ['contact' => 'Maximilian Wolverhampton-Cholmondeley-Fitzwilliam', 'phone' => '+61 2 9876 5432', 'line1' => 'Receiving Dock 17, Hydraulic Engineering Distribution Centre', 'line2' => '1200 Llanfairpwllgwyngyllgogerychwyrndrobwllllantysiliogogogoch Road', 'city' => 'Eastern Creek', 'state' => 'NSW', 'code' => '2766', 'country' => 'Australia', 'address_type_id' => $types[6]->id];
                $order->addresses()->create($billing);
                foreach ([$order->addresses(), $delivery->addresses(), $purchaseOrder->address()] as $relation) {
                    $relation->create($shipping);
                }

                $field = Field::firstOrCreate(['name' => 'Procurement portal'], ['type' => 'text']);
                foreach ([$quote, $order, $lead, $deal] as $model) {
                    foreach (['Enterprise', 'Key account', 'Hydraulics'] as $name) {
                        $model->labels()->attach(Label::firstOrCreate(['name' => $name], ['hex' => '05b3a9'])->id);
                    }
                    $model->fields()->create(['field_id' => $field->id, 'value' => 'https://procurement.example.test/suppliers/consolidated-international-hydraulic-engineering-holdings']);
                }

                $status = FeatureStatus::firstOrCreate(['name' => 'Under consideration'], ['color' => '#05b3a9']);
                $feature = Feature::create(['title' => $title, 'description' => $description, 'feature_status_id' => $status->id, 'submitted_by_user_id' => $owner->id, 'is_public' => true, 'votes_count' => 1, 'views_count' => 1]);
                FeatureVote::create(['feature_id' => $feature->id, 'user_id' => $owner->id]);

                $task = $order->tasks()->create(['name' => 'Confirm-the-hydraulic-pressure-regulator-installation-schedule with the procurement team', 'due_at' => now()->addWeek(), 'user_owner_id' => $user->id]);
                $order->activities()->create([
                    'causeable_type' => $owner->getMorphClass(), 'causeable_id' => $owner->id, 'description' => 'created',
                    'timelineable_type' => $order->getMorphClass(), 'timelineable_id' => $order->id,
                    'recordable_type' => $task->getMorphClass(), 'recordable_id' => $task->id,
                ]);

                return array_map(fn ($model) => ['id' => $model->id, 'external_id' => $model->external_id], [
                    'order' => $order, 'quote' => $quote, 'lead' => $lead, 'deal' => $deal, 'invoice' => $invoice,
                    'delivery' => $delivery, 'purchase-order' => $purchaseOrder, 'feature' => $feature,
                ]);
            });
            Route::get('/fixture/dashboard', fn () => view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-dashboard', 'parameters' => []]));
            Route::get('/fixture/show/{type}/{id}', function ($type, $id) {
                $class = 'VentureDrake\\LaravelCrm\\Models\\'.Str::studly($type);

                return view()->file(__DIR__.'/page.blade.php', ['component' => 'crm-'.$type.'-show', 'parameters' => [Str::camel($type) => $class::findOrFail($id)]]);
            });
            Route::get('/fixture/file-result/{id}', function ($id) {
                return ['deleted' => File::withTrashed()->findOrFail($id)->trashed()];
            });
            Route::get('/fixture/result/{order}', function (Order $order) {
                $line = $order->orderProducts()->first();

                return ['quantities' => $line->deliveryProducts()->pluck('quantity'), 'remainder' => $line->deliveryRemainder()];
            });
        });
    }

    /**
     * A person and an organization with a long unbroken name, email, address
     * and LinkedIn handle, labels, a custom field, each other as a related
     * contact, and a task and a call logged as activities, so the pages that
     * show them are as wide as they get.
     *
     * @return array{organization: Organization, person: Person}
     */
    private static function narrowContacts(User $user): array
    {
        $records = [
            'organization' => Organization::create([
                'name' => 'Consolidated-International-Hydraulic-Engineering-Holdings',
                'vat_number' => 'GB123456789', 'number_of_employees' => 250,
                'linkedin' => 'consolidated-international-hydraulic-engineering-holdings',
                'description' => 'An organization for the narrow screen test.', 'user_owner_id' => $user->id,
            ]),
            'person' => Person::create([
                'first_name' => 'Maximilian', 'middle_name' => 'Alexander', 'last_name' => 'Wolverhampton-Cholmondeley-Fitzwilliam-Montgomery',
                'description' => 'A person for the narrow screen test.', 'user_owner_id' => $user->id,
            ]),
        ];
        $field = Field::firstOrCreate(['name' => 'Procurement portal'], ['type' => 'text']);
        foreach ($records as $model) {
            $model->phones()->create(['number' => '+61 2 9876 5432', 'type' => 'work', 'primary' => true]);
            $model->emails()->create(['address' => 'procurement.department.head@consolidated-hydraulic-engineering.example.com', 'type' => 'work', 'primary' => true]);
            $model->addresses()->create([
                'external_id' => Str::uuid()->toString(),
                'line1' => 'Level 42, International Towers Sydney', 'line2' => 'Tower Three, 300 Barangaroo Avenue',
                'city' => 'Barangaroo', 'state' => 'NSW', 'code' => '2000', 'country' => 'Australia', 'primary' => true,
            ]);
            foreach (['Enterprise', 'Key account', 'Hydraulics'] as $name) {
                $model->labels()->attach(Label::firstOrCreate(['name' => $name], ['hex' => '05b3a9'])->id);
            }
            $model->fields()->create(['field_id' => $field->id, 'value' => 'https://procurement.example.test/suppliers/consolidated-international-hydraulic-engineering-holdings']);

            $items = [
                $model->tasks()->create([
                    'name' => 'Follow up on the quarterly pricing review with the procurement team',
                    'start_at' => '2026-08-08 09:00:00', 'due_at' => '2026-09-18 17:30:00', 'user_owner_id' => $user->id,
                ]),
                $model->calls()->create(['name' => 'Quarterly pricing review call', 'start_at' => '2026-08-08 09:00:00', 'finish_at' => '2026-08-08 10:30:00']),
            ];
            foreach ($items as $item) {
                $model->activities()->create([
                    'causeable_type' => $user->getMorphClass(), 'causeable_id' => $user->id,
                    'timelineable_type' => $model->getMorphClass(), 'timelineable_id' => $model->id,
                    'recordable_type' => $item->getMorphClass(), 'recordable_id' => $item->id,
                ]);
            }
        }
        // Each is the other's related contact, as RelatedPeople saves it.
        foreach ([[$records['organization'], $records['person']], [$records['person'], $records['organization']]] as [$model, $other]) {
            $model->contacts()->create(['entityable_type' => $other->getMorphClass(), 'entityable_id' => $other->id]);
        }

        return $records;
    }

    public static function families(): array
    {
        return [
            'quote' => ['Quote', 'quoteProducts'],
            'order' => ['Order', 'orderProducts'],
            'invoice' => ['Invoice', 'invoiceLines'],
            'purchase-order' => ['PurchaseOrder', 'purchaseOrderLines'],
            'deal' => ['Deal', 'dealProducts'],
        ];
    }
}
