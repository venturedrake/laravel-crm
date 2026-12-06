<?php

namespace VentureDrake\LaravelCrm\Console;

use Carbon\CarbonImmutable;
use Dcblogdev\Xero\Facades\Xero;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\XeroContact;
use VentureDrake\LaravelCrm\Models\XeroItem;
use VentureDrake\LaravelCrm\Models\XeroPerson;
use VentureDrake\LaravelCrm\Support\XeroIntegration;

/**
 * Pulls Xero contacts and items into the CRM, and pushes CRM products that
 * Xero does not have yet.
 *
 * It runs every ten minutes, so it does work in proportion to what changed in
 * Xero rather than to the size of either dataset:
 *
 * - Each pull sends `If-Modified-Since` with the start time of the last run
 *   that succeeded (less a small overlap), so Xero returns only what changed.
 *   With no watermark, or with `--full`, it fetches everything.
 * - Contacts are fetched a page at a time, so memory has a fixed ceiling.
 * - Each page loads its existing mirror rows in one query per table, and is
 *   written in one transaction.
 * - A row is written only when a value actually differs. With
 *   `encrypt_db_fields` on, every save of an encrypted field writes a fresh
 *   ciphertext, so Eloquent's dirty check cannot see "unchanged"; the values
 *   are compared decrypted instead.
 */
class LaravelCrmXero extends Command
{
    /**
     * Xero's base URL for the accounting API.
     */
    protected const API_URL = 'https://api.xero.com/api.xro/2.0/';

    /**
     * Contacts per page: Xero's maximum. Tests lower it to exercise paging.
     */
    public static int $contactsPageSize = 1000;

    /**
     * Items are not paged by Xero; they are written in batches of this size.
     */
    protected const ITEMS_BATCH_SIZE = 500;

    /**
     * Minutes subtracted from the watermark when it is sent, to cover clock
     * drift between this server and Xero. Re-processing a record is harmless.
     */
    public const WATERMARK_OVERLAP_MINUTES = 5;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravelcrm:xero
                            {model : contacts or products}
                            {--full : Ignore the last sync time and fetch every record from Xero}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync Xero contacts or products with the CRM';

    /**
     * Counts for the summary line.
     *
     * @var array{fetched: int, created: int, updated: int, unchanged: int}
     */
    protected array $stats = ['fetched' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0];

    /**
     * The CRM owner's user id, resolved once per run.
     */
    protected ?int $ownerId = null;

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        // Artisan reuses a command instance within one process.
        $this->stats = ['fetched' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0];
        $this->ownerId = null;

        if (! XeroIntegration::installed()) {
            $this->error('LaravelCRM Xero integration requires the dcblogdev/laravel-xero package. Run: composer require dcblogdev/laravel-xero');

            return self::FAILURE;
        }

        $this->info('Updating LaravelCRM Xero Integration '.ucfirst($this->argument('model')).'...');

        if (! XeroIntegration::connected()) {
            // Not a failure: the schedule runs this on every install with Xero
            // credentials, connected or not.
            $this->error('LaravelCRM Xero integration not connected');

            return self::SUCCESS;
        }

        try {
            switch ($this->argument('model')) {
                case 'contacts':
                    $this->syncContacts();

                    break;

                case 'products':
                    $this->syncProducts();

                    break;

                case 'quotes':
                    //
                    break;

                case 'invoices':
                    if ($this->settingEnabled('xero_invoices')) {
                        foreach (Xero::invoices()->get() as $invoice) {
                            // Update invoices TBC
                        }
                    }

                    break;
            }
        } catch (Throwable $e) {
            report($e);

            $this->error('LaravelCRM Xero Integration '.ucfirst($this->argument('model')).' failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Updating LaravelCRM Xero Integration Complete.');

        return self::SUCCESS;
    }

    protected function syncContacts(): void
    {
        if (! $this->settingEnabled('xero_contacts')) {
            $this->info('LaravelCRM Xero Integration Contacts disabled');

            return;
        }

        $startedAt = CarbonImmutable::now('UTC');
        $since = $this->modifiedSince('xero_contacts_synced_at');
        $this->ownerId = $this->resolveOwnerId();

        $page = 1;

        do {
            $contacts = $this->fetch('Contacts', 'Contacts', [
                'page' => $page,
                'pageSize' => static::$contactsPageSize,
            ], $since);

            $this->stats['fetched'] += count($contacts);

            if ($contacts !== []) {
                DB::transaction(fn () => $this->syncContactsPage($contacts));
            }

            $page++;
        } while (count($contacts) >= static::$contactsPageSize);

        $this->storeWatermark('xero_contacts_synced_at', $startedAt);
        $this->summary('contacts');
    }

