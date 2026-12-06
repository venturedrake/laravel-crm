<?php

/*
 * `laravelcrm:xero contacts` and `laravelcrm:xero products` run every ten
 * minutes. They used to download every contact and item each run and rewrite
 * every row - with encrypt_db_fields on, a fresh ciphertext made every
 * encrypted column look changed. They now fetch only what changed since the
 * last good run, page through contacts, and write a row only when a value
 * differs.
 */

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use VentureDrake\LaravelCrm\Console\LaravelCrmXero;
use VentureDrake\LaravelCrm\Models\Email;
use VentureDrake\LaravelCrm\Models\Organization;
use VentureDrake\LaravelCrm\Models\Person;
use VentureDrake\LaravelCrm\Models\Product;
use VentureDrake\LaravelCrm\Models\ProductPrice;
use VentureDrake\LaravelCrm\Models\Setting;
use VentureDrake\LaravelCrm\Models\XeroContact;
use VentureDrake\LaravelCrm\Models\XeroItem;
use VentureDrake\LaravelCrm\Models\XeroPerson;

/**
 * Stands in for the Xero facade: token and tenant for the direct HTTP calls,
 * and post() for the products push.
 */
class SyncXeroStub
{
    /** @var array<int, array{0: string, 1: array}> */
    public array $posts = [];

    public function isConnected(): bool
    {
        return true;
    }

    public function getAccessToken($redirectWhenNotConnected = true): string
    {
        return 'token-1';
    }

    public function getTenantId(): string
    {
        return 'tenant-1';
    }

    public function post(string $url, array $data): array
    {
        $this->posts[] = [$url, $data];

        return ['body' => ['Items' => [[
            'ItemID' => 'pushed-'.$data['Code'],
            'Code' => $data['Code'],
            'Name' => $data['Name'],
            'IsTrackedAsInventory' => false,
            'IsSold' => true,
            'IsPurchased' => true,
        ]]], 'headers' => []];
    }
}

function xeroContactRow(int $n, array $overrides = []): array
{
    return array_merge([
        'ContactID' => "contact-{$n}",
        'Name' => "Company {$n}",
        'FirstName' => "First{$n}",
        'LastName' => "Last{$n}",
        'EmailAddress' => "person{$n}@example.com",
    ], $overrides);
}

function xeroItemRow(int $n, array $overrides = []): array
{
    return array_merge([
        'ItemID' => "item-{$n}",
        'Code' => "CODE-{$n}",
        'Name' => "Item {$n}",
        'Description' => "Item {$n} description",
        'IsTrackedAsInventory' => false,
        'IsSold' => true,
        'IsPurchased' => true,
        'PurchaseDescription' => null,
        'PurchaseDetails' => ['UnitPrice' => 5, 'AccountCode' => '310'],
        'SalesDetails' => ['UnitPrice' => 12.5, 'AccountCode' => '200', 'TaxType' => 'OUTPUT'],
    ], $overrides);
}

/**
 * What the faked Xero endpoints serve. Http::fake() stacks and the first
 * match wins, so the fakes are registered once and read from here.
 */
class XeroFakeData
{
    public static array $contacts = [];

    public static int $pageSize = 1000;

    public static array $items = [];

    public static bool $registered = false;

    public static function register(): void
    {
        if (static::$registered) {
            return;
        }

        static::$registered = true;

        Http::fake([
            'api.xero.com/api.xro/2.0/Contacts*' => function (Request $request) {
                $page = (int) ($request->data()['page'] ?? 1);

                return Http::response(['Contacts' => array_slice(static::$contacts, ($page - 1) * static::$pageSize, static::$pageSize)]);
            },
            'api.xero.com/api.xro/2.0/Items*' => fn () => Http::response(['Items' => static::$items]),
        ]);
    }
}

/**
 * Serve $contacts from the Contacts endpoint in pages of $pageSize.
 */
function fakeXeroContacts(array $contacts, int $pageSize = 1000): void
{
    XeroFakeData::$contacts = $contacts;
    XeroFakeData::$pageSize = $pageSize;
    XeroFakeData::register();
}

function fakeXeroItems(array $items): void
{
    XeroFakeData::$items = $items;
    XeroFakeData::register();
}

/**
 * Count UPDATE statements run by $callback, ignoring the watermark setting.
 */
function countUpdates(callable $callback): int
{
    $updates = 0;

    DB::listen(function ($query) use (&$updates) {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'update') && ! str_contains($query->sql, 'settings')) {
            $updates++;
        }
    });

    $callback();

    return $updates;
}

