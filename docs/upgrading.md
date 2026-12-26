# Upgrade guide

Published at <https://laravelcrm.com/docs/2.x/upgrading>, which is where the CRM's own
"Upgrade guide" links point.

Notes for operators upgrading an existing `venturedrake/laravel-crm` install.

Two things to read: **How to update** below, which is the same every release, and the
**version-specific notes** at the bottom for the release you are moving to. Read the latter
**before** you deploy — some releases change who is allowed to do what, and the failure mode is a
`403` for a user who could previously click the button.

---

## Secure CRM attachment storage before upgrading

Livewire stages files before the CRM validates an attachment. If the host has served its
temporary upload directory publicly, block anonymous access to that directory at the web
server, CDN or object store immediately. Preserve access logs and quarantine suspect files
outside the web root before cleanup. A disk change affects future uploads only.

1. **Set the temporary disk in the consuming application.** In the existing
   `temporary_file_upload` section of `config/livewire.php`, set `'disk' => 'local'` or the
   name of a private shared disk. If the config file is missing, publish it with
   `php artisan livewire:publish --config`. This setting applies to every Livewire uploader
   in the host. Check the resolved root in `config/filesystems.php` against the document
   root, public symlinks and web-server aliases. For object storage, deny anonymous reads
   to the temporary prefix through both the bucket and any CDN. [Livewire upload configuration](https://livewire.laravel.com/docs/3.x/uploads#configuration)
2. **Choose the permanent disk before rollout.** New CRM attachments use
   `laravel-crm.attachments.disk`. An unset or blank value uses `local`. Set
   `LARAVEL_CRM_ATTACHMENTS_DISK` to another private disk if needed. On multi-node or
   ephemeral hosts, select durable shared storage for attachments and make staged uploads
   available to the node that saves them. Verify the permanent disk's access settings too.
   Existing attachments download from their recorded disk. Review any formerly public
   attachments and cached copies separately. Rebuild cached configuration on every node.
3. **Update Livewire with the package.** The attachment policy uses file contents to
   validate the MIME type and independently checks the submitted filename extension.
   The package requires Livewire 3.8.6 or later on 3.x, or 4.4.8 or later on 4.x. Both
   minimums detect the MIME type from the staged bytes, including on remote disks.
   If Composer has locked an earlier release, include
   `livewire/livewire` in the package update. [Laravel file validation](https://laravel.com/docs/12.x/validation#rule-mimes)
4. **Verify the deployed paths.** Upload a uniquely named, harmless text document through
   the CRM Files tab. In the browser debugger, pause at the upload success callback just
   before `$wire.save()`. Locate the actual staged object on the private disk and verify
   its contents. From a signed-out client, request the corresponding unsigned public URL
   using the object's storage name. Check the old public temporary URL with a known,
   harmless file present there as well. Both requests should deny access or return 404.
   Resume the save, download the attachment from the CRM, and compare the downloaded
   bytes with the original. Remove the test documents after verification.

---

## How to update (local)

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

That is the whole procedure. The first command republishes assets and clears caches via the
composer hook; the second applies database changes.

> `composer update && php artisan migrate` is **not** enough. Migrations published before 2.4.0
> ship as `.stub` files that have to be published into your `database/migrations` before the
> migrator can see them, and a stale `manifest.json` will point at asset filenames that no longer
> exist on disk. `laravelcrm:update` does both.

---

## How to update (production deploy)

```bash
composer install --no-dev --optimize-autoloader   # post-autoload-dump fires laravelcrm:upgrade
php artisan laravelcrm:update --force             # migrations + backfills, no prompts
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

`--force` skips the production confirmation prompt. `laravelcrm:update` exits non-zero if
migrations or seeding fail, so `&&` chains and CI steps stop where they should.

### Zero-downtime deploys (Envoyer, Deployer, Vapor)

The two commands belong in different hooks:

| Command | Hook | Why |
| --- | --- | --- |
| `laravelcrm:upgrade` | **Build / install** (it fires automatically from `composer install`) | It writes into *that release's* `public/`, so it has to run per release directory, before the symlink flips |
| `laravelcrm:update` | **Activate / after-deploy**, once | It touches the shared database. Running it per server would run the same migrations concurrently |

If your platform builds each release in a fresh directory, nothing extra is needed for the first
one — the composer hook handles it. Just make sure the second is not in a per-server hook.

---

## What each command does

| | `laravelcrm:upgrade` | `laravelcrm:update` |
| --- | --- | --- |
| Republishes built assets (JS/CSS/images) | ✅ | ✅ (calls `upgrade` first) |
| Prunes stale content-hashed build files | ✅ | ✅ |
| Clears cached config, routes, views | ✅ | ✅ |
| Publishes Flasher assets | ✅ | ✅ |
| Publishes migration stubs | ❌ | ✅ |
| Runs `migrate` | ❌ | ✅ |
| Runs seeders and data backfills | ❌ | ✅ |
| Stamps the `db_version` marker | ❌ | ✅ |
| Prompts | never | only on an interactive production console, unless `--force` |
| Exits non-zero on failure | only if asset publishing itself errors | on any failure |

**`laravelcrm:upgrade` never opens a database connection.** That is deliberate: it runs from a
composer hook, which can fire during a build when the database is unreachable, mid-migration, or
belongs to a different release. All database work is in `laravelcrm:update`, which you run
explicitly.

`laravelcrm:update` also runs the lookup-data seeders that this guide used to tell you to run by
hand — `laravelcrm:lead-sources`, and on teams installs `laravelcrm:permissions`,
`laravelcrm:labels`, `laravelcrm:addresstypes`, `laravelcrm:contacttypes` and
`laravelcrm:organizationtypes`. All are idempotent.

---

## One-time step for installs from before 2.4.0

New installs get this from `laravelcrm:install`. Existing hosts add it once, to the host
application's `composer.json`:

```json
"scripts": {
    "post-autoload-dump": [
        "@php artisan package:discover --ansi",
        "@php artisan laravelcrm:upgrade --ansi"
    ]
}
```

Then run `composer dump-autoload` to confirm it fires. From that point on, every `composer install`
and `composer update` republishes CRM assets and clears caches on its own.

The line must come **after** `package:discover` — that is what makes the package's artisan
commands resolvable.

---

## Caveats

**Published views are frozen.** If you ran `vendor:publish --tag=views`, your host's copies in
`resources/views/vendor/laravel-crm` shadow the package's and will *not* pick up template changes
from a release. Re-publish with `--force` and re-apply your edits, or diff the package's
`resources/views` against your copies before upgrading. The same applies to published lang files.

**New config keys arrive automatically, but caches hide them.** Keys added to
`config/package.php` and `config/laravel-crm.php` reach your app through `mergeConfigFrom`, so you
do not need to re-publish the config. A stale `php artisan config:cache` from the previous release
will hide them — the composer hook runs `config:clear` for exactly this reason. Keys you have
overridden in your published `config/laravel-crm.php` stay as you set them.

2.4.0 adds one: `upgrade_guide_url` (`LARAVEL_CRM_UPGRADE_GUIDE_URL`), which every "Upgrade guide"
link in the CRM now points at, defaulting to <https://laravelcrm.com/docs/2.x/upgrading>. It is
separate from `docs_url`, which keeps carrying the "View version X details" link. Override it if
you host your own documentation.

**The database can be behind the code without anything looking wrong.** The CRM stamps a
`db_version` setting when `laravelcrm:update` completes and reports a banner when the installed
code is ahead of it, or when one of *this package's* migrations has not run. Migrations belonging
to your own application or to other packages are not counted — an unrun migration of yours will
never raise a CRM banner. If you see *"Your Laravel CRM version requires some database updates"*,
run `php artisan laravelcrm:update`.

**Rolling back the package does not roll back the database.** Migrations are not reversed by
downgrading the composer constraint. Restore from a backup if you need to go back.

**Remove the composer hook before you remove the package.** `post-autoload-dump` fires on
`composer remove venturedrake/laravel-crm` too, at which point `laravelcrm:upgrade` no longer
exists and composer reports the script returned a non-zero exit code. Delete the
`@php artisan laravelcrm:upgrade --ansi` line from your `composer.json` first.

---

## Version-specific notes

## 2.7.9

This is a bug-fix release that also lets you turn off the REST API. Run these commands in the host
application when upgrading from 2.7.8.

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

This patch adds no migrations, and the built assets did not change. The Artisan command advances
the `db_version` marker to 2.7.9.

### New config key: turn off the REST API

`api_enabled` (`LARAVEL_CRM_API_ENABLED`) defaults to `true`, so the API keeps working as before.
Set it to `false` and no `/crm/api/v2` routes are registered. The key arrives through
`mergeConfigFrom`, so you do not need to re-publish the config. If you cache config or routes,
rebuild both caches after changing it. See [Disabling the API](api.md#disabling-the-api).

### Amounts in currencies without two decimals

The CRM stores every amount as the amount x 100, but displayed it as if it were in the currency's
own minor units. Yen (JPY) amounts showed 100 times too big, and Kuwaiti dinar (KWD) amounts 10
times too small. They now show at the right scale (#171). **USD, EUR, AUD and other two-decimal
currencies look the same as before.**

- **No records are recalculated.** The stored amounts were right; only the display was wrong. If
  someone entered amounts at the wrong scale to make them look right, correct those by hand.
- **Currencies with no decimals now round to whole units.** Lines, tax and payments in a currency
  like JPY are rounded when they are calculated. An older document keeps its stored amounts until
  it is edited and saved.
- **Older invoices that owe a fraction of a yen can be paid off.** A payment within a yen of the
  balance settles the invoice.
- **Use `crm_money()` in your own code.** If your host application or your published views call
  `money($amount, $currency)` on a CRM amount, change it to `crm_money($amount, $currency)`.
  `money()` still shows the wrong scale for these currencies.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, this release changes these 39.
An old copy still shows JPY, KWD and similar amounts at the wrong scale. If you only use two-decimal
currencies, an old copy looks the same as the new one.

| Where the amounts show | Views |
|---|---|
| PDFs | `invoices/pdf.blade.php`, `quotes/pdf.blade.php`, `orders/pdf.blade.php`, `purchase-orders/pdf.blade.php`, and `invoice`, `quote`, `order` and `purchase-order.blade.php` in each of `pdfs/bold/`, `pdfs/compact/`, `pdfs/modern/` and `pdfs/professional/` |
| Record pages, indexes, boards and the dashboard | `livewire/dashboard.blade.php`, `livewire/deals/deal-show.blade.php`, `livewire/invoices/invoice-show.blade.php`, `livewire/kanban-board/record.blade.php`, `livewire/leads/lead-show.blade.php`, `livewire/orders/order-index.blade.php`, `livewire/orders/order-related-index.blade.php`, `livewire/orders/order-show.blade.php`, `livewire/organizations/organization-show.blade.php`, `livewire/products/product-index.blade.php`, `livewire/products/product-show.blade.php`, `livewire/purchase-orders/purchase-order-show.blade.php`, `livewire/quotes/quote-show.blade.php` |
| Emails | `mail/templates/send-invoice/message.blade.php`, `mail/templates/send-purchase-order/message.blade.php`, `mail/templates/send-quote/message.blade.php` |
| Portal | `portal/invoices/show.blade.php`, `portal/purchase-orders/show.blade.php`, `portal/quotes/show.blade.php` |

If you upgrade from an earlier version, also follow the 2.7.8 notes.

## 2.7.8

This is a bug-fix release. Run these commands in the host application when upgrading from 2.7.7.

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

This patch adds no migrations or config keys. The Artisan command advances the `db_version`
marker to 2.7.8.

### Assets rebuilt

The fix for activity date badges on narrow screens (#164) adds CSS classes, so this release ships
a new `app-*.css` build and `manifest.json`. The composer hook (`laravelcrm:upgrade`) republishes
them, and `laravelcrm:update` runs it too. If your deploy skips the composer hook, republish the
assets with `php artisan laravelcrm:upgrade`. **Until you do, activity date badges still spill out
of their cards on narrow screens.**

### Behaviour change: blank addresses are not saved

The person and organization create and edit forms add an empty address row with the default
country when the record has no address. That row was saved as a country-only address. It is now
skipped, and a blank, country-only address saved before this release is deleted the next time the
person or organization is saved (#168). A new organization typed in on a lead or deal also gets no
address when only the prefilled country was given (#167).

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, this release changes these:

| View | What you miss if you keep the old copy |
|---|---|
| `livewire/calls/call-item.blade.php`, `livewire/files/file-item.blade.php`, `livewire/lunches/lunch-item.blade.php`, `livewire/meetings/meeting-item.blade.php`, `livewire/notes/note-item.blade.php`, `livewire/tasks/task-item.blade.php` | The fix for activity date badges (#164). An old copy still has badges spilling out of their cards on narrow screens |
| `livewire/products/product-show.blade.php`, `components/custom-field-values/_row.blade.php` | The fix for the product page on narrow screens (#165). An old copy still has the product page scrolling sideways |
| `livewire/notes/note-item.blade.php` | The warning shown when a note is changed in another copy on the page while you edit it (#166). The other copies still refresh, and Edit still loads the latest text, with the old view |
| `livewire/people/person-show.blade.php`, `livewire/organizations/organization-show.blade.php`, `livewire/related-people.blade.php`, `livewire/related-organizations.blade.php` | The fix for the person and organization pages on narrow screens (#169). An old copy still has the page scrolling sideways |

If you upgrade from an earlier version, also follow the 2.7.7 notes.

## 2.7.7

This is a bug-fix release. Run these commands in the host application when upgrading from 2.7.6.

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

This patch adds no migrations or config keys. The Artisan command advances the `db_version`
marker to 2.7.7.

### Assets rebuilt

The fix for console errors after `wire:navigate` (#162) is in JavaScript, so this release ships a
new `app-*.js` build and `manifest.json`. The composer hook (`laravelcrm:upgrade`) republishes
them, and `laravelcrm:update` runs it too. If your deploy skips the composer hook, republish the
assets with `php artisan laravelcrm:upgrade`. **Until you do, the browser console still logs
errors such as `selected is not defined` after a `wire:navigate` link is followed while a request
is in flight.**

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, this release changes these:

| View | What you miss if you keep the old copy |
|---|---|
| `invoices/pdf.blade.php`, `quotes/pdf.blade.php`, `orders/pdf.blade.php`, `purchase-orders/pdf.blade.php`, and `invoice`, `quote`, `order` and `purchase-order.blade.php` in each of `pdfs/bold/`, `pdfs/compact/`, `pdfs/modern/` and `pdfs/professional/` | The postcode on addresses in invoice, quote, order and purchase order PDFs (#160) |
| `livewire/calls/call-item.blade.php`, `livewire/files/file-item.blade.php`, `livewire/lunches/lunch-item.blade.php`, `livewire/meetings/meeting-item.blade.php`, `livewire/notes/note-item.blade.php`, `livewire/tasks/task-item.blade.php` | The fix for Delete (#161). An old copy still throws `showModal is not a function` when the record is shown in both the Activity tab and its own tab |

If you upgrade from an earlier version, also follow the 2.7.6 notes.

## 2.7.6

This is a bug-fix release, with a behaviour change for installs connected to Xero. Run these
commands in the host application when upgrading from 2.7.5.

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

This patch adds no migrations. The Artisan command advances the `db_version` marker to 2.7.6.

### Assets rebuilt

The fix for the Xero icon in index tables adds CSS classes, so this release ships a new
`app-*.css` build and `manifest.json`. The composer hook (`laravelcrm:upgrade`) republishes them,
and `laravelcrm:update` runs it too. If your deploy skips the composer hook, republish the assets
with `php artisan laravelcrm:upgrade`. **Until you do, the Xero icon in index tables still shrinks
to a dot or disappears.**

### Invoices and purchase orders are saved only if Xero accepts them

When Xero is connected, a new invoice or purchase order is now sent to Xero as the last step of
saving it, inside the same database transaction:

- **Xero accepts it:** it is saved, with its `crm_xero_invoices` / `crm_xero_purchase_orders` row,
  as before.
- **Xero rejects it, or cannot be reached:** nothing is saved. That includes a person or
  organization typed in on the form and its custom field values. The form keeps what was entered
  and shows the reason next to Save, for example
  `The invoice wasn't saved. Xero rejected it: Item code 'ADM-179' is not valid.` Failures that
  are not Xero's own validation errors are reported to your exception handler.
- **The organization has no Xero contact, or there is no organization:** the document is refused
  before Xero is called. **A new organization has no Xero contact**, so with Xero connected an
  invoice for one is blocked until the contact sync (`php artisan laravelcrm:xero`) has linked it.
- **The CRM save fails after Xero accepted it** (for example a custom field): the invoice is
  voided in Xero, or the purchase order deleted. If that call fails as well, the error log names
  both documents so you can void it by hand.

The REST API answers `POST /crm/api/v2/invoices` with a `422` and the reason under
`errors.xero`. Earlier releases saved the document and then failed, which is how a retry made a
duplicate.

Only creating a document pushes it; editing one never has.

### New config key

```php
'xero' => [
    'require_push' => env('LARAVEL_CRM_XERO_REQUIRE_PUSH', true),
],
```

It reaches an existing install through `mergeConfigFrom`, so you do not need to re-publish
`config/laravel-crm.php`. Set `LARAVEL_CRM_XERO_REQUIRE_PUSH=false` to keep saving documents that
Xero rejects. They are then saved without a Xero record, the form shows the reason as a warning
toast, the API adds it under `warnings` in the `201` response, and the failure is reported.

### The Xero invoice setting now does something, and purchase orders have one

On the Xero integration settings page, "Create Invoices" (`xero_invoices`) now decides whether
invoices are pushed, and the new "Create Purchase Orders" (`xero_purchase_orders`) decides whether
purchase orders are. A setting that was never saved counts as **on**, which is how every earlier
release behaved.

The invoice toggle used to have no effect, and the page showed it off until it was saved. **If you
saved that page with the toggle off, invoices stop being pushed after this upgrade.** Open the page
and check both toggles.

### Item codes

A line whose product is not linked to a Xero item is now sent without an `ItemCode`, as a plain
description line. Earlier releases sent the CRM product code, and Xero rejected the whole document
when it had no item with that code. A variation's code is still sent only when Xero already has an
item with that code.

### Documents saved but never sent to Xero (2.7.0 to 2.7.5)

On these releases a document Xero rejected was still saved, with no Xero record. To list the ones
created since Xero was connected (the Xero package's token table has no `crm_` prefix):

```sql
SELECT i.id, i.invoice_id, i.number, i.organization_id, i.total / 100 AS total, i.created_at
FROM crm_invoices i
LEFT JOIN crm_xero_invoices xi ON xi.invoice_id = i.id AND xi.deleted_at IS NULL
WHERE xi.id IS NULL
  AND i.deleted_at IS NULL
  AND i.created_at >= (SELECT MIN(created_at) FROM xero_tokens);

SELECT po.id, po.purchase_order_id, po.number, po.organization_id, po.total / 100 AS total, po.created_at
FROM crm_purchase_orders po
LEFT JOIN crm_xero_purchase_orders xpo ON xpo.purchase_order_id = po.id AND xpo.deleted_at IS NULL
WHERE xpo.id IS NULL
  AND po.deleted_at IS NULL
  AND po.created_at >= (SELECT MIN(created_at) FROM xero_tokens);
```

Adjust the `crm_` prefix if you changed `db_table_prefix`. The token row's `created_at` is when
Xero was last connected. If you disconnected and reconnected, replace the subquery with the date
you first connected. Check each result in Xero before you delete or re-create it: the user may
already have saved it again, as a duplicate.

### Invoices in Xero use Xero's PDF and online link

For an invoice that is in Xero (it has a `crm_xero_invoices` row) while Xero is connected:

- **Preview and download** show the PDF Xero renders, not the CRM's PDF template.
- **Send** attaches Xero's PDF, and the link in the email is Xero's online invoice link.
- **Get link** gives Xero's online invoice link instead of the CRM portal link.

When Xero is not connected, or the call to Xero fails, each of these falls back to the CRM PDF
and the portal link, as before, and the failure is reported to your exception handler. Invoices
that are not in Xero are not affected.

Xero has an online invoice link only for an invoice that is **AUTHORISED or PAID**. For a draft or
submitted invoice, Get link and Send keep using the portal link. Xero's link does not expire, so
the Get link modal says so instead of showing the portal link's expiry. The link is cached for 7
days, so opening Get link again does not call Xero. The PDF is not cached, because it changes as
payments come in.

### Xero sync fetches only what changed

`php artisan laravelcrm:xero contacts` and `laravelcrm:xero products` now ask Xero only for
records that changed since the start of the last run that succeeded. That time is stored in the
`xero_contacts_synced_at` and `xero_products_synced_at` settings, and the command subtracts 5
minutes from it to cover clock drift. Contacts are fetched a page at a time, and a row is written
only when a value differs. To fetch everything again, run the command with `--full`.

**The first run after the upgrade has no stored time, so it fetches everything**, as earlier
releases did on every run. Later runs fetch only what changed.

The scheduled syncs changed too:

- Both use `withoutOverlapping(60)`, so a crashed run's lock expires within an hour rather than
  24 hours.
- Both use `onOneServer()` and `runInBackground()`.
- Contacts still run every ten minutes. Products now run 5 minutes after contacts
  (`5-59/10 * * * *`), so the two never start together.

**`onOneServer()` needs a default cache store that supports atomic locks:** `redis`, `memcached`,
`database`, `dynamodb`, or `file` on a single server. Laravel needs the same store for
`withoutOverlapping()`. With the `array` store, the lock does not last beyond one process.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, this release changes these:

| View | What you miss if you keep the old copy |
|---|---|
| `livewire/invoices/invoice-create.blade.php`, `livewire/purchase-orders/purchase-order-create.blade.php` | The reason Xero rejected the document. Nothing is saved either way, but an old copy shows no message, so the Save button seems to do nothing |
| `livewire/settings/integrations/xero/xero-connect.blade.php` | The "Create Purchase Orders" toggle. Purchase orders are still pushed, since an unsaved setting counts as on |
| `livewire/get-link.blade.php`, `components/get-link-button.blade.php` | Xero's online invoice link. Get link keeps giving the portal link for invoices in Xero |
| `livewire/invoices/invoice-index.blade.php`, `livewire/invoices/invoice-related-index.blade.php`, `livewire/invoices/invoice-show.blade.php`, `livewire/purchase-orders/purchase-order-index.blade.php`, `livewire/purchase-orders/purchase-order-related-index.blade.php`, `livewire/purchase-orders/purchase-order-show.blade.php`, `livewire/organizations/organization-index.blade.php`, `livewire/organizations/organization-show.blade.php`, `livewire/products/product-index.blade.php`, `livewire/products/product-show.blade.php` | The `<x-crm-xero-icon>` component. An old copy keeps the raw `<img>`, so the Xero icon still shrinks to a dot or disappears |

If you publish lang files, six keys were added to `en` and `fa`: `xero_push_not_saved`,
`xero_push_saved_warning`, `xero_push_rejected`, `xero_push_failed`, `xero_organization_missing`
and `xero_contact_missing`. One more, `xero_online_invoice_link_hint`, was added to `en`, `en_au`,
`en_gb` and `fa`.

If you upgrade from an earlier version, also follow the 2.7.5 notes.

## 2.7.5

This is a bug-fix release. Run these commands in the host application when upgrading from 2.7.4.

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

This patch adds no migrations, config keys or assets. The Artisan command advances the
`db_version` marker to 2.7.5.

### Activity timestamps

The activity feed and the activity timeline on related records now show `created_at` in the CRM
timezone (the `timezone` setting), formatted with the `date_format` and `time_format` settings
(defaults `Y-m-d` and `g:i A`). Earlier releases showed the app-timezone time in a hard-coded
`m/d/Y h:i A` format, so these timestamps now look different. Stored data is not changed.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, this release changes these:

| View | What you miss if you keep the old copy |
|---|---|
| `livewire/activities/activity-feed.blade.php`, `livewire/activities/activity-index.blade.php` | Activity timestamps in the CRM timezone and date format. A published copy keeps the old hard-coded `m/d/Y h:i A` format |

If you upgrade from an earlier version, also follow the 2.7.4 notes.

## 2.7.4

This is a bug-fix release. Run these commands in the host application when upgrading from 2.7.3.

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

This patch adds no migrations, config keys, views or assets, so you do not need to re-publish
anything. The Artisan command advances the `db_version` marker to 2.7.4.

If you upgrade from an earlier version, also follow the 2.7.3 notes.

## 2.7.3

This is a bug-fix release. Run these commands in the host application when upgrading from 2.7.2.

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

This patch adds no migrations or config keys. The Artisan command advances the `db_version`
marker to 2.7.3.

### Assets rebuilt

The fix for money inputs that never saved (#156) is in JavaScript, so this release ships a new
`app-*.js` build and `manifest.json`. The composer hook (`laravelcrm:upgrade`) republishes them,
and `laravelcrm:update` runs it too. If your deploy skips the composer hook, republish the assets
with `php artisan laravelcrm:upgrade`. **Until you do, money inputs such as an organization's annual
revenue still do not save.**

### Task times are read in the CRM timezone

Task start and due times come from `datetime-local` inputs and are stored as wall-clock time in
the CRM timezone (the `timezone` setting). Earlier releases read them back in the app timezone. On
an install where the two timezones differ, relative times ("due in 2 hours"), overdue badges and
the dashboard's upcoming and overdue tasks now move to the correct values. Task, call, meeting
and lunch reminders also fire at the right time. Stored data is not changed. Installs whose CRM
timezone is the same as the app timezone see no difference.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, this release changes these:

| View | What you miss if you keep the old copy |
|---|---|
| `deliveries/pdf.blade.php`, `pdfs/bold/delivery.blade.php`, `pdfs/compact/delivery.blade.php`, `pdfs/modern/delivery.blade.php`, `pdfs/professional/delivery.blade.php` | The state and postcode on delivery PDFs, and the expected date in the configured date format |
| `livewire/organizations/organization-form.blade.php` | The CRM currency symbol on the annual revenue input. The form still shows `$` |
| `livewire/organizations/organization-show.blade.php` | Annual revenue shown in the CRM currency |
| `livewire/organizations/organization-import.blade.php`, `livewire/people/person-import.blade.php`, `livewire/users/user-import.blade.php` | The fix that makes **Download sample CSV** download the file. A frozen copy still replaces the page with the CSV |

## 2.7.2

**Previously delivered unsigned email and SMS campaign click links will return HTTP 403**
as soon as the web application runs 2.7.2. It rejects those clicks before recording analytics.

Run these commands in the host application when upgrading from 2.7.1.

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

This patch adds no migrations. The Artisan command advances the `db_version` marker to 2.7.2.

Restart the campaign queue workers with the web deployment so newly sent messages contain
signed links. After the restart, open one click link from a worker-generated email and one
from a worker-generated SMS through the public HTTPS hostname. Confirm that each redirects
to its intended destination.

## 2.7.1

This is a security patch release. CRM attachments could be stored on a public disk, and the legacy
files component accepted any file type. **Before you deploy, follow
[Secure CRM attachment storage before upgrading](#secure-crm-attachment-storage-before-upgrading)**,
and set Livewire's temporary upload disk to a private disk first. The upgrade itself is the usual

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

If Composer has locked `livewire/livewire` below the new minimum (see
[Livewire minimum raised](#livewire-minimum-raised)), add it to the update:

```bash
composer update venturedrake/laravel-crm livewire/livewire
```

### No migrations

2.7.1 adds no tables or columns. Run `laravelcrm:update` anyway: it advances the `db_version`
marker, and without it the system check reports the database as behind the code.

### New config key

```php
'attachments' => [
    'disk' => env('LARAVEL_CRM_ATTACHMENTS_DISK') ?: 'local',
],
```

It reaches an existing install through `mergeConfigFrom`, so you do not need to re-publish
`config/laravel-crm.php`. New attachments from the Files tab and from the legacy files component
are stored on this disk. An unset or blank value means `local`. Existing files keep downloading from
the disk recorded on each row, so changing this key does not move them.

### Livewire minimum raised

The package now requires `livewire/livewire` `^3.8.6|^4.4.8` (it was `^3.0|^4.0`). Both versions
detect the MIME type from the staged bytes, including on remote disks, and the attachment rules rely
on that. Composer refuses to install 2.7.1 alongside an older Livewire, so include
`livewire/livewire` in the update if it is locked lower.

### View to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, this release changes one:

| View | What you miss if you keep the old copy |
|---|---|
| `livewire/files/file-related.blade.php` | Nothing functional. It now reads the size label from view data. The validation and private storage are PHP-only, so they apply even with a frozen copy |

If you publish lang files, one key was added to `en` and `fa`: `file_upload_failed`, the message
shown when an attachment cannot be written to the disk.

## 2.7.0

This minor release adds email campaign audiences, part payments on invoices, pipeline stage
ordering and paged boards, and fixes a stored XSS in notes, task descriptions and PDF free text.
The upgrade is the usual

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

but **take a database backup first**: five of its six migrations change existing rows and have no
`down()`. Three rewrite invoice and lead data (two of them lossily, see the table); the other
two soft-delete rows. Only the email campaign audience migration can be rolled back. If you have published views, the XSS fix only reaches you once you re-publish the
affected views (see [Views to re-publish](#views-to-re-publish)).

If you are still on CRM 1.x, follow [Upgrading from v1](#upgrading-from-v1-go-straight-to-260)
with `^2.7.1` in place of `^2.6.0`.

### Six migrations

All live in `database/updates/` and run with a plain `php artisan migrate` (or
`laravelcrm:update`). Each is guarded, so running it again changes nothing.

| Migration | What it does | Reversible |
|---|---|---|
| `2026_11_01_000001_backfill_amount_due_on_laravel_crm_invoices_table` | Gives every invoice with a `NULL` balance one | No (see below) |
| `2026_11_01_000002_settle_legacy_paid_invoices_on_laravel_crm_invoices_table` | Records invoices marked paid as paid in full | **No, lossy** (see below) |
| `2026_11_06_000001_reopen_leads_whose_deals_were_deleted_on_laravel_crm_leads_table` | Clears `converted_at` on leads whose only deals were deleted | **No, lossy** (see below) |
| `2026_11_08_000001_remove_orphaned_custom_field_links_on_laravel_crm_field_models_table` | Soft-deletes custom field links and values whose field is gone | No |
| `2026_11_11_000001_remove_country_only_addresses_on_laravel_crm_addresses_table` | Soft-deletes order and delivery addresses that hold only a country | No |
| `2026_11_12_000001_add_audience_to_laravel_crm_email_campaigns_table` | Adds `audience_type` (default `all`) and `audience_ids` to `crm_email_campaigns` | Yes |

### New config key

```php
'board' => [
    'per_column' => env('LARAVEL_CRM_BOARD_PER_COLUMN', 20),
],
```

It reaches an existing install through `mergeConfigFrom`, so you do not need to re-publish
`config/laravel-crm.php`. See [Boards load one page per column](#boards-load-one-page-per-column).

### Two invoice balance migrations, neither reversible

Both live in `database/updates/` and run with a plain `php artisan migrate` (or `laravelcrm:update`).
Each only fills in or corrects stored values, and each has an empty `down()`: the values they
replace carried no information worth restoring, so a rollback leaves the corrected ones in place.

- `2026_11_01_000001_backfill_amount_due_on_laravel_crm_invoices_table` gives every invoice with
  a `NULL` balance one: `amount_due = total - amount_paid`, `amount_paid` set to `0` where it was
  `NULL`. Form-created invoices never had a balance before, so the Pay drawer could not take a
  payment against them and the dashboard's outstanding total skipped them.
- `2026_11_01_000002_settle_legacy_paid_invoices_on_laravel_crm_invoices_table` records as paid in
  full any invoice marked paid with nothing recorded against it (`amount_paid = total`,
  `amount_due = 0`). The old Pay drawer only ever accepted a payment of `0`, so that is how every
  invoice paid through it was stored. It also raises any `amount_due` below zero to `0`. **This is
  the lossy one**: the previous `amount_paid` (always `0` or `NULL`) is overwritten and is not
  kept anywhere.

### Paid invoices keep their total

Once a payment is recorded against an invoice, an edit that would change its subtotal or tax is
refused - through the form, the API (`422` on `line_items`) and the legacy controller alike. A
line re-sent with the product, price and quantity it was saved with keeps its saved amount and
tax, so edits that leave the lines alone still save (even after a product's tax rate has
changed); an edit that changes a line is repriced and then judged. Previously such an edit could
leave a part-paid invoice with no way to close it, or reopen a paid one and lose the date it was
paid on.

### Boards load one page per column

The leads, deals and quotes boards now render 20 cards per column with a **Load more** button,
and each column header shows its full count with the value of the whole column beneath it. Set
`LARAVEL_CRM_BOARD_PER_COLUMN` to change the page size. Search by contact name on the boards now
works with `LARAVEL_CRM_ENCRYPT_DB_FIELDS=true`.

The quote and invoice lists and the quote board share one Send drawer per page, filled when it
opens. If you have published the package's views, republish or update these:

| File | What goes wrong otherwise |
|---|---|
| `livewire/kanban-board/stage.blade.php`, `record.blade.php` | No paging controls, and the board's Send item calls a method that no longer exists |
| `livewire/kanban-board/sortable.blade.php` | Drags still save, but a failed drag or one that overlaps another update leaves the board out of date until the next full render, and card order can go wrong if another session moved a card |
| `livewire/leads/lead-board.blade.php`, `livewire/deals/deal-board.blade.php` | Load more does nothing |
| `livewire/quotes/quote-board.blade.php` | Load more and the board's Send item do nothing |
| `livewire/quotes/quote-send.blade.php`, `livewire/invoices/invoice-send.blade.php` | The Send drawer opens with empty fields |
| `livewire/quotes/quote-index.blade.php`, `livewire/invoices/invoice-index.blade.php` | Each row keeps its own Send component, so the lists are heavier than they need to be |

If you extend `LeadBoard`, `DealBoard` or `QuoteBoard`, they now extend `PipelineBoard`, which pages
its own queries:

- `records()` is no longer called, and returns nothing if you call it through `parent`, so the cards
  a subclass filtered out come back. Move that filter to `boardScope()`, calling the parent first,
  and qualify its columns with `$this->column('title')`. A search joins the people and organizations
  tables, which share columns such as `title`, `user_owner_id` and `team_id`, so a bare column name
  fails as ambiguous as soon as someone searches.
- `onStageSorted()` and `onStageChanged()` take new optional arguments. An override with the old
  signature is a fatal error, so add `$stageId = null, $lastRender = null` and
  `$fromStage = null, $lastRender = null` respectively.

Boards that extend `KanbanBoard` directly are not paged. One thing changes for a quote board: a
card's Send item now dispatches `quote-send` to a shared drawer, instead of calling the board's
`send()` method and mounting a drawer per card. `livewire/kanban-board/board.blade.php` mounts that
drawer for a quote board, so republish it if you published the views. A board with its own view
needs `<livewire:crm-quote-send type="menu-item" />` in it once, or Send does nothing.

### Leads whose deal was deleted are reopened

A converted lead can no longer be converted again, and deleting its last deal now clears
`converted_at` so that it can. `2026_11_06_000001_reopen_leads_whose_deals_were_deleted_on_laravel_crm_leads_table`
does the same for deals deleted before this release. Those leads would otherwise show as converted
with no deal, no **Convert** button, and no place on the list or board.

It clears `converted_at` on every lead that has a deleted deal and no remaining deal. Leads with no
deals at all, leads with a deal left, and deleted leads are left alone. Expect the following after
it runs:

- The reopened leads reappear on the lead list and board, and count as open again.
- Dashboard conversion figures drop by the same leads.
- Each lead keeps its current stage, such as **Converted** or **Won**, because nothing records the
  stage before it. Move them by hand.
- A lead is reopened even if you replaced its deal with a new one that isn't linked to it, or
  deleted the deal on purpose, because a deleted deal doesn't say why it went. Delete the lead, or
  convert it again, if it shouldn't be open.

**This migration is lossy.** `down()` does nothing, because the cleared dates can't be recovered.
Take a database backup first. To see which leads it will reopen before you upgrade:

```sql
SELECT l.id, l.title, l.converted_at
FROM crm_leads l
WHERE l.converted_at IS NOT NULL
  AND l.deleted_at IS NULL
  AND EXISTS (SELECT 1 FROM crm_deals d WHERE d.lead_id = l.id AND d.deleted_at IS NOT NULL)
  AND NOT EXISTS (SELECT 1 FROM crm_deals d WHERE d.lead_id = l.id AND d.deleted_at IS NULL);
```

Use your own table prefix if `db_table_prefix` isn't the default `crm_`.

### Deleted custom fields stop breaking record creation

Deleting a custom field used to leave its links to models live, so creating any record of a linked
model failed. `FieldObserver` now removes a field's links and values on delete, and
`2026_11_08_000001_remove_orphaned_custom_field_links_on_laravel_crm_field_models_table`
soft-deletes the links and values left behind by earlier deletes. Nothing visible is lost: the
field they belonged to is already gone.

### Country-only order and delivery addresses are removed

The order and delivery forms prefill the country, and an order or delivery saved with its address
left blank got an address that was only a country. Those are no longer saved, and
`2026_11_11_000001_remove_country_only_addresses_on_laravel_crm_addresses_table` soft-deletes the
existing ones. Team (settings) addresses and purchase orders' copies of them are left alone. The
purchase-order form no longer offers a team address that has no line 1 or city.

### Email campaigns: existing campaigns target everyone, new ones save as drafts

Existing campaigns get `audience_type = all`, so they keep sending to all subscribed contacts. A new
campaign saves as a draft unless you choose **Send now** and confirm it, and a campaign with an
empty audience can't be sent.

### Quotes, orders and contacts are harder to delete or change

- An accepted quote, or one with an order, is read-only, and a quote with an order can't be
  deleted or unaccepted.
- An order with invoices, deliveries or purchase orders can't be deleted.
- A tax rate that products still use can't be deleted.
- `/crm/pipelines/create` is a 404. The pipeline stage create page is back at
  `/crm/pipeline-stages/create`.

The REST API returns `422` or `403` for the same cases. See the 2.7.0 entries in
[docs/api.md](api.md).

### Stricter validation on contact details and dates

Person, organization, lead, deal, quote and order forms reject badly formed email addresses and
phone numbers, and invoices, quotes and purchase orders reject an end date before the start date.
Stored values are not changed, so a person saved earlier with an invalid email has to be corrected
the next time they are edited.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, the view finder uses your
frozen copy instead of the package's. This release changes more than a hundred views. The ones that
matter most:

| View | What you miss if you keep the old copy |
|---|---|
| `livewire/notes/note-item.blade.php`, `livewire/tasks/task-item.blade.php` | **The XSS fix.** A frozen copy still runs script stored in a note or task description |
| `quotes/pdf.blade.php`, `orders/pdf.blade.php`, `invoices/pdf.blade.php`, `purchase-orders/pdf.blade.php`, `deliveries/pdf.blade.php` and every file under `pdfs/` | **The XSS fix** for PDF free text, which the public portal also renders in a browser |
| `livewire/model-products.blade.php`, and the quote, order, invoice, purchase-order and delivery `-create` / `-edit` views | The searchable product picker, and Save sending the current lines. **With a frozen copy, an edit made just before Save can still be lost** |
| `livewire/invoices/invoice-pay.blade.php`, `invoice-show.blade.php`, `invoice-index.blade.php`, `invoice-related-index.blade.php`, `portal/invoices/show.blade.php` | Part payments, and the amount paid and balance due |
| `livewire/kanban-board/*`, `livewire/leads/lead-board.blade.php`, `livewire/deals/deal-board.blade.php`, `livewire/quotes/quote-board.blade.php` | Board paging and the shared Send drawer (see the table under [Boards load one page per column](#boards-load-one-page-per-column)) |
| `livewire/quotes/quote-show.blade.php`, `quote-index.blade.php`, `livewire/orders/order-show.blade.php`, `order-index.blade.php` | The disabled Edit and Delete buttons on locked quotes and orders, with the reason |
| `livewire/email-campaigns/email-campaign-create.blade.php`, `email-campaign-edit.blade.php`, `email-campaign-show.blade.php` | Audience selection and draft-by-default sends |
| `livewire/purchase-orders/purchase-order-form.blade.php` | The Pickup default when the team has no delivery address |
| `livewire/settings/pipelines/pipeline-show.blade.php`, `livewire/settings/pipeline-stages/pipeline-stage-index.blade.php` | Stage ordering and the Create pipeline stage button |
| `livewire/settings/integrations/xero/xero-connect.blade.php` | The fix for the jQuery error on the Xero page |
| `livewire/monitors/_monitor-form.blade.php` | The scheme selector fix |
| `mail/templates/send-quote/subject.blade.php`, `message.blade.php` | The quote number in the email instead of a blank reference |

New views (`components/board-card-menu`, `components/record-link`,
`livewire/email-campaigns/_audience-send`, `_confirm-send`, `livewire/kanban-board/records`,
`scripts`, `livewire/settings/pipeline-stages/pipeline-stage-create`,
`settings/pipeline-stages/create`) are read from the package unless you publish them. Run
`git diff 2.6.0 2.7.0 --stat -- resources/views` in the package for the full list.

If you publish lang files, many keys were added to `en` and `fa`.

## 2.6.0

This minor release adds three groups of configuration keys: order form options, delivery options
and a fixed route domain. Every key defaults to today's behaviour, so an install that sets nothing
sees no change. It also fixes the v1 → v2 upgrade (`laravelcrm:v2`). Those fixes were prepared as
2.5.1, which was never tagged, so 2.6.0 is the first release that has them. If you are still on CRM
1.x, read [Upgrading from v1](#upgrading-from-v1-go-straight-to-260) first. On v2, the upgrade is the usual

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

### No migrations

2.6.0 adds no tables or columns. Run `laravelcrm:update` anyway: it advances the `db_version`
marker, and without it the system check reports the database as behind the code.

One migration you have already published is fixed in place:
`add_extra_fields_to_laravel_crm_organizations_table` now adds and drops only the columns it needs
to. `laravelcrm:update` re-publishes it over your copy, and because the file name stays the same, a
migration that has already run does not run again.

### New config keys

The new keys reach an existing install through `mergeConfigFrom`, so you do not need to re-publish
`config/laravel-crm.php`. Clear a stale `config:cache` (the composer hook does this). The merge
only covers top-level keys. If you add an `orders` block to your published config and leave out a
`form` key, that key uses its default.

```php
'route_domain' => env('LARAVEL_CRM_ROUTE_DOMAIN'), // e.g. crm.example.com.au

'orders' => [
    'form' => [
        'description' => true,        // false hides the description textarea
        'labels' => true,             // false hides the labels picker
        'custom_fields' => true,      // false hides both custom field blocks
        'unallocated_owner' => true,  // false removes "Unallocated" from the owner select
        'addresses' => ['billing', 'shipping'], // which address tabs to show and save
    ],
],

'deliveries' => [
    'delivered_on' => true,                          // false hides "Delivered on" everywhere
    'delivery_expected_label' => 'delivery_expected', // lang key used to label delivery_expected
],
```

All three are install-wide, including on teams installs. They are not in the Settings UI.

**Hiding a field never changes stored data.** Validation and save skip a hidden field rather than
clearing it, so an order's description, labels, custom field values and any address of an unlisted
type survive an edit, and so does a delivery's `delivered_on`. With `unallocated_owner` off, editing
an order with no owner presets the select to the signed-in user, and the owner becomes required.
`addresses` names `Billing` / `Shipping` address types, not ids. An order created from a quote still
copies the quote's description when the field is hidden. The REST API is not affected by any of
these keys.

`delivery_expected_label` must be a key in the `laravel-crm::lang` file. `delivery_expected` and
`delivery_date` exist in `en`, `en_au`, `en_gb` and `fa`. An unknown key falls back to
`delivery_expected`. The delivery PDFs have always headed this date "Delivery date", and at the
default they still do. Any other key relabels the PDFs too.

For a host that wants the trimmed order form and deliveries:

```php
'orders' => [
    'form' => [
        'description' => false,
        'labels' => false,
        'custom_fields' => false,
        'unallocated_owner' => false,
        'addresses' => ['shipping'],
    ],
],

'deliveries' => [
    'delivered_on' => false,
    'delivery_expected_label' => 'delivery_date',
],
```

### Subdomain installs: set `route_domain`

`route_domain` is now the recommended setting for a subdomain install:

```dotenv
LARAVEL_CRM_ROUTE_DOMAIN=crm.example.com.au
LARAVEL_CRM_ROUTE_PREFIX=
```

When it is set, it wins over `route_subdomain`:

- The CRM, login and API route groups are bound to exactly that host. Before, the domain was worked
  out from the host of whatever request booted the app, so `php artisan route:cache` and queue
  workers registered routes from the CLI environment. A cached route list now matches an uncached
  boot. Check it with `php artisan route:cache && php artisan route:list --name=laravel-crm.dashboard`.
- The public `/p` routes (quote and invoice portal, chat widget embed, email and SMS tracking) stay
  unbound, as before.
- **New redirect.** With `route_prefix` empty, `GET` and `HEAD` requests for the bare domain or
  `www.` go to the same path and query on `route_domain`, including URLs that match no CRM route.
  It is registered as global HTTP middleware (`RedirectToRouteDomain`). `POST` and other methods,
  `/api/*` and `/p/*` are never redirected, and nothing is redirected while `route_prefix` is set.
  If you added your own middleware to redirect the bare domain to the subdomain, remove it once
  `route_domain` is set.
- `RouteSubdomain` compares the full host with `route_domain` and 404s any other host.

Without `route_domain`, nothing changes except one thing. `RouteSubdomain` used to 404 a two-label
host such as `example.com`, so the login page rendered on the bare domain and every page behind it
404'd. It now redirects `GET` and `HEAD` there to `{route_subdomain}.{host}`, keeping the path and
query, and other methods still 404. It also runs on the login routes now, and before
`Authenticate`, so a guest is sent to the subdomain before the login page.

### Deleting a user now releases their CRM records

Deleting a user used to fail with an integrity violation once they had a personal setting, had
created a CRM record or had a team seat. The CRM tables reference users with foreign keys that have
no `ON DELETE` action. The delete now goes through:

- The user's personal `crm_settings` rows and their `crm_team_user` rows are deleted.
- Every nullable CRM column with a foreign key to the user is set to `NULL`. That includes
  `user_owner_id`, so records the user owned become unallocated, `user_assigned_id`, and the
  `user_created_id`, `user_updated_id`, `user_deleted_id` and `user_restored_id` audit columns.
  Reassign the user's records first if you want to keep an owner on them.
- A required reference still blocks the delete. The usual one is a team owner (`crm_teams.user_id`).
  In that case nothing is changed.
- A soft delete of the user leaves every reference in place.

This runs from `UserObserver::deleting()`, so it also applies to users deleted by your own code,
for example a Filament `DeleteAction`. The foreign keys are read from your live schema, so a column
your published stubs never constrained is left as it is.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, the view finder uses your
frozen copy instead of the package's. This release changes these views:

| View | What you miss if you keep the old copy |
|---|---|
| `livewire/orders/order-form.blade.php` | The order form options. **A frozen copy still shows every field**, but a save skips the fields you hide, so an edit to a field that is still on screen is silently not saved |
| `livewire/orders/partials/order-address-fields.blade.php` | New in 2.6.0. The address fields `order-form` now includes for each tab. Publish it along with `order-form` |
| `livewire/deliveries/delivery-form.blade.php`, `livewire/deliveries/delivery-show.blade.php` | `delivered_on` and `delivery_expected_label`. A frozen form still shows "Delivered on" when it is off, and a save does not write it |
| `deliveries/pdf.blade.php` (the `classic` delivery template) and `pdfs/bold/delivery.blade.php`, `pdfs/compact/delivery.blade.php`, `pdfs/modern/delivery.blade.php`, `pdfs/professional/delivery.blade.php` | `delivery_expected_label` on the PDFs. A frozen copy keeps "Delivery date" |
| `livewire/model-products.blade.php` | Drag-and-drop ordering of product lines, and saving line comments on Livewire 4. **With a frozen copy, line comments are still not saved on Livewire 4** |
| `purchase-orders/pdf.blade.php` (the `classic` purchase-order template) and `pdfs/bold/purchase-order.blade.php`, `pdfs/compact/purchase-order.blade.php`, `pdfs/modern/purchase-order.blade.php`, `pdfs/professional/purchase-order.blade.php` | Purchase-order lines printed in their saved order |
| `livewire/quotes/quote-show.blade.php`, `livewire/orders/order-show.blade.php`, `livewire/invoices/invoice-show.blade.php`, `livewire/purchase-orders/purchase-order-show.blade.php` | Line comments printed inside the product's cell instead of in a row of their own |
| `livewire/chat/chat-index.blade.php`, `livewire/chat/chat-show.blade.php` | The fix for a conversation whose lead was deleted. **A frozen `chat-show` still crashes** on such a conversation |

The delivery index and related index columns are built in PHP, so they follow the delivery options
even if you keep frozen views.

If you publish lang files, `billing_address` was added to `en` and `fa`. `delivery_expected` and
`delivery_date` were added to `en_au` and `en_gb`.

### Upgrading from v1: go straight to 2.6.0

If you are already on v2, the `laravelcrm:v2` changes below do not affect you.

If you are still on CRM 1.x, upgrade directly to 2.6.0 and do **not** run 2.5.0's `laravelcrm:v2`.
2.5.0 left v1 class names in ten columns and could abort part-way. The procedure is:

1. Take a full database backup.
2. `composer require venturedrake/laravel-crm:^2.6.0`
3. `php artisan laravelcrm:v2 --force`

Do not run `php artisan migrate` or `php artisan laravelcrm:update` before step 3. `laravelcrm:v2`
renames the v1 tables first and then runs `laravelcrm:update` itself.

#### `laravelcrm:v2 --force`

`--force` skips the backup prompt and passes `--force` on to `laravelcrm:update`, so the command can
run from a deploy script. Without it, `laravelcrm:v2` still asks you to confirm that you have taken
a backup.

#### Exit codes

`laravelcrm:v2` now exits `1` when:

- you decline the backup prompt (it used to exit `0`)
- it runs non-interactively without `--force` (it used to treat that as declining)
- the nested `laravelcrm:update` fails (it used to ignore the failure and print "Laravel CRM is now
  updated to version 2.")

On a failure it tells you to fix the error and re-run `php artisan laravelcrm:v2`. Re-running it is
safe: every step skips work that is already done.

#### `migrate` is blocked on a v1 database

`php artisan migrate` and `php artisan laravelcrm:update` now refuse to start while any of
`crm_organisations`, `crm_organisation_types` or `crm_clients` exists (with your table prefix). They
stop with a message that tells you to take a backup and run `php artisan laravelcrm:v2` first.
Running the v2 migrations first creates empty v2 tables next to the v1 ones, and that used to strand
the v1 data. `migrate:status` and other commands are not affected, and neither are the `migrate` and
`laravelcrm:update` calls that `laravelcrm:v2` makes itself. The check uses the default database
connection only.

If you added an `App\Listeners\GuardCrmV2Upgrade` listener to work around this, you can delete it
once you are on 2.6.0. Keeping it is harmless.

#### Stranded v2 tables are healed

If `migrate` already ran before `laravelcrm:v2`, `laravelcrm:v2` now finds the v2 tables and
columns sitting next to their v1 counterparts before it changes anything:

- A v2 table with no rows (`crm_customers`, `crm_organization_types`, `crm_organizations`) is
  dropped, and the v1 table is renamed into its place.
- A v2 column that is NULL in every row (for example `crm_leads.customer_id` next to `client_id`) is
  dropped, together with its indexes, and the v1 column is renamed into its place.

If a v2 table has rows, or a v2 column has values, the command lists each one with both names and
both counts, prints "Nothing has been changed" and exits `1`. Decide which side holds the data you
want. Usually that is the v1 side, unless people have used the CRM since the early `migrate`. Then
remove or empty the other side, or restore your backup, and re-run `php artisan laravelcrm:v2`.

#### If you already ran 2.5.0's `laravelcrm:v2`

2.5.0 rewrote `Organisation` and `Client` class names only in the emails, phones, addresses, field
values, notes, contacts, files and customers tables. Check the other columns with this query. It
assumes the default `crm_` prefix, so adjust it if yours differs, and leave out the `audits` line if
you never had that table. MySQL needs the doubled backslashes in string literals; on PostgreSQL and
SQLite, use single ones.

```sql
SELECT 'crm_labelables.crm_labelable_type' AS col, COUNT(*) AS n FROM crm_labelables WHERE crm_labelable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client')
UNION ALL SELECT 'crm_tasks.taskable_type', COUNT(*) FROM crm_tasks WHERE taskable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client')
UNION ALL SELECT 'crm_calls.callable_type', COUNT(*) FROM crm_calls WHERE callable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client')
UNION ALL SELECT 'crm_meetings.meetingable_type', COUNT(*) FROM crm_meetings WHERE meetingable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client')
UNION ALL SELECT 'crm_lunches.lunchable_type', COUNT(*) FROM crm_lunches WHERE lunchable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client')
UNION ALL SELECT 'crm_activities.timelineable_type', COUNT(*) FROM crm_activities WHERE timelineable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client')
UNION ALL SELECT 'crm_activities.recordable_type', COUNT(*) FROM crm_activities WHERE recordable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client')
UNION ALL SELECT 'crm_activities.causeable_type', COUNT(*) FROM crm_activities WHERE causeable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client')
UNION ALL SELECT 'crm_field_models.model', COUNT(*) FROM crm_field_models WHERE model IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client')
UNION ALL SELECT 'audits.auditable_type', COUNT(*) FROM audits WHERE auditable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
```

If any count is above zero, take a backup and re-run `php artisan laravelcrm:v2 --force` on 2.6.0.
It is idempotent: on a database that is already on v2 it renames nothing, rewrites the class names
in the newly covered columns, marks the renamed migrations as run, and runs `laravelcrm:update`.

To fix the columns by hand instead, run one statement per column (MySQL shown):

```sql
UPDATE crm_labelables SET crm_labelable_type = CASE crm_labelable_type WHEN 'VentureDrake\\LaravelCrm\\Models\\Organisation' THEN 'VentureDrake\\LaravelCrm\\Models\\Organization' ELSE 'VentureDrake\\LaravelCrm\\Models\\Customer' END WHERE crm_labelable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
UPDATE crm_tasks SET taskable_type = CASE taskable_type WHEN 'VentureDrake\\LaravelCrm\\Models\\Organisation' THEN 'VentureDrake\\LaravelCrm\\Models\\Organization' ELSE 'VentureDrake\\LaravelCrm\\Models\\Customer' END WHERE taskable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
UPDATE crm_calls SET callable_type = CASE callable_type WHEN 'VentureDrake\\LaravelCrm\\Models\\Organisation' THEN 'VentureDrake\\LaravelCrm\\Models\\Organization' ELSE 'VentureDrake\\LaravelCrm\\Models\\Customer' END WHERE callable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
UPDATE crm_meetings SET meetingable_type = CASE meetingable_type WHEN 'VentureDrake\\LaravelCrm\\Models\\Organisation' THEN 'VentureDrake\\LaravelCrm\\Models\\Organization' ELSE 'VentureDrake\\LaravelCrm\\Models\\Customer' END WHERE meetingable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
UPDATE crm_lunches SET lunchable_type = CASE lunchable_type WHEN 'VentureDrake\\LaravelCrm\\Models\\Organisation' THEN 'VentureDrake\\LaravelCrm\\Models\\Organization' ELSE 'VentureDrake\\LaravelCrm\\Models\\Customer' END WHERE lunchable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
UPDATE crm_activities SET timelineable_type = CASE timelineable_type WHEN 'VentureDrake\\LaravelCrm\\Models\\Organisation' THEN 'VentureDrake\\LaravelCrm\\Models\\Organization' ELSE 'VentureDrake\\LaravelCrm\\Models\\Customer' END WHERE timelineable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
UPDATE crm_activities SET recordable_type = CASE recordable_type WHEN 'VentureDrake\\LaravelCrm\\Models\\Organisation' THEN 'VentureDrake\\LaravelCrm\\Models\\Organization' ELSE 'VentureDrake\\LaravelCrm\\Models\\Customer' END WHERE recordable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
UPDATE crm_activities SET causeable_type = CASE causeable_type WHEN 'VentureDrake\\LaravelCrm\\Models\\Organisation' THEN 'VentureDrake\\LaravelCrm\\Models\\Organization' ELSE 'VentureDrake\\LaravelCrm\\Models\\Customer' END WHERE causeable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
UPDATE crm_field_models SET model = CASE model WHEN 'VentureDrake\\LaravelCrm\\Models\\Organisation' THEN 'VentureDrake\\LaravelCrm\\Models\\Organization' ELSE 'VentureDrake\\LaravelCrm\\Models\\Customer' END WHERE model IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
UPDATE audits SET auditable_type = CASE auditable_type WHEN 'VentureDrake\\LaravelCrm\\Models\\Organisation' THEN 'VentureDrake\\LaravelCrm\\Models\\Organization' ELSE 'VentureDrake\\LaravelCrm\\Models\\Customer' END WHERE auditable_type IN ('VentureDrake\\LaravelCrm\\Models\\Organisation', 'VentureDrake\\LaravelCrm\\Models\\Client');
```

`audits.old_values` and `new_values` are history and are not rewritten, by the command or by these
statements.

## 2.5.0

This minor release adds product variations, and it runs three migrations. The upgrade is still

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

but read the sections below before you deploy. Two route groups are gone, and if you publish or
freeze the package views, several of them need re-publishing. No configuration keys are added.

### Product Attributes removed

The unfinished Settings → Product Attributes page is gone, along with its `laravel-crm.product-attributes.*`
routes. Host code that calls `route('laravel-crm.product-attributes.index')` (or any sibling) now throws
`RouteNotFoundException`. The page never worked, because core never created a `product_attributes` table.
Use custom fields attached to Products instead.

One migration, `remove_product_attribute_permissions_from_laravel_crm`, deletes the four
`crm product attributes` permissions and their role and user assignments. It does not touch any
`product_attributes` table your application may have created itself. Its `down()` is lossy: it
recreates the permissions but cannot restore which roles held them.

### Customers routes removed

The leftover v1 `/customers` pages are gone, along with their `laravel-crm.customers.*` routes.
Host code that calls `route('laravel-crm.customers.index')` (or any sibling) now throws
`RouteNotFoundException`. The pages never worked in v2: the index threw a `BadMethodCallException`
and the other pages pointed at views that no longer exist. Use People and Organizations instead.
The `customers` table and `Customer` model are unchanged, and no migration runs.

### Product variations: two migrations

`php artisan laravelcrm:update` (or a plain `php artisan migrate`) runs two new migrations from
`database/updates`. You do not need to publish anything:

- `add_code_and_audit_columns_to_laravel_crm_product_variations_table` adds `code` (indexed),
  `barcode`, `order`, `active` (default `true`) and the `user_created_id` / `user_updated_id` /
  `user_deleted_id` / `user_restored_id` columns to `crm_product_variations`.
- `add_comments_and_order_product_id_to_laravel_crm_purchase_order_lines_table` adds `comments`
  and `order_product_id` to `crm_purchase_order_lines`. `PurchaseOrderService` already wrote both
  columns, so before this migration, saving a purchase order with lines failed on a real database.

Both migrations check for each column before adding it, so they are safe on installs that added any
of these columns by hand, and running them twice does nothing. Neither migration changes existing
rows.

A product with no variations behaves as before. If host code reads `$product->productPrices`, note
that it now returns product-level prices only. Variation prices share the `crm_product_prices` table
and are reached through `$variation->productPrices`.

#### Views to re-publish

If you publish or freeze the package views, re-publish these:

- the product form and show page
- the deal form and show page
- `livewire/model-products.blade.php`
- the quote, order, invoice and purchase-order forms
- the quote, order, invoice, purchase-order and delivery show pages
- every PDF template

- **Line-item views** (the show pages and PDFs): these now print the variation name
  (`$line->displayName()`). A published copy that still prints `$line->product->name` shows the
  product name without the variation.
- **Quote, order, invoice and purchase-order forms:** these now pass the document currency to
  `crm-model-products`. Without it, variations are priced in the install currency, not the
  document's.
- **Quote form:** it also starts a quote created from a deal with the deal's lines.

### Person and organization linking

Saving a lead, deal, quote, order, invoice or purchase order with both a contact person and an
organization now links the two as related contacts. The fix is PHP-only (the create and edit
Livewire components and `PersonService::linkToOrganization()`), so it applies even if you keep
published or frozen views. It does not backfill: records saved before this release stay unlinked
until they are saved again.

## 2.4.7

### No migrations, no new config keys

This is a bug-fix patch release. It adds no tables, columns or configuration keys, so

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

is the whole upgrade. Run `laravelcrm:update` even though there is nothing to migrate. It still
advances the `db_version` marker, and without it the system check reports the database as behind
the code.

### Views

No views changed. The fix that unlinks a person or organization when you edit its name is
PHP-only (in the `HasPersonSuggest` and `HasOrganizationSuggest` traits), so it applies even if you
keep published or frozen views.

## 2.4.6

### No migrations, no new config keys

This is a bug-fix patch release. It adds no tables, columns or configuration keys, so

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

is the whole upgrade. Run `laravelcrm:update` even though there is nothing to migrate. It still
advances the `db_version` marker, and without it the system check reports the database as behind
the code.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, the view finder uses your
frozen copy instead of the package's. This release changes these views:

| View | What you miss if you keep the old copy |
|---|---|
| `livewire/related-organizations.blade.php`, `livewire/related-people.blade.php` | The autocomplete fix. **A frozen copy stays broken**: it keeps `wire:blur`, so clicking a suggestion still does not link the organization or person |
| `livewire/leads/lead-form.blade.php` and the same file under `.../deals`, `.../quotes`, `.../orders`, `.../invoices`, `.../purchase-orders` (`deal-form`, `quote-form`, `order-form`, `invoice-form`, `purchase-order-form`) | The same fix for the person and organization fields on the create and edit forms. A frozen copy still loses the click on a suggestion |
| `mail/templates/send-quote/subject.blade.php`, `mail/templates/send-invoice/subject.blade.php`, `mail/templates/send-purchase-order/subject.blade.php` | The person-name fallback. A frozen copy still ends the subject in a dangling "for" when the document has no organization |
| `mail/templates/send-invoice/message.blade.php` | The morph-marker fix. A frozen copy still puts `<!--[if BLOCK]><![endif]-->` into the message body |
| `livewire/users/user-form.blade.php` | Cosmetic only: a frozen copy still prints a stray `>` under the form |

The team-members fix (`TeamEdit`) and the encrypted autocomplete search are PHP-only. They apply even
if you keep frozen views.

`php artisan laravelcrm:upgrade` names your drifted published views on every deploy (added in 2.4.1),
so this table is a cross-check rather than the only signal you will get.

## 2.4.5

### No migrations, no new config keys

This release changes only which packages composer installs and how the Xero integration behaves when
one of them is absent. It adds no tables, columns or configuration keys, so

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

is the whole upgrade. `laravelcrm:update` still advances the `db_version` marker, so run it even
though there is nothing to migrate — otherwise the system check reports the database as behind the
code.

### If you use the Xero integration, require it yourself *before* you deploy

`dcblogdev/laravel-xero` was in this package's `require`. It is now a `suggest` plus a `require-dev`,
which means nothing pulls it into your application any more. Add it to your own `composer.json`:

```bash
composer require dcblogdev/laravel-xero:1.1.3
```

Do that **in the same change as the upgrade**, not after it. Upgrade first and the package is gone
between the two deploys, and the integration stops syncing in that window without saying so.

**Nothing errors when it is missing — it goes quiet.** Every entry point now gates on
`XeroIntegration::installed()`, so with the package absent the `XeroToken` observer is never
registered, `XeroTenant` is never pushed onto the `web` or `crm-api` middleware groups,
`Product` / `Invoice` / `PurchaseOrder` sync becomes a no-op, and `php artisan laravelcrm:xero`
exits non-zero with the install command instead of a fatal error. There is no banner and no failed
job. The one visible sign is **Settings → Integrations → Xero**, where the "Connect to Xero" button
is replaced by an alert naming the missing package.

Your data is not touched. Stored tokens and the `crm_xero_*` mirror rows survive, so installing the
package restores the connection with nothing to re-authorise.

### Why: the package would not install on Guzzle 8

`composer require venturedrake/laravel-crm` failed outright in any app that had resolved
`guzzlehttp/guzzle` 8 — which includes a stock Laravel 13.32+ app, since `laravel/framework` moved
to `^7.8.2 || ^8.0` at that version. Composer named this package's own `^6.0|^7.0` constraint first,
so it read as a one-line bump, but the binding cap arrived transitively from `dcblogdev/laravel-xero`,
which pins guzzle to `^7.9.3` at most in **every version it has ever published**. There is no
upstream release of it compatible with Guzzle 8.

So the choice is yours rather than ours, and it is a real one:

| You want | Do this | Consequence |
| --- | --- | --- |
| Xero sync | `composer require dcblogdev/laravel-xero:1.1.3` | Your app stays on Guzzle 7 until that package ships a Guzzle 8 release |
| Guzzle 8 / Laravel 13.32+ | Nothing | The Xero integration is inert, as described above |

You cannot have both today.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, the view finder prefers your
frozen copy, and this release changes one of them:

| View | What you miss if you keep the old copy |
|---|---|
| `livewire/settings/integrations/xero/xero-connect.blade.php` | The "not installed" alert. A frozen copy still renders a **Connect to Xero** button with the package absent. It is not fatal — the route redirects back to this same screen — but it loops silently instead of naming what to install, which removes the only signal this release gives you |

`php artisan laravelcrm:upgrade` names your drifted published views on every deploy (added in 2.4.1),
so this table is a cross-check rather than the only signal you will get.

### If you copied blades out of `resources/v1/` during a v1 → v2 migration

`resources/v1/views/invoices/partials/fields.blade.php` and its purchase-order twin were gated in
this release too, but nothing in the package loads or publishes that tree — it is there for v1-era
apps that lifted the blades into their own `resources/views`. If yours is one of them, a copy taken
before this release calls `\Dcblogdev\Xero\Facades\Xero::isConnected()` directly, and with the
package absent that is a hard `Class "Dcblogdev\Xero\Facades\Xero" not found` on the invoice and
purchase-order forms. Swap the call for
`\VentureDrake\LaravelCrm\Support\XeroIntegration::connected()`, which is a drop-in replacement, or
keep `dcblogdev/laravel-xero` installed.

## 2.4.4

### No migrations, no new config keys

This is a performance patch release. It adds no tables or columns and no configuration keys, so

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

is the whole upgrade. `laravelcrm:update` still advances the `db_version` marker, so run it even
though there is nothing to migrate — otherwise the system check reports the database as behind the
code.

### The Owner filter no longer has a "Select all"

The Owner filter used to hand the whole users table to the filter drawer, which is why a page on a
large install could weigh tens of megabytes and take seconds to render. It now searches server-side:
type a name and the matches come back from the database, capped at 20 at a time, instead of scrolling
a list that was pre-rendered in full on every request.

The trade is **Select all**, which is gone from that filter. It could only ever have selected the
options that happened to be rendered, so on any install big enough for this to matter it was already
selecting a subset rather than "all owners". **Clear** takes its place for emptying the filter in one
click, and owners you have already selected stay visible as chips even when they fall outside the
current search.

No action is required. Tell your support and sales people, since it is the one change in this release
they will notice.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, the view finder prefers your
frozen copy, and this release changes the Owner `<x-mary-choices>` on 15 of them:

| View | What you miss if you keep the old copy |
|---|---|
| The 12 index blades (`livewire/people/person-index.blade.php`, `livewire/organizations/organization-index.blade.php`, `livewire/leads/lead-index.blade.php`, and the same file under `.../deals`, `.../quotes`, `.../orders`, `.../invoices`, `.../deliveries`, `.../purchase-orders`, `.../products`, `.../tasks`, `.../teams`) | The `searchable` / `search-function="searchUsers"` / `clearable` Owner filter. **This one does not error — it goes quietly wrong.** A frozen copy keeps `allow-all` and has no search box, while the component behind it now returns at most 20 users, so the filter lists only the first 20 owners alphabetically with no way to reach the rest, and **Select all** selects those 20 rather than everyone. On an install with more than 20 users, re-publishing these is not optional |
| The 3 board blades (`livewire/leads/lead-board.blade.php`, `livewire/deals/deal-board.blade.php`, `livewire/quotes/quote-board.blade.php`) | The same change, and the same silent failure |

`php artisan laravelcrm:upgrade` names your drifted published views on every deploy (added in 2.4.1),
so this table is a cross-check rather than the only signal you will get.

(The reverse combination *does* throw: MaryUI rejects `allow-all` together with `searchable`, which is
why **Select all** could not simply be kept alongside the new search.)

## 2.4.3

### No migrations, no new config keys

This is a performance patch release. It adds no tables or columns and no configuration keys, so

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

is the whole upgrade. `laravelcrm:update` still advances the `db_version` marker, so run it even
though there is nothing to migrate — otherwise the system check reports the database as behind the
code.

### Clear your application cache after deploying

This release gates the settings-seeding pass that used to run on every CRM page behind a cache flag,
which is the one genuinely new operator-facing behaviour here. The flag is stamped with the package
version (`crm.settings-seeded.2.4.3`), so **the version bump re-arms it on its own** — the first CRM
request after the upgrade runs the seeding pass once, and every request after that skips it. You do
not have to clear anything by hand for that to happen, and `laravelcrm:upgrade` (which fires from
the composer hook, and which `laravelcrm:update` calls first) clears your caches anyway. This is a
caveat only for anyone who bypasses both.

The flag also carries a 24-hour TTL, so a settings row deleted by hand heals itself on the next day's
first request rather than staying missing until the next release.

**On a teams install the flag is partitioned by team.** Most of what the pass seeds is team-scoped —
`organization_name`, `currency`, the document prefixes — so each team's first request after a deploy
does its own seeding pass, once. A single shared flag would have meant whichever team requested first
got its rows and no other team did.

### The version phone-home now has timeouts

The CRM's version check posts to `api.laravelcrm.com`. Guzzle defaults both `connect_timeout` and
`timeout` to "wait forever", and the install id is only recorded from a successful response, so **an
install with blocked egress to that host was putting a blocking outbound POST with no timeout in
front of every CRM page load.** The call is now capped at 2s connect / 3s total, with an hour-long
backoff marked before the request goes out, so a failure costs one attempt an hour rather than one
per page view.

No action is needed. It is worth knowing about if your page load times drop noticeably after this
upgrade, or if you had previously worked around the stall by blocking the CRM's own checks.

### `crm_usage_requests.visitor` values change format

The visitor pseudonym was hashed with `crypt($ip, config('hashing.encryption_key'))` — not a stock
Laravel config key, so the salt was null and PHP emitted a deprecation on every page view. It is now
a sha256 over your application key.

**Rows written before the upgrade will not match rows written after it for the same visitor.** There
is no migration and no backfill, and none is offered: the column is a pseudonym, not a key, and
nothing joins on it. The practical consequence is that any report counting *distinct* visitors over a
window spanning the upgrade double-counts anyone who appears on both sides of it. Pick a window that
starts after the deploy if the number has to be exact.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, the view finder prefers your
frozen copy, and this release changes:

| View | What you miss if you keep the old copy |
|---|---|
| `livewire/people/person-index.blade.php`, `livewire/organizations/organization-index.blade.php` | The removal of the always-blank `next_activity` column. The eager loading is in the components, not the views, so the pages are fast either way |
| `livewire/quotes/quote-index.blade.php`, `livewire/users/user-index.blade.php` | Column changes paired with the new eager loads |
| `layouts/app.blade.php` | The `version_compare()` badge fix and the cached settings read — a frozen copy keeps two raw queries on every page and keeps showing the wrong badge once the minor version passes 2.10 |
| `mail/templates/send-quote/*`, `send-invoice/*`, `send-purchase-order/*` (both `message` and `subject`) | The memoised settings read. The rendered output is identical; the query count is not, and these render once per row behind the index send buttons |

`php artisan laravelcrm:upgrade` names your drifted published views on every deploy (added in 2.4.1),
so this table is a cross-check rather than the only signal you will get.

## 2.4.2

### Republish assets — the pdf.js worker filename changed

The pdf.js worker is now emitted as `pdf.worker.min-<hash>.js` where it was
`pdf.worker.min-<hash>.mjs`. `.mjs` is in the default MIME map of neither nginx nor older Apache, so
those servers handed it over as `application/octet-stream` and the browser's strict module-script
MIME check refused to run it — every PDF preview failed with *"setting up fake worker failed"*, on a
build and a publish that were both correct.

`manifest.json` names the new filename, so **a host that upgrades without republishing assets has a
manifest pointing at a file that is no longer on disk, and every preview fails.** Nothing manual is
needed — the composer hook fires `laravelcrm:upgrade`, which republishes the assets and prunes the
stale content-hashed file — but this is the release where `composer update` on its own is not
enough. If you have not added the hook, see **One-time step for installs from before 2.4.0** above,
or run `php artisan laravelcrm:upgrade` by hand.

### No migrations; one config key removed

No tables and no columns. Unlike 2.4.1 this is *not* a "no new config keys" release: `portal.team_id`
is **removed** — see below. Run

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

as usual. `laravelcrm:update` still advances the `db_version` marker, so run it even though there is
nothing to migrate — otherwise the system check reports the database as behind the code.

### Multi-tenant installs should upgrade promptly

Before this release the public portal rendered a document's page and PDF from **unscoped** settings.
The portal is anonymous — a signed link, no login — so `BelongsToTeamsScope` never engaged there and
the settings query returned every team's rows; `pluck()` keys by name, so whichever team the database
listed last supplied the organisation name, ABN, contact block and logo on every tenant's quotes,
invoices and purchase orders alike. On a `laravel-crm.teams` install, a customer opening one team's
emailed invoice link could be shown another team's branding. See the **Security** entry in
[CHANGELOG.md](../CHANGELOG.md) for the full description.

**No data migration is needed.** The fix is in the scope and the cache key — the portal controllers
pin the settings service to the document's own team before rendering — so upgrading and clearing the
application cache is sufficient. Single-tenant installs were never affected.

### `LARAVEL_CRM_PORTAL_TEAM_ID` is gone

`LARAVEL_CRM_PORTAL_TEAM_ID` and `config('laravel-crm.portal.team_id')` are **removed**. The variable
sat ahead of every other portal team signal as a hard single-tenant lock, which was harmless while
the portal served only roadmaps and wrong once the portal started answering "whose branding does this
invoice carry?" — a document states its own owner, and one env var was silently overruling it for
every team on the install. Every portal team signal is now derived from the request or the record.

**If you had that variable set,** delete it from your `.env` and drop the `team_id` line from
`config/laravel-crm.php` if you have published the config. Nothing reads it any more, so leaving it
in place is inert rather than harmful — but the portal will stop behaving as a single-tenant lock,
which is the point. A team whose board you do *not* want public should have its features marked
non-public rather than relying on the other teams being locked out.

Boards stay reachable per team at `/p/features/team/{id}`, and bare `/p/features` resolves as it has
since 2.4.0: the team in the URL, the board remembered in the visitor's session, the signed-in user's
current team, and finally — when exactly one team has a public board — that team.

### Views to re-publish

**None.** Neither change in this release touches `resources/views`, so a published view cannot hide
either fix. If you are coming from 2.4.0, the 2.4.1 table below still applies to you.

## 2.4.1

### No migrations, no new config keys

This is a patch release. It adds no tables or columns and no configuration keys, so

```bash
composer update venturedrake/laravel-crm
php artisan laravelcrm:update
```

is the whole upgrade. `laravelcrm:update` still advances the `db_version` marker, so run it even
though there is nothing to migrate — otherwise the system check reports the database as behind the
code.

### Multi-tenant installs should upgrade promptly

Before this release the settings cache was global while the query behind it was team-scoped, so on
a `laravel-crm.teams` install whichever team warmed the cache served its organisation name, ABN,
address and logo to every other team until the next settings write — on the settings screen and on
the documents those settings are rendered into. See the **Security** entry in
[CHANGELOG.md](../CHANGELOG.md) for the full description.

**No data migration is needed.** The fix is in the cache key, so upgrading and clearing the
application cache is sufficient. Single-tenant installs were never affected.

### Views to re-publish

If you have published views into `resources/views/vendor/laravel-crm`, the view finder prefers your
frozen copy, and this release changes:

| View | What you miss if you keep the old copy |
|---|---|
| `livewire/settings/setting-edit.blade.php` | The flat single-column settings page persists — harmless, and it keeps saving correctly |
| `livewire/kanban-board/record.blade.php`, `livewire/kanban-board/sortable.blade.php` | The client-side half of the drag-and-drop fix — the `data-record-id` marking. The server side resolves, filters and renumbers regardless, so the 500 and the authorization gap are closed either way |
| The quote / order / delivery / invoice / purchase-order `*-index`, `*-related-index`, `*-show` and `*-form` views | The Preview and **Get link** buttons — the routes exist, but nothing renders a link to them |
| `portal/quotes/show`, `portal/invoices/show`, `portal/purchase-orders/show` | The portal page keeps its own hand-built layout instead of rendering the record's PDF template |
| `layouts/app.blade.php`, `layouts/portal.blade.php` | The Get-link modal mount, the chrome-free portal document pages and the footer fix. `layouts/partials/nav-integrations.blade.php` no longer exists in the package at all |
| `pdfs/{modern,bold,compact,professional}/*` and the five classic `*/pdf.blade.php` | The null-date guards, the Bold header inset and its logo alignment |
| `mail/templates/send-invoice/message.blade.php` | The no-due-date variant of the emailed invoice body |

`php artisan laravelcrm:upgrade` now names your drifted published views on every deploy, so you no
longer have to work this out by hand — it md5-compares each published blade against the packaged
one and warns on both drifted views and views the package no longer ships. It only warns; it never
fails the run.

**The Settings → Templates thumbnails come back on their own.** 2.4.0 shipped without the five
template SVGs, so the picker rendered broken images; the artwork has moved out of the build output
directory and is republished by `laravelcrm:upgrade`, which `laravelcrm:update` calls first. Nothing
manual is needed.

**If you published the portal views**, note the three `crm-portal-*-line-items` Livewire components
are gone. A published portal view still referencing one will throw — remove the reference, or
re-publish the view.

### New routes

Five preview routes are added: `laravel-crm.quotes.preview` and its order, delivery, invoice and
purchase-order siblings. Each carries the same `can:view` guard as the download route it mirrors,
so they grant nothing your existing roles did not already allow.

## 2.4.0

### Migrations no longer need publishing

Migrations added from this release ship as real `.php` files inside the package, in
`database/updates`, and are loaded with `loadMigrationsFrom`, so a plain `php artisan migrate` runs
them. The existing `.stub` set is frozen and still published into your `database/migrations` —
**existing hosts are unaffected and keep the filenames they already have.**

The seven migrations this release adds all arrive this way, so there is nothing to publish for any
of them:

| Migration | What it does |
|---|---|
| `add_perf_notified_at_to_laravel_crm_monitors_table` | Performance-alert dedup timestamp |
| `add_recovered_notified_at_to_laravel_crm_monitors_table` | Recovery-alert dedup timestamp |
| `create_crm_user_invitations_table` | The user invitation lifecycle |
| `add_soft_deletes_and_last_sent_at_to_crm_user_invitations_table` | Resend + revoke support |
| `add_pdf_template_to_laravel_crm_tables` | Per-document PDF template choice |
| `add_start_at_to_laravel_crm_tasks_table` | Task start time |
| `change_quantity_to_decimal_on_laravel_crm_tables` | Decimal line item quantities (see below) |

One related change: newly published stubs are now stamped from a fixed `2024_01_01` epoch rather
than the moment of publishing, so a fresh install orders them correctly against the package-loaded
migrations. This only affects stubs that have never been published on a given host; anything
already in your `database/migrations` keeps its name.

### `laravelcrm:update` now fails loudly

It used to catch migration and seeder exceptions, print a warning, and still report
`Laravel CRM is now updated.` with exit code 0 — so a broken upgrade and a clean one looked
identical in a deploy log. It now prints an error and exits non-zero. **If your deploy script was
relying on it always succeeding, it will now stop where it previously carried on.** That is the
point, but check your pipeline for it.

### Line item quantities become decimal — six `ALTER TABLE`s

Line item `quantity` widens from `integer` to `decimal(15,3)` so a product can be sold by
weight or volume (3.5 Kg, 0.25 L). `php artisan laravelcrm:update` publishes and runs
`change_quantity_to_decimal_on_laravel_crm_tables`, which alters six tables:

| Table |
| --- |
| `crm_quote_products` |
| `crm_order_products` |
| `crm_deal_products` |
| `crm_invoice_lines` |
| `crm_purchase_order_lines` |
| `crm_delivery_products` |

**No data is lost.** `decimal(15,3)` strictly contains the old `INT` range
(2,147,483,647), so every existing row widens exactly. NULL quantities stay NULL. Nothing
needs backfilling.

**Plan for a brief write lock.** On MySQL each `ALTER` rewrites the table. On a small CRM
that is a fraction of a second; on a large install with millions of invoice lines, budget
for it or run the migration in a maintenance window. Postgres is likewise a table rewrite.

**Rolling back truncates.** `down()` puts the column back to `integer`, which discards the
decimal part of any quantity entered since. There is no lossless inverse — if you need to
roll back after users have entered fractional quantities, export those rows first.

**Verify afterwards.** `laravelcrm:update` now exits non-zero when a migration fails, so its
output can be trusted — but if you ran an older build of it, which swallowed failures and printed
success anyway, confirm the change actually landed:

```sql
SHOW COLUMNS FROM crm_quote_products LIKE 'quantity';   -- decimal(15,3), Null: YES
```

Three behaviour changes ride along with it:

- **The Order → Invoice and Order → Delivery quantity dropdown is now a number input.** A
  dropdown cannot express 3.5. The cap on the outstanding quantity is unchanged but has
  moved server-side — previously it existed only in the browser, so an over-invoice was
  reachable by anyone posting the form directly. On submit the remainder is recomputed
  from the order line and the invoices or deliveries already raised against it, so a
  request is checked against the database rather than against anything it sent.
- **The API `quantity` field is now a JSON number rather than an integer.** See
  [docs/api.md](api.md#quantity-accepts-decimals-up-to-3-places).
- **`$lineItem->quantity` now reads back as a PHP `float`, not an `int`.** The new
  `HasDecimalQuantity` trait casts it on `QuoteProduct`, `OrderProduct`, `DealProduct`,
  `InvoiceLine`, `PurchaseOrderLine` and `DeliveryProduct`. Host code doing
  `is_int($line->quantity)` or `$line->quantity === 2` breaks — a whole quantity of 2 now
  compares as `2.0`, so `===` against an integer is `false` and `is_int()` is `false`. Loose
  `==` and arithmetic are unaffected. Search your app for strict comparisons and `is_int` /
  `gettype` checks against a line item quantity before you deploy; `(int)` casts of your own
  still work but will silently truncate a fractional quantity, which is the thing this
  release exists to allow.

---

### The per-team backfill rewrites `pipeline_stage_id` on seven tables

**Teams installs only** (`laravel-crm.teams = true`) — single-tenant installs skip this
entirely. Take a database backup before running `laravelcrm:update`, as you should for any
release, and read this first if you have customised your pipelines.

`laravelcrm:update` runs a one-time backfill (`db_update_1201`) that gives every pre-existing
team its own copy of the CRM lookup data and pipelines, then **re-points existing records at
the per-team pipeline stages**. Without it, `/leads/create` on a teams install renders against
an empty per-team pipeline. The rewrite touches `pipeline_stage_id` on seven tables:

| Table |
| --- |
| `crm_leads` |
| `crm_deals` |
| `crm_quotes` |
| `crm_orders` |
| `crm_invoices` |
| `crm_deliveries` |
| `crm_purchase_orders` |

What it does, precisely:

- **Matching is by stage name**, within the same pipeline model — a global stage on the Lead
  pipeline maps only to the per-team Lead stage of the same name, never to a Deal stage that
  happens to share it.
- **Only rows belonging to the team being backfilled are touched.** Other teams' rows are left
  where they are.
- **A stage name with no per-team counterpart is left alone.** Nothing is nulled out and
  nothing errors — the record keeps pointing at the global stage. If you renamed stages per
  team, add or rename the missing stage first and re-run, otherwise those records stay on the
  global pipeline.
- **There is no `down()`.** This is a data migration, not a schema one, so rolling the package
  back does not put the ids back. Restore from a backup if you need to reverse it.
- **It is safe to re-run.** The lookup copy upserts on the team plus the row's own name, and
  the re-point matches on `pipeline_stage_id = <global id>`, which the first run has already
  replaced. Running `laravelcrm:update` (or `laravelcrm:v2`) twice adds no duplicate labels,
  tax rates, industries, types or pipelines, and re-migrates nothing.

> Builds before this one seeded the six lookup tables with a plain `INSERT`, so a team that
> already held them — which is every team created since 2.3.0 — got a **second full copy** the
> first time the backfill ran: duplicate labels, tax rates, industries and type lookups in
> every dropdown. If you ran a pre-release build of `laravelcrm:update` or `laravelcrm:v2`,
> check for duplicates by name before upgrading:
>
> ```sql
> SELECT team_id, name, COUNT(*) FROM crm_labels GROUP BY team_id, name HAVING COUNT(*) > 1;
> ```
>
> Repeat for `crm_tax_rates`, `crm_industries`, `crm_organization_types`, `crm_address_types`
> and `crm_contact_types`. Released 2.4.0 cannot produce them.

---

### PDF documents render through a template, and your published view still wins

Quotes, orders, invoices, deliveries and purchase orders now render through one of five shipped
templates, picked per document type under **Settings → Templates** and overridable per record on
the document form. The shipped default is **Modern**.

**If you customised a PDF by publishing and editing it** — `resources/views/vendor/laravel-crm/
invoices/pdf.blade.php` and its siblings, which was the only way to restyle a PDF before this
release — **nothing changes.** Those documents keep rendering through your file until you pick a
template on the Templates page. The check compares your published copy against the packaged one,
so an untouched `vendor:publish --tag=views` does not count as a customisation and gets the new
default like everyone else.

Two things to know:

- **Saving the Templates page retires the override**, for every document type at once — the form
  writes a choice for all five. The page warns you on any tab where an override is currently in
  effect. To keep your view *and* opt into the picker, choose **Classic**: it is a thin
  `@include` of the original views, so a published override of those files still applies.
- **Emailed PDFs now match downloaded ones.** `SendQuote`, `SendInvoice` and `SendPurchaseOrder`
  loaded the original views directly and so ignored the picker. They resolve the same way as the
  download routes now, including the published-view fallback.

---

### Every team gets its own public portal

The public feature board is team-aware on a `laravel-crm.teams` install. Each team's board lives
at `/p/features/team/{team_id}` — a shareable URL that works for an anonymous visitor, which is
the whole point of a public roadmap.

`LARAVEL_CRM_PORTAL_TEAM_ID` is **no longer required**. Bare `/p/features` resolves the board
from, in order: the team in the URL, the board remembered in the visitor's session, the signed-in
user's current team, and finally — when exactly one team has a public board — that team. So a
single-team install needs no configuration at all. Admins can copy the right link from the
**Public board** button on `/crm/features`.

If you *have* set `portal.team_id`, it still behaves exactly as before: a hard single-tenant lock
that 404s every feature outside that team. Unset it to give the other teams a portal.

> The variable is **removed** in 2.4.2. If you are upgrading past this release, see the
> **`LARAVEL_CRM_PORTAL_TEAM_ID` is gone** note in the 2.4.2 section above.

One behaviour fix comes with this: submitting a feature through the portal used to require the
submitter's `currentTeam` to match the board's team, which `403`'d every visitor who registered
through `/p/register` — they hold no host-app team. Submissions are now stamped with the board's
team regardless of the submitter's own.

---

### Authorization is now enforced on every mutating action

This release closes a long-standing gap: the UI has always advertised permissions via Blade
`@can` directives, but the Livewire components behind those buttons did not re-check them on the
server. Anyone who could reach a CRM page could invoke its actions directly over the Livewire
endpoint, regardless of role.

Every mutating Livewire action, every route group that previously had none, and the Blade
controls that trigger them now enforce the **same** Spatie permission the UI already advertised.
**No new permission name is introduced anywhere in this change** — the guards use permissions
that already ship in `LaravelCrmTablesSeeder`.

Concretely, the following now return `403` instead of silently succeeding:

- Livewire actions that create, update, delete, send, pay, complete, accept/reject, or reorder a
  record (leads, deals, quotes, orders, invoices, deliveries, purchase orders, products, tasks,
  people, organizations, notes/calls/meetings/lunches/files, settings lookups, chat, imports,
  templates, campaigns).
- Route groups that shipped ungated: `activities/*` and the deal/quote/order `products`
  sub-resources.
- Deleting a user who is not in your current team, and assigning the `Owner` role if you are not
  an Owner yourself.

Kanban cards are no longer draggable for users without the matching `edit` permission (previously
they were draggable and the drop 403'd), and mutating buttons/menu items are hidden rather than
shown-then-denied.

---

### 1. Re-run the permission seeder first — before deploying the new code

**This is the most likely cause of unexpected 403s after upgrade, and it is entirely
preventable.**

An install that has been upgraded over time without re-seeding may be missing permissions added
in later releases. Those permissions did not matter before, because the actions they gate were
not enforced. They matter now. The six families most commonly missing on long-lived installs:

| Permission family | Added for |
| --- | --- |
| `crm monitors` | Uptime / SSL monitoring |
| `crm features` | Feature voting & feedback portal |
| `crm email-campaigns` | Email marketing |
| `crm sms-campaigns` | SMS marketing |
| `crm chat` | Live chat |
| `crm activities` | Activity timeline |

If the permission row does not exist, no role holds it, and every action it gates will `403` —
**including for Owner and Admin**, because those roles are granted `Permission::all()` *as it
existed at the moment they were seeded*.

**Run this before you deploy:**

```bash
# 1. Creates any missing permission rows and re-grants them to the stock roles.
php artisan laravelcrm:update

# …or, to re-run only the seeder without also migrating:
php artisan db:seed --class="VentureDrake\LaravelCrm\Database\Seeders\LaravelCrmTablesSeeder" --force

# 2. Multi-tenant (laravel-crm.teams = true) installs ONLY — run after step 1.
#    laravelcrm:update now runs this for you; it is listed here so you can run it
#    on its own, and so the ordering is explicit.
php artisan laravelcrm:permissions
```

**Step 1 is the step that fixes missing permissions, and it is safe to re-run.** Every permission
is created with `Permission::firstOrCreate(...)` and every role with
`Role::firstOrCreate(...)->givePermissionTo(...)`, so existing rows are matched rather than
duplicated and existing grants are additive. Re-seeding revokes nothing and does not touch custom
roles.

**`php artisan laravelcrm:permissions` is not a substitute for step 1.** Despite the name it
creates no permissions — it copies the global CRM roles and their *existing* grants down to each
team, so it only does anything when `laravel-crm.teams = true`. Run on a single-tenant install it
prints `Teams config for multi-tenant support is not enabled.` and exits without changing
anything. If that message is all you saw, the missing permissions are still missing: go back and
run step 1.

Verify before you deploy:

```bash
php artisan tinker
>>> Spatie\Permission\Models\Permission::where('name', 'like', '%crm monitors%')->count();  // expect 4
>>> Spatie\Permission\Models\Role::where('name', 'Owner')->first()->permissions->count();   // expect all
```

---

### 2. Custom roles with view-only permissions lose actions they could previously perform

This is **correct behaviour**, not a bug — but it will generate support traffic, so audit it
before you upgrade rather than after.

If your team built custom roles under **Settings → Roles** (for example a "Read only" or
"Support" role granted `view crm leads` but not `edit crm leads`), those users could previously
still edit, delete, and reorder records by using the on-screen controls. The UI hid some of the
buttons; the server did not check. After this upgrade the server checks, so those actions return
`403` and the buttons no longer render.

Audit your custom roles before deploying:

```bash
php artisan tinker
>>> Spatie\Permission\Models\Role::where('crm_role', 1)
...     ->whereNotIn('name', ['Owner', 'Admin', 'Manager', 'Employee'])
...     ->get()
...     ->mapWithKeys(fn ($r) => [$r->name => $r->permissions->pluck('name')]);
```

For each custom role, ask whether the people holding it are *expected* to perform the actions
they have been performing. If yes, grant the matching `create` / `edit` / `delete` permission.
If no, nothing to do — the upgrade is the fix. Either way, tell those users first.

---

### 3. Installs with a trimmed `config('laravel-crm.modules')` will 403 on the disabled module

Every policy gates its methods on an `isEnabled()` helper:

```php
protected function isEnabled()
{
    if (is_array(config('laravel-crm.modules')) && in_array('deals', config('laravel-crm.modules'))) {
        return true;
    } elseif (! config('laravel-crm.modules')) {
        return true;
    }
}
```

Note the missing `else`: when `modules` **is** an array but does **not** contain the module,
`isEnabled()` returns `null`. Every policy method reads `if ($this->isEnabled() && $user->hasPermissionTo(...))`,
so a disabled module denies the action no matter which permissions the user holds — Owner
included.

Before this release that only affected surfaces which already called `authorize()`. Now it
affects every mutating action in the module. If you have trimmed `modules` in
`config/laravel-crm.php` but left the module's UI reachable, users will hit `403`.

Check what is enabled:

```bash
php artisan tinker
>>> config('laravel-crm.modules');
```

If a module is listed in your config it behaves normally. If it is absent and you still expect
people to use it, add it back to the array. If it is absent deliberately, confirm the module's
navigation is also hidden — the module toggles and the `@has{module}enabled` Blade directives
already handle this for the shipped views.

---

### What does not change

Verified against `database/seeders/LaravelCrmTablesSeeder.php`:

- **Owner and Admin lose nothing.** Both are granted `Permission::all()`
  ([`LaravelCrmTablesSeeder.php:569-570`](../database/seeders/LaravelCrmTablesSeeder.php#L569-L570)
  and [`:578-579`](../database/seeders/LaravelCrmTablesSeeder.php#L578-L579)), so they satisfy
  every new guard — provided the permission rows exist, which is exactly what step 1 above
  guarantees.
- **Manager and Employee lose nothing on the core entities.** Both hold
  `create` / `view` / `edit` / `delete` on leads, deals, quotes, orders, invoices, deliveries,
  purchase orders, people, organizations, contacts, activities, tasks, notes, calls, meetings,
  lunches, files, pipelines, and features.
- **No new permission name is introduced anywhere in this change.** Every guard reuses a
  permission that already ships in the seeder.

Three pre-existing gaps in the stock roles, unchanged by this release but worth knowing about
because they are now enforced rather than merely advertised:

- Neither Manager nor Employee holds any `crm monitors` permission — monitoring is Owner/Admin
  only by default.
- Employee holds `view crm chat` and `reply crm chat` only, and holds no `crm email-campaigns` or
  `crm sms-campaigns` permissions.
- Manager holds no `crm customers` permission (Employee does).

If your Managers or Employees are expected to run campaigns, manage monitors, or edit customers,
grant those permissions explicitly under **Settings → Roles** before you upgrade.

---

### Smaller breaking changes for host code

None of these affect a stock install. Each one only matters if you have extended, published or
integrated against the thing named.

**The `laravel-crm.users.sendinvite` route is gone.** It is the only named route dropped since
2.3.0 — user invitations now run through the `crm_user_invitations` table and its Livewire
surface. `route('laravel-crm.users.sendinvite')` throws `RouteNotFoundException`, so grep your
app for it. The package's own last caller,
`resources/v1/views/users/partials/card-invite.blade.php`, is unreachable dead code —
`resources/v1` is not registered as a view namespace anywhere — and is left as it is.

**`SystemCheck` middleware is replaced by the `crm-system-check` Livewire component.** It was
pushed onto the `crm` middleware group and did its work through flash messages; the banner is a
Livewire component now, backed by `SystemCheckService`. If you referenced
`VentureDrake\LaravelCrm\Http\Middleware\SystemCheck` in your own middleware stack, remove the
reference — the class no longer exists.

**`ModelProducts` renamed the `quantities` row key to `quantity_max`.** The per-row array the
line-item component builds carried a `quantities` array of `<select>` options; it now carries a
single `quantity_max` number, because the control is a bounded number input rather than a
dropdown. A **published** copy of `resources/views/vendor/laravel-crm/livewire/model-products.blade.php`
still iterates `$products[$index]['quantities']` and will render an empty control. Re-publish
that view with `--force` and re-apply your edits.

**`UserIndex` swapped its query-string filters.** The `#[Url]` properties `user_id` and
`label_id` are replaced by `role_id` (array) and `crm_access` (nullable string), matching the
filters the page actually offers. Bookmarked or generated links carrying `?user_id=` /
`?label_id=` are ignored rather than erroring.

**`CheckAmount`'s `subTotal()` / `tax()` / `total()` return a real `bool`.** They previously
returned `true` on a match and fell off the end returning `null` on a mismatch. Code doing
`=== false` against them never matched and now does; `=== null` no longer matches. Loose
falsy checks are unaffected.

**The REST API rejects `subtotal` and `total` on quote / order / invoice writes.** They are
computed from `line_items`. Sending them is now a `422` naming the cause, where a pre-release
build silently ignored them and returned recomputed numbers. See
[docs/api.md](api.md#subtotal-and-total-are-computed-and-rejected-on-input) for this and the
other API changes in this release — cross-team ids now `422`, `discount` / `tax` gained
`min:0`, and `POST /auth/token` can now return `429`.

---

### Release type

**This ships as a minor release, not a patch.** It changes observable behaviour for existing
users: actions that previously succeeded can now return `403`. Treat it as a minor version bump
with a prominent security note in your own release communications, and give your admins the
heads-up in step 2 before you deploy.