    /**
     * @param  array<int, array<string, mixed>>  $contacts
     */
    protected function syncContactsPage(array $contacts): void
    {
        $ids = array_values(array_filter(array_column($contacts, 'ContactID')));

        $xeroContacts = XeroContact::whereIn('contact_id', $ids)->with('organization')->get()->keyBy('contact_id');
        $xeroPeople = XeroPerson::whereIn('contact_id', $ids)->with('person.emails')->get()->keyBy('contact_id');

        foreach ($contacts as $contact) {
            $this->line('Updating LaravelCRM Xero Contact: '.$contact['Name'], null, OutputInterface::VERBOSITY_VERBOSE);

            $this->tally($this->syncContact($contact, $xeroContacts->get($contact['ContactID']), $xeroPeople->get($contact['ContactID'])));
        }
    }

    /**
     * @return string created, updated or unchanged
     */
    protected function syncContact(array $contact, ?XeroContact $xeroContact, ?XeroPerson $xeroPerson): string
    {
        $created = false;
        $changed = false;

        $organization = $xeroContact?->organization;

        if (! $organization) {
            $organization = Organization::create([
                'name' => $contact['Name'],
                'user_owner_id' => $this->ownerId,
            ]);
            $created = true;
        } else {
            $changed = $this->syncIfChanged($organization, ['name' => $contact['Name']]) || $changed;
        }

        if (! $xeroContact) {
            XeroContact::create([
                'organization_id' => $organization->id,
                'contact_id' => $contact['ContactID'],
                'name' => $contact['Name'],
            ]);
            $created = true;
        } else {
            $changed = $this->syncIfChanged($xeroContact, [
                'organization_id' => $organization->id,
                'name' => $contact['Name'],
            ]) || $changed;
        }

        if (isset($contact['FirstName']) || isset($contact['LastName'])) {
            $person = $xeroPerson?->person;

            $personValues = [
                'first_name' => $contact['FirstName'] ?? null,
                'last_name' => $contact['LastName'] ?? null,
                'organization_id' => $organization->id,
            ];

            if (! $person) {
                $person = Person::create($personValues + ['user_owner_id' => $this->ownerId]);
                $person->setRelation('emails', collect());
                $created = true;
            } else {
                $changed = $this->syncIfChanged($person, $personValues) || $changed;
            }

            if (isset($contact['EmailAddress'])) {
                $email = $person->emails->first(fn (Email $email) => (bool) $email->primary);

                if (! $email) {
                    $person->emails()->create([
                        'primary' => 1,
                        'address' => $contact['EmailAddress'],
                        'type' => 'work',
                    ]);
                    $changed = true;
                } else {
                    $changed = $this->syncIfChanged($email, [
                        'address' => $contact['EmailAddress'],
                        'type' => 'work',
                    ]) || $changed;
                }
            }

            $xeroPersonValues = [
                'person_id' => $person->id,
                'first_name' => $contact['FirstName'] ?? null,
                'last_name' => $contact['LastName'] ?? null,
                'email' => $contact['EmailAddress'] ?? null,
                'is_primary' => 1,
            ];

            if (! $xeroPerson) {
                XeroPerson::create(['contact_id' => $contact['ContactID']] + $xeroPersonValues);
                $created = true;
            } else {
                $changed = $this->syncIfChanged($xeroPerson, $xeroPersonValues) || $changed;
            }
        }

        return $created ? 'created' : ($changed ? 'updated' : 'unchanged');
    }