function watermark(string $name): ?string
{
    return Setting::where('name', $name)->value('value');
}

beforeEach(function () {
    $this->xero = new SyncXeroStub;
    app()->instance('xero', $this->xero);
    Facade::clearResolvedInstance('xero');

    Setting::updateOrCreate(['name' => 'xero_contacts'], ['value' => 1]);
    Setting::updateOrCreate(['name' => 'xero_products'], ['value' => 1]);
    Setting::updateOrCreate(['name' => 'currency'], ['value' => 'USD']);

    XeroFakeData::$registered = false;
    Http::preventStrayRequests();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    LaravelCrmXero::$contactsPageSize = 1000;
});

test('the first contacts run fetches everything and creates the CRM records', function () {
    CarbonImmutable::setTestNow('2026-12-06 10:00:00');
    fakeXeroContacts([xeroContactRow(1), xeroContactRow(2, ['FirstName' => null, 'LastName' => null, 'EmailAddress' => null])]);

    $this->artisan('laravelcrm:xero', ['model' => 'contacts'])
        ->expectsOutputToContain('2 fetched, 2 created, 0 updated, 0 unchanged')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => ! $request->hasHeader('If-Modified-Since')
        && $request->header('Xero-tenant-id') === ['tenant-1']
        && $request->header('Authorization') === ['Bearer token-1']);

    $organization = XeroContact::where('contact_id', 'contact-1')->first()->organization;
    expect($organization->name)->toBe('Company 1');

    $person = XeroPerson::where('contact_id', 'contact-1')->first()->person;
    expect($person->first_name)->toBe('First1')
        ->and($person->last_name)->toBe('Last1')
        ->and($person->organization_id)->toBe($organization->id)
        ->and($person->emails()->where('primary', true)->first()->address)->toBe('person1@example.com');

    // A contact with no person gets an organization only.
    expect(XeroContact::where('contact_id', 'contact-2')->first()->organization->name)->toBe('Company 2')
        ->and(XeroPerson::where('contact_id', 'contact-2')->exists())->toBeFalse();

    expect(watermark('xero_contacts_synced_at'))->toBe(CarbonImmutable::parse('2026-12-06 10:00:00', 'UTC')->toIso8601String());
});

test('the next run sends If-Modified-Since as the watermark less the overlap', function () {
    Setting::updateOrCreate(['name' => 'xero_contacts_synced_at'], ['value' => '2026-12-06T10:00:00+00:00']);
    fakeXeroContacts([]);

    $this->artisan('laravelcrm:xero', ['model' => 'contacts'])->assertSuccessful();

    $expected = CarbonImmutable::parse('2026-12-06T10:00:00Z')
        ->subMinutes(LaravelCrmXero::WATERMARK_OVERLAP_MINUTES)
        ->format('Y-m-d\TH:i:s');

    Http::assertSent(fn (Request $request) => $request->header('If-Modified-Since') === [$expected]);
});

test('--full ignores the watermark', function () {
    Setting::updateOrCreate(['name' => 'xero_contacts_synced_at'], ['value' => '2026-12-06T10:00:00+00:00']);
    fakeXeroContacts([]);

    $this->artisan('laravelcrm:xero', ['model' => 'contacts', '--full' => true])->assertSuccessful();

    Http::assertSent(fn (Request $request) => ! $request->hasHeader('If-Modified-Since'));
});

test('contacts are fetched page by page until a short page', function () {
    LaravelCrmXero::$contactsPageSize = 2;
    fakeXeroContacts(array_map(fn ($n) => xeroContactRow($n), range(1, 5)), 2);

    $this->artisan('laravelcrm:xero', ['model' => 'contacts'])
        ->expectsOutputToContain('5 fetched, 5 created')
        ->assertSuccessful();

    expect(Http::recorded()->map(fn ($pair) => $pair[0]->data()['page'])->all())->toBe([1, 2, 3])
        ->and(Http::recorded()->first()[0]->data()['pageSize'])->toBe(2)
        ->and(XeroContact::count())->toBe(5);
});

test('a full last page fetches one more, empty, page', function () {
    LaravelCrmXero::$contactsPageSize = 2;
    fakeXeroContacts(array_map(fn ($n) => xeroContactRow($n), range(1, 4)), 2);

    $this->artisan('laravelcrm:xero', ['model' => 'contacts'])->assertSuccessful();

    expect(Http::recorded()->map(fn ($pair) => $pair[0]->data()['page'])->all())->toBe([1, 2, 3]);
});

