# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

- Documents
- Calendar
- Payments

## 2.8.0 - 2027-01-01

This release fixes several security problems, most of them in installs with teams, and lets teams share the default roles. Read the [2.8.0 upgrade notes](docs/upgrading.md#280) before deploying:

- **`laravelcrm:update` no longer runs your application's own migrations.** Add `php artisan migrate --force` to your deploy script if it relied on that.
- **With teams on and more than 100 role copies to merge, `laravelcrm:update` stops** until you have run `laravelcrm:consolidate-roles --force`.
- **With teams on a Team model of your own, you may have to set `LARAVEL_CRM_HOST_TEAM_MODEL`.** Without it one of the security problems can stay open.
- **Livewire 3.8.12 or 4.4.9 is now the minimum.** Include `livewire/livewire` in the `composer update`.
- **The API refuses some requests that it accepted before**, with a 422 or a 404.
- **46 views changed and 4 are new.** Re-publish the ones you have published.

### Changed
- **Version bumped to `2.8.0`.** This is a minor release because it adds two migrations, a config key (`role_id_columns`) and a command (`laravelcrm:consolidate-roles`), raises the Livewire minimum, and changes what `laravelcrm:update` and the API do. It ships a rebuilt `app-*.js`, `app-*.css` and `manifest.json`, and adds language keys in `en` and `fa`
- **`laravelcrm:update` no longer runs the host application's own migrations.** It ran `migrate` with no path, so every pending migration in the app ran, whoever it belonged to. It now runs only the CRM's, says how many others are pending, and still exits 0. **If your deploy script relied on it, add `php artisan migrate --force` after it.** On a new, empty database run `migrate` first, with the CRM's published migrations committed to your repository: `laravelcrm:update` needs your `users` table, and stops before changing the database if it is missing. Do the same in a deploy that turns on teams for an existing install, because it also needs the `team_id` column of `roles`. See the [upgrade notes](docs/upgrading.md#280)
- **`laravelcrm:update` no longer calls `laravelcrm:labels`, `laravelcrm:addresstypes`, `laravelcrm:contacttypes` or `laravelcrm:organizationtypes`.** New teams get these rows when they are created. The commands still exist to run by hand, and now copy the global rows only to teams that have none
- **Livewire minimum raised to `^3.8.12|^4.4.9`.** Earlier versions have a security flaw, GHSA-vw9g-2c4c-g767, that affects a CRM on its own domain: see the saved-request fix below. If Composer has locked a lower version, include `livewire/livewire` in the update. Pages that are open during the deploy have to be reloaded
- **The API refuses a `unit_price` the currency cannot hold.** A quote, order or invoice line at 18.49 in JPY gets a 422 on `line_items.N.unit_price`. That includes an older line that is sent again as it was stored: send 18, and for a quote or order the amount to match. Currencies with two decimals are not affected. Part of the yen price fix below (#177)
- **The API refuses a third decimal in currencies such as KWD, BHD and OMR.** Amounts are stored to 2 decimals, so a `unit_price` of 3.456 was rounded to 3.46. It now gets a 422, on `line_items.N.unit_price` for quotes, orders and invoices, and on `unit_price` for products and variations. A posted `amount` is still rounded. Part of the fix below (#179)
- **In the API, `X-Team-ID` now also selects the team of the record in the URL.** A request with the header of one team and the UUID of a record in another gets a 404. It used to find the record in the user's current team. Part of the security fix below
- **Connecting and disconnecting Xero needs the `edit crm settings` permission.** Any CRM user could open both addresses. The buttons are now hidden from users without it. One view changed: `livewire/settings/integrations/xero/xero-connect.blade.php`
- **Teams share the default roles.** With teams on, every new team used to get its own copy of Owner, Admin, Manager and Employee and all their permissions. With hundreds of teams, Spatie needed more memory than PHP had to rebuild its cache, so web requests and `laravelcrm:update` failed. These roles are now one shared row each, and a team gets a copy only of a role that it changes. **On an install with more than 100 copies to merge, `laravelcrm:update` now stops, with a non-zero exit code, until you have run `laravelcrm:consolidate-roles --force`.** Installs without teams see no change. See the [upgrade notes](docs/upgrading.md#teams-share-the-default-roles). Covered by `tests/Update/SharedRolesTest.php`, `tests/Update/ConsolidateRolesTest.php` and `tests/Update/RoleIsolationTest.php`
- **A team can change every role except Owner**, including Admin and roles that have users, and can reset a changed default role. Someone who is not an Owner can only add permissions that they hold themselves, and the application's own permissions are no longer offered. Teams only. Three views changed and one is new, all in `livewire/settings/permissions/`
- **A default role whose permissions a team has changed no longer gets the permissions a release adds.** `laravelcrm:permissions` no longer makes roles for teams, or gives back permissions they have removed
- **Every country and currency dropdown can be searched by typing**, such as "swi" or "CHF" (#172). Accents are optional: "reunion" finds Réunion. Stored values and labels are the same. This is a new component, `crm-searchable-select`, and 12 views changed: see the [upgrade notes](docs/upgrading.md#searchable-country-and-currency-dropdowns). Covered by `tests/Feature/Livewire/SearchableSelectTest.php` and `tests/browser/searchable-select.spec.js`

### Added
- **`laravelcrm:consolidate-roles`** replaces the copies that teams have not changed by the shared roles. It only shows what it would do, unless you add `--force`. `--remove-app-permissions` also takes your application's own permissions away from the shared roles
- **The `role_id_columns` config key and the `RoleReplaced` event**, for applications that store the ids of CRM roles in tables of their own
- **Two migrations.** One adds the CRM's columns to `roles`, `permissions` and `users` if they are missing, which happens when your app has a migration of its own with the same name as the CRM's. The other adds `crm_permissions_seen` to `roles`: with teams on, a team's copy of a default role notes there the newest permission it has been offered, so that a later update gives it what it missed and not what the team removed

### Fixed
- **A quote with a fraction of a yen in a unit price could not be sent, accepted or rejected.** 25 at ¥18.49 was charged as 25 at ¥18, ¥450, but the price was stored as typed, and the check on the quote then expected ¥462. In a currency with no decimals, quote, order, invoice and purchase order forms now refuse such a price with an error on the line. Prices the CRM fills in from a product are rounded. Quotes that were already stuck work again without being edited. When you open an older line to edit it, its price is rounded and its amount follows; nothing changes until you save. An order made from a quote and the lines of a paid invoice keep their amounts. An invoice made from an older order is still billed at the rounded price, as in 2.7.9. If you change the currency of a new order or invoice made from another document to one that cannot hold its prices, it is refused until you change it back. USD, EUR and other currencies with two decimals are not affected. See the [upgrade notes](docs/upgrading.md#unit-prices-in-currencies-without-decimals) (#177). Covered by `tests/Feature/Livewire/QuoteLineRoundingTest.php`, `tests/Feature/Livewire/LineItemPricePrecisionTest.php` and `tests/Feature/Api/V2/LineItemPricePrecisionTest.php`
- **A third decimal in KWD, BHD, OMR and similar currencies was lost without a message.** The CRM stores amounts to 2 decimals, but the price field dropped the third digit as it was typed, so 3.456 became 3.45. The digit now stays in the field, with an error, and the form is not saved until it is corrected. This applies to the lines of quotes, orders, invoices and purchase orders, to invoice payments, and to product and variation prices. Three decimals are still not possible: enter 3.45 or 3.46. No stored amounts change, and other currencies work as before. Three views changed: `livewire/model-products.blade.php`, `livewire/invoices/invoice-pay.blade.php` and `livewire/products/product-form.blade.php`. A published copy keeps dropping the digit until you re-publish it. See the [upgrade notes](docs/upgrading.md#amounts-in-currencies-with-three-decimals) (#179). Covered by `tests/Feature/Livewire/LineItemPricePrecisionTest.php`, `tests/Feature/Api/V2/ProductPricePrecisionTest.php` and `tests/browser/model-products-submit.spec.js`
- **A variation edited just after changing the tax rate on the product form could go back to its old value.** The tax rate select sends a request at once. When all variations had unsaved edits, the response put back the values from before it, and Save then stored the old price without an error. On the edit form this also happened with no earlier edits, if every variation had a price. What you type while a request is in flight is now kept, also when you change the currency, move a variation, or create a product from a quote, order, invoice or purchase order. The built `app-*.js` and `manifest.json` changed, so the assets must be re-published: `composer update` and `laravelcrm:update` do this. A published copy of `livewire/products/product-form.blade.php` has to be re-published too, as in the entry above. Covered by `tests/browser/product-form-edits.spec.js` and `tests/Feature/Livewire/ProductVariationsFormTest.php`
- **The dashboard added up amounts in different currencies.** A ¥495 quote added $495.00 to the total in the CRM currency. Pipeline value, deals won, outstanding, invoices paid, quotes and orders now show a total for each currency, and the Revenue and Deals Pipeline charts have a series for each. Nothing is converted, because the CRM has no exchange rates. If you only use the CRM currency, the dashboard looks the same as before. One view changed: `livewire/dashboard.blade.php`. See the [upgrade notes](docs/upgrading.md#dashboard-totals-per-currency) (#176). Covered by `tests/Feature/Livewire/DashboardCurrencyTotalsTest.php`
- **`laravelcrm:update` overwrote published migrations.** It re-published every stub with `--force`, which discarded a host's edits, brought back squashed migrations, and could replace a host's own `create_devices_table`. Migrations that have run are now left alone. Files that differ from this release's in more than formatting are listed
- **`laravelcrm:update` granted the host's own permissions to CRM roles.** Owner and Admin were given every row in the permissions table. If any was on another guard, the update failed. Only CRM permissions on the role's guard are granted now. The CRM's own new permissions are created on that guard, also if your default guard has changed since you installed the CRM
- **Whoever creates a team can get the host's own permissions.** Earlier updates granted them to the default Owner role, and a team's creator becomes Owner. That is **not** repaired by itself: `laravelcrm:update` now lists them, and `laravelcrm:consolidate-roles --force --remove-app-permissions` removes them. See the [upgrade notes](docs/upgrading.md#your-applications-permissions-on-the-shared-roles)
- **`laravelcrm:update` handed back permissions removed from a role.** Existing Admin, Manager and Employee roles now get only the permissions a release adds. Owner still gets every CRM permission
- **Permissions created by a failed update were never granted.** If an earlier update created a release's permissions and then stopped, the next one now hands them out, to the shared roles and to the copies of teams that got none. See the [upgrade notes](docs/upgrading.md#permissions-an-earlier-update-did-not-hand-out)
- **A team role with an edited description stopped `laravelcrm:permissions`.** Roles were matched on their description too, so it tried to insert a second one and hit the unique key. If bringing the teams' copies up to date fails during an update, the next update now tries again
- **Security: creating an unrelated `App\Models\Team` could make a user the CRM Owner of a tenant.** In an app whose tenants are another model, any `App\Models\Team` was still given CRM roles, under its own id, and its creator became Owner of the tenant with that id. The CRM's roles and data now go only to the model it uses for teams. **It has to know which that is: set `LARAVEL_CRM_HOST_TEAM_MODEL` if your user model has neither a `currentTeam()` nor an `ownedTeams()` relation. Without one of those the hole is still open.** Roles already given are not taken away: see the [upgrade notes](docs/upgrading.md#teams-installs-with-their-own-team-model)
- **Security: "+ New team" could switch a user into another tenant.** It always created the team through the user model's `ownedTeams()`. In an app where that is something else than the teams the CRM uses, such as memberships, the id of the new record was stored as the user's current team. It now uses `ownedTeams()` only if those are the CRM's teams, and creates the team directly otherwise
- **Security: a user with no current team saw every team's data.** With teams on, records are limited to the user's current team, and a user who had none, because their team was deleted or they were removed from it, was not limited at all. The dashboard needs no permission, so it showed them the tasks and totals of every tenant. With an `X-Team-ID` header the API also let them read, change and delete a record of another team if they knew its UUID. If Spatie's teams were off, the record pages and the API showed them everything. A user with CRM access and no current team now sees no records. In the API, `X-Team-ID` still selects one of their teams. The public portal is not affected. See the [upgrade notes](docs/upgrading.md#users-with-no-current-team). Covered by `tests/Feature/UserWithoutTeamTest.php`
- **Security: a saved request from a CRM page still answered after its user had signed out or lost CRM access.** Livewire sends updates to a route of its own, where the CRM's login and access checks did not run. Pages that need a permission were protected by that check, but the dashboard needs none, so its request went on returning data, even to a guest, and then without a team: the tasks and totals of every tenant. If the CRM has its own domain or subdomain, the other pages were open too, through another hostname of the app. Both checks now run on every update of a CRM page, and the new Livewire minimum refuses an update sent to another host. Covered by `tests/Feature/UserWithoutTeamTest.php` and `tests/Feature/Routing/RouteDomainTeamsTest.php`
- **Security: `X-Team-ID` gave a team's owner an Owner's rights in other teams.** The API read the header after it had loaded the user's roles and looked up the record in the URL, both in the user's current team. Someone who owns one team and is a member of another could read, change and delete that team's records, whatever their role there. The header's team now applies to the whole request. See the [upgrade notes](docs/upgrading.md#x-team-id-in-the-api). Covered by `tests/Update/ApiTeamHeaderTest.php`
- **Security: a user with no current team used another team's Xero account.** With teams on, they were given the first account there was, and any CRM user could open the address that disconnects it. They now have no Xero connection. Covered by `tests/Feature/Xero/XeroTenantTest.php`
- **The API used the wrong Xero account with `X-Team-ID`.** The account was chosen before the header was read, so a product created for one team was sent to the Xero of the user's current team
- **Records moved to a team's pipeline stages stayed on the shared pipeline.** The team cannot see that one, so marking such a deal as won, lost or pending cleared its stage. The update now moves the pipeline too. Installs where an earlier release did the move have to [run it once more](docs/upgrading.md#records-that-an-earlier-update-moved-to-a-teams-pipeline)
- **A pending `create_xero_tokens_table` of your own stopped the update halfway.** The update does not run that file, but ran the CRM migration that changes its table. It now names `xero_tokens` and stops before anything runs, like it does for `roles`
- **A CRM domain switched off part of teams.** With `LARAVEL_CRM_ROUTE_DOMAIN` or `LARAVEL_CRM_ROUTE_SUBDOMAIN` set, the middleware that selects the team's roles and Xero account did not run on web pages, and what other packages had added to the `web` group was lost. Covered by `tests/Feature/Routing/RouteDomainTeamsTest.php`
- **An invitation to a second team was reported as invalid.** It was looked up among those of the user's current team
- **Changed team lookup rows were undone.** Re-running the team backfill reset a recoloured label and added a renamed row again. An existing team that has any rows in a table now keeps them as they are. Pipelines are checked one by one, so a team that an interrupted backfill left without some of them still gets the rest
- **Deleted defaults came back for teams.** A label, tax rate or pipeline stage that was deleted before teams were turned on was copied to every team as a live row, so a team could be given a deleted default tax rate. Deleted rows are no longer copied. Teams that already have such a row keep it
- **Installs last seeded by 0.12.2 to 0.14.1 are given the invoice permissions.** Those releases did not grant them to Manager and Employee. The next update does, once
- **The team backfill ran while the CRM's own teams were off.** It went by Spatie's `permission.teams`, so an app that uses Spatie teams with a single-tenant CRM could get a second set of labels, types and pipelines. It now goes by `laravel-crm.teams`
- **The four lookup commands read unprefixed tables.** They looked at `labels`, `address_types`, `contact_types` and `organization_types` instead of the `crm_` tables, so they did nothing on v2, or wrote to a host's own table of that name
- **Deleted and renamed default lead sources came back on every update.** They are now seeded once
- **Teams on a custom Team model got no CRM data.** Only `App\Models\Team` and `App\Team` were looked for, and the backfill was marked as done when neither existed. `laravelcrm:update`, `laravelcrm:install` and `laravelcrm:v2` now use `LARAVEL_CRM_HOST_TEAM_MODEL` and the user model's `currentTeam()` and `ownedTeams()` relations as well, and teams that were skipped are repaired. New teams on such a model now get their Owner, pipelines and lookup rows when they are created; before, their create pages for leads, deals, quotes, orders and invoices returned a 500. A team created before the CRM's tables exist, such as by one of your migrations, is seeded by the next `laravelcrm:update`. That also stops `App\Models\Team` from failing there
- **A role name that was already in use gave an error page.** With teams off, creating a role with such a name, or renaming one to it, ended in an HTTP 500. With teams on, so did two people saving the same name at the same moment. The form now says that the name is taken and keeps the ticked permissions. With teams off, a name also counts as taken if it differs only in case or in spaces around it, or if your application has a role of that name on the same guard, and `Owner` is reserved. A role and its permissions are now saved together or not at all. Covered by `tests/Update/DuplicateRoleNamesTest.php` (#178)
- **Your application's tests called the CRM's version API.** The check for a new version runs when the CRM has no `install_id` setting yet. A test suite usually starts with an empty database, so each test that opened a CRM page made a real request, which slowed it down and registered a new install. The call is now skipped when `APP_ENV` is `testing`. The CRM's default settings are still created, and other environments see no change. Covered by `tests/Feature/Middleware/VersionCheckClientTest.php`
- **Record pages, the dashboard and the feature page scrolled sideways on narrow screens.** On a 390px screen the order page was 845px wide, the quote page 608px, and the lead, deal, invoice, delivery and purchase order pages 533px. At 320px the dashboard and the feature page were 360px. This is the same cause as #165 and #169: below `lg` the page grids had no column template, so the activity tabs or a chart set the width of the page. The pages now fit both widths. Long titles and values wrap, the line-item tables scroll inside their card, and the buttons at the top of a page wrap to a second line when they do not fit. **If you have published any of these views, re-publish them:** `livewire/dashboard.blade.php`, `livewire/deals/deal-show.blade.php`, `livewire/deliveries/delivery-show.blade.php`, `livewire/features/feature-show.blade.php`, `livewire/invoices/invoice-show.blade.php`, `livewire/leads/lead-show.blade.php`, `livewire/orders/order-show.blade.php`, `livewire/purchase-orders/purchase-order-show.blade.php` and `livewire/quotes/quote-show.blade.php`. The assets have not changed. Fixes #180. Covered by `tests/browser/record-show-narrow.spec.js` and `tests/Feature/Livewire/RecordShowNarrowLayoutTest.php`
- **The team page showed two "Created" times.** The second one is when the team was last changed, and is now labelled "Updated". If you have published `livewire/teams/team-show.blade.php`, re-publish it. Covered by `tests/Feature/Livewire/TeamShowTimestampsTest.php` (#181)
- **SMS campaigns had two opt-out instructions, and sent unknown placeholders without a warning.** The CRM adds "Reply STOP to opt out or visit" and a link to every SMS, but the sample templates and the installed "Welcome" template had a STOP sentence of their own. A sentence such as "Reply STOP to unsubscribe." is now left out when the message is put together, so the preview, the sent SMS and the segment count have one. Your templates and campaigns are not changed. Any other wording with STOP in it, such as "Reply STOP to cancel your appointment", is kept. Placeholders that the CRM does not replace, such as `{{order_id}}` in sample data from before 2.7.0, now show a warning in the forms, the preview, the template page and the page of a draft or scheduled campaign, and a new campaign that has one asks you to confirm before it is saved. The hint beside the message now describes SMS instead of email. Seven views changed and one is new. See the [upgrade notes](docs/upgrading.md#sms-opt-out-text-and-unsupported-placeholders) (#182). Covered by `tests/Feature/Sms/SmsCampaignMessageTest.php` and `tests/Feature/Livewire/SmsCampaignPlaceholderWarningTest.php`
- **Switzerland and the Swiss franc looked as if they were missing** (#172). The country and currency dropdowns were in the order of the ISO codes, so Switzerland (CH) was between the Republic of the Congo and Ivory Coast. They are now sorted by the name shown. Covered by `tests/Feature/Helpers/SelectOptionsHelperTest.php`
- **Custom fields were blank on an order made from a quote.** A Project Code entered on the quote had to be typed again. If the same custom field is attached to both quotes and orders, the new order now starts with the quote's value, and you can change it before you save. A field left blank on the quote stays blank. Separate fields that only have the same label are not matched. The quote, existing orders and the API are not affected. See the [upgrade notes](docs/upgrading.md#custom-fields-on-an-order-made-from-a-quote). Covered by `tests/Feature/Livewire/OrderFromQuoteCustomFieldsTest.php` (#183)
- **A contact's only email or phone was ignored if it was not marked primary.** The person's own page showed it, but the People list and the To field of the Send drawers were blank. A sole email or phone is now used wherever the CRM shows or fills in a contact's primary one, such as the People list, the Send drawers, the lead edit form, and the lead, deal, quote, order, invoice and purchase order pages. The PDF and portal templates in the package do not print a contact's email or phone, but your own might. With several and none marked primary, To stays blank, and the quote, invoice and purchase order Send drawers list the addresses to click. Existing contacts are covered, and no stored data changes. Postal addresses still have to be marked. On the lead edit form, entering another contact name now clears the old contact's email and phone, so they are no longer saved on the new contact; anything you typed is kept. Four views changed, `livewire/quotes/quote-send.blade.php`, `livewire/invoices/invoice-send.blade.php`, `livewire/purchase-orders/purchase-order-send.blade.php` and `livewire/leads/lead-form.blade.php`, and `livewire/partials/recipient-suggestions.blade.php` is new. See the [upgrade notes](docs/upgrading.md#contacts-with-no-primary-email-or-phone) (#187). Covered by `tests/Feature/Models/ContactDetailsTest.php`, `tests/Feature/Livewire/SendRecipientTest.php`, `tests/Feature/Livewire/LeadEditContactDetailsTest.php`, `tests/browser/send-recipient.spec.js` and `tests/browser/lead-contact-details.spec.js`
- **Convert on a lead led to a 403 page when Deals was disabled.** The list and the board offered it to everyone who could edit leads. Those two and the lead page also offered it to users without the `create crm deals` permission. Convert now shows only to users who can edit leads and create deals, with Deals enabled. Three views changed: `livewire/leads/lead-index.blade.php`, `livewire/leads/lead-show.blade.php` and `livewire/kanban-board/record.blade.php`. If you have published them, re-publish them (#185). Covered by `tests/Feature/Livewire/LeadConversionTest.php`
- **New leads and deals ignored the configured country.** The organization address on the lead and deal forms always started with United States. It now starts with the country from the CRM settings, like the address on the other forms. Editing a lead also showed only the state and country of the organization's saved address; all its lines, the suburb and the postcode are now filled in. If you type a new organization name there, the new organization is saved with the address shown in the form. Covered by `tests/Feature/Livewire/DefaultAddressCountryTest.php` (#186)
- **The profile page showed `&#039;` instead of an apostrophe.** The text under "Profile information" read `Update your account&#039;s profile information`, because it was escaped twice. The title of that card had the same fault for translations with special characters. Both are now escaped once. If you have published `livewire/profile/update-profile-information-form.blade.php`, re-publish it. Covered by `tests/Feature/Livewire/ProfileInformationSubtitleTest.php` (#188)
- **The Xero settings page showed every CRM user a Composer command.** Without the optional Xero package, it told them to run `composer require` and warned about Guzzle versions. It now says that Xero isn't available and to ask the person who manages the CRM installation. The install command is still in the README. One view changed: `livewire/settings/integrations/xero/xero-connect.blade.php`. If you have published it, re-publish it (#189). Covered by `tests/Feature/Livewire/XeroConnectNotInstalledTest.php`
- **Invoice PDFs did not show payments.** After a part payment, the invoice page and the portal showed what was paid and what was still due, but the PDF stopped at the original total. All five templates now add Amount paid and Balance due under the total once an invoice has a payment or is marked paid. Unpaid invoices look the same as before, and the preview, download and email of an invoice in Xero still use Xero's own PDF when Xero can supply it. Five views changed: `invoices/pdf.blade.php`, and `invoice.blade.php` in each of `pdfs/bold/`, `pdfs/compact/`, `pdfs/modern/` and `pdfs/professional/`. If you have published them, re-publish them: see the [upgrade notes](docs/upgrading.md#payments-on-invoice-pdfs) (#190). Covered by `tests/Feature/Pdf/InvoicePdfBalanceTest.php`
- **Published PDF views that nobody had edited were treated as customised.** If you had published the views and not chosen a template, a release that changed `invoices/pdf.blade.php`, or the same file for quotes, orders, deliveries or purchase orders, switched those PDFs from Modern to the old Classic layout. Unedited copies from 2.4.0 and later are now recognized, and the PDFs use Modern again. Edited copies, and copies published before 2.4.0, are still used. To keep Classic, choose it under Settings → Templates: see the [upgrade notes](docs/upgrading.md#payments-on-invoice-pdfs). Covered by `tests/Feature/Pdf/PublishedPdfViewFallbackTest.php`
- **The warning about a note changed elsewhere did not have its soft colours.** The built CSS had been missing the `alert-soft` class since 2.7.8. The CSS is rebuilt, so the assets must be re-published: `composer update` and `laravelcrm:update` do this

## 2.7.9 - 2026-12-26

A bug-fix release that also lets you turn off the REST API. Read the [2.7.9 upgrade notes](docs/upgrading.md#279): 39 views changed, and there is one new config key, `api_enabled`.

### Added
- **The REST API can be turned off.** Set `LARAVEL_CRM_API_ENABLED=false` (config key `api_enabled`) and no `/crm/api/v2` routes are registered, including `POST auth/token`, so every API path returns a 404. The default is `true`, so existing installs see no change. It does not depend on `LARAVEL_CRM_USER_INTERFACE`. If you cache config or routes, rebuild both caches after changing it. See [Disabling the API](docs/api.md#disabling-the-api). Covered by `tests/Feature/Routing/ApiDisabledTest.php` and `tests/Feature/Routing/ApiWithoutUserInterfaceTest.php`

### Changed
- **Version bumped to `2.7.9`.** This is a patch release. It adds no migrations or dependency changes, and the built assets did not change. It adds one config key, `api_enabled`, and the `payment_rounds_to_zero` language key

### Fixed
- **Amounts in JPY, KWD and other currencies without two decimals showed at the wrong scale.** Every amount is stored as the amount x 100, whatever the currency, but `money()` reads an integer in the currency's own ISO minor units. So yen amounts showed 100 times too big and Kuwaiti dinar amounts 10 times too small, on record pages, indexes, boards, PDFs, emails and the portal. The new `crm_money()` helper (`Support\Money::format()`) rescales a stored amount for display, and is now used for every stored amount. In a currency with no decimals, lines, tax and payments are now rounded to whole units when they are calculated. An invoice saved before this release can still owe a fraction of a yen, so a payment within a yen of the balance settles it, and a payment that rounds to zero is refused with a message. Stored amounts are not changed, and two-decimal currencies look the same as before. Fixes #171. 39 views changed. Covered by `tests/Feature/Livewire/InvoiceCurrencyScaleTest.php`, `tests/Feature/CrmMoneyHelperUsageTest.php`, `tests/Unit/Support/MoneyTest.php`, `tests/Unit/Support/LineAmountTest.php` and `tests/Unit/CheckAmountHelperTest.php`

## 2.7.8 - 2026-12-13

A bug-fix release. Read the [2.7.8 upgrade notes](docs/upgrading.md#278): the built CSS changed, 12 views changed, and a blank address is no longer saved.

### Changed
- **Version bumped to `2.7.8`.** This is a patch release. It adds no migrations, config keys or dependency changes. It ships a rebuilt `app-*.css` and `manifest.json`, and adds the `note_changed_elsewhere` language key

### Fixed
- **Activity date badges spilled out of their cards on narrow screens.** On task, call, meeting and lunch cards, a squeezed date badge wrapped its text past DaisyUI's fixed badge height. The badge row could not wrap, so on organization and person pages it also widened the page. The badge row now wraps, and a badge whose text wraps grows instead of spilling (a single-line badge keeps the `badge-sm` height). The title column shrinks and breaks long words, and the related link and the task "requested by / assigned to" line wrap. Notes and files get the same header classes; file names break anywhere. The same spill showed on desktop in the Activity tab, where the cards are half width. Fixes #164. Six item views changed, and the built `app-*.css` and `manifest.json` changed, so hosts must re-publish the assets. Covered by `tests/Feature/Livewire/ActivityItemNarrowLayoutTest.php` and `tests/browser/activity-badges-narrow.spec.js`
- **The product page scrolled sideways on narrow screens.** On a 390px screen the product page was about 432px wide. Below `lg`, the page grid and its two columns had no column template, so each got one implicit `auto` track. An `auto` track is never narrower than its items' min-content width, so the variations table's width passed up through its `overflow-x-auto` wrapper, the card and both tracks, and the wrapper never had a bounded width to scroll inside. With long SKUs the right column also overflowed on desktop. The grid and both columns now use `grid-cols-1` (a `minmax(0, 1fr)` track) below `lg`, and the columns are `min-w-0`, so each table scrolls inside its card. Long SKUs, barcodes and other detail values, custom field values and the product name now wrap. Desktop keeps its two columns. Fixes #165. `livewire/products/product-show.blade.php` and the shared `components/custom-field-values/_row.blade.php` changed. The built assets did not change. Covered by `tests/Feature/Livewire/ProductShowNarrowLayoutTest.php` and `tests/browser/product-show-narrow.spec.js`
- **Editing a pinned note left its other copies on the page out of date, and their editors showed the old text.** A pinned note is shown three times on a record page: in the pinned panel, the Activity tab and the Notes tab. Livewire never re-renders a mounted note item when its list re-renders, so after one copy was saved the other two kept the old text. Their form fields were set once, when they mounted, so Edit on another copy offered the old text, and saving it wrote that text back over the newer revision. Edit now always loads the stored note. Saving, pinning or unpinning a note dispatches `note-item-changed.{id}`, and every other copy of that note refreshes from the record. A copy that is being edited keeps the unsaved text and, when the stored text or noted-at time changed, shows a warning that the note changed (a pin or unpin only updates its menu, as saving would not undo it); Cancel shows the latest version. The existing `note-updated`, `note-updated-pin` and `activity-logged` events are unchanged. Fixes #166. `livewire/notes/note-item.blade.php` changed, and there is a new `note_changed_elsewhere` language key. Covered by `tests/Feature/Livewire/NoteItemSiblingRefreshTest.php` and `tests/browser/note-sibling-refresh.spec.js`
- **The address typed for a new organization on a lead or deal was lost.** The Livewire lead and deal forms send the address as `address_line_1`, `address_suburb`, `address_postcode` and so on, but `OrganizationService::createFromRelated()` read only the column names, and it wrote the city to `suburb`, which is not a column. So the new organization got an empty primary address, and its Edit form showed blank fields and the first country. The service now reads the column names first and the form names second, writes `city`, and saves no address when only the prefilled country was given. Fixes #167. Covered by `tests/Feature/Livewire/LeadOrganizationAddressTest.php`
- **Editing a person or organization saved a country-only address.** The edit and create forms add an empty address row with the default country when there is none, and it was saved. `PersonService` and `OrganizationService` now skip blank address rows (`Support\AddressContent::isBlank`). A blank address saved before this release is deleted the next time the record is saved. Fixes #168. Covered by `tests/Feature/Livewire/PersonBlankAddressTest.php`
- **The person and organization pages scrolled sideways on narrow screens.** On a 390px screen both pages were about 533px wide. This is the same cause as #165 (the product page). Below `lg`, the page grid and its two columns had no column template, so each got one implicit `auto` track, which is never narrower than its items' min-content width. The widest item was Mary's activity tab strip: seven labels that do not wrap, about 522px. The strip already scrolls (`overflow-x-auto`), but it never had a bounded width to scroll inside, so it widened the column and every card in it. The related people and related organizations lists had the same bare grid, and Mary's list item does not wrap, so a long related contact name widened its card too. The page grid, both columns and the related contact lists now use `grid-cols-1` (a `minmax(0, 1fr)` track), and the columns are `min-w-0`. The tab strip now scrolls sideways inside the screen. Long names, emails, addresses, LinkedIn URLs and other detail values wrap, and a related contact name wraps next to its remove button. Desktop keeps its two columns. Fixes #169. `livewire/people/person-show.blade.php`, `livewire/organizations/organization-show.blade.php`, `livewire/related-people.blade.php` and `livewire/related-organizations.blade.php` changed. The built assets did not change. Covered by `tests/Feature/Livewire/PersonOrganizationShowNarrowLayoutTest.php` and `tests/browser/person-organization-show-narrow.spec.js`. `tests/browser/activity-badges-narrow.spec.js` no longer hides the tab strip's width, so its page-width check now covers the whole page

## 2.7.7 - 2026-12-11

A bug-fix release. Read the [2.7.7 upgrade notes](docs/upgrading.md#277): the built JS changed, and 26 views changed.

### Changed
- **Version bumped to `2.7.7`.** This is a patch release. It adds no migrations, config keys or dependency changes. It ships a rebuilt `app-*.js` and `manifest.json`

### Fixed
- **The postcode was missing from invoice, quote, order and purchase order PDFs.** The PDF templates read `->postcode`, but `Address` stores the postcode in `code`, so it never printed. The fallback address blocks and the purchase order delivery address also no longer print an empty line when line 1, or the city, state and postcode, are blank. Fixes #160. Covered by `tests/Feature/Pdf/DocumentPdfAddressTest.php`
- **Delete on a file, call, task, note, meeting or lunch threw `showModal is not a function`.** A record shown in both the Activity tab and its own tab rendered two delete dialogs with the same ID, so the named-element global became an `HTMLCollection`. Each item's dialog ID now ends with its Livewire component ID, and is opened with `getElementById`. Fixes #161. Covered by `tests/Feature/Livewire/ActivityItemDialogIdsTest.php` and `tests/browser/file-delete-dialog.spec.js`
- **Console errors after `wire:navigate`.** Navigating away while a Livewire request was in flight let its late response morph into the torn-down page, and Alpine logged `selected is not defined`, `focused is not defined` and `Illegal invocation`. The destination page was not affected. The new `livewire-teardown-guard.js` drops responses for components that `wire:navigate` destroyed, on Livewire 3 and 4. Fixes #162. Covered by `tests/browser/navigate-teardown.spec.js`

## 2.7.6 - 2026-12-07

A bug-fix release with a behaviour change for installs connected to Xero. It also uses Xero's PDF and online link for invoices that are in Xero, and makes the Xero sync faster. Read the [2.7.6 upgrade notes](docs/upgrading.md#276): invoices and purchase orders are no longer saved when Xero rejects them, a new config key lets you opt out, the built CSS changed, and 15 views changed.

### Added
- **Invoices in Xero use Xero's PDF and online link.** For an invoice that is in Xero, preview, download and Send use the PDF Xero renders, and Get link (and the link in the Send email) uses Xero's online invoice link, through the new `Support\XeroInvoiceDocument`. When Xero is not connected, or the call fails, they fall back to the CRM PDF and portal link. The online link is cached, so opening Get link again does not call Xero. Covered by `tests/Feature/Xero/XeroInvoiceDocumentTest.php`

### Changed
- **Version bumped to `2.7.6`.** This is a patch release. It adds no migrations or dependency changes. It adds one config key, `xero.require_push`, and ships a rebuilt `app-*.css` and `manifest.json`
- **Invoices and purchase orders are no longer saved when Xero rejects them.** When Xero is connected, a new invoice or purchase order is sent to Xero as the last step of saving it, and is saved only if Xero accepts it. If Xero rejects it, or cannot be reached, nothing is saved (including a new contact or custom field values entered on the form) and the form shows why. Set `LARAVEL_CRM_XERO_REQUIRE_PUSH=false` to save anyway and show the reason as a warning
- **An organization with no Xero contact now blocks the push.** With Xero connected, an invoice or purchase order for an organization that is not linked to a Xero contact, or with no organization, is refused with a message, before Xero is called. A new organization has no Xero contact until the contact sync links it
- **The Xero "Create Invoices" setting now stops the push when switched off, and purchase orders have their own setting.** The `xero_invoices` toggle used to do nothing; it now gates the invoice push. The new "Create Purchase Orders" toggle (`xero_purchase_orders`) gates the purchase order push. A toggle that was never saved counts as on. An install that saved the Xero settings page with Invoices off stops pushing invoices after this upgrade
- **`ItemCode` is no longer sent for a product that is not linked to a Xero item.** The line goes to Xero as a description line. A variation's code is still sent only when Xero already has an item with that code
- **The Xero sync fetches only what changed.** `laravelcrm:xero` sends `If-Modified-Since` from the start of the last good run, stored in the `xero_contacts_synced_at` and `xero_products_synced_at` settings (less a 5-minute overlap). It fetches contacts a page at a time, and writes a row only when a value differs. The new `--full` option ignores the stored time and fetches everything. The scheduled syncs now use `withoutOverlapping(60)`, `onOneServer()` and `runInBackground()`, and products run 5 minutes after contacts. Covered by `tests/Feature/Xero/XeroSyncCommandTest.php`

### Fixed
- **Xero rejecting an invoice or purchase order showed "Unable to save" for a document that had been saved.** The push ran after the commit, and its `catch (Exception $e)` named an unimported `Services\Exception`, so it never caught. Xero's error escaped after the save, and saving again made a duplicate (INV-2316). The push now runs inside the save transaction through `Support\XeroDocumentPush`, and any failure throws `Exceptions\XeroPushFailed` and rolls the save back. Covered by `tests/Feature/Xero/XeroDocumentPushTest.php`
- **Xero's reason is shown.** The invoice and purchase order forms show Xero's own validation message (for example `Item code 'ADM-179' is not valid.`) next to Save and keep what was entered. Other failures (an outage, an expired token, a network error) show a short message and are reported. `POST /crm/api/v2/invoices` answers with a `422` on `errors.xero`, and the legacy purchase order form redirects back with the error
- **A document Xero accepted is taken back out if the CRM save then fails.** If the save rolls back after Xero accepted the document (for example a custom field fails), the invoice is voided in Xero and the purchase order deleted. If that fails too, it is logged with both numbers and reported, so it can be voided by hand. On Laravel releases without `DB::afterRollBack()`, `Support\TransactionRollback` does the same from the transaction events
- **Invoices and purchase orders sent an item code Xero did not know.** `XeroLineItem::itemCode()` fell back to the CRM product code when the product had no Xero item, and Xero rejects the whole document for an unknown code. Covered by `tests/Feature/Support/XeroLineItemTest.php`
- **A catch that names an unimported class now fails the build.** `tests/Feature/UnimportedCatchTest.php` checks every `catch` under `src/`. The two in `InvoiceService` and `PurchaseOrderService` were the only ones that did not resolve
- **The Xero icon shrank to a dot, or vanished, in index tables.** Tailwind v4 preflight's `img { height: auto; max-width: 100% }` overrode the icon's `height` attribute, so the narrow Xero column squeezed it. The new `<x-crm-xero-icon>` component sizes it with classes and replaces the raw `<img>` in the invoice, purchase order, organization and product views. Covered by `tests/Feature/Livewire/XeroIconTest.php`

## 2.7.5 - 2026-12-05

A bug-fix release. Read the [2.7.5 upgrade notes](docs/upgrading.md#275): two activity views changed, and activity timestamps now display in the CRM timezone and date format.

### Changed
- **Version bumped to `2.7.5`.** This is a patch release. It adds no migrations, config keys, assets or dependency changes

### Fixed
- **Saving a task as Unallocated failed (#158).** The owner and assignee selects send "Unallocated" as the ID `0`. That value was saved as-is, and the `users` foreign key rejected it. `Support\UserOption` now turns `0` (or an empty value) into `null` on every task save path (`TaskService`, `TaskEdit`, `TaskItem`, `TaskRelated`). Any other ID must exist in `users`, so an unknown ID fails validation and does not hit the foreign key. Covered by `tests/Feature/Livewire/TaskUnallocatedTest.php`
- **Activity timestamps ignored the CRM timezone and date format (#159).** The activity feed and the related-record activity timeline printed `created_at` in the app timezone, with the format hard-coded to `m/d/Y h:i A`. They now use the new `CrmTimezone::formatDateTime()`. It converts to the CRM timezone and applies the `date_format`/`time_format` settings. Covered by `tests/Feature/Livewire/ActivityTimestampFormatTest.php`

## 2.7.4 - 2026-12-02

A bug-fix release. Read the [2.7.4 upgrade notes](docs/upgrading.md#274).

### Changed
- **Version bumped to `2.7.4`.** This is a patch release. It adds no migrations, config keys, views, assets or dependency changes

### Fixed
- **The dashboard hung, or threw on PHP 8.5, when the host app uses immutable dates.** If a host app calls `Date::use(CarbonImmutable::class)`, `now()` returns an immutable Carbon. The dashboard chart built its hourly, weekly and monthly labels with `$current->addHour()` and similar calls, and threw away the result. An immutable `$current` never moved forward, so the loop never ended (PHP 8.5 throws a `#[\NoDiscard]` error instead). The loop now reassigns `$current`, so it works with both mutable and immutable dates. Covered by `tests/Feature/Livewire/DashboardDateLabelsTest.php`

## 2.7.3 - 2026-11-30

A bug-fix release. Read the [2.7.3 upgrade notes](docs/upgrading.md#273): the built assets changed, and task due times on an install whose CRM timezone differs from the app timezone now display differently.

### Changed
- **Version bumped to `2.7.3`.** This is a patch release. It adds no migrations, config keys or dependency changes

### Fixed
- **Money inputs never saved (#156).** Mary's `<x-mary-input money />` (for example an organization's annual revenue) calls `new Currency(...)`, but Mary does not bundle that class, so the input threw on load and never sent its value to Livewire. Mary's own `currency.js` is now bundled in `resources/js/app.js`, which ships as a new `app-*.js` build. Covered by `tests/Feature/MoneyInputAssetsTest.php` and `tests/browser/organization-money-input.spec.js`
- **Task due and start times were read in the app timezone (#154).** They are entered with `datetime-local` and stored as wall-clock time in the CRM timezone. `Task` now casts `start_at` and `due_at` with `Casts\CrmLocalDateTime`, which reads them in the CRM timezone (`Support\CrmTimezone`), so "due in 2 hours" and overdue badges are correct. The dashboard's upcoming and overdue tasks compare against the CRM clock. `laravelcrm:reminders` reads its reminder window off the CRM clock too, so task, call, meeting and lunch reminders fire on time. Covered by `tests/Feature/Livewire/TaskTimezoneTest.php`
- **Delivery PDFs dropped the state and postcode, and printed a raw expected date (#151).** All five delivery templates (`deliveries/pdf` and the bold, compact, modern and professional `pdfs/*/delivery`) print city, state and postcode on one line. They read the Address `code` column rather than a `postcode` attribute that does not exist, and skip empty lines. The expected delivery date uses the configured date format. Covered by `tests/Feature/Pdf/DeliveryPdfAddressAndDateTest.php`
- **An order created from a quote started with an empty reference and no addresses (#157).** The order form is now prefilled with the quote's reference and the organization's billing and shipping addresses, preferring the primary one of each type. The order gets its own copies, so the organization's addresses are never changed. Covered by `tests/Feature/Livewire/OrderFromQuoteDefaultsTest.php`
- **A delivery created from an order started with an empty shipping address (#150).** It is now prefilled from the order's shipping address. Covered by `tests/Feature/Livewire/BlankAddressFormTest.php`
- **Organization annual revenue always showed a `$` (#155).** The form prefix and the show page use the CRM currency. An organization with no revenue now opens the edit form with the field empty, rather than `0`, so saving it leaves the revenue `null`. Covered by `tests/Feature/Livewire/OrganizationRevenueCurrencyTest.php`
- **The product index search ignored the product's own SKU (#152).** It matched the name and variation SKUs only. It now matches the base product `code` too, and still respects the owner filter. Covered by `tests/Feature/Livewire/ProductVariationsFormTest.php`
- **The Download sample CSV buttons on the organization, people and user import pages replaced the page with the CSV (#153).** Livewire's `wire:navigate` fetched the file and swapped it in as the page body. The buttons now use `no-wire-navigate`, so the browser downloads the file. Covered by `tests/Feature/ImportSampleCsvLinkTest.php`

## 2.7.2 - 2026-11-28

Read the [2.7.2 upgrade notes](docs/upgrading.md#272) before deploying this security patch.

### Security

- **Email and SMS campaigns now sign click links.** Each signature binds the recipient and destination to the campaign channel. Previously delivered unsigned click links return HTTP 403 after the upgrade. Restart the campaign queue workers when deploying the web update, then open a worker-generated link for each channel through the public HTTPS hostname and confirm it reaches the intended destination.

## 2.7.1 - 2026-11-27

This is a security release. Read the [2.7.1 upgrade notes](docs/upgrading.md#271) and follow [Secure CRM attachment storage before upgrading](docs/upgrading.md#secure-crm-attachment-storage-before-upgrading) before deploying. In particular, set Livewire's temporary upload disk (`temporary_file_upload.disk` in `config/livewire.php`) to a private disk first.

### Security
- **Attachments could be stored on a public disk, and the legacy files component accepted any file type.** The Files tab (`Livewire\Files\FileRelated`) stored uploads on `filesystems.default`, which may be a public disk. The legacy `LiveFiles` component validated only `required`, so any file type was accepted. Both upload paths now go through `Support\AttachmentUpload`, which detects the MIME type from the file contents and checks the filename extension separately (pdf, jpg/jpeg/png/gif/webp, doc/docx, xls/xlsx, csv/tsv/txt and zip). It also limits files to 10 MB and stores them on a private disk (`laravel-crm.attachments.disk`, default `local`). If the write fails, the upload is refused with a validation error and no File row is left pointing at a missing file. Covered by `tests/Feature/Livewire/Files/FileRelatedTest.php` and `tests/Feature/Livewire/Files/LegacyFileUploadTest.php`

### Changed
- **Version bumped to `2.7.1`.** This is a patch release. The new config key below defaults to `local` and reaches existing installs through `mergeConfigFrom`, so nothing needs re-publishing
- **Livewire minimum raised to `^3.8.6|^4.4.8`.** Both versions detect the MIME type from the staged bytes, including on remote disks, which the attachment rules depend on. If Composer has locked an earlier Livewire, include `livewire/livewire` in the update
- **New config key `attachments.disk` (`LARAVEL_CRM_ATTACHMENTS_DISK`).** It names the disk for new CRM attachments. An unset or blank value means `local`. Existing attachments keep downloading from the disk recorded on each row

### Fixed
- **Legacy file uploads wrote their activity to the wrong columns.** `LiveFiles` wrote the upload activity to `causable_*`, columns that do not exist, instead of `causeable_*`. It also read the `show_related_activity` setting as an object when it is a plain value (so did `LiveFile`), and called the Livewire 2 APIs `emit`, `dispatchBrowserEvent` and `notify`, which Livewire 3 removed

## 2.7.0 - 2026-11-16

Read the [2.7.0 upgrade notes](docs/upgrading.md#270) before deploying. Five of the six new migrations change existing rows and cannot be rolled back (three rewrite data, two soft-delete rows), and several published views need re-publishing.

### Changed
- **Version bumped to `2.7.0`.** The last tagged release is 2.6.0. `SystemCheckService::normalisedVersion()`, the `db_version` marker written by `laravelcrm:update`, the update banner in `UpdateController` and the Settings middleware's `crm.settings-seeded.<version>` flag all key off that value. This is a minor release because it adds a configuration key (`board.per_column`), new columns and new features (email campaign audiences, pipeline stage ordering)
- **Document header totals now come from the saved lines.** Quote, order, invoice and purchase-order `create()` / `update()` sum the stored lines' `amount` and `tax_amount` in cents (`Support\DocumentTotals::fromLines()`) instead of storing the totals the form or API posted. A line with quantity 0 no longer leaves its amount in the header. Line amounts are computed in integer cents in one place (`Support\LineAmount`), so the form and the "check amounts" badge agree on half-cent boundaries (333.33 × 2.5 = 833.33). Covered by `tests/Feature/Services/DocumentTotalsFromLinesTest.php`, `tests/Unit/Support/LineAmountTest.php` and `tests/Feature/Livewire/QuoteLineRoundingTest.php`
- **REST API: header `tax` is ignored, invoice line amounts are derived.** A quote, order or invoice's `tax` is the sum of its lines' tax, and an invoice line's `amount` is `unit_price × quantity`. Both are still accepted on the request. See [docs/api.md](docs/api.md)
- **Document saves are atomic.** Quote, order, invoice, delivery and purchase-order services, and the Livewire create/edit forms that create contacts and custom field values alongside them, run in one `DB::transaction`. A failure part-way leaves no half-made document or orphan contact. The Xero push from invoice and purchase-order create runs after commit. Covered by `tests/Feature/Livewire/DocumentSaveAtomicTest.php`
- **The leads, deals and quotes boards are paged.** Each column renders 20 cards (`LARAVEL_CRM_BOARD_PER_COLUMN`) with a **Load more** button. Column headers show the full count and the column's total value, one line per currency. A board with a few thousand records took up to 25 seconds and 49 MB of HTML before. `LeadBoard`, `DealBoard` and `QuoteBoard` now extend `PipelineBoard`; see the upgrade notes if you extend them. The quote and invoice lists and the quote board share one Send drawer per page. Covered by `tests/Feature/Livewire/KanbanBoardPaginationTest.php`, `tests/Feature/Livewire/KanbanBoardHostSubclassTest.php` and `tests/Feature/Livewire/SharedSendDrawerTest.php`
- **Line-item product picker is searchable.** The per-row select that rendered the whole catalogue is replaced by a server-searched picker capped at 20 results, on the quote, order, invoice, purchase-order and deal forms. Covered by `tests/Feature/Livewire/ModelProductsProductSearchTest.php`
- **Activity guest pickers are searched on the server.** Call, meeting and lunch panels loaded every person on each render (20,426 models on one invoice page). They now return up to 20 matches for a typed term, and the record page's activity tabs other than Activity and pinned notes load when opened. Covered by `tests/Feature/Livewire/GuestPickerTest.php`
- **Converting a lead moves it to a Converted, Closed Won or Won stage** when its pipeline has one (`LeadService::markConverted()`)
- **Sending a quote, and the customer accepting or rejecting it, now updates its stage.** Sending moves a Draft quote to Sent once the email has gone. All accept / reject / unaccept / unreject paths go through the new `QuoteStateService`. The portal refuses a response to a quote that is already decided, ordered or expired, and treats the expiry day as still valid. Covered by `tests/Feature/Services/QuoteStateServiceTest.php`
- **Edit forms redirect to the record's show page after saving**, and creating a team lands on the new team
- **Dev dependencies moved to Pest 3/4 and Testbench 10/11.** Composer now blocks every Laravel 10/11 release on security advisories, so `pest-plugin-laravel ^2` no longer resolved. Host apps are unaffected. Browser regression tests run with `npm run test:browser` (Playwright)

### Added
- **Email campaign audiences.** A campaign can target all subscribed contacts, labels, organizations, pipeline stages or specific people, with a live recipient count. New campaigns save as drafts, **Send now** needs a confirmed second save, an empty audience can't be sent, and a draft can be scheduled from edit. A new migration adds `audience_type` (default `all`) and `audience_ids` to `crm_email_campaigns`, so existing campaigns keep targeting all subscribed contacts. Covered by `tests/Feature/Services/EmailCampaignAudienceTest.php` and `tests/Feature/Livewire/EmailCampaignCreateSendTest.php`
- **Part payments on invoices.** The Pay drawer accepts any amount up to the balance, records it in cents, and says how much is still due ("Payment of $100.00 recorded. $120.00 still due."). The invoice show page, the lists and the portal invoice page show the amount paid and balance due (#111, #116), and the lists refresh after a payment (#136). New invoices start with `amount_paid = 0` and `amount_due = total`. Concurrent payments are serialised. Covered by `tests/Feature/Livewire/InvoicePayTest.php`, `tests/Feature/Livewire/InvoiceShowPaymentTest.php` and `tests/Feature/Livewire/InvoiceListPaymentRefreshTest.php`
- **Pipeline stage ordering (#123).** Stages can be reordered by dragging them on the pipeline's settings page (`PipelineStageService`). A reorder that overlaps another user's is refused with a warning rather than applied. Covered by `tests/Feature/Livewire/Settings/PipelineStageOrderingTest.php` and `tests/Feature/Services/PipelineStageServiceTest.php`
- **Pipeline stage create page (#114).** Restored as a v2 Livewire component, with a **Create pipeline stage** button on the stages index. A new stage goes after the pipeline's last one, and the form defaults to the first pipeline (#138)
- **Search by record number and reference.** The quote, order, invoice, purchase-order, lead, deal and delivery lists and the boards find "QU-3002", "3002" or "qu-3002", and match the reference on documents that have one. `%` and `_` are escaped. Covered by `tests/Feature/Livewire/RecordSearchTest.php`
- **Converted leads show a dated Converted badge and a link to the deal**, through the new `Lead::deal()` relation. Covered by `tests/Feature/Livewire/LeadConversionTest.php`
- **Quotes with an order show an "Ordered" badge**, and documents whose source quote or order was deleted show its number with a "deleted" badge instead of a broken link

### Fixed
- **A converted lead could be converted again into a second deal.** The show page, a stale deal form, `DealService::create()` and the API (`422`) all refuse it now. Deleting a lead's last deal clears `converted_at`, so the lead can be converted again
- **Accepted or ordered quotes could still be edited, unaccepted or deleted.** A locked quote's Edit button is disabled with the reason, the edit route redirects to the show page, and `QuoteService::update()` (and the API) refuse it with a `422`. An ordered quote can't be unaccepted or deleted (API `403`). Covered by `tests/Feature/Livewire/QuoteLockTest.php` and `tests/Feature/Livewire/QuoteDeleteTest.php`
- **Orders with invoices, deliveries or purchase orders could be deleted (#102).** `OrderPolicy::delete` now refuses with the reason (API `403`). Deleting a person or organization warns which records still link to it, and those records show "Name (deleted)". Covered by `tests/Feature/Livewire/OrderDeleteTest.php` and `tests/Feature/Livewire/ContactDeleteWarningTest.php`
- **Paid invoices could be repriced.** Once a payment is recorded, an edit that would change the subtotal or tax is refused in the form, the API (`422`) and the legacy controller. Lines re-sent unchanged keep their saved amount. Covered by `tests/Feature/Livewire/InvoiceEditPaidTest.php`
- **A follow-up invoice from a part-invoiced order billed the whole order line again.** It is now priced from the quantity still outstanding, skips lines already invoiced in full, and the final invoice for a line bills the exact remainder, so 1.25 + 1.25 of 833.33 comes to 833.33 rather than 833.32. Covered by `tests/Feature/Services/InvoiceOrderLineRemainderTest.php`
- **A part payment was always refused.** The Pay drawer validated the amount against a `NULL` balance and subtracted `amount_paid` twice. Reopening the drawer after a part payment also showed an empty amount
- **New invoices and purchase orders showed "Sent" before they were sent**, and sending them never set `sent`. Covered by `tests/Feature/Livewire/DocumentSentBadgeTest.php`
- **An invalid recipient address in the quote, invoice or PO Send drawer was a 500.** Addresses are validated (comma or semicolon separated) before the PDF is rendered, and a mail transport failure shows an error toast and keeps the drawer open. Covered by `tests/Feature/Livewire/SendEmailValidationTest.php`
- **The quote email subject and body printed a blank reference** ("Quote  from …"). They use the quote number
- **Purchase order "Deliver" with no address was a 500.** A delivery address is required and must be one offered. The form defaults to Pickup when the team has no delivery address (#124), and only offers addresses with a line 1 or city (#115). Covered by `tests/Feature/Livewire/PurchaseOrderDeliveryDefaultsTest.php`
- **Orders and deliveries saved a country-only address (#115).** A blank address is no longer saved, and blanking one on edit removes it. Covered by `tests/Feature/Livewire/BlankAddressFormTest.php`
- **Delivery line quantities were not saved on edit (#135)**, and can no longer exceed what is left on the order line. Covered by `tests/Feature/Services/DeliveryServiceTest.php`
- **Line-item edits made just before Save could be lost (#134, #142, #146, #147).** Save sends the current rows with the request. A variation picked just before Save is priced as that variation, a price typed alongside a variation pick is kept, and quantities typed while a custom-field update is pending are no longer reverted. Covered by `tests/Feature/Livewire/ModelProductsSubmitTest.php`, `tests/Feature/Livewire/QuoteEditCustomFieldProductsTest.php` and `tests/browser/model-products-submit.spec.js`
- **Deals created without products showed an empty products section (#139)**, and a blank product row was saved as a deal line. Covered by `tests/Feature/Livewire/DealProductsTest.php`
- **Invalid email addresses and phone numbers were accepted** on person, organization, lead, deal, quote and order forms (`ContactEmail`, `PhoneNumber` rules). The API rejects badly formed values on those endpoints, which it does not store. Existing values are unchanged. Covered by `tests/Feature/Livewire/ContactValidationTest.php` and `tests/Feature/Rules/ContactDetailRulesTest.php`
- **People created from a lead, deal, quote or order saved their email with no type (#144)**, which then blocked unrelated edits on the person form. The type defaults to work. Covered by `tests/Feature/Livewire/LeadContactEmailTypeTest.php`
- **End dates earlier than start dates were accepted (#106)** for invoice due dates, quote expiry and PO delivery dates, in the forms, the API (`422`) and the legacy requests. Covered by `tests/Feature/Livewire/DocumentDateOrderTest.php`
- **Tax rates accepted text and negative values (#104)**, and a 0% default tax rate was dropped. Rates must be 0–100. A tax rate that products still use can't be deleted (#103). Covered by `tests/Feature/Livewire/Settings/TaxRateValidationTest.php` and `tests/Feature/Livewire/Settings/TaxRateDeleteTest.php`
- **Deleting a custom field broke creating records of a linked model (#100).** `FieldObserver` removes the field's links and values, and a migration cleans up those already left behind. Custom field defaults are initialised before binding, and grouped mode no longer renders a field twice (#113). Covered by `tests/Feature/CustomFieldDeletionTest.php` and `tests/Feature/Livewire/CustomFieldDefaultsTest.php`
- **Board fixes.** The filter drawer's Reset button was a 500 on the lead, deal and quote boards. Card menus were cut off by the board and could be restored stuck open by Back / Forward. A card could be moved to a stage outside the board's pipeline. Board search found no contacts with encryption on. The team list's Owner filter queried a missing column. Covered by `tests/Feature/Livewire/FilterDrawerContractTest.php` and `tests/Feature/Livewire/BoardCardMenuTest.php`
- **Table sorts on display-only columns errored**, and an unsupported sort in the URL reached `orderBy()`. Lists sort only on real columns (`SortsTable`)
- **The generated lead, deal and quote title overwrote a title typed by hand** when the contact name changed
- **Activity forms accepted a finish time before the start time.** Covered by `tests/Feature/Livewire/QaRegressionTest.php`
- **Deliveries showed a blank reference and contact.** They read both from the order. Covered by `tests/Feature/Livewire/DeliveryDisplayTest.php`
- **The monitor form's scheme selector and URL field disagreed (#143).** The URL is now built from the selected scheme plus the hostname, a pasted full `http(s)://` URL moves its scheme into the selector, and the unsupported TCP option is gone. Covered by `tests/Feature/Livewire/MonitorUrlSchemeTest.php`
- **The Xero integrations page threw a jQuery error (#145)** and showed no organization name when connected. Covered by `tests/Feature/Livewire/XeroConnectTest.php`
- **The product categories page failed on any re-render (#126)**, and person and other show pages raised `ucfirst(null)` deprecations (#125). The person birthday uses the `date_format` setting. Covered by `tests/Feature/Livewire/Settings/ProductCategoryIndexTest.php` and `tests/Feature/Livewire/PersonShowNullAttributesTest.php`
- **Twelve toast messages showed raw lang keys (#112).** `tests/Feature/LangKeysExistTest.php` now fails on any lang key used in `src/` or views that is missing from `en`
- **Invoice overpayment and a missing pipeline on a stage showed raw validation messages (#127)**
- **The legacy Send Quote / Invoice / Purchase Order components wrote PDFs to `storage/app/private` on Laravel 11+** instead of `storage/app`
- **The update check in `UpdateController` had no timeout.** It has one now. The version-check client is resolved from a container binding, so the test suite no longer calls `api.laravelcrm.com`. Covered by `tests/Feature/Middleware/VersionCheckClientTest.php`
- **The invoice list search crashed** on a missing trait. Covered by `tests/Feature/Livewire/InvoiceSearchTest.php`
- **Seeded campaign templates left placeholder braces in the preview (#137).** The editor and both renderers use `{first_name}`, but `laravelcrm:sample-data` wrote `{{first_name}}`, so the preview showed "Hello {Jane},". The seeder now writes `{key}`, and placeholders that never existed (`{{product_name}}`, `{{discount}}`, `{{order_id}}`) are replaced with plain copy. The email and SMS renderers also accept `{{key}}` and replace it whole, so records already seeded that way render correctly without a data change. The unsupported placeholders in existing demo data still show literally until you run `php artisan laravelcrm:sample-data --fresh`. Covered by `tests/Feature/Mail/CampaignPlaceholderRenderingTest.php` and `tests/Feature/Seeders/SampleDataSeederTest.php`
- **Email campaign subjects were sent with their placeholders unreplaced.** `EmailCampaignMessage::build()` now substitutes the subject. Like the preview text, it is not HTML-escaped. This also fixes preview text being escaped twice
- **The email campaign and template preview showed no subject and did not substitute the preview text.** The preview drawer now shows the subject, filled in with the sample recipient

### Security
- **Stored XSS in notes, task descriptions and PDF free text.** Note content and task descriptions were echoed unescaped, so a note containing `<img src=x onerror=…>` ran script for every user who opened the record. The PDF templates (also rendered on the public portal) did the same with description, terms, delivery instructions, contact details and payment instructions. All are now escaped with line breaks kept. Covered by `tests/Feature/StoredMarkupEscapedTest.php`

### Removed
- **The v1 pipeline and pipeline stage create/store routes (#107).** They rendered views v2 never shipped and returned a 500. `/crm/pipelines/create` is now a 404, along with the `StorePipelineRequest` / `StorePipelineStageRequest` classes. The pipeline stage create page is back as a v2 component (see Added)

## 2.6.0 - 2026-10-29

### Changed
- **Version bumped to `2.6.0`.** The last tagged release is 2.5.0. `SystemCheckService::normalisedVersion()`, the `db_version` marker written by `laravelcrm:update`, the update banner in `UpdateController` and the Settings middleware's `crm.settings-seeded.<version>` flag all key off that value. This is a minor release because it adds configuration keys. It also includes the v1 → v2 upgrade fixes that were prepared on `develop` as 2.5.1. That version was never tagged, so it is not listed separately

### Added
- **Order form options (`laravel-crm.orders.form`).** `description`, `labels` and `custom_fields` set to `false` hide the description textarea, the labels picker and both custom field blocks. `unallocated_owner` set to `false` removes "Unallocated" from the owner select (`usersOptions()` takes a new `$unallocated` parameter), presets an order with no owner to the signed-in user, and makes the owner required. `addresses` lists the address tabs to show and save by type name (`['billing', 'shipping']`). With one listed it is shown without the tab switcher. Every key defaults to the full form. Hidden fields are skipped by validation and save, never cleared: an existing description, labels, custom field values and an address of an unlisted type survive an edit. An order created from a quote still copies the quote's description when the field is hidden. `OrderService::create()` / `update()` take the options as an optional `FormOptions` argument, so the API and the legacy controller save as before. The address tabs moved into `livewire/orders/partials/order-address-fields.blade.php`. The keys are read through `Support\FormOptions`, keyed by document type, so quotes, invoices and purchase orders can take the same `form` shape later. Covered by `tests/Feature/Livewire/OrderFormOptionsTest.php`
- **Delivery options (`laravel-crm.deliveries`).** `delivered_on` set to `false` removes "Delivered on" from the delivery form, show page, index and related index, and a save no longer writes the column, so a stored date survives an edit. No PDF template printed it. `delivery_expected_label` names the `laravel-crm::lang` key that labels `delivery_expected` on the form, show page, both index headers and the delivery PDFs. An unknown key falls back to `delivery_expected`, and at the default the PDFs keep their existing "Delivery date" heading. `delivery_expected` and `delivery_date` were added to the `en_au` and `en_gb` lang files. Covered by `tests/Feature/Livewire/DeliveryOptionsTest.php`
- **`route_domain` (`LARAVEL_CRM_ROUTE_DOMAIN`).** A fixed host for the CRM, login and API route groups, which wins over `route_subdomain` and is now the recommended setting for subdomain installs. With `route_prefix` empty, new global middleware (`RedirectToRouteDomain`) redirects `GET` / `HEAD` on the bare domain and `www.` to the same path and query on `route_domain`, including URLs that match no CRM route. It never redirects other methods, `/api/*` or the domain-less `/p` routes (portal, chat embed, tracking), whose signed URLs would stop validating. Covered by `tests/Feature/Routing/RouteDomainTest.php`

### Fixed
- **Subdomain installs on a two-label host landed on a 404 after login.** `routeConfiguration()` and `authRouteConfiguration()` guessed the domain from `request()->getHost()` and bound none on a host like `example.com`, so the login page rendered on the bare domain while `RouteSubdomain` 404'd every CRM page behind it. `RouteSubdomain` now redirects `GET` / `HEAD` on a two-label host to `{route_subdomain}.{host}` and 404s other methods. It also runs on the login routes, and before `Authenticate`, so a guest's session starts on the subdomain. Covered by `tests/Feature/Routing/RouteSubdomainTest.php`
- **Route registration depended on the booting host.** Under `php artisan route:cache` and in queue workers there is no real request, so subdomain routes and generated URLs followed the CLI environment. With `route_domain` set they no longer read the request at all
- **Drag-and-drop ordering of product lines was restored** on the quote, order, invoice and purchase-order forms, and purchase-order PDFs print their lines in that order. Covered by `tests/Feature/Livewire/ModelProductsOrderingTest.php`
- **Product line comments were not saved on Livewire 4.** The comments input on the quote, order, invoice and purchase-order line items used `wire:model.blur`. On Livewire 4 that only updates the browser copy, so the comment never reached the parent form's save. It is now `wire:model.live.debounce.500ms`. Lines carried over from a quote or order keep their read-only comment. Covered by `tests/Feature/Livewire/ModelProductsCommentsTest.php`
- **Line comments on the quote, order, invoice and purchase-order show pages read as a separate line.** They were printed in a table row of their own under the product. They are now printed inside the product's cell, as on the PDFs
- **Updating an invoice changed the tax on its existing lines.** `InvoiceService::update()` looked up the tax rate with the invoice line's own id instead of the product id. An existing line then took its tax from whichever product had that id, or got no tax when there was none. New lines were not affected. Covered by `tests/Feature/Services/InvoiceServiceTest.php`
- **The chat show page crashed when the lead a conversation was converted to had been deleted.** The page and the chat index checked `lead_id` and then built a link to a lead that no longer existed. They now check the lead itself, so the page renders without the lead link, and the conversation can be converted again. Covered by `tests/Feature/Livewire/ChatDeletedLeadTest.php`
- **A user could not be deleted once they had a personal setting, had created a CRM record or had a team seat.** The CRM tables reference users with foreign keys that have no `ON DELETE` action, so the delete failed with an integrity violation. `UserObserver::deleting()` now calls the new `Support\UserReferences::release()`. It deletes the user's personal `crm_settings` rows and `crm_team_user` rows, and sets every nullable CRM foreign key to that user (`user_owner_id`, `user_assigned_id`, `user_created_id` and the other audit columns) to `NULL`, so records the user owned become unallocated. It reads the foreign keys from the live schema. A required reference, such as the user owning a team, still blocks the delete, and in that case nothing is changed. A soft delete leaves the references in place. The CRM's delete actions now use `deleteOrFail()`. Covered by `tests/Feature/Observers/UserDeletionTest.php`
- **`laravelcrm:v2` left v1 class names in ten columns.** It rewrote `Organisation` → `Organization` and `Client` → `Customer` only in the emails, phones, addresses, field values, notes, contacts, files and customers morphs. Labels, tasks, calls, meetings and lunches on an organization, activity timeline entries (`timelineable_type`, `recordable_type`, `causeable_type`), custom-field model assignments (`crm_field_models.model`) and the v1 `audits.auditable_type` still pointed at classes that no longer exist, so those records disappeared from organization pages. The rewrite now covers every column that stores a CRM class name. It matches exactly, so `Person` rows are untouched, and it leaves `audits.old_values` / `new_values` alone. Hosts that already ran 2.5.0's `laravelcrm:v2` can re-run `php artisan laravelcrm:v2 --force` on 2.6.0 to repair them (see [docs/upgrading.md](docs/upgrading.md))
- **`laravelcrm:v2` aborted with a duplicate column on v1 hosts.** v2 republishes seven v1 migrations under new names, and the nested `migrate` ran them again. `add_extra_fields_to_laravel_crm_organizations_table` has no guards, so it failed on `vat_number`. The stub now adds and drops only the columns it needs to, and `laravelcrm:update` re-publishes it over your copy. `laravelcrm:v2` also marks the v2 name of each renamed v1 migration as run, in the v1 row's batch, and keeps the v1 row. `add_client_to_laravel_crm_deals_table` is deliberately not reconciled: from 0.19.0 that v1 stub added `url` columns instead of `client_id`, so its guarded v2 counterpart runs and adds `customer_id` where it is missing
- **Running `migrate` before `laravelcrm:v2` stranded the v1 data.** It created empty `crm_organizations`, `crm_organization_types` and `crm_customers` tables and NULL `customer_id` columns next to the v1 ones, and the renames then skipped them. `migrate` and `laravelcrm:update` now refuse to start while a v1 table exists, and tell you to run `laravelcrm:v2` first (`GuardCrmV2Upgrade`; `migrate:status` and the commands `laravelcrm:v2` runs itself are not affected). `laravelcrm:v2` checks for stranded v2 tables and columns before it changes anything. Empty ones are dropped, and v2 data next to v1 data stops the upgrade with both row counts and "Nothing has been changed"
- **`laravelcrm:v2` reported success when it had failed.** It ignored the exit code of the nested `laravelcrm:update` and printed "Laravel CRM is now updated to version 2." over a failed migration. **Exit codes change:** it now exits `1` when `laravelcrm:update` fails, when you decline the backup prompt (previously `0`), and when it runs non-interactively without `--force`. The new `--force` option skips the prompt and passes `--force` on to `laravelcrm:update`, for deploy scripts. Re-running it after a failure is safe
- The four `laravelcrm:v2` fixes above are covered by `tests/Upgrade/V1ToV2UpgradeTest.php`, which now runs against a realistic v1 database (`tests/Stubs/V1Schema.php`), so the nested `laravelcrm:update` has to succeed for real

## 2.5.0 - 2026-10-23

### Changed
- **Version bumped to `2.5.0`.** `config/package.php` still read `2.4.7`. `SystemCheckService::normalisedVersion()`, the `db_version` marker written by `laravelcrm:update`, the update banner in `UpdateController` and the Settings middleware's `crm.settings-seeded.<version>` flag all key off that value. Without the bump, the update banner and the "database is behind the code" check would compare this release against the previous one's number, and a deploy would not re-arm the seeding pass. This is a minor release rather than a patch because it adds a feature (product variations) and a new API sub-resource

### Added
- **Product variations.** A product can now have named variations (for example "Small" or "Gold / 18in"). Each variation has its own SKU, barcode, price and active flag, and you can pick one on deal, quote, order, invoice and purchase-order lines. The `crm_product_variations` table, `crm_product_prices.product_variation_id` and the `product_variation_id` line columns were already in the schema, but no code read or wrote them. A product with no variations behaves exactly as before
  - **Product form.** A new Variations card adds, edits, reorders, deactivates and removes variations. Each variation has one price, in the product's currency, and a variation without a price sells at the product price. Removing a variation soft-deletes it, so lines that use it keep their label. The product show page lists the variations, and searching the products index by a variation SKU finds the parent product
  - **Line items.** Choosing a variation is optional. Once a product with active variations is chosen, a variation select appears next to it. Picking a variation prices the line from the variation's price in the document currency, or from the product price if the variation has none in that currency (`Product::unitPriceFor()`). Changing the product clears the variation. The services only store a variation that belongs to that line's product in the current team (`ResolvesProductVariation`)
  - **Conversions carry the variation.** Deal → quote, quote → order, order → invoice and order → purchase order keep it, even if it has since been deleted. Delivery lines show the variation of the order line they deliver
  - **Show pages, PDFs, emails and the portal** print `Product — Variation` (`displayName()` on the line models). All five PDF styles are covered, and the emailed and portal documents reuse those PDF views. The quote, order, invoice, purchase-order and delivery show pages also print the variation's SKU when it has one, and the product SKU otherwise (`displayCode()`)
  - **Xero.** Invoice and purchase-order lines send the variation name in `Description`. They send the variation's SKU as `ItemCode` only when a synced Xero item already has that code; otherwise they send the parent product's item code as before. Variations are never created as Xero items (`src/Support/XeroLineItem.php`)
  - **REST API.** Product responses include `variations`, and the new `products/{product}/variations` sub-resource lets you create, read, update and delete them. It is authorised against the parent product, so it needs no new permissions. Quote, order and invoice `line_items` accept `product_variation_id`, and the API returns 422 for a variation that belongs to another product or team. See [docs/api.md](docs/api.md)
  - Two `database/updates` migrations add the variation `code`, `barcode`, `order`, `active` and `user_*_id` columns, plus the purchase-order line columns listed under Fixed. Both are idempotent. New `ProductVariationObserver` sets `external_id` and the `user_*_id` columns
  - Covered by `tests/Feature/Models/ProductVariationTest.php`, `tests/Feature/Livewire/ProductVariationsFormTest.php`, `tests/Feature/Livewire/ModelProductsVariationTest.php`, `tests/Feature/Livewire/DealProductVariationTest.php`, `tests/Feature/Services/ProductVariationConversionTest.php`, `tests/Feature/Pdf/LineItemVariationNameTest.php`, `tests/Feature/Support/XeroLineItemTest.php`, `tests/Feature/Api/V2/ProductVariationApiTest.php` and `tests/Feature/ProductVariationMigrationsTest.php`

### Fixed
- **A contact person and an organization saved together were never linked to each other (#94).** Saving a lead, deal, quote, order, invoice or purchase order with both a contact person and an organization now links them as related contacts, so each one lists the other on its show page. This applies whether the person and organization are new or picked from the autocomplete. A link that already exists is not duplicated, and changing the person or organization on a record keeps the old link (`PersonService::linkToOrganization()`). Covered by `tests/Feature/Livewire/PersonOrganizationLinkTest.php`
- **Saving a purchase order with lines failed on a real database.** `PurchaseOrderService::create()` writes `comments` and `order_product_id` to `crm_purchase_order_lines`, but no migration had added either column. The test schema had `comments` but no test saved a purchase order with lines, so the suite passed. A new `database/updates` migration adds both
- **Edits to purchase-order lines were silently lost.** `PurchaseOrderService::update()` read `$request->purchaseOrderLines`, which the form never sends. It now reads `products`, using the same row keys as `create()`. It updates matched lines, adds new ones and removes lines that are no longer submitted. It also only matches lines that belong to the purchase order being edited. A dynamic product typed into the purchase-order form is named after the typed text again (`addProduct()` read keys the form does not send)
- **A restored product, lunch or file still showed who deleted it.** `ProductObserver::restored()`, `LunchObserver::restored()` and `FileObserver::restored()` wrote the restoring user into `user_deleted_id` instead of `user_restored_id`. They now clear `user_deleted_id` and set `user_restored_id`, as the other observers do. Covered by `tests/Feature/Models/ProductTest.php` and `tests/Feature/Observers/RestoredUserColumnsTest.php`
- **Creating a quote from a deal dropped the deal's products.** The quote form now starts with the deal's lines (product, variation, quantity and price), and they stay editable
- **Variation prices could be read back as the product price.** `Product::getDefaultPrice()`, the API product payload and the Xero product sync all read the first matching row in `crm_product_prices`, and that table holds variation prices too. `Product::productPrices()` now returns product-level rows only. `ProductPrice::scopeDefault()` also excludes variation prices, and it compared the currency against a `Setting` model instead of its value

### Removed
- **Leftover v1 `/customers` routes removed.** Customers were dropped from the v2 UI, but the `laravel-crm.customers.*` route group and `CustomerController` were still registered. Opening `/crm/customers` called the v1 `sortable()` query macro and failed with `Call to undefined method Illuminate\Database\Eloquent\Builder::sortable()` ([#93](https://github.com/venturedrake/laravel-crm/issues/93)). The routes, `CustomerController`, the empty `customers/index` view and the unused `StoreClientRequest` / `UpdateClientRequest` classes are gone. The `Customer` model, observer and policy stay, because the V1→V2 upgrade still migrates the `customers` table and leads, deals, quotes and orders still carry `customer_id`. Use People and Organizations instead. Covered by `tests/Feature/CustomersRoutesRemovedTest.php`
- **Product Attributes settings page removed.** It was an unfinished v1 stub (no table, no views), so every route errored with `Table 'product_attributes' doesn't exist` ([#53](https://github.com/venturedrake/laravel-crm/issues/53)). The `laravel-crm.product-attributes.*` routes, `ProductAttributeController`, the `ProductAttribute` model, `ProductAttributePolicy`, the empty index view, both Settings nav entries and the unused `product_attribute*` lang keys are gone. Use custom fields attached to Products for product details (material, brand, warranty and so on). Product variations are separate and unaffected by this removal (see Product variations under Added)
- **The four `crm product attributes` permissions.** The seeder no longer creates them. Existing installs still had them, and the role form lists every permission, so they showed up as checkboxes that granted nothing. A new `database/updates` migration deletes them along with their `role_has_permissions` / `model_has_permissions` rows and clears Spatie's permission cache. It runs from a plain `php artisan migrate` or `laravelcrm:update`. Its `down()` recreates the permissions but not the roles that held them. Covered by `tests/Feature/ProductAttributesRemovedTest.php`

## 2.4.7 - 2026-10-04

### Changed
- **Version bumped to `2.4.7`.** `config/package.php` still read `2.4.6`. `SystemCheckService::normalisedVersion()`, the `db_version` marker written by `laravelcrm:update`, the update banner in `UpdateController` and the Settings middleware's `crm.settings-seeded.<version>` flag all key off that value. Without the bump, the update banner and the "database is behind the code" check would compare this release against the previous one's number, and a deploy would not re-arm the seeding pass

### Fixed
- **Editing a linked person or organization name kept the old link.** After you picked "Paul Clark" from the autocomplete and then changed the name to "Paul", the form stayed linked to Paul Clark. The "New" badge stayed hidden, and saving attached the existing Paul Clark instead of creating "Paul". The `HasPersonSuggest` and `HasOrganizationSuggest` traits now clear `person_id` / `organization_id` once the trimmed name no longer matches the linked record. They use Livewire's trait-scoped `updatedHasPersonSuggest()` / `updatedHasOrganizationSuggest()` hooks, so they still fire on forms that define their own `updatedPersonName()` / `updatedOrganizationName()`. The comparison uses the decrypted model name, so it works with `encrypt_db_fields` on. Covered by `tests/Feature/Livewire/ContactSuggestSearchTest.php`

## 2.4.6 - 2026-10-04

### Changed
- **Version bumped to `2.4.6`.** `config/package.php` still read `2.4.5`. `SystemCheckService::normalisedVersion()`, the `db_version` marker written by `laravelcrm:update`, the update banner in `UpdateController` and the Settings middleware's `crm.settings-seeded.<version>` flag all key off that value. Without the bump, the update banner and the "database is behind the code" check would compare this release against the previous one's number, and a deploy would not re-arm the seeding pass

### Fixed
- **Picking a suggestion from a person or organization autocomplete did nothing.** The input had `wire:blur="hidePeople"` / `wire:blur="hideOrganizations"`. Clicking a suggestion blurred the input first, so the round trip removed the dropdown before the click on the item registered, and the person or organization was never linked. Alpine now controls the dropdown: it opens on focus and input and closes on `@click.outside`, Esc and Tab. The input has `autocomplete="off"`, so the browser's own suggestion list no longer covers it. Thanks [@opwatchlabs](https://github.com/opwatchlabs) ([#97](https://github.com/venturedrake/laravel-crm/pull/97))
  - #97 fixed the **Related organizations** and **Related people** cards. This release applies the same pattern to the person and organization autocompletes on the **lead, deal, quote, order, invoice and purchase-order** forms, which had the same race
  - Fixes a `w-cloak` typo in `related-organizations.blade.php`, which made the attribute a no-op. It is now `x-cloak`, matching the people card
  - `hidePeople()` and `hideOrganizations()` stay on the traits. The package views no longer call them, but published copies of the old blades still do
- **Saving a team removed all of its members.** `TeamEdit::mount()` loaded the current members into `$team_users`, but the checkboxes and `save()` read `$teamUsers`. The form opened with nothing checked, and saving synced an empty list. Members now load into `$teamUsers`, and the unused `$team_users` property is removed. Thanks [@tixastronauta](https://github.com/tixastronauta) ([#92](https://github.com/venturedrake/laravel-crm/pull/92))
- **The user create/edit form printed a stray `>`** after the card, from a leftover character after `</x-mary-card>`. Thanks [@tixastronauta](https://github.com/tixastronauta) ([#91](https://github.com/venturedrake/laravel-crm/pull/91))
- **The organization and person autocompletes found nothing when `encrypt_db_fields` was on.** `searchOrganizations()` and `searchPeople()` ran `LIKE` and `ORDER BY` against the encrypted columns, so they compared the search term with ciphertext. With encryption on, both now match and sort on decrypted values through `SearchesEncryptableContacts`, the same trait the index searches already use. With encryption off, the SQL path is unchanged. Covered by `tests/Feature/Livewire/ContactSuggestSearchTest.php`
- **The Send quote, invoice and purchase-order subjects ended in a dangling "for".** The subject templates always printed `for {{ organization->name }}`, so a document with no organization got "…from Acme for" (or "for." on quotes). They now fall back to the person's name, and drop the clause when there is neither. Covered by `tests/Feature/Mail/SendSubjectTemplateTest.php`
- **`<!--[if BLOCK]><![endif]-->` appeared as literal text in the Send invoice message.** Livewire wraps every Blade `@if` in morph-marker comments. The send templates are rendered into the subject and message fields as plain text, so the markers ended up in the email. The `@if` in `send-invoice/message.blade.php` is now an inline expression, and the send templates contain no Blade conditionals

## 2.4.5 - 2026-09-23

### Changed
- **Version bumped to `2.4.5`.** `config/package.php` still read `2.4.4`, which `SystemCheckService::normalisedVersion()`, the `db_version` marker written by `laravelcrm:update`, the update banner in `UpdateController` and the Settings middleware's `crm.settings-seeded.<version>` flag all key off — so the update banner and the "database is behind the code" check would both have compared this release against the previous one's number, and the seeding pass would never have been re-armed on deploy
- **Existing installs that use the Xero integration have to require `dcblogdev/laravel-xero` themselves.** It moved out of this package's `require`, so nothing pulls it in for you any more: upgrading to this release removes it unless your own `composer.json` asks for it, and a production `composer install --no-dev` will not bring it back from this package's `require-dev` either. The integration then goes quiet rather than erroring — connected or not, `XeroIntegration::installed()` is false, so the `XeroToken` observer is never registered, `XeroTenant` drops out of the web stack, `Product`/`Invoice`/`PurchaseOrder` sync no-ops and `laravelcrm:xero` exits with the install instruction. **There is no banner and no failed job**; the sign on screen is the settings page replacing "Connect to Xero" with an alert naming the missing package. Stored tokens and `crm_xero_*` rows are untouched, so `composer require dcblogdev/laravel-xero` restores the connection with nothing to re-authorise. See [docs/upgrading.md](docs/upgrading.md#245) for the deploy-order detail

### Fixed
- **The package can be installed again on Guzzle 8.** `composer require venturedrake/laravel-crm` failed outright in any app that had resolved `guzzlehttp/guzzle` 8 — which includes a stock Laravel 13.32+ app, since `laravel/framework` moved to `^7.8.2 || ^8.0` at that version. Composer reported the clash against this package's own `guzzlehttp/guzzle ^6.0|^7.0` first, so it read as a one-line bump, but widening that constraint alone did not fix it: the binding cap came in transitively from `dcblogdev/laravel-xero`, which pins `guzzlehttp/guzzle` to `^7.9.3` at most in **every version it has ever published**. There is no upstream release of that package compatible with Guzzle 8
  - **`dcblogdev/laravel-xero` is now optional** — `suggest` plus `require-dev` rather than `require`. Apps that use the Xero integration install it explicitly with `composer require dcblogdev/laravel-xero` and keep the behaviour they have today (at the cost of staying on Guzzle 7); everyone else is no longer held back by an integration they never enabled
  - New `src/Support/XeroIntegration.php` gates every entry point into the integration. `Dcblogdev\*` classes may now be absent at runtime, and while a `use` statement never autoloads, any *reference* to a missing class is fatal — so the `XeroToken` observer registration, the `XeroTenant` middleware, the `connect`/`disconnect` routes, `Product`/`Invoice`/`PurchaseOrder` service sync, the `laravelcrm:xero` command and the v1 invoice/purchase-order field partials all check `XeroIntegration::installed()` / `::connected()` first
  - The Xero routes stay registered when the package is absent, because the integrations tab strip and the app layout build links to `laravel-crm.integrations.xero` by name and would otherwise throw `RouteNotFoundException` on every page carrying the settings menu. They redirect back to the settings screen, which now explains what to install instead of offering a dead "Connect to Xero" button. `laravelcrm:xero` exits with the same instruction rather than a fatal error
  - Covered by `tests/Feature/Support/XeroIntegrationTest.php`, which resolves each file's `use Dcblogdev\...;` imports — plain, aliased or grouped — to their local aliases and fails the build on any file under `src/` or `resources/` that reaches one of those classes without gating on `XeroIntegration`. Matching the literal string `Dcblogdev` is not enough, since every PHP caller writes `Xero::isConnected()`, which carries none of it; neither is per-line comment handling, since a gate named only in a docblock is not a gate. Comments are stripped once with PHP's tokenizer and both halves of the check run against that, and the scanner is itself pinned against fixtures for every property it claims. Plus `tests/Feature/Livewire/XeroConnectNotInstalledTest.php`
- **`guzzlehttp/guzzle` now allows `^8.0`** alongside `^6.0|^7.0`

## 2.4.4 - 2026-09-11

### Changed
- **Version bumped to `2.4.4`.** `config/package.php` still read `2.4.3`, which `SystemCheckService::normalisedVersion()`, the `db_version` marker and the Settings middleware's `crm.settings-seeded.<version>` flag all key off — so the update banner and the "database is behind the code" check would both have compared this release against the previous one's number, and the seeding pass would never have been re-armed on deploy
- **The Owner filter searches server-side instead of rendering every user.** It handed `User::orderBy('name')->get()` straight to `<x-mary-choices>`, which json_encodes every option into an Alpine `x-data` block and renders a `<div>` per option — and Livewire then serialises and checksums that payload on every round trip. On an install with ~11,500 users a 25-row people page weighed **31.7 MB** and spent six seconds in render, and every keystroke, filter toggle and page change paid it again. Rendering `PersonIndex` against 3,000 users goes from **7,813,797 bytes to 94,868**. New `src/Livewire/Traits/HasUserOwnerFilter.php` replaces the 15 copy-pasted `users()` methods with one `#[Computed]` source capped at 20 rows and searched server-side; selected owners are merged back into that collection because MaryUI resolves a chip's label out of the same options it was handed, so an owner that falls out of the matches would otherwise render as a blank badge. Covered by `tests/Feature/Livewire/OwnerFilterSearchTest.php`
  - **`allow-all` ("Select all") is gone from the Owner filter** on all 15 screens. MaryUI throws when `allow-all` is combined with `searchable`, and selecting all would only ever have covered the rendered page of options anyway. `clearable` takes its place. **This is a visible change** to the filter drawer on the 12 index pages and the 3 boards
  - `Label`, `LeadSource` and `Role` filter options are narrowed to the `id` and `name` columns the list items actually render

### Fixed
- **Selecting an owner on nine screens threw an ambiguous-column `QueryException`.** `DealIndex`, `DealBoard`, `LeadIndex`, `LeadBoard`, `QuoteIndex`, `QuoteBoard`, `OrderIndex`, `InvoiceIndex` and `PurchaseOrderIndex` all left-join `crm_people` / `crm_organizations`, both of which carry their own `user_owner_id`, so the filter's unqualified column was ambiguous — a hard 500 on applying the filter, not merely a slow render. The column is now table-qualified

## 2.4.3 - 2026-09-11

### Changed
- **Version bumped to `2.4.3`.** `config/package.php` still read `2.4.2`, which both `SystemCheckService::normalisedVersion()` and the `db_version` marker key off — so the update banner and the "database is behind the code" check would both have compared this release against the previous one's number. A third consumer arrives with this release: the Settings middleware's `crm.settings-seeded.<version>` flag is stamped with the same value, and that stamp is what makes a deploy re-run the seeding pass exactly once without anyone remembering to clear a cache
- **The CRM index pages issue a bounded number of queries.** Every index table is a MaryUI `<x-mary-table>`, which resolves a dotted header key with `data_get($row, 'ownerUser.name')` — a lazy relation load *per row* unless the list query already loaded it. Add the relations each blade touches in its `@scope` cells and a 25-row page cost anywhere from 75 to nearly 500 queries: measured against the demo database, `/people` was 171 and `/orders` 486, and both are now 15 and 22. New `Traits/HasPrimaryContactDetails` gives `Person`, `Organization` and `Lead` eager-loadable `primaryEmail` / `primaryPhone` / `primaryAddress` morphOnes; `getPrimaryEmail()` and its siblings keep their signatures and read the loaded relation when there is one, so **every existing caller gets the saving with no code change**. Deal counts come from three `withCount` aggregates rather than hydrating the whole collection and filtering it in PHP three times, and the filter-drawer option queries are wrapped in `#[Computed]` so a debounced search keystroke reuses them. Covered by three new suites — `PersonIndexQueryCountTest` (a bounded query count for the people index), `IndexEagerLoadingTest` (every index column resolves without a further query) and `SettingsSeedingCacheTest` (the cold/warm middleware guard below)
  - Six read-paths that ran once or more *per row* now read the loaded collection instead of rebuilding a query: `CheckAmount\getItems()`, `Quote::orderComplete()`, `Order::invoiceComplete()`, `Order::deliveryComplete()`, `Product::getDefaultPrice()` and `Delivery::getShippingAddress()`. The `*_prefix` and `organization_name` settings move onto the memoised settings map in the four `get*IdAttribute()` accessors and the six send-document mail templates, which the per-row `<livewire:crm-*-send>` components render
- **The Settings middleware's seeding pass is gated behind a version-stamped, team-partitioned cache flag.** It is idempotent work that only matters after an install, an upgrade or a cache clear, and it cost 36 `crm_settings` queries plus an `information_schema` probe on *every* CRM page. The flag carries a 24h TTL, so a hand-deleted settings row still heals itself and the version check keeps its own cadence. It is partitioned by team because most of what the pass seeds is team-scoped — `organization_name`, `currency`, the document prefixes — and a single shared flag would mean whichever team made the first request after a deploy got its rows and every other team got none
- **The `next_activity` column is gone from the people and organizations index tables.** No column, accessor or relation of that name exists on either model, so the cell always rendered blank. **This is a visible change to those two tables**
- **`LogUsage` no longer hashes the visitor IP with `crypt()`** — see Fixed for why that call was also emitting a deprecation. The replacement is a sha256 over the application key, so **`visitor` values written before this release will not match ones written after it for the same visitor**: any unique-visitor count over `crm_usage_requests` that spans the upgrade is split across the boundary. There is no migration and no backfill — the column is a pseudonym, not a key

### Fixed
- **The version phone-home could block every page load indefinitely.** Guzzle defaults both `connect_timeout` and `timeout` to "wait forever", and `install_id` is only written from a *successful* response — so against an unreachable API the `! $installIdSetting` guard stayed true and the CRM put a blocking outbound POST in front of every single request, with no timeout to end it. The call now carries a 2s connect / 3s total timeout and an hour-long backoff that is marked *before* the request goes out, so a failure costs at most one attempt an hour rather than one per page view
- **The version badge lied once the minor version reached double digits.** The popover compared version strings with `<`, and `'2.2.0' < '2.10.0'` is false lexicographically — so an install would show *"Latest Version"* against a release that was in fact newer. It uses `version_compare()` now, matching `SystemCheckService`. The popover's two settings are also read off the cached map rather than two raw queries per page
- **`LogUsage` emitted a PHP deprecation on every page view.** It called `crypt($ip, config('hashing.encryption_key'))`, which is not a stock Laravel config key, so the salt was null — a deprecation today and a hard error in a future PHP release

## 2.4.2 - 2026-09-07

### Changed
- **Version bumped to `2.4.2`.** `config/package.php` still read `2.4.1`, which both `SystemCheckService::normalisedVersion()` and the `db_version` marker key off — so the update banner and the "database is behind the code" check would both have compared this release against the previous one's number

### Removed
- **`LARAVEL_CRM_PORTAL_TEAM_ID` / `config('laravel-crm.portal.team_id')`.** It sat ahead of every other signal as a hard single-tenant lock, which was harmless while the portal only served roadmaps and wrong the moment `PortalTeam::forDocument()` started answering "whose branding does this invoice carry?" — a document states its own owner, and one env var was silently overruling it for every team on the install, re-opening the leak below wherever it had been set. Every portal team signal is now derived from the request or the record. Boards remain reachable per team at `/p/features/team/{id}`; see [docs/upgrading.md](docs/upgrading.md)

### Fixed
- **Every PDF preview failed with *"setting up fake worker failed"* on nginx and older Apache**, on a correctly built and correctly published install. Vite emitted the pdf.js worker as `pdf.worker.min-<hash>.mjs`, and `.mjs` is in neither server's default MIME map, so the file was served as `application/octet-stream`; the browser's strict module-script MIME check then rejected both `new Worker(url, {type:'module'})` and pdf.js's own `import()` fallback, which is why there was no working path left and the drawer failed on every document. `vite.config.js` rewrites the emitted extension through `assetFileNames` rather than depending on each host's server config, so the worker inherits the `.js` mapping every server already has. The bytes are identical either way — module-ness comes from `{type:'module'}` and the `Content-Type`, not from the extension. **A host must republish its assets**, since `manifest.json` now names a different file; `laravelcrm:upgrade` does that and prunes the stale one, and it runs from the composer hook. See [docs/upgrading.md](docs/upgrading.md)
- **`BelongsToTeamsScope` now stands down on the three signed document routes.** Those links are authorised by their signature and the recipient has no account at all, so a staff member who happened to be signed in to team A was getting a 404 on team B's valid link — the route-model binding filtered the record out. Who is logged in should not decide whether a signed link opens

### Security
- **The public portal printed another tenant's branding on a document.** The portal is anonymous by design — a signed link, no login — so `BelongsToTeamsScope` never engaged there and every settings read on a quote, invoice or purchase-order page was unscoped: `pluck()` keys by name, so whichever team's row the database listed last supplied the organisation name, the ABN, the contact block and the logo for every tenant's documents alike, on the page and in the PDF behind the download button. The portal controllers now pin `SettingService` to the document's own team via `forTeam()` before rendering anything, which corrects every downstream reader of the shared scoped instance — `PdfContactDetails`, `PdfLogo` and the view composer included. A document that predates teams renders a blank From block rather than borrowing whoever sorted last
  - The cached settings map is partitioned on the same answer, so warming the page with one team's invoice cannot serve its branding to the next team's for the rest of the TTL. The pinned key deliberately collides with the one an authenticated member of that team produces, because the pinned query restates the scope's condition exactly

## 2.4.1 - 2026-09-06

### Added
- **A PDF preview drawer on every document.** A **Preview** action now sits beside every download button on quotes, orders, deliveries, invoices and purchase orders — on the show pages and on the index rows — rendering the real generated PDF in a slide-over rather than sending the user out through the browser's download tray and the OS file browser to check a document before sending it. The drawer renders with pdf.js, so what is on screen is the same bytes the download produces, not an HTML approximation of it
  - Five new `*/preview` routes (`laravel-crm.quotes.preview` and its four siblings), each carrying the same `can:view` guard as the download twin it mirrors, so preview grants nothing download did not
  - New `Http\Controllers\Concerns\ServesPdfDocuments` with `buildPdf()` / `pdfFilename()`: one generated PDF served two ways, so the preview and the download cannot drift apart as the templates change
  - `pdfjs-dist` is imported lazily, so the viewer chunk and its worker are only fetched the first time a preview is opened — a user who never previews downloads none of it
- **A "Get link" button** beside the preview button on the invoice, quote and purchase-order show pages and index rows, handing over the same 14-day signed portal URL that gets emailed to the customer — previously the only way to obtain that link was to send the document. New `Support\PortalLink` replaces six duplicated `generateUrl()` bodies, so all six surfaces sign the same URL with the same expiry. The modal is mounted once in the layout rather than once per row, and `confirm()` re-resolves the record through a model whitelist and the policy rather than trusting the component's own state, so a tampered payload cannot mint a link to a record the caller may not view
- **The portal document pages render the record's selected PDF template**, so the page a customer opens from an emailed link and the PDF they download from it are the same document — they had been separate hand-maintained layouts that drifted apart the moment the 2.4.0 template picker landed. New `Support\PortalDocument` renders the chosen template and embeds it in a self-sizing sandboxed iframe. The sandbox deliberately withholds `allow-scripts`: the templates emit record content unescaped, which is safe in a PDF renderer and is not safe in a browser document
- **The settings logo can be deleted.** `deleteLogo()` removes whichever logo is on screen, and a pending upload discards back to the saved logo rather than destroying artwork that is still printing on every PDF — there had been no way to remove a logo at all, only to replace it. Guarded with `authorize('update', Setting::class)`, matching the rest of the settings form
- **`laravelcrm:upgrade` warns about drifted published views.** It md5-compares every published blade under `resources/views/vendor/laravel-crm` against the copy the package ships, reporting both the views that have drifted and the ones the package no longer ships at all, skipping `PdfTemplateRegistry::LEGACY_VIEWS` (whose whole purpose is to be a preserved override). This is how `demo.laravelcrm.com` started 500ing on `/crm/users` with `Undefined variable $ownerUsers` — a published view frozen at an older component contract, with nothing anywhere in the upgrade path saying so. The check degrades to a single `warn()` and never fails a composer run, since it fires from a `post-autoload-dump` hook on production boxes
- **A shared `pdf_contact_details` setting** — **Settings → General → Document contact details** — filling the "From" block on quote, order, delivery and invoice PDFs. Only invoices had such a field before, which is why the other document types had no way to populate the block the 2.4.0 templates render. A document type's own `{type}_contact_details` setting still takes precedence, so existing invoice output is unchanged. Two gaps are deliberate, since closing either would change the visible output of a document that never rendered the block: **purchase orders** show no contact block on any of the 5 templates — their layouts pair a **Supplier** column with a **Delivery details** one rather than From/To, so `purchase_order_contact_details` resolves through the same chain but prints nowhere — and the **`classic`** template, which reproduces the pre-2.4.0 layout unchanged, renders the block on invoices only. Filling this field therefore affects quote, order and delivery PDFs on the `modern`, `bold`, `compact` and `professional` templates, and invoice PDFs on all 5. All 15 render call sites resolve through one `PdfContactDetails` helper
  - **Both fields in the chain can now be cleared.** They save on `!== null` / `has()` rather than the truthy check the neighbouring prefix and terms fields use, which makes a field write-once — clearing the textarea binds `''`, the `set()` is skipped, the old row survives, and `mount()` restores the stale text on the next visit while the PDFs keep printing it. That would have been a dead end on the shared key, and a sharper one on `invoice_contact_details`, which *shadows* the shared value: an admin who had ever filled the invoice field could never drop back to the shared block, which is exactly what that field's hint offers. An empty row is a meaningful value for both — `PdfContactDetails::for()` reads with `filled()`, so a cleared row resolves to null and falls through the chain. A field never filled on an install still writes no row at all

### Changed
- **Version bumped to `2.4.1`.** `config/package.php` still read `2.4.0`, which both `SystemCheckService::normalisedVersion()` and the `db_version` marker key off — so the update banner and the "database is behind the code" check would both have compared this release against the previous one's number
- **Settings → General is now split across tabs** rather than one flat column of ~27 unrelated controls. The page grouped organisation identity, localisation, tax defaults, seven ID prefixes and five blocks of document terms into a single card, so finding "invoice terms" meant scrolling past everything else — and it only grew as document settings accumulated. It now uses the same DaisyUI tab strip as **Settings → Templates**, with one tab per entity in the order records flow through the CRM: **General**, **Leads**, **Deals**, **Quotes**, **Orders**, **Invoices**, **Deliveries** and **Purchase orders** — each entity tab holding that entity's ID prefix beside its own terms. **General** keeps everything that belongs to no single entity: identity, localisation, tax defaults, the shared **Contact details** block (`pdf_contact_details`, which feeds quote, order, delivery and invoice PDFs alike), the two account-wide toggles, and the phone / email / address panels. Tabs are query-string-synced, so `/crm/settings?tab=invoices` deep-links; an unrecognised or module-disabled tab falls back to General. Each tab is hidden when its module is off, and a validation failure jumps to the tab holding the offending field rather than leaving Save looking inert
  - **There is no longer a Documents tab.** It had briefly held the shared contact-details block on its own; that block sits on **General** alongside the rest of the account-wide settings, and `?tab=documents` falls back to General rather than 404ing a bookmark
  - **Nothing about how the page saves changed.** It is still one form and one atomic save covering every panel, whichever tab is showing; no public property was renamed or removed, no public method was removed, and `save()` does not branch on the visible tab
  - **A host that published `resources/views/vendor/laravel-crm/livewire/settings/setting-edit.blade.php` keeps the flat single-column page** until it re-publishes the view — the view finder prefers the on-disk copy. The published copy keeps working because the component's contract is unchanged
  - New `VentureDrake\LaravelCrm\Support\Modules` helper exposes the `laravel-crm.modules` rule to PHP callers, and the 13 `@has*enabled` Blade directives now delegate to it instead of each carrying its own copy. Behaviour is identical, including the non-obvious case that an **empty** `modules` array means every module is enabled, not none — the 12 copies of the same rule in `src/Policies/` are deliberately left alone
- **The integration settings pages match the rest of the settings area.** Xero and ClickSend rendered under MaryUI underline tabs that navigated with `window.location.href`, which was the only place in the settings area not using the DaisyUI lifted-tab panel the rebuilt UI settled on. They now share an `integration-tabs` slot component over that panel, so the tab strip, the active state and the card edge match Settings → General and Settings → Templates
- **Emailed quote, invoice and purchase-order portal pages drop the navbar.** The brand logo, dark-mode toggle and **Login** button were rendered above a document a customer had opened from an emailed link, offering an account they do not have; the pages also inherited whatever theme the visitor's browser preferred, so a document meant to mirror a printed PDF could arrive dark. Those pages now render chrome-free and pin `data-theme="light"`. The portal's auth, feature board and invite pages keep their navbar — they are pages you navigate, not documents you read
- **The settings logo preview is framed like the fields around it** and bounded on both axes, so a tall or very wide upload no longer pushes the rest of the form down the page, and the remove button is laid out as a flex sibling rather than floating over the artwork it removes

### Removed
- The `crm-portal-quote-line-items`, `crm-portal-invoice-line-items` and `crm-portal-purchase-order-line-items` Livewire components, dead once the portal pages render the PDF template itself. A host that references one of them in a published portal view needs the reference removed
- `resources/views/layouts/partials/nav-integrations.blade.php`, replaced by the `integration-tabs` component
- The lang keys `record_ids`, `record_ids_hint` and `documents`, dead after the settings tab split

### Fixed
- **Settings → Templates rendered five broken images instead of the template artwork**, on every 2.4.0 install. The thumbnails lived in `public/vendor/laravel-crm/img/pdf-templates` — which is the Vite build output directory, and `vite.config.js` sets `emptyOutDir: true`, so the `npm run build` that preceded the 2.4.0 tag deleted all five SVGs and the tag shipped with no thumbnail artwork at all. This also made 2.4.0's *"thumbnails are served from the package, falling back to the copy inside the package"* fallback inert on arrival: `PdfTemplateRegistry::thumbnailFile()` checks the host's published copy and then the packaged one, and at 2.4.0 neither existed, so it returned null and the route 404'd for every slug. The artwork now lives in `resources/assets/img/pdf-templates` alongside the other static assets — a publish source mapped to the same destination, and one the build cannot reach — so `THUMBNAIL_DIR` and the published lookup are unchanged and a build can no longer delete it
- **Downloading a quote, order or delivery PDF returned a 500 on every template except `classic`.** The themed templates added in 2.4.0 print a "From" contact block guarded on a `$contactDetails` variable, but only the invoice and purchase-order call sites ever passed one — the commit that repointed all 14 download / send / portal call sites at `PdfTemplateRegistry::viewForModel()` changed the view name and left the view-data array alone. Quotes, orders and deliveries therefore rendered a blade reading a variable nobody supplied, and `modern` is the default template, so a stock 2.4.0 install failed on `Undefined variable $contactDetails` at the first quote download. All six affected call sites now pass the variable, and all 16 themed blades guard the read with `?? null` so a host that published its views at 2.4.0 — and whose on-disk copy the view finder prefers over the package's — is fixed by `composer update` alone, without republishing
- **Portal quote and invoice downloads never showed the organisation's address.** Both call sites guarded on `$quote->organisation` / `$invoice->organisation`, but the relation is spelled `organization` on both models, so Eloquent resolved the British spelling to `null`, the branch never ran, and `organization_address` was always passed as null. Portal-download PDFs now render the organisation address block, matching the authenticated download and the portal purchase-order controller. **This changes the visible output of portal PDFs** for records whose organisation has a primary address
- **Template previews showed the invoice contact block for every document type.** `TemplatePreviewController::sampleData()` hardcoded the `invoice_contact_details` setting, so previewing a quote, order, delivery or purchase-order template displayed whatever the invoice was configured to say. It now resolves per document type
- **A single null `due_date` took down the entire invoices index** with `Call to a member function diffinDays() on null`. `crm_invoices.due_date` is nullable and the V2 API accepts a null value for it, so one such record 500'd the page for every user of the install, not only for whoever created it. The date is guarded now on the invoices index and show blades, in the classic PDF and in all four themed templates; the send-invoice mail body splits into due-date and no-due-date variants rather than interpolating a formatted null; and four `$model->date->format(...) ?? null` reads become nullsafe — the `??` there never fired, because the method call on null fatalled before the coalesce was ever reached
- **Kanban drag-and-drop 500'd on non-record sibling ids.** Each card is followed in the DOM by its own delete-confirm `<dialog>`, so `onEnd` collected arrays like `['3', 'modalDeleteLead3', '7']` and the server ran `Lead::find('modalDeleteLead3')->update()`, which fatalled; the interleaved dialogs also inflated `pipeline_stage_order` to 1, 3, 5 rather than 1, 2, 3. Cards now carry `data-record-id` and the server side resolves, filters and renumbers the batch in a transaction. **This also closed an authorization gap** — `onStageSorted` authorized only the first resolvable record in the batch and then updated every id it had been handed, so a record the user had no right to edit was reordered as long as an editable one led the list
- **Deleting a product made every document that referenced it permanently unviewable.** `Product` soft-deletes, but the line-item `belongsTo` relations did not `withTrashed()` and the show views guarded on the foreign-key column rather than on the relation, so the column was still populated, the relation resolved to null, and `->product->name` fatalled on a quote, order or invoice that had been fine for months. Fixed across `QuoteProduct`, `OrderProduct`, `InvoiceLine`, `PurchaseOrderLine`, `DealProduct` and `DeliveryProduct::orderProduct()`, restoring the historic line description on the show views, in all 14 PDF templates and in the Xero sync. The product pickers still query `Product::` directly, so a deleted product stays out of selection lists — it is readable on the documents that already reference it, not choosable on new ones
- **The portal page's line pitch did not match the PDF's.** DomPDF multiplies the font's own height by a unitless `line-height` rather than treating it as the line box height, so Modern's declared `1.2` renders at roughly 1.79em there and 1.2em in a browser — the same template producing visibly different line spacing on the portal page and in the downloaded file. The correction is applied on the way out by `PortalDocument` rather than in the template CSS, since a template-side fix would inflate the PDF by the same factor it removes from the page. Covers `modern`, `bold`, `compact` and `professional`; `classic` declares no unitless line-height and is excluded
- **The Bold header band lost its inset in a browser.** The band is a `<table>` carrying its inset as padding, and CSS ignores a table's own padding under `border-collapse: collapse` — DomPDF applies it anyway, browsers drop it, so the portal page rendered the title flush against the left edge of the band while the PDF looked right. The inset is declared per cell now, which both honour. The band's logo plate is also `vertical-align: middle`: as an `inline-block` it sat on the text baseline and rode about 5px above centre. Both changes were verified byte-identical in the PDF output
- **The portal footer** now spans the full viewport width, is pinned to the bottom of the page rather than floating under short documents, and no longer breaks its credit line across two lines
- **The contact-details hint rendered as literal HTML entities.** The field passed `hint="{{ ... }}"`, so Blade escaped the string and MaryUI escaped the result again — a hint containing a quotation mark arrived on screen as `&amp;quot;`. Binding with `:hint` hands the raw string over once; `invoice_contact_details_hint` carried the identical latent bug and is fixed with it
- **The preview drawer distorted pages when zoomed.** Tailwind's `max-w-full` capped the canvas width while the inline height stayed at the zoomed value, so at 200% an invoice rendered around two-thirds width at full height. The opening scale is also picked by `fitScale()` from the measured panel width rather than a fixed guess, so a document opens fitted rather than arbitrarily cropped
- **The preview drawer failed every render with `Cannot read from private field`.** Alpine's deep reactivity wraps component state in a `Proxy`, and pdf.js brand-checks its `#private` fields against the real instance, so every proxied call was rejected. The document, the viewer module, the abort controller and the render token now live in the `Alpine.data()` closure instead of on reactive state. This is why the drawer header rendered correctly and only `getPage()` died — `numPages` reads a plain property and needs no brand check
- The PDF preview button no longer renders a second `o-eye` beside the show button on index rows; it uses `o-document-magnifying-glass`

### Security
- **The settings cache was global in front of a team-scoped query.** On a teams install, whichever team warmed the cache served its organisation name, ABN, address and logo to every other team until the next settings write — on the settings screen itself and on every invoice, quote and PDF those settings render into. `SettingService::cacheKey()` partitions by the current team, with a generation counter so `forgetCache()` still reaches every team's entry on cache drivers that cannot tag or scan. Alongside it: `SettingsComposer` drops its own second, never-invalidated cache and its static; the three team-switch sites flush the cache and unset the now-stale `currentTeam` relation; and the settings services bind as `scoped` rather than `singleton`, so memoised state cannot outlive a queued job or survive between requests under Octane
  - **`CurrentTeamController`'s non-Jetstream fallback switched a user into any team id it was handed.** It verifies membership of the target team before switching now

## 2.4.0 - 2026-08-09

### Added
- **User invitations.** A CRM admin can now invite someone by email instead of creating the account themselves and handing over a password out of band. the **Invite** button on `/crm/users` sends a `UserInvitationNotification` carrying an accept link; the invitee follows it and either signs in as an existing host user or sets a password and gets a new one, landing with the CRM role and team the inviter chose. The old `laravel-crm.users.sendinvite` route did none of this and is gone — see Removed
  - New `crm_user_invitations` table and `UserInvitation` model, route-keyed on a 64-character `code`, with `isPending()` / `isExpired()` / `isAccepted()` / `isValid()` state predicates and an observer stamping `external_id` and `code` on `creating`
  - `UserInvite` Livewire form on the users index, offering only the roles the caller may hand out (`Role::assignableBy()` — see Security)
  - Public accept routes `users/invitations/{code}/accept` (`GET` and `POST`), deliberately outside both `auth.laravel-crm` and the CRM-access check — a logged-out invitee has to reach them, and an invited user carries `crm_access = 0` until they accept
  - A **Pending Invitations** tab on the users index alongside **Registered Users**, with resend (stamping `last_sent_at`) and revoke (soft delete) row actions
- **Five PDF templates, pickable per document type and per record.** Invoices, orders, quotes, purchase orders and deliveries render through one of `modern` (the new default), `classic`, `bold`, `compact` or `professional` (`PdfTemplateRegistry::SLUGS`) rather than the single hardcoded layout each had before
  - **Settings → Templates** sets the default per document type, with a tab per type, packaged thumbnails and a live full-page preview rendered from sample data through `TemplatePreviewController`
  - A **PDF template** select on each of the five document create / edit forms pins a template to that record; the blank option means "follow the Settings default". Every later download, email send and portal render of that record resolves through `PdfTemplateRegistry::viewForModel()`, so all 12 render call sites agree on one answer
  - A host that customised its PDFs the pre-picker way — by publishing and editing `resources/views/vendor/laravel-crm/invoices/pdf.blade.php` and its siblings — keeps that view; see Fixed
- **Every team gets its own CRM lookup data and pipelines.** On a teams install the pipelines, stages, labels, tax rates, industries and the three type lookups were global, so `/leads/create` rendered against an empty per-team pipeline and no team could tailor its own stages. The one-time `db_update_1201` backfill — run by `laravelcrm:update`, `laravelcrm:install` and `laravelcrm:v2` — copies the lot to every pre-existing team, then re-points existing records at that team's stages, rewriting `pipeline_stage_id` on `crm_leads`, `crm_deals`, `crm_quotes`, `crm_orders`, `crm_invoices`, `crm_deliveries` and `crm_purchase_orders`. Matching is by stage name within the same pipeline model, only the backfilled team's rows are touched, a stage with no per-team counterpart is left alone, and there is no `down()`. **Take a database backup before upgrading a teams install** — see [docs/upgrading.md](docs/upgrading.md)
- **A host-team switcher in the CRM header.** Under `config('laravel-crm.teams')` the app layout gained a dropdown listing the teams the signed-in user belongs to, with a per-team `POST` switch form and a check mark on the current one, so an operator no longer has to leave the CRM to change team. It works on hosts without Jetstream — team detection falls back to the user's `ownedTeams()` relation. Tenant teams are labelled **Enterprise**
  - **`+ New team` creates the team from inside the CRM.** New `HostTeamController` and a quick-create form write the row through the host application's own team model and switch the user onto it, so a host whose `teams.create` route sits behind its own middleware (Jetstream's `hasNoTeam`, for instance) no longer blocks the link. New `host_team_model` config key (`LARAVEL_CRM_HOST_TEAM_MODEL`) overrides the auto-detection
- **Tasks take an optional start date and time.** `start_at` on `crm_tasks`, surfaced on the create / edit form, the inline task item, the related-task list and the show page, so a task can describe a window rather than only a deadline
- **Role and CRM-access filters on the users index**, replacing the owner and label filters the page had inherited from the CRM entity indexes — neither matched anything a user row actually carries. See Changed for the query-string break
- **A shared tabs bar across the integration settings pages.** Xero and ClickSend each rendered inside the general settings sidebar shell, so moving between them meant navigating back out to Settings. They now share `layouts/partials/nav-integrations.blade.php`, and the two items are dropped from the settings sidebar
- **Persian (`fa`) translations** — a full `resources/lang/fa` set alongside the existing `en`, `en_au` and `en_gb`
- **Performance and recovery alerts stop re-firing on every monitor check.** `perf_notified_at` and `recovered_notified_at` on `crm_monitors` rate-limit the slow-response and recovered notifications the way `notified_at` already did for downtime — a monitor sitting just over its performance threshold sent one email per check, so a 5-minute monitor mailed its owner 288 times a day. Both windows are configurable (`monitoring.perf_alert_rate_limit_minutes` and `monitoring.recovered_alert_rate_limit_minutes`, 60 minutes each by default), and a recovery alert is only sent when a down or slow alert actually preceded it
  - **`monitoring.max_response_bytes`** (`LARAVEL_CRM_MONITORING_MAX_RESPONSE_BYTES`, 5 MB) caps the response body `MonitorCheckService` will read, so a monitored endpoint streaming an unbounded response cannot exhaust the queue worker's memory
- **Every foreign key on an API write is now validated against the caller's team.** New `ScopedExists` rule builds an `exists` rule constrained to the current team when `laravel-crm.teams` is on. The bare Laravel `exists` rule queries the database directly and so bypasses `BelongsToTeamsScope`, which let an authenticated caller reference another tenant's `external_id` and have it accepted. Applied across every `Store*` / `Update*` request for leads, deals, quotes, orders, invoices, people and products; a table with no `team_id` (labels, lead sources) falls back to a bare `exists` rather than producing a SQL error, and a caller holding no current team is failed rather than passed. `OwnerInCurrentTeam` was rewritten onto the same footing. Cross-team ids now present as a `422`
- **`POST /api/crm/v2/auth/token` is throttled per account as well as per IP** — `api.token_attempts_per_account` (5) failed attempts per `api.token_attempts_decay_seconds` (600), so credential stuffing spread across many IPs against one email address no longer gets unlimited attempts. Exhausting it returns `429`. See [docs/api.md](docs/api.md)
- **`php artisan laravelcrm:upgrade`** — the safe, database-free half of an upgrade: republishes built assets, prunes stale content-hashed build output, publishes Flasher assets and clears cached config/routes/views. It never opens a database connection and never prompts, so it is safe to run unattended from a composer hook on a production box mid-build. `laravelcrm:install` now adds `@php artisan laravelcrm:upgrade --ansi` to the host application's `post-autoload-dump` scripts, so every later `composer install` / `composer update` republishes assets on its own — the same hook Filament uses, and for the same reason (it fires on `install` as well as `update`, so a production `composer install --no-dev` is covered). Existing installs add the line once by hand; see [docs/upgrading.md](docs/upgrading.md)
  - Pruning matters because Vite output is content-hashed and `vendor:publish --force` adds but never removes, so a host accumulated one `app-<hash>.js` per release it had ever installed while `manifest.json` named exactly one of them. Only top-level files in `public/vendor/laravel-crm/assets` with no counterpart in the package are removed — `img/`, `fonts/`, `libs/` and `css/` are untouched
- **New migrations no longer need publishing.** They ship as real `.php` files in `database/updates`, loaded with `loadMigrationsFrom`, so they reach every host through a plain `php artisan migrate` with no publish step, no hand-picked order number and no entry in the service provider. The existing 134-entry `.stub` publish array is frozen and still published, so existing hosts are entirely unaffected and keep the filenames they already have. `loadMigrationsFrom` previously pointed at `database/migrations`, which holds only `.stub` files and is therefore invisible to the migrator's `*_*.php` glob — the call was inert
  - **All seven migrations added in this release now take that route**, where they had been left behind as `.stub` files with publish-array entries 135–141 — the exact arrangement this change exists to retire. A host following the documented `composer update && php artisan migrate` would have received none of them and then hit `Column not found` on the first task save (`start_at`) or PDF template choice. `SystemCheckService` already scanned `database/updates` for unrun migrations; it simply had nothing to find
- **A `db_version` marker**, stamped by `laravelcrm:install` and by `laravelcrm:update` on success, so the app can tell that the code is ahead of the database. The existing `version` setting cannot carry this: `Http/Middleware/Settings` overwrites it with `config('laravel-crm.version')` on the first web request after a deploy, so it always reads as current no matter what the database has had applied
- **`upgrade_guide_url` config key** (`LARAVEL_CRM_UPGRADE_GUIDE_URL`), defaulting to <https://laravelcrm.com/docs/2.x/upgrading>. Every "Upgrade guide" link in the CRM — both on the updates page and the one in the system check's upgrade-required banner — now points there instead of at the GitHub repository. `docs_url` is unchanged and still carries the "View version X details" link, which is a release-notes link rather than an install one
- **Both update commands are now printed in the UI.** The updates page gained a "How to update" card showing `composer update venturedrake/laravel-crm` and `php artisan laravelcrm:update`, and flags a database that is behind the code; the system check banner now shows the command to run rather than only linking to a page about it
- **`laravelcrm:sample-data` now covers this release's new surfaces**, so a demo or dev install shows them rather than leaving them empty: a start date and time on ~40% of tasks, a `pdf_template` across all five document types (the majority left null, so the "follow the Settings default" path is represented too), fractional quantities on ~30% of line items, and `crm_user_invitations` rows in each of the pending, expired and accepted states. The seeder also gained its first execution coverage — `tests/Feature/Seeders/SampleDataSeederTest.php` runs it end to end at 2% scale and asserts money stored as integer cents, quantities surviving the copy from quote to order to invoice and delivery, and every document sitting in a stage of its own pipeline

### Changed
- **Version bumped to `2.4.0`.** `config/package.php` still read `2.3.0`, which both `SystemCheckService::normalisedVersion()` and the `db_version` marker key off — so the update banner and the "database is behind the code" check would both have compared this release against the previous one's number
- **Breaking (API): `subtotal` and `total` are rejected on quote / order / invoice writes.** Both are computed from `line_items`, `discount`, `tax` and `adjustments`. They had been dropped from the validation rules, so a client still sending its own authoritative totals was silently ignored and got recomputed numbers back with no error — the kind of break that surfaces weeks later when figures stop reconciling. They are now `prohibited` with a message pointing at `line_items`, so it presents as a `422` naming the cause. `prohibited` passes for an absent or `null` value, so a payload that never sent them is unaffected. See [docs/api.md](docs/api.md)
- **`FeatureComment` goes back to `$guarded = ['id']`.** It had swapped to an explicit `$fillable`, making it the only one of the five `Feature*` models not using `$guarded`. It protected nothing — `FeatureService::comment()` builds its array from explicit typed parameters, so no user-controlled array reaches `create()` — while silently dropping `external_id` for host code that mass-assigns its own
- **`laravelcrm:update` no longer swallows failures.** `migrate` and the base seeder were wrapped in try/catch, downgraded to warnings, and the command still printed `Laravel CRM is now updated.` and exited 0 — so a broken upgrade and a clean one produced the same deploy log and the same exit code, and a deploy script's `&&` chain carried on over a half-applied schema. Both are now fatal: the command prints an error and returns a failure exit code, and `db_version` is stamped only on the success path. **A deploy script that relied on this command always succeeding will now stop where it previously carried on.** It also gained `--force` for non-interactive use, calls `laravelcrm:upgrade` first so one command by hand still does everything, and had its description corrected from `Install Laravel CRM package`
- **`laravelcrm:update` runs the lookup-data seeders operators used to run by hand** — `laravelcrm:lead-sources`, and on teams installs `laravelcrm:permissions`, `laravelcrm:labels`, `laravelcrm:addresstypes`, `laravelcrm:contacttypes` and `laravelcrm:organizationtypes`. All are idempotent (`updateOrInsert` / `firstOrCreate` / existence-checked inserts), so re-running revokes nothing and duplicates nothing
- **`SystemCheckService` no longer depends on a hand-maintained list to notice that an update is due.** `DB_UPDATE_REQUIRED` now fires on any of three signals: a `db_update_*` flag still at `0` (as before), a missing or stale `db_version`, or an unrun migration belonging to this package (guarded on `repositoryExists()`, so a host that has never migrated still reports `UPGRADE_REQUIRED` instead). The pending-migration check is scoped to the package's own files — those loaded from `database/updates`, plus published stubs matched back to the `.stub` set by filename — so an unrun migration belonging to the host application or another package cannot raise a CRM banner telling the operator to run `laravelcrm:update` over it. The `DB_UPDATES` list stays as the *worklist* of data backfills, but is no longer load-bearing for detection — it was frozen at `db_update_1201` and nothing complained
- Published migration stubs are stamped from a fixed `2024-01-01` epoch rather than the moment of publishing. `date('Y_m_d_His', strtotime("+$order sec"))` meant a stub published today sorted **after** a package-loaded migration authored earlier in the same year, so on a fresh install the migrator would try to alter tables that did not exist yet. Hosts that have already published keep their existing filenames — the glob-reuse branch returns the published path unchanged
- **Line item quantities accept up to 3 decimal places** — a product sold by weight or volume (3.5 Kg, 0.25 L) can now be quoted, ordered, invoiced, delivered and purchase-ordered at its real quantity. Previously `quantity` was an `integer` column behind a bare `<input type="number">`, so a fractional quantity could not be entered at all.
  - `quantity` widens from `integer` to `decimal(15,3)` on `crm_quote_products`, `crm_order_products`, `crm_deal_products`, `crm_invoice_lines`, `crm_purchase_order_lines` and `crm_delivery_products`. The new range strictly contains the old `INT` range, so every existing row widens losslessly and NULLs stay NULL — see [docs/upgrading.md](docs/upgrading.md) for the write-lock note and the fact that rolling back truncates
  - New `Support\Quantity` helper and `HasDecimalQuantity` model trait: quantities round to 3dp on write and read back as floats on every driver, so a whole quantity still renders as `2` rather than `2.000`
  - **The Order → Invoice and Order → Delivery quantity dropdown is now a bounded number input.** The dropdown was built by an integer `for` loop over the remaining quantity, so an order line of 2.5 could only ever be invoiced as 2, leaving 0.5 outstanding forever. The cap on the outstanding quantity is now enforced **server-side** as well — previously it lived only in the browser, so an over-invoice was reachable by posting the form directly. The submitted quantity is checked against a remainder recomputed from the order line and the invoices or deliveries already raised against it, not against the row's own `quantity_max` (a public Livewire property, and so whatever the caller sends back). The delivery form, which ran no validation at all, now validates its quantities
  - **Breaking (API response type):** `quantity` in the quote / order / invoice API responses was cast to an integer and is now a JSON number that may come back fractional. Clients decoding it into an `int` will truncate. The request side is a widening — `integer|min:1` becomes `numeric|min:0.001|max:999999999` with at most 3 decimal places, so every previously valid payload still passes
  - Xero invoice and purchase order sync now sends `Quantity` as a JSON number (Xero's `LineItem.Quantity` takes 4dp, so 3dp fits). Xero recomputes `LineAmount` itself and may round a fractional line differently from the amount stored here
- **Breaking: the users index swapped its query-string filters.** The `#[Url]` properties `user_id` and `label_id` are replaced by `role_id` (array) and `crm_access` (nullable string), matching the filters the page now offers. A bookmarked or generated `?user_id=` / `?label_id=` link is ignored rather than erroring. See [docs/upgrading.md](docs/upgrading.md)
- **Breaking (API): `discount` and `tax` gained `min:0`** on quote / order / invoice writes, alongside the `subtotal` / `total` change above. A negative value in either previously passed validation and inflated the computed total past the sum of the line items
- The users index and the Templates settings page moved from MaryUI's tabs component to DaisyUI `tabs-lift` radio tabs, matching the rest of the rebuilt UI. The active tab's radio is checked on first render, so the default tab is highlighted before any interaction rather than after the first click
- The **General Settings** sidebar item is matched exactly now, in both the live sidebar and the legacy v1 settings side-card. MaryUI's activate-by-route falls back to a URL prefix match, so `/crm/settings` stayed highlighted while sitting on `/crm/settings/templates` or `/crm/settings/feature-statuses`

### Removed
- `create_audits_table.php.stub` — a leftover from when this package depended on `owen-it/laravel-auditing`. It has no entry in the publish array, so it could never reach a host, and the dependency itself is long gone
- `LaravelCrmUpdate::checkQuantityColumns()` — a release-specific check that existed only to compensate for `migrate` failures being swallowed. Now that a failed migration exits non-zero, the general mechanism covers it; the migration itself stays pinned by `tests/Feature/QuantityMigrationTest.php`
- **Breaking: the `laravel-crm.users.sendinvite` route.** The only named route dropped since 2.3.0 — invitations run through the `crm_user_invitations` table and its Livewire surface now. `route('laravel-crm.users.sendinvite')` throws `RouteNotFoundException`, so host code referencing it needs updating. The package's own last caller, `resources/v1/views/users/partials/card-invite.blade.php`, is unreachable dead code (`resources/v1` is registered as a view namespace nowhere) and is left as-is
- **Breaking: the `SystemCheck` middleware.** It was pushed onto the `crm` middleware group and reported through flash messages; the banner is the `crm-system-check` Livewire component backed by `SystemCheckService` now. A host referencing `VentureDrake\LaravelCrm\Http\Middleware\SystemCheck` in its own stack needs the reference removed — the class is gone

### Fixed
- **`laravelcrm:sample-data --fresh` did not clear `crm_user_invitations`.** The table was absent from the truncate list, so a re-run doubled the invitations and left the earlier ones pointing at a sample user the same run had just hard-deleted — the delete could not be blocked, since the truncate step disables foreign key constraints around it, so the dangling `invited_by` simply persisted
- **Sample deals landed with no pipeline stage, and sample document totals could read a cent short.** Two long-standing seeder faults that only surfaced once the seeder had test coverage:
  - `LaravelCrmPipelineTablesSeeder` writes the Deal stages with `firstOrCreate(['id' => n], ...)`, and `id` is guarded on the model, so the rows it means to create at 35/36/37 are created at 10/11/12 instead — the ids Pending, Closed Won and Closed Lost are keyed on, which then match and are skipped. The Deal pipeline came out with four stages rather than seven and roughly two thirds of the sample deals had nowhere to sit. `ensureDealPipelineStages()` now ensures all six non-Draft stages by name rather than only the three intermediate ones
  - Line amounts and per-line tax were rounded in dollars, which put fractional-quantity lines up to a cent away from the figure `CheckAmount` recomputes from `quantity x price` and flagged the document as broken on the index. Both are now rounded to whole cents, the way the columns store them
- **`TeamObserver::seedCrmDataForTeam()` gave every existing team a second copy of six lookup tables.** Labels, organization types, address types, contact types, industries and tax rates were copied with an unconditional `INSERT`, while only the pipelines/stages block below them used `updateOrInsert` — so the `db_update_1201` backfill, which calls the helper for *every* team, duplicated the lot on any teams install upgrading from 2.3.0, where `TeamObserver::created()` had already seeded them. The result was two of every label, tax rate, industry and type in every dropdown, with fresh UUIDs and no clean de-dup key afterwards. `laravelcrm:v2` was worse: it calls the same helper with no `db_update_*` marker guard at all, so each run added another set. All six now upsert on `team_id` + the row's `name`; `external_id` and `created_at` are written on first insert only, so a re-run neither re-keys a row the host is already linking to nor resurrects one the team deleted. The pipelines and stages block was moved onto the same helper for the same reason — it was idempotent on row count but re-minted `external_id` on every run. Fresh installs were never affected: `laravelcrm:install` runs the backfill before any team holds data. Pinned by `tests/Feature/Observers/TeamObserverSeedTest.php`
  - The two comments asserting the helper was already idempotent — in `LaravelCrmUpdate` and `LaravelCrmV2` — described only the pipelines block and are corrected
- **Every team now gets its own public portal, and `LARAVEL_CRM_PORTAL_TEAM_ID` is optional.** Under `laravel-crm.teams` the portal was hard-wired to one team: unset, the feature board and every public feature 404'd outright; set, only that team had a portal at all. A public roadmap is read by a team's customers, who are anonymous and carry no `currentTeam`, so the team cannot be inferred from the session — new `Support\PortalTeam` resolves it from a team-addressable board URL (`/p/features/team/{id}`), the board remembered in the visitor's session, the signed-in user's current team, or the only team that has a board, in that order. A single-team install needs no configuration; `portal.team_id`, when set, still behaves as the single-tenant lock it always was. The admin features index gained a **Public board** button carrying the team-scoped link
  - A public feature is now reachable by its own link whichever team owns it, and opening one moves the visitor onto that board for the rest of the session, so "back to the board", voting and commenting all follow. An install with `portal.team_id` set keeps 404ing everything outside that team
  - **Portal submissions no longer 403 the people the portal is for.** The submit path required the submitter's `currentTeam` to equal the board's team — but a visitor who registered through `/p/register` holds no host-app team, so every genuine public submission was rejected. Features are stamped with the board's team instead
- **PDF documents fall back to a published view the host has customised.** Rendering moved to the new template registry with `modern` as the default, which silently retired any PDF restyled the pre-picker way — by publishing and editing `resources/views/vendor/laravel-crm/invoices/pdf.blade.php` and its siblings. `PdfTemplateRegistry::viewForModel()` now prefers that file when it exists *and differs from the packaged copy*; an explicit choice on the record or in Settings → Templates still wins. The content comparison matters: `vendor:publish --tag=views` copies the whole directory, so presence alone would have pinned a host that published last week to the old layout forever. The Templates page warns on any tab where an override is in effect, since saving it writes a choice for all five doc types at once
- **Emailed PDFs ignored the template picker.** `SendQuote`, `SendInvoice` and `SendPurchaseOrder` loaded `laravel-crm::quotes.pdf` and friends directly, so the attachment a customer received did not match the document the sender had just downloaded. All three resolve through `PdfTemplateRegistry::viewForModel()` now
- **`orderComplete()` / `invoiceComplete()` / `deliveryComplete()` compared floats with `> 0`** — a 1.1 order fulfilled as 0.7 + 0.4 leaves `1.11e-16` behind, so the document read as "not fully invoiced" forever. Latent while quantities were integers; user-visible the moment decimals exist. Now compared within half the smallest storable unit
- **`CheckAmount` compared line and document totals with an exact `==`** — price is integer cents, so 3.5 × $9.99 computes 3496.5 against a stored 3497 and **every** fractional line would have shown a red mismatch icon on the show page and a "broken document" badge on the index. Each line is now rounded to the cent the same way the stored one was, and `subTotal()` / `total()` sum those rounded lines rather than rounding once at the end — otherwise two lines of 0.5 × $9.99 store 500 + 500 = 1000 but compute 999, and a perfectly consistent document reads as broken. `subTotal()` / `tax()` / `total()` also now return a real `bool` — they previously returned `true` or fell off the end returning `null`
- **The line item quantity was cast with `(int)` before pricing** — a quantity of 3.5 at $1.99 stored 597 cents instead of 697, and the document header followed the lines, so nothing looked wrong
- The deal form's `(int) $product['quantity'] ?? 1` fallback was dead code — `(int)` binds tighter than `??`, so the default never applied
- The Order line-item loop leaked `$quantityRemaining` across iterations, so a line that did not draw down inherited the previous line's remainder
- **`laravelcrm:v2` was broken on the v1 → v2+ upgrade path.** `fix_line1_nullable_on_laravel_crm_addresses_table` hardcoded the `crm_addresses` table name instead of reading `db_table_prefix`, so a host on any other (or an empty) prefix halted the migrate run — which then cascaded into missing `feature_statuses` and `pipeline_stage_probabilities` on the seeders that followed. The command also passed an unsupported `--force` to `flasher:install`, which already wipes and rebuilds `public/vendor/flasher/` on its own. Alongside those: renames now run before migrations, migration stubs are force-published so previously broken published copies are refreshed, nine dangling stub references were pruned from the service provider, the customer / organization stubs gained idempotency guards so a re-run against an already-renamed database no longer fails, and the corrupted `add_customer_to_laravel_crm_deals` stub — which was writing `url` columns across many unrelated tables — is repaired
- **Option-backed custom fields could not be saved.** `select`, `radio` and `checkbox_multiple` values are stored as the `FieldOption` id, but the sample data seeder wrote the option's *value* string, so editing any record carrying one failed `Rule::in([option ids])` — and for `checkbox_multiple` the errors landed on `fields.N.*` keys that no input rendered, so the form silently did nothing on save. Legacy option-value strings are mapped to ids on hydration, the wildcard keys gained messages and attributes, `checkbox_multiple` renders its errors, display falls back to matching by value, and the seeder writes ids
- **Masked money values were stored unnormalised.** Money inputs are masked in the UI, so a value such as `"$1,234.56"` reached the model mutators and services as a formatted string; multiplying it by 100 raised `A non-numeric value encountered`, or a `TypeError` on an empty value, when saving quotes, orders, invoices, purchase orders and deals. New `Support\Money` normalises a user-supplied value to a float or to integer cents, and every money mutator and the services' tax and amount-due arithmetic route through it
- **The line item totals footer zeroed out and stayed there.** `updatedProducts()` reset `sub_total`, `tax` and `total` before returning early for any update that replaced the products array wholesale rather than editing one `{index}.{attribute}` — and the sum itself cast the masked input values, so `"14,000"` counted as `14`. Totals are now always summed from the lines through `Money::toFloat`, derived from the lines on mount so a stale stored total cannot mask them, and dispatched when a row is added
- **Cancelling an inline activity edit did not restore the fields.** `edit()` snapshotted the form values into a *private* `$revert` array, which Livewire does not dehydrate — and `edit()` and `cancel()` are separate requests, so the snapshot was always empty by the time `cancel()` ran. On calls, meetings, lunches and tasks that made Cancel a silent no-op, with the edits left on screen as though they had been kept; on notes it was worse, `cancel()` indexed `$this->revert['content']` directly and threw `Undefined array key`. `mount()` and `cancel()` now share a private `hydrateFromRecord()`, so cancel means "discard the edits and re-read the record" — no state has to survive the round trip, and the fields are right even if someone else edited the record meanwhile
- **`LeadCreate::mount()` threw on a null pipeline stage.** The lookup is null-safe now, so a lead pipeline with no stages renders the form rather than a 500
- **The brand logo did not render in generated PDFs.** DomPDF will not fetch an `http(s)` URL unless the host enables `dompdf.enable_remote`, which is off by default — so the raw storage path the templates wrapped in `asset('storage/...')` produced a broken-image box on every render. New `Support\PdfLogo` reads the file off the `public` disk and inlines it as a base64 `data:` URI, needing no host configuration; it is applied at all 14 PDF render sites. A missing logo file now resolves to `null` so the templates fall back to the organisation name as text rather than a broken image. The Settings → Templates preview was unaffected because it already inlined the file, which is why this went unnoticed. The portal's on-screen views and campaign emails keep the `asset()` URL, which browsers and mail clients fetch fine
- **PDF template thumbnails are served from the package.** The Templates picker linked them through `asset()` behind a `file_exists(public_path(...))` check, so any host whose published assets predated the artwork silently degraded to text-only placeholders. They now resolve through a settings-gated route that prefers the host's published copy and falls back to the copy inside the package
- **`db_update_*` flags are read and written install-wide.** They describe the schema, which is install-wide, but they went through `BelongsToTeamsScope` — and a console command has no authenticated user and so stamps no `team_id`. `laravelcrm:install` and `laravelcrm:update` therefore wrote rows a teams host could never see: every team got its own copy seeded at `0`, and a freshly installed or freshly updated install reported database updates it had already applied. New `SettingService::setInstallWide()` drops the team scope and rewrites every row of the same name, so per-team duplicates left by older versions clear too; a flag counts as pending when *any* of its rows holds `0`, so a stale duplicate cannot mask a genuinely outstanding update
- **The updates page compared versions as raw strings.** `'2.2.0' >= '2.10.0'` is `true` in PHP — it compares character by character — so the page claimed the install was up to date and stopped offering the update the moment the minor version reached double digits. Both comparisons use `version_compare()` now and are derived from one computed value so they cannot drift out of being exact inverses. The page also reads through `app('laravel-crm.settings')` rather than two inline `Setting::where(...)` lookups, and `laravel-crm.updates.index` gained a `can:view crm updates` gate, matching the sidebar link that has always carried one
- **A feature status could be deleted while features still pointed at it**, orphaning them on the board; the delete is refused with a message now. Clearing the "default status" flag is also scoped to the current team, so marking a default on one team no longer unsets every other team's
- **The invitation email resolved the team name badly on hosts without Jetstream.** It goes through the configured host team model with sensible fallbacks now
- **The Pending Invitations tab is gated on `create crm users`**, matching the Invite button beside it, and the `team_user` insert on accept is deduplicated so accepting cannot add a second pivot row
- **The teams dropdown is gated on `config('laravel-crm.teams')`** rather than on the modules Blade directive, so a host running the CRM single-tenant no longer sees a switcher for teams it does not have
- `product-attributes` routes were 403 for every user including Owner: the route parameter was named `{productCategory}` while the `can:` guard read `productAttribute`, so the gate was handed `null` and resolved no policy
- **The deal / quote / order `products` sub-resource groups asked for a permission they were designed not to need.** Each route carried a per-route `can:view,{param}` / `can:update,{param}` guard underneath the group's `can:manageProducts,<Model>`. `can:update` resolved to the same `edit crm <entity>` check as `manageProducts` and was pure duplication; `can:view` resolved to `view crm <entity>` — and `manageProducts` exists precisely so that line items key off the parent's **edit** permission and nothing else. A custom role built under Settings → Roles holding edit-but-not-view could open a deal's form and then `403` on the line items embedded in it. The group gate is now the single rule, which is what the shipped roles and the tests always described
- Every method on `DealProductController` / `QuoteProductController` / `OrderProductController` now type-hints its parent, so a nonexistent parent 404s at the binding, and `$id` lands on the parameter it names — with two route parameters and neither bound, arguments were passed positionally and `show($id)` was handed the parent's key rather than the product's

### Security
- **Authorization is now enforced on every mutating Livewire action and CRM route** — every action now checks the same Spatie permission the UI already advertised via `@can`. Previously the Blade layer hid buttons a user could not use, but the Livewire components behind them did not re-check on the server, so any user who could reach a CRM page could invoke its actions directly over the Livewire endpoint regardless of role.
  - `$this->authorize(...)` added to 165 mutating actions across 117 Livewire components covering leads, deals, quotes, orders, invoices, deliveries, purchase orders, products, tasks, people, organizations, notes / calls / meetings / lunches / files, settings lookups, chat, imports, templates, and campaigns
  - `can:` middleware added to the previously ungated `activities/*` route group and the deal / quote / order `products` sub-resource groups
  - Cross-team user deletion and non-Owner `Owner` role assignment now blocked; the users listing is scoped to the current team so the visible set matches the actionable set
  - 38 `@can` / `@canany` gates added across 20 Blade views, and kanban cards are no longer draggable without the matching `edit` permission (they previously dragged, then 403'd on drop)
  - New `ActivityPolicy`; the orphaned `ProductAttributePolicy` is now registered (it existed but was never wired up, so every `ProductAttribute` authorization check silently fell through to deny)
  - `ActionAuthorizationCoverageTest` added as a regression guard — a mutating Livewire action without a guard or a documented exemption fails the suite by name
  - **No new permission name is introduced.** Stock Owner and Admin receive `Permission::all()`, and Manager and Employee hold create / view / edit / delete on the core CRM entities, so no seeded role loses access it previously exercised (see the upgrade guide for the exact per-role breakdown)
  - **Upgrading — re-run the permission seeding first.** Installs that have upgraded over time without re-seeding may be missing later-release permissions (`crm monitors`, `crm features`, `crm email-campaigns`, `crm sms-campaigns`, `crm chat`, `crm activities`) and will start returning `403`. Run `php artisan laravelcrm:update` (or `db:seed --class=...\LaravelCrmTablesSeeder`) to create any missing permission rows — the seeder is `firstOrCreate` + `givePermissionTo` throughout, so it is idempotent and revokes nothing. On multi-tenant (`teams`) installs, follow it with `php artisan laravelcrm:permissions`, which fans the global CRM roles out to each team; that command creates no permissions of its own and exits with an error when teams are disabled. Custom view-only roles built under Settings → Roles will correctly lose actions they could previously perform, and hosts with a trimmed `config('laravel-crm.modules')` will `403` on the disabled module. See [docs/upgrading.md](docs/upgrading.md) for the full guide.
  - **Ships as a minor release, not a patch** — it changes observable behaviour for existing users
- **Owner-escalation vetting is centralised in `Role::assignableBy()`.** Roles arriving from user creation, user editing, invitation *and* CSV import are all vetted through one predicate now, so a non-Owner cannot grant `Owner` by any route. Previously each site made its own decision and they disagreed
  - `Role::assignableBy()` layers the Owner check onto `assignable()`, so the role dropdowns, the `AssignableRole` validation rule and `UserInvite` share one predicate and cannot offer a role the caller may not hand out. A null caller (console, queue, unauthenticated) is treated as not an Owner
  - **`UserImport` resolved roles with a bare `Role::where('name', $csvColumn)` and `Role::find($this->defaultRole)`.** Both inputs are caller-controlled, so anyone holding `create crm users` could import `role=Owner`, a host-application role such as `super-admin`, or a role belonging to another tenant. Both go through `assignableBy()` now, and an unassignable role is dropped rather than failing the row. Its role dropdown also filtered on `where('team_id', currentTeam->id)`, which rendered empty under teams (the seeded roles carry `team_id => null`) and 500'd for a user with no current team — the options offered and the values accepted can no longer diverge
  - `UserController::store/update` and `UserCreate::save` resolve and vet the role **before** the user row is written. A blocked escalation previously aborted after `forceCreate()`, leaving an orphaned role-less user and burning the email address against the unique index
  - `UserEdit` prefilled its role from the unfiltered Spatie `roles()` relation, so a host-application role or an Owner being edited by a non-Owner was silently offered back
  - `UserIndex::users()` team scoping no longer 500s on a host that enables `laravel-crm.teams` without shipping Jetstream's `team_user` pivot (Spark Classic names it `team_users`), and stops hiding a team owner from their own user list — Jetstream keeps owners out of the pivot and merges them back in via `Team::allUsers()`

## 2.3.0 - 2026-05-31
### Added
- **Feature voting & feedback portal** — public roadmap board where customers and team members can submit feature requests, vote, comment, and follow status changes
  - New entities: `Feature`, `FeatureStatus`, `FeatureComment`, `FeatureVote`, `FeatureView`
  - Admin surface under `/crm/features`: list, kanban board grouped by status, show, create, edit, voters list
  - Public portal under `/p/features`: board view, individual feature page, submit form, voting and commenting (gated by sign-in)
  - **Charts on the show page** — votes-over-time and views-over-time displayed side by side, with selectable period (7 / 30 / 90 / 365 days)
  - **View tracking** with per-visitor de-duplication (configurable via `LARAVEL_CRM_FEATURES_VIEW_DEDUP_MINUTES`)
  - Notifications: `FeatureSubmittedNotification`, `FeatureStatusChangedNotification`, `FeatureCommentPostedNotification`
  - Default statuses seeded: Under Review, Planned, In Progress, Completed, Declined
  - Module toggle `features` and Blade directive `@hasfeaturesenabled`
  - `FeaturePolicy` and permission seeding for view / create / update / delete / manage-statuses
- **Uptime & SSL monitoring module** — track external HTTP/HTTPS endpoints from inside the CRM
  - New entities: `Monitor`, `MonitorCheck`
  - Admin surface under `/crm/monitors`: list with 7-day performance sparkline, show page with response-time bar chart (24h / 7d / 30d / 90d / 365d), CRUD forms
  - Configurable per-monitor: URL, method, expected status code, check interval, timeout, performance threshold, custom request headers/body, SSL expiry alert window
  - SSRF guard rejects loopback/private/reserved targets by default (override via `LARAVEL_CRM_MONITORING_ALLOW_PRIVATE_TARGETS`)
  - Response time measured via Guzzle `on_stats` transfer time (more accurate than wall-clock)
  - Queued `RunMonitorCheck` job + `laravelcrm:monitor-check` console command (scheduled via the package scheduler)
  - Mail notifications for downtime and SSL expiry alerts
  - Module toggle `monitoring` and `MonitorPolicy` / `MonitorCheckPolicy`
- **Public portal redesign** — rebuilt the entire portal layout on Vite + Tailwind v4 + DaisyUI v5 + MaryUI
  - New top navbar with logo, theme toggle, and auth-aware actions
  - Centred main container, toast notifications, and a footer
  - Public quote, invoice, and purchase-order show pages refactored to the new stack
  - Portal auth scaffold (login / register) gated by `LARAVEL_CRM_PORTAL_ALLOW_REGISTRATION`
- **File upload improvements**
  - Drag-and-drop dropzone affordance on the file-upload component, with inline selected-file preview and remove control
  - Upload progress bar
  - Per-component `size` and `allowed-types` properties enforced via Livewire validation rules
  - Translation keys for max-size and allowed-types hints
  - Upload now deferred until the upload button is clicked (no auto-submit on file pick)
  - Captures uploaded-file metadata before `store()` to avoid loss after the temporary file is moved
- **Installer module selection prompt** — `laravelcrm:install` now asks which optional modules to enable, with `--modules=all` and `--modules=leads,deals,...` flags for non-interactive installs
- **`@hasfeaturesenabled` Blade directive** for gating UI by the `features` module
### Changed
- **Sample data seeder** expanded to include 10 sample features with hundreds of votes spread across the last 90 days, and realistic comments
- Sample monitors added to the seeder
- Currency support added to float helpers
- `checkbox_multiple` custom fields now render as checkboxes (was rendering incorrectly as a select)
- Tightened spacing between `checkbox_multiple` options to match `mary-radio` styling
- People index `name` sort key now correctly maps to `last_name`
- Feature title in show header no longer double-encodes HTML entities
- `FeatureStatus` colors normalised so badges render consistently
- Monitor list drops the URL column and falls back to host when name is empty
- Monitor performance threshold rendered as a dotted line on response-time charts
- Monitor form expanded with hints, suffixes, and a threshold field; required fields and labels tightened
- Quote / order / invoice / purchase-order product line UI repaired:
  - `wire:model.live` restored on product select for auto-populating price
  - Tax and amount recalculate when editing price or quantity
  - Model-products keyed correctly on order, invoice, and purchase-order forms
- `flasher:install` now runs silently inside the CRM installer
- Hardened API V2, monitors, and feature-status colour input against SSRF / CSS injection / cross-team access
### Fixed
- Label filter SQL error on index pages
- Monitor name column now nullable; underlying error surfaced when monitor save fails
- `CarbonImmutable` accepted in monitor chart helpers
- Sample data seeder now uses synthetic voter IDs for feature votes (avoids FK/uniqueness conflicts and supports portal-visitor votes)

## 2.2.1 - 2026-05-23
### Fixed
- PDF save directory not created before writing invoice/quote/purchase-order PDF attachments (`file_put_contents: failed to open stream: No such file or directory`)
- Portal routes (quotes, invoices) returning 401 — moved out of authenticated CRM middleware group into own `web`-only route group so signed links are publicly accessible
- Missing portal route for purchase orders (`laravel-crm.portal.purchase-orders.show` not defined) — added `PurchaseOrderController`, portal view, and routes under `/p/purchase-orders`
- PHPFlasher v2 API compatibility — replaced `flash($msg)->success()->important()` chained calls with `flash()->success($msg)` across all controllers (v2 no longer supports chaining type/importance methods on the returned `Envelope`)
- Flash notifications appearing behind the fixed-top navbar on portal pages — bumped `.fl-wrapper` z-index above Bootstrap's navbar in the portal layout
- Missing `invoice_sent` and `purchase_order_sent` lang keys

## 2.2.0 - 2026-05-22
### Added
- **REST API (v2)** — Sanctum-authenticated JSON API mounted at `/crm/api/v2`
  - Full CRUD for 8 entities: leads, products, organizations, people, deals, quotes, orders, invoices (with nested line items on quotes/orders/invoices)
  - Auth endpoints: `POST auth/token`, `GET auth/me`, `DELETE auth/token`
  - `laravel-crm-api` rate limiter (60 req/min/user authenticated, 30 req/min/IP unauthenticated)
  - Multi-tenancy support via optional `X-Team-ID` header
  - Ops artisan command `laravel-crm:api-token` for issuing tokens from the CLI
- **Page titles** across the entire UI — every CRM page now sets a descriptive `<title>` (dashboard, core CRM pipeline entities, sales, marketing, communication, operational, user/team/profile/updates, settings, chat-widgets)
- Filament plugin planning doc (`plan-filamentPlugin.prompt.md`)
### Changed
- **PHP minimum is now 8.2** (was 8.1)
- **Laravel minimum is now 11** (was 10)
- Hardened `auth/token` endpoint to return 422 on validation failures
- Improved PDF document styling
- Chat conversations are now only created when a visitor initiates the conversation (not on widget load)
- Updated sample data seeder
### Fixed
- Undefined `$title` variable when Livewire components call `->layout('laravel-crm::layouts.app')` directly (Xero/ClickSend integration pages)
- Deal pipeline bug
- Purchase order edit bug
- Settings address missing bug
- Product update bug when removing a price
- Download PDF buttons not working
- API: preserve Lead person/organization relations on partial PUT updates
- API: preserve Deal person/organization relations on partial PUT updates
- API: null-safe contact-update helpers in `PersonService` and `OrganizationService`
- API: null-safe `OrderService::updateOrderAddresses`

## 2.1.1 - 2026-05-17
### Added
- Optional CSV import fields for users: `email_verified_at`, `created_at`, `updated_at`, `last_online_at`, `mailing_list`
- Dark mode support for autocomplete dropdown backgrounds
### Changed
- Dispatch email campaign jobs to dedicated `email` queue
- Dispatch SMS campaign jobs to dedicated `sms` queue
- Make sample chat conversations recent (last 30 days) for a live demo feel
- Removed v1 docs from repo
- Updated AGENTS docs
### Fixed
- `taxName` undefined variable in invoice/purchase-order PDFs
- Refactored PDF render calls to use `app('laravel-crm.settings')->get(...)` pattern
- Missing `dateFormat` variable in PDF templates
- Added missing PDF blade templates (invoices, orders, purchase-orders, deliveries)
- Campaign job trait composition error (`$queue` property conflict with `Queueable`)
- `laravelcrm:update` command failing in test environments when tables pre-exist
- Address line 1 missing in some forms
- Sorting quotes by labels
- Null crash on updates page when version settings not seeded
- Default `email_verified_at` to null in user CSV import
- Sanitise NULL/blank date values in user CSV import to prevent Carbon parse exceptions
- Attribute type cast
- Double-namespaced `Carbon::Carbon::` introduced by bulk sed replace
- `CarbonImmutable` compatibility in sample data seeder
- Widened encryptable columns migration to fit encrypted payloads
- Sample data seeding date

## 2.1.0- 2026-06-14
### Added
- People & Organizations CSV import
### Fixed
- Missing migrations for chat conversation
- System check

## 2.0.0 - 2026-05-13
### Added
- Support for Laravel 12 & 13
- Web / In-app Chat
- Email Marketing
- SMS Marketing
### Changed
- Complete rewrite of the application using the TALL stack
- TALL stack = Tailwind, Alpine, Laravel & Livewire

## 1.4.1- 2025-08-05
### Fixed
- Bug with default quote item ordering

## 1.4.0 - 2025-06-14
### Added
- More details on autocomplete dropdowns

## 1.3.4 - 2025-0609
### Fixed
- Fixed bug when uploading files
- Fixed bug when deleting activity and the component not refreshing

## 1.3.3 - 2025-05-24
### Fixed
- Fixed bug when adding new emails, phone numbers and addresses and setting as primary

## 1.3.2 - 2025-05-06
### Added
- Better support for Jetstream teams
### Fixed
- Typo in task reminder with organization link

## 1.3.1 - 2025-04-07
### Fixed
- sortBy bug when creating new quotes, orders, invoices, deliveries & purchase orders

## 1.3.0 - 2025-04-04
### Added
- Quote, Order, Invoice, Delivery & Purchase Order Item order drag & drop
### Fixed
- Fixed issue with Lead, Deal & Quote board drag & drop ordering

## 1.2.3 - 2025-02-25
### Added
- Cache settings in view composer
- Create & add another PO from orders
### Changed
- Updated invoice payment instructions
- Unallocated option for leads, orders, etc
- Don't paginate boards
### Fixed
- Missing pipeline on lead to deal conversion
- Archive command added to provider
- Handle invalid payload on decrypt
- Issue with searching on related fields
- Missing client relation on person model

## 1.2.2 - 2024-08-25
### Fixed
- Kanban board search
- Search when not using encrypted fields
- Bug when custom field has been deleted

## 1.2.1 - 24-08-24
### Fixed
- Force seed pipeline settings

## 1.2.0 - 2024-08-24
### Added
- Kanban boards
- Custom Fields
- Disabled double click on form submits
- Lead prefix
- Deal prefix
### Changed
- Improved logo sizing on pdfs
- Vertical navigation for settings
- Imporved updating process
### Fixed
- Unreject quotes functionality
- But when added organization
- Version check

## 1.1.0 - 2024-06-17
### Added
- Support for Laravel 11
- Product barcode
- Create multiple purchase orders from an order
- Show purchase orders tab on orders
- Custom fields to various models
- Download, show and send Xero invoices
- Search invoices, deliveries & purchase orders
- Email purchase orders
- Delivery types
### Changed
- Product code renamed as SKU
- Updates to custom fields
- Updated purchase order PDF
- Added setting for checking for global field scope
- Updated totals, tax totals checks
### Fixed
- Edit/delete purchase orders
### Removed

## 1.0.0 - 2024-03-09
### Added
- Comments on invoice lines
- Purchase orders
- Purchase order Xero integration
- Some statistics totals widgets on dashboard
- Set default tax rate when creating products
- Setting to disable adding products dynamically when creating quotes, orders, invoices
- Added VAT / Sales Tax number
- Added some extra fields to organisations
- Email validate helper
- Tax type on tax rates
### Changed
- Updated form request validation on settings
- Moved global view settings to view composer
- Updated some setting variable names to avoid conflicts
- Don't apply the teams scope when using Laravel Nova
- Order search results on leads, orders & quotes by latest
### Fixed
- Issue when query string too long when many filters added
- Allow null tax name and rate on settings
- But in multi-tenant mode when adding orders
- Bug when adding invoice line items
### Removed
- Duplicated notes tab removed
- Auth checker package removed

## 0.19.10 - 2023-09-25
### Added
- Phone, emails & address to settings and users
- VAT/ABN to settings
- Added setting to disable update notifications
- Address multiple lines helper
### Changed
- No longer adds zero quantity items to deliveries
### Fixed
- Adding new organisation or person bug when creating invoice
- Produce code required to post products to Xero api

## 0.19.9 - 2023-09-04
### Fixed
- Database update for tax amounts

## 0.19.8 - 2023-09-04
### Added
- Tax rates and tax amount added to quote products, order products & invoice lines
- Indicate on products whether exist in Xero items
### Fixed
- Bug with create new products setting when creating quotes, orders, invoices
- Tax rate show view
### Removed
- Save/Cancel buttons on product category show view

## 0.19.7 - 2023-09-01
### Changed
- Switched cs from laravel to prs12
### Fixed
- Related contacts bug when deleting peron or organisation
- Bug when allowing null value on custom field
- Fixed bug by disabling create new labels when adding leads, contacts, etc

## 0.19.6 - 2023-08-29
### Fixed
- Error when sending quotes and missing organization name setting
- Error when deleting custom fields and attached models
- Error when showing deliveries when order has been deleted
- Ensure address isset on pdf before displaying
- Error on PDF when person not set

## 0.19.5 - 2023-08-29
### Fixed
- Consider soft deleted models when incrementing numbers

## 0.19.4 - 2023-08-28
### Added
- Delivery number
### Fixed
- Copying billing & shipping address from quote to order
- Copying shipping address from order to delivery

## 0.19.3 - 2023-08-28
### Added
- Show quote orders
- Show order invoices
- Show order deliveries
### Changed
- Update command for order related deliveries

## 0.19.2 - 2023-08-28
### Fixed
- Version 0.19.1 database update check

## 0.19.1 - 2023-08-28
### Changed
- Now using Laravel Pint and Laravel preset for code style
- Create multiple invoices from an order
### Fixed
- Typo on quote show view
### Removed
- Travis config
- cs fixer config

## 0.19.0 - 2023-08-25
### Added
- Update command for updating database
- Make some of the models optional with config setting
- Show related contact activity setting
- Client search
- Using Pint and Laravel preset for code style
- Tax rates setting
- Invoice contact details setting
- Check app is running on correct subdomain setting
- Added setting default config
- Show users with update permissions update alerts
- Send task, call, meeting and lunch reminder emails
### Changed
- Add related contacts to person and use contacts relation
- Update some dependencies for Laravel 10 support
- PDF download filenames updated
- Default invoice, order & quote number set to 1000
- Allowing products to be added during order, quote, invoice create
### Fixed
- Disabled settings no longer throws error
- Bug when no activity
- Support for removed Jetstream personal team
- Invoice title fixed
- Missing product on invoice
- Invoice due badge
- Timezone global view share
- Tax amount on invoice lines
- Validation on phone number & email type
### Removed

## 0.18.1 - 2023-06-04
### Added
- Laravel 10 support

## 0.18.0 - 2023-06-02
### Added
- Show product code on quote, order & invoice lines
- Default sales account for xero integration
- Purchase & sales account codes on products
- Quote prefix setting
- Order prefix setting
- Indicate related invoice order
- Indicate related quote on order
- Split quote into multiple orders
- Split order into multiple deliveries
- Added checks on totals and indicted when errors
### Changed
- Activate select2 when adding quote, order & invoice items
- Improved PDF formatting
### Fixed
- Copy reference to invoice created from order
- Bug with deleting notes & related activity
- Bug with issue & due dates on xero invoices
- Fixed error when creating order without a quote
- Don't show unordered list when zero notes, removes extra padding above tabs

## 0.17.1 - 2023-04-23
### Added
- Date & time format setting
- Option to show specific addresses on orders
### Fixed
- Missing invoice number, issue and due date on PDF
- Missing delivery date on delivery PDF
- Bug with non numeric values in price & quantity on quote, order, invoice items
- Bug when missing address and creating or editing orders
- Bug when settings have no value

## 0.17.0 - 2023-04-12
### Added
- Number formatting on quotes, orders & invoice items
- Add products to xero when adding to crm
- Add reference to xero invoice
- Row delete on quote, order & invoice items
- Added received by on deliveries
- Added delivery contact to delivery pdf
- Added pdf attachment to send quotes email
- Added pdf attachment to send invoices email
- Indicate if a contact is in xero
- Indicate required fields
- Customer on orders
- Added expected and actual delivery dates
- Added customer to leads, deals, quotes & orders
- Create leads, deals, quotes & orders from customers, organisations & people
### Changed
- Load select2 options from data array
- Quote, Orders & Invoice PDF formatting
- Improved title generation on leads & orders
- Client now called customer
- Invoice number not required when using xero integration
### Fixed
- Fixed quote to order error
- Fixed error on pdf when contact person not set
- Fixed organisation name on invoice pdf
- Fixed support for db seeder when using teams
- Fixed bug showing delivery when order is deleted
- Fixed bug on lead form fields

## 0.16.0 - 2023-03-12
### Added
- Menu icons
- User model relations trait
- Client model
- Invoice generation in xero integration
- Billing & shipping addresses on orders
- Shipping address on Deliveries
### Changed
- No text wrapping on responsive tables
- Quote items now using Select2
- Order items now using Select2
- Invoice lines now using Select2
- Improved layout for quote items, order items & invoice lines
### Fixed
- Typo in delivery products migration
- Bug when retrieving related contacts by type
- Bug with decimal missing from product pricing in xero integration
- Layout issues fixed on smaller screens

## 0.15.0 - 2023-02-24
### Added
- Usage request logging
- Custom fields and field groups
- Disable UI setting
- Deliveries
- Quote, Order, Invoice & Delivery PDF downloads
- Default Quote & Invoice Terms setting
### Changed
- Use mail template for outgoing emails
### Fixed
- Validate signed urls for quotes and invoices
- Only run xero schedule commands with integration enabled
- Fixed multi-tenant xero connection
- Increase url fields size on usage requests table

## 0.14.1 - 2023-01-20
### Added
- Laravel Breeze profile section support
### Changed
- Completed the CLI installer

## 0.14.0 - 2023-01-17
### Added
- Invoicing

## 0.13.0 - 2023-01-06
### Added
- Orders
- Calls, meetings and lunches
- Logo and favicon
### Changed
- Merged notes and tasks into activities
### Fixed
- Button background colors
- Zero tasks, notes and orders

## 0.12.2 - 2022-12-10
### Added
- Lead source observer
- Invoices permissions
- Retain filters when searching
- Return to search results
### Changed
- Only run xero scheduled tasks when relevant setting is true
- Moved model filters to a modal for better UX
- Set multi-select max height
### Fixed
- Xero middleware check if auth user before setting tenant id
- Sorting working with encrypted table fields
- Default owner user filter
- Support for browser back button with search

## 0.12.1 - 2022-12-03
### Added
- Aggregated notes
- Support for xero integration multi-tenancy
### Changed
- Quote items in a table
- Disable autofill on noted_at field
### Fixed
- Xero integration when using teams
- Deleting of activity when notes, tasks or files deleted

## 0.12.0 - 2022-11-19
### Added
- Quote builder
- Send quotes
- Accept/Reject quotes
- Tasks
- Files upload
- Xero integration
- Noted at field on notes
- Pin notes
- Toast notifications
- Timezone setting
- Logo setting
### Fixed
 - Support for country domains when using subdomain
 - Issue with spatie permissions when conflicting tables exist
 - Various minor bugs and typos

## 0.11.0 - 2022-09-03
### Added
- Laravel 9 support
- Default settings in config
- Better subdomain support so not to conflict with other routes
- Noted at datetime on notes
### Changed
- Replaced countries package for Laravel 9 support
### Fixed
- Laravel 6 support
- PHP 7 support
- Team settings
- Bug when not using teams support causing issue with permissions and seeder

## 0.10.1 - 2022-03-22
### Fixed
- Issue with middleware affecting access to non-crm API

## 0.10.0 - 2022-03-11
### Added
- Link to owner profile on contacts
- Clear filters button
- Sort functionality on filters where available
- Auto build lead title
### Fixed
- Remove organisation from a person
- Problem when query has joins and using teams 
- https://github.com/venturedrake/laravel-crm/issues/33
- https://github.com/venturedrake/laravel-crm/issues/34

## 0.9.9 - 2021-12-15
### Added
- Show related notes from related contacts
### Fixed
- Notes when using teams

## 0.9.8 - 2021-12-08
### Fixed
- Issue with loading team roles, settings when not using teams mode

## 0.9.7 - 2021-11-27
### Fixed
- Issue with adding owner role when creating new team

## 0.9.6 - 2021-11-24
### Added
- Related organisations and people
- AU & GP language variables

## 0.9.5 - 2021-11-16
### Fixed
- Missing command from service provider

## 0.9.4 - 2021-11-15
### Added
- Ability to add notes to leads, deals & contacts
- Auth logging
- Organization types
- Search option on multiselect search filters
### Fixed
- Incorrectly names morph fields on notes table
- Typo in lang file
- Formatting of delete button on phone, email and addresses

## 0.9.3 - 2021-11-05
### Changed
- Filters now use post request and stored in session

## 0.9.2 - 2021-11-03
### Fixed
- Address types migration command

## 0.9.1 - 2021-11-03
### Fixed
- Missing command in service provider

## 0.9.0 - 2021-11-02
### Added
- Model audit logging
- Config for spatie permissions
### Fixed
- Address types teams support

## 0.8.1 - 2021-10-28
### Fixed
- Editing roles in teams mode

## 0.8.0 - 2021-10-27
### Added
- Spatie permissions team support
- allTeams scope
### Fixed
- Search filter scope
- Problem with team permissions cache

## 0.7.2 - 2021-10-20
### Added
- Added owner and label browsing filters
### Changed
- Use owner rather than assigned to field
### Fixed
- Issue with address and contact types migrations
- Search leads and deals
- Settings menu active main menu issue
### Removed

## 0.7.1 - 2021-10-08
### Added
- Name field on address
### Fixed
- Issue with copying labels to teams
### Removed
- Don't set a team if not using teams

## 0.7.0 - 2021-09-24
### Added
- Labels admin
- Labels description
- Multiple contact addresses
- Mutliple contact phone numbers
- Mutliple contact emails
- Fax number type
- Select2 for labels

## 0.6.8 - 2021-09-12
### Fixed
- Roles & Permissions team owner role missing

## 0.6.7 - 2021-09-12
### Added
- Roles & Permissions team support

## 0.6.6 - 2021-09-03
### Changed
- Default field level encryption security setting to false
### Fixed
- Issue with table field size when using field level encryption

## 0.6.5 - 2021-08-29
### Fixed
- Issue with user policy when user in models directory

## 0.6.4 - 2021-08-13
### Changed
- Dual listbox for managing crm team users
### Fixed
- Show crm team users only

## 0.6.3 - 2021-07-29
### Fixed
- Issue with publishing migrations

## 0.6.2 - 2021-07-28
### Added
- blade directives to show/hide CRUD buttons
### Fixed
- Missing lang keys
- Bug where converted leads were still showing
- Hide on team users from latest online users dashboard widget

## 0.6.1 - 2021-07-15
### Fixed
- Users in teams

## 0.6.0 - 2021-07-14
### Added
- Support for Jetstream/Spark teams
### Fixed
- Model observers - https://github.com/venturedrake/laravel-crm/issues/29
- Assign role instead of sync - https://github.com/venturedrake/laravel-crm/pull/28

## 0.5.1 - 2021-05-31
### Fixed
- Missing key in lang file

## 0.5.0 - 2021-05-31
### Added
- Language support
### Fixed
- Bug when converting lead to deal

## 0.4.0 - 2021-05-21
### Added
- Products & product categories
- Product & product category permissions
### Fixed
- Issue with editing a role name
- Issue with dashboard chart

 ## 0.3.1 - 2021-05-12
### Added
- Version check on updates route

## 0.3.0 - 2021-05-11
### Added
- Dashboard
- team_id to models
### Removed
- User model class

## 0.2.7 - 2021-04-04
### Fixed
- Conflict with Laravel 8 Jetstream teams route

## 0.2.6 - 2021-04-26
### Fixed
- Conflict with Laravel 8 default routes

## 0.2.5 - 2021-04-25
### Added
- Support for Laravel 8 App\Models\User
- Config file comments and updated readme
### Fixed
- Conflict with default Laravel auth routes

## 0.2.4 - 2021-04-23
### Fixed
- Issue with timestamp on published migrations

## 0.2.3 - 2021-04-23
### Fixed
- Issue with migrations being before spatie permissions

## 0.2.2 - 2021-04-23
### Fixed
 - Typo in readme
 - Issue with order of published migrations

## 0.2.1 - 2021-04-22
### Changed
 - Moved lead, deal, person, organisation, users & team views to partials & components
### Fixed
 - Bug with LeadPolicy
 - Bug with checking user on team

## 0.2.0 - 2021-04-15
### Added
- Roles / Permissions
- Traits HasCrmAccess & HasCrmTeams for App\User model

### Changed
- Contacts created when adding leads
- Use the App\User model by default

### Fixed
- New contact badge
- Role not required when editing user
- Check if settings table exists and create if not
- Version check bug
- btn hover style on table rows
- form group for crm access toggle

### Removed
- VentureDrake\LaravelCrm\Models\User model

## 0.1.6 - 2021-04-07
### Changed

- Updated crm middleware group

## 0.1.5 - 2021-04-01
### Fixed

- Bug with seeder not working after assets published

## 0.1.4 - 2021-04-01
### Changed

- Support for Laravel 7/8
- Livewire support for Laravel 7/8

## 0.1.3 - 2021-04-01
### Removed

- Livewire dependency

## 0.1.2 - 2021-03-19
### Added

- Version checking

## 0.1.1 - 2021-03-19
### Removed

- Disabled seeding sample data

## 0.1.0 - 2021-03-18
### Added

- Leads
- Deals
- People
- Organizations
- Users
- Teams