    protected function syncProducts(): void
    {
        if ($this->settingEnabled('xero_products')) {
            $startedAt = CarbonImmutable::now('UTC');
            $since = $this->modifiedSince('xero_products_synced_at');
            $this->ownerId = $this->resolveOwnerId();
            $currency = Setting::currency()?->value ?? 'USD';

            // Xero does not page Items; If-Modified-Since keeps the response
            // down to what changed.
            $items = $this->fetch('Items', 'Items', [], $since);

            $this->stats['fetched'] += count($items);

            foreach (array_chunk($items, static::ITEMS_BATCH_SIZE) as $batch) {
                DB::transaction(fn () => $this->syncItemsBatch($batch, $currency));
            }

            $this->storeWatermark('xero_products_synced_at', $startedAt);
            $this->summary('products');
        } else {
            $this->info('LaravelCRM Xero Integration Products disabled');
        }

        $this->pushProducts();
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function syncItemsBatch(array $items, string $currency): void
    {
        $ids = array_values(array_filter(array_column($items, 'ItemID')));

        $xeroItems = XeroItem::whereIn('item_id', $ids)->with('product.productPrices')->get()->keyBy('item_id');

        foreach ($items as $item) {
            $this->line('Updating LaravelCRM Xero Integration Item: '.$item['Name'], null, OutputInterface::VERBOSITY_VERBOSE);

            $this->tally($this->syncItem($item, $xeroItems->get($item['ItemID']), $currency));
        }
    }

    /**
     * @return string created, updated or unchanged
     */
    protected function syncItem(array $item, ?XeroItem $xeroItem, string $currency): string
    {
        $created = false;
        $changed = false;

        $productValues = [
            'code' => $item['Code'] ?? null,
            'purchase_account' => $item['PurchaseDetails']['AccountCode'] ?? null,
            'sales_account' => $item['SalesDetails']['AccountCode'] ?? null,
            'tax_rate' => $this->taxTypePercentage($item),
            'name' => $item['Name'],
            'description' => $item['Description'] ?? null,
        ];

        $product = $xeroItem?->product;

        if (! $product) {
            $product = Product::create($productValues + ['user_owner_id' => $this->ownerId]);
            $product->setRelation('productPrices', collect());
            $created = true;

            // ProductObserver replaces tax_rate with the install default on
            // create; put Xero's back so the next run finds nothing to change.
            $this->syncIfChanged($product, ['tax_rate' => $productValues['tax_rate']]);
        } else {
            $changed = $this->syncIfChanged($product, $productValues) || $changed;
        }

        if (isset($item['SalesDetails']['UnitPrice'])) {
            $price = $product->productPrices->firstWhere('currency', $currency);

            if (! $price) {
                $product->productPrices()->create([
                    'currency' => $currency,
                    'product_variation_id' => null,
                    'unit_price' => $item['SalesDetails']['UnitPrice'],
                ]);
                $changed = true;
            } else {
                $changed = $this->syncIfChanged($price, ['unit_price' => $item['SalesDetails']['UnitPrice']]) || $changed;
            }
        }

        $xeroItemValues = ['product_id' => $product->id] + $this->xeroItemValues($item);

        if (! $xeroItem) {
            XeroItem::create(['item_id' => $item['ItemID']] + $xeroItemValues);
            $created = true;
        } else {
            $changed = $this->syncIfChanged($xeroItem, $xeroItemValues) || $changed;
        }

        return $created ? 'created' : ($changed ? 'updated' : 'unchanged');
    }

    /**
     * Add every CRM product with a code and no Xero item to Xero.
     */
    protected function pushProducts(): void
    {
        $products = Product::whereNotNull('code')
            ->where('code', '!=', '')
            ->whereDoesntHave('xeroItem')
            ->lazyById(200);

        foreach ($products as $product) {
            $this->info('LaravelCRM Xero Integration Adding product '.$product->name.' to Xero');

            $defaultPrice = $product->getDefaultPrice();

            $xeroProduct = Xero::post('Items', [
                'Code' => $product->code,
                'Name' => $product->name,
                'Description' => $product->description,
                'PurchaseDetails' => [
                    'AccountCode' => $product->purchase_account ?? 310,
                ],
                'SalesDetails' => [
                    'UnitPrice' => ($defaultPrice?->unit_price) ? $defaultPrice->unit_price / 100 : null,
                    'AccountCode' => $product->sales_account ?? 200,
                ],
            ]);

            $item = $xeroProduct['body']['Items'][0];

            $product->xeroItem()->updateOrCreate([
                'item_id' => $item['ItemID'],
            ], $this->xeroItemValues($item));
        }
    }

    /**
     * The xero_items columns mirrored from a Xero item.
     */
    protected function xeroItemValues(array $item): array
    {
        return [
            'code' => $item['Code'] ?? null,
            'name' => $item['Name'] ?? null,
            'inventory_tracked' => $item['IsTrackedAsInventory'] ?? false,
            'is_sold' => $item['IsSold'] ?? false,
            'is_purchased' => $item['IsPurchased'] ?? false,
            'purchase_price' => $item['PurchaseDetails']['UnitPrice'] ?? null,
            'sell_price' => $item['SalesDetails']['UnitPrice'] ?? null,
            'purchase_description' => $item['PurchaseDescription'] ?? null,
        ];
    }

    /**
     * GET a Xero collection, optionally only what changed since a time.
     *
     * The dcblogdev client sends a fixed set of headers, so it cannot send
     * If-Modified-Since; this goes to the API directly with its token.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function fetch(string $endpoint, string $key, array $query, ?CarbonImmutable $since): array
    {
        $headers = [
            'Accept' => 'application/json',
            'Xero-tenant-id' => Xero::getTenantId(),
        ];

        if ($since) {
            $headers['If-Modified-Since'] = $since->utc()->format('Y-m-d\TH:i:s');
        }

        $response = Http::withToken(Xero::getAccessToken(false))
            ->withHeaders($headers)
            ->timeout(120)
            // Laravel passes null for a non-2xx response that is not an error
            // (e.g. 304 Not Modified), so both callbacks must accept it.
            ->retry(3, function (int $attempt, ?Throwable $e) {
                // Xero's rate limit says how long to wait.
                $retryAfter = $e instanceof RequestException ? (int) $e->response->header('Retry-After') : 0;

                return min(max($retryAfter, 1), 60) * 1000;
            }, fn (?Throwable $e) => $e instanceof RequestException && $e->response->status() === 429)
            ->get(static::API_URL.$endpoint, $query);

        if ($response->status() === 304) {
            return [];
        }

        $response->throw();

        return $response->json($key) ?? [];
    }

    /**
     * The If-Modified-Since time for a run: the last good run's start, less
     * the overlap. Null means fetch everything.
     */
    protected function modifiedSince(string $setting): ?CarbonImmutable
    {
        if ($this->option('full')) {
            return null;
        }

        $value = Setting::where('name', $setting)->value('value');

        if (! $value) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc()->subMinutes(static::WATERMARK_OVERLAP_MINUTES);
        } catch (Throwable) {
            return null;
        }
    }