test('re-running with identical data writes nothing', function (bool $encrypt) {
    config(['laravel-crm.encrypt_db_fields' => $encrypt]);

    fakeXeroContacts([xeroContactRow(1), xeroContactRow(2)]);
    $this->artisan('laravelcrm:xero', ['model' => 'contacts'])->assertSuccessful();

    if ($encrypt) {
        // The stored values really are ciphertext.
        expect(DB::table('crm_organizations')->value('name'))->not->toBe('Company 1');
    }

    $updates = countUpdates(function () {
        $this->artisan('laravelcrm:xero', ['model' => 'contacts', '--full' => true])
            ->expectsOutputToContain('2 fetched, 0 created, 0 updated, 2 unchanged')
            ->assertSuccessful();
    });

    expect($updates)->toBe(0);
})->with(['plain' => false, 'encrypted' => true]);

test('a changed contact updates only what changed', function () {
    config(['laravel-crm.encrypt_db_fields' => true]);

    fakeXeroContacts([xeroContactRow(1), xeroContactRow(2)]);
    $this->artisan('laravelcrm:xero', ['model' => 'contacts'])->assertSuccessful();

    fakeXeroContacts([xeroContactRow(1, ['Name' => 'Renamed Co', 'EmailAddress' => 'new@example.com']), xeroContactRow(2)]);

    $this->artisan('laravelcrm:xero', ['model' => 'contacts', '--full' => true])
        ->expectsOutputToContain('2 fetched, 0 created, 1 updated, 1 unchanged')
        ->assertSuccessful();

    $organization = XeroContact::where('contact_id', 'contact-1')->first()->organization;
    expect($organization->name)->toBe('Renamed Co')
        ->and(XeroContact::where('contact_id', 'contact-1')->value('name'))->toBe('Renamed Co')
        ->and(XeroPerson::where('contact_id', 'contact-1')->first()->person->emails->first()->address)->toBe('new@example.com')
        ->and(Organization::count())->toBe(2)
        ->and(Person::count())->toBe(2)
        ->and(Email::count())->toBe(2);
});

test('a failed request leaves the watermark unchanged', function () {
    Setting::updateOrCreate(['name' => 'xero_contacts_synced_at'], ['value' => '2026-12-06T10:00:00+00:00']);
    Http::fake(['api.xero.com/*' => Http::response(['Message' => 'boom'], 500)]);

    $this->artisan('laravelcrm:xero', ['model' => 'contacts'])->assertFailed();

    expect(watermark('xero_contacts_synced_at'))->toBe('2026-12-06T10:00:00+00:00');
});

test('a failure on a later page leaves the watermark unchanged', function () {
    LaravelCrmXero::$contactsPageSize = 2;
    Http::fake([
        'api.xero.com/api.xro/2.0/Contacts*' => Http::sequence()
            ->push(['Contacts' => [xeroContactRow(1), xeroContactRow(2)]])
            ->push(['Message' => 'boom'], 500),
    ]);

    $this->artisan('laravelcrm:xero', ['model' => 'contacts'])->assertFailed();

    // The first page was committed; the run as a whole was not.
    expect(XeroContact::count())->toBe(2)
        ->and(watermark('xero_contacts_synced_at'))->toBeNull();
});

test('a 304 Not Modified is an empty, successful run', function (string $model, string $label) {
    CarbonImmutable::setTestNow('2026-12-06 10:10:00');
    Setting::updateOrCreate(['name' => "xero_{$model}_synced_at"], ['value' => '2026-12-06T10:00:00+00:00']);
    Http::fake(['api.xero.com/*' => Http::response('', 304)]);

    $this->artisan('laravelcrm:xero', ['model' => $model])
        ->expectsOutputToContain("{$label}: 0 fetched, 0 created, 0 updated, 0 unchanged")
        ->assertSuccessful();

    Http::assertSentCount(1);
    expect(watermark("xero_{$model}_synced_at"))->toBe(CarbonImmutable::parse('2026-12-06 10:10:00', 'UTC')->toIso8601String());
})->with([
    'contacts' => ['contacts', 'Contacts'],
    'products' => ['products', 'Products'],
]);

test('a 429 is retried after Retry-After', function () {
    Sleep::fake();

    Http::fake([
        'api.xero.com/api.xro/2.0/Contacts*' => Http::sequence()
            ->push(['Message' => 'slow down'], 429, ['Retry-After' => '7'])
            ->push(['Contacts' => [xeroContactRow(1)]]),
    ]);

    $this->artisan('laravelcrm:xero', ['model' => 'contacts'])
        ->expectsOutputToContain('1 fetched, 1 created')
        ->assertSuccessful();

    Http::assertSentCount(2);
    Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 7, 1);
});