    protected function storeWatermark(string $setting, CarbonImmutable $startedAt): void
    {
        Setting::updateOrCreate(['name' => $setting], ['value' => $startedAt->toIso8601String()]);
    }

    protected function settingEnabled(string $name): bool
    {
        return Setting::where('name', $name)->value('value') == 1;
    }

    protected function resolveOwnerId(): ?int
    {
        $userModel = config('auth.providers.users.model');
        $owner = config('laravel-crm.crm_owner');

        if (! $userModel || ! $owner) {
            return null;
        }

        return $userModel::where('email', $owner)->value('id');
    }

    /**
     * Update only the keys whose values differ, compared decrypted.
     *
     * @return bool whether anything was written
     */
    protected function syncIfChanged(EloquentModel $model, array $values): bool
    {
        $changed = [];

        foreach ($values as $key => $value) {
            if ($this->differs($model, $key, $value)) {
                $changed[$key] = $value;
            }
        }

        if ($changed === []) {
            return false;
        }

        $model->update($changed);

        return true;
    }

    protected function differs(EloquentModel $model, string $key, mixed $incoming): bool
    {
        $encrypted = config('laravel-crm.encrypt_db_fields')
            && method_exists($model, 'getEncryptable')
            && in_array($key, $model->getEncryptable(), true);

        if ($encrypted) {
            // Encrypting gives a fresh ciphertext every time, so compare plain text.
            return ! $this->sameValue($model->getAttribute($key), $incoming);
        }

        // Run the incoming value through the model's mutators (e.g. money
        // ×100) and compare it to the stored value.
        $probe = $model->newInstance();
        $probe->setAttribute($key, $incoming);

        return ! $this->sameValue($model->getAttributes()[$key] ?? null, $probe->getAttributes()[$key] ?? null);
    }

    protected function sameValue(mixed $current, mixed $incoming): bool
    {
        [$current, $incoming] = array_map(function ($value) {
            if (is_bool($value)) {
                return (int) $value;
            }

            return $value === '' ? null : $value;
        }, [$current, $incoming]);

        if ($current === null || $incoming === null) {
            return $current === $incoming;
        }

        // A database returns decimals as strings ("10.00"); JSON gives numbers.
        // Compare numerically only when one side is a real number, so codes
        // such as "001" and "1" stay different.
        if ((is_int($current) || is_float($current) || is_int($incoming) || is_float($incoming))
            && is_numeric($current) && is_numeric($incoming)) {
            return abs((float) $current - (float) $incoming) < 0.000001;
        }

        return (string) $current === (string) $incoming;
    }

    protected function tally(string $outcome): void
    {
        $this->stats[$outcome]++;
    }

    protected function summary(string $label): void
    {
        $this->info(sprintf(
            'LaravelCRM Xero Integration %s: %d fetched, %d created, %d updated, %d unchanged.',
            ucfirst($label),
            $this->stats['fetched'],
            $this->stats['created'],
            $this->stats['updated'],
            $this->stats['unchanged'],
        ));
    }

    protected function taxTypePercentage($item)
    {
        if (isset($item['SalesDetails']['TaxType'])) {
            switch ($item['SalesDetails']['TaxType']) {
                case 'OUTPUT':
                    return 10;

                case 'INPUT':
                    return 0;

                case 'INPUT2':
                    return 15;

                case 'CAPEXOUTPUT':
                    return 17.5;
            }
        }

        return null;
    }
}