test('disabled contacts sync fetches nothing', function () {
    Setting::where('name', 'xero_contacts')->update(['value' => 0]);

    $this->artisan('laravelcrm:xero', ['model' => 'contacts'])
        ->expectsOutputToContain('Contacts disabled')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(watermark('xero_contacts_synced_at'))->toBeNull();
});

test('the first products run creates products, prices and mirror rows', function () {
    CarbonImmutable::setTestNow('2026-12-06 10:05:00');
    fakeXeroItems([xeroItemRow(1)]);

    $this->artisan('laravelcrm:xero', ['model' => 'products'])
        ->expectsOutputToContain('1 fetched, 1 created, 0 updated, 0 unchanged')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request) => ! $request->hasHeader('If-Modified-Since'));

    $xeroItem = XeroItem::where('item_id', 'item-1')->first();
    $product = $xeroItem->product;

    expect($product->name)->toBe('Item 1')
        ->and($product->code)->toBe('CODE-1')
        ->and((float) $product->tax_rate)->toBe(10.0)
        ->and($product->sales_account)->toBe('200')
        ->and(ProductPrice::where('product_id', $product->id)->value('unit_price'))->toBe(1250)
        ->and((bool) $xeroItem->is_sold)->toBeTrue()
        ->and($xeroItem->code)->toBe('CODE-1');

    expect(watermark('xero_products_synced_at'))->toBe(CarbonImmutable::parse('2026-12-06 10:05:00', 'UTC')->toIso8601String())
        ->and($this->xero->posts)->toBe([]);
});

test('re-running products with identical data writes nothing', function () {
    fakeXeroItems([xeroItemRow(1, ['SalesDetails' => ['UnitPrice' => 12, 'AccountCode' => '200', 'TaxType' => 'OUTPUT']]), xeroItemRow(2, ['Description' => null])]);
    $this->artisan('laravelcrm:xero', ['model' => 'products'])->assertSuccessful();

    $updates = countUpdates(function () {
        $this->artisan('laravelcrm:xero', ['model' => 'products', '--full' => true])
            ->expectsOutputToContain('2 fetched, 0 created, 0 updated, 2 unchanged')
            ->assertSuccessful();
    });

    expect($updates)->toBe(0);
});

test('a changed item price updates the product price', function () {
    fakeXeroItems([xeroItemRow(1)]);
    $this->artisan('laravelcrm:xero', ['model' => 'products'])->assertSuccessful();

    fakeXeroItems([xeroItemRow(1, ['SalesDetails' => ['UnitPrice' => 20, 'AccountCode' => '200', 'TaxType' => 'OUTPUT']])]);
    $this->artisan('laravelcrm:xero', ['model' => 'products', '--full' => true])
        ->expectsOutputToContain('1 fetched, 0 created, 1 updated, 0 unchanged')
        ->assertSuccessful();

    expect(ProductPrice::count())->toBe(1)
        ->and(ProductPrice::value('unit_price'))->toBe(2000);
});

test('the push sends only products with a code and no Xero item', function () {
    Setting::where('name', 'xero_products')->update(['value' => 0]);

    $linked = Product::create(['name' => 'Linked', 'code' => 'LINKED']);
    XeroItem::create(['product_id' => $linked->id, 'item_id' => 'item-linked', 'code' => 'LINKED']);
    Product::create(['name' => 'No code']);
    Product::create(['name' => 'Empty code', 'code' => '']);
    $new = Product::create(['name' => 'New', 'code' => 'NEW']);

    $this->artisan('laravelcrm:xero', ['model' => 'products'])->assertSuccessful();

    expect(array_column($this->xero->posts, 1))->toHaveCount(1)
        ->and($this->xero->posts[0][0])->toBe('Items')
        ->and($this->xero->posts[0][1]['Code'])->toBe('NEW')
        ->and($new->fresh()->xeroItem->item_id)->toBe('pushed-NEW');

    // The pull was disabled, so nothing was fetched.
    Http::assertNothingSent();

    // Now that it has a Xero item, a second run pushes nothing.
    $this->xero->posts = [];
    $this->artisan('laravelcrm:xero', ['model' => 'products'])->assertSuccessful();
    expect($this->xero->posts)->toBe([]);
});
