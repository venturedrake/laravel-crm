# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What This Repo Is

A Laravel **package** (`venturedrake/laravel-crm`) that installs a full CRM into any Laravel application. All source lives under `src/` with namespace `VentureDrake\LaravelCrm\`. Supports Laravel 11–13, PHP 8.2+, Livewire 3–4.

This package is developed in a **multi-project workspace**. Changes here take effect immediately in host apps (via Composer path repository) — no publish step needed for code:

| Project | Path | Purpose |
|---|---|---|
| **This package** | `/Users/andrewdrake/Packages/laravel-crm` | All CRM source code |
| **Laravel 12 host** | `/Users/andrewdrake/Sites/laravel-12-crm-v2` | Primary dev/test host |
| **Premium host** | `/Users/andrewdrake/Sites/laravel-crm-premium` | Laravel 11 + Jetstream + Xero |

## Commands

```bash
# Frontend
npm run dev          # Vite watch mode
npm run build        # Production build (outputs to public/vendor/laravel-crm/)

# PHP code style
composer format      # Run Laravel Pint formatter
composer format-test # Dry-run formatting check

# Tests (Pest, not PHPUnit — uses testbench, SQLite in-memory)
composer test
composer test-coverage  # Generates HTML coverage report

# Key artisan commands (run from a host app)
php artisan laravelcrm:install              # Initial setup
php artisan laravelcrm:permissions          # Teams: bring old per-team role copies up to date
php artisan laravelcrm:consolidate-roles    # Teams: merge unchanged role copies into the shared roles (dry run without --force)
php artisan laravelcrm:sample-data          # Generate dev sample data
php artisan laravelcrm:add-user             # Add a user with CRM access
php artisan laravelcrm:encrypt              # Encrypt sensitive DB fields
php artisan laravelcrm:decrypt              # Decrypt DB fields
php artisan laravelcrm:address-types        # Seed address types
php artisan laravelcrm:contact-types        # Seed contact types
php artisan laravelcrm:organization-types   # Seed organization types
php artisan laravelcrm:fields               # Manage custom fields
php artisan laravelcrm:labels               # Manage labels
php artisan laravelcrm:email-campaigns      # Dispatch email campaigns (scheduled)
php artisan laravelcrm:sms-campaigns        # Dispatch SMS campaigns (scheduled)
php artisan laravelcrm:reminders            # Send reminder notifications (scheduled)
php artisan laravelcrm:update               # Check for/apply package updates
php artisan laravelcrm:archive              # Archive old records
php artisan laravelcrm:v2                   # V1→V2 migration helper
php artisan laravelcrm:xero                 # Xero integration utilities
```

## Architecture

### Layered Stack

```
Routes (src/Http/routes.php)
  → Controllers (src/Http/Controllers/)  ← return views/redirects only, no business logic
    → Views (resources/views/)           ← load Livewire components
      → Livewire (src/Livewire/)         ← all UI state and form logic
        → Services (src/Services/)       ← create/update orchestration
          → Models (src/Models/)         ← Eloquent + Observers
```

Repositories (`src/Repositories/`) are thin wrappers — put business logic in Services.

### Two Livewire Namespaces

- **`src/Livewire/`** — current components, registered with `crm-` prefix (e.g. `crm-lead-index`)
- **`src/Http/Livewire/`** — legacy sub-components, registered with short names (e.g. `live-lead-form`)

All components are manually registered in `LaravelCrmServiceProvider` (not auto-discovered). When adding a new Livewire component, register it there.

### Key Source Directories

| Directory | Purpose |
|---|---|
| `src/Models/` | 75+ Eloquent models, all extend `src/Models/Model.php` |
| `src/Services/` | Business logic for create/update (LeadService, DealService, etc.) |
| `src/Observers/` | 64 observers — generate IDs; about half also set the `user_created_id` / `user_updated_id` / `user_deleted_id` audit columns, and only some set `user_restored_id` (`DealObserver` and `LeadObserver` do not) |
| `src/Policies/` | 41 authorization policies, one per model |
| `src/Console/` | 18 artisan commands |
| `src/Livewire/` | Current Livewire components by domain |
| `src/Http/Livewire/` | Legacy inline/sub-components |
| `src/Traits/` | Shared traits for models and Livewire components |
| `src/View/Components/` | Blade components registered with `crm-` prefix |
| `src/Http/Helpers/` | Global helpers autoloaded via composer (SelectOptions, PersonName, etc.) |
| `src/Http/Middleware/` | 10 custom middleware classes |
| `src/Events/` | Broadcast events (e.g. `ChatMessageSent`) |
| `src/Listeners/` | Event listeners (e.g. `NewAuthDevice` for 2FA) |
| `src/Jobs/` | Queued jobs for campaign dispatch (email, SMS) |
| `src/Mail/` | Mailable classes (SendInvoice, SendQuote, SendPurchaseOrder, EmailCampaignMessage) |
| `src/Notifications/` | Reminder notifications (call, task, meeting, lunch reminders) |
| `src/Scopes/` | Query scopes (`BelongsToTeamsScope`) |
| `resources/views/livewire/` | Livewire component views |
| `resources/lang/` | i18n strings under `laravel-crm::` namespace |
| `database/updates/` | **New migrations go here** — real `.php` files, loaded via `loadMigrationsFrom`, run by a plain `php artisan migrate`. `laravelcrm:update` runs only these and the published stubs, never the host's migrations (`src/Support/CrmMigrations.php`) |
| `database/migrations/` | Legacy `.stub` files published to the host app. **Frozen — do not add to it or to the publish array in the service provider** |

## Model Conventions

| Convention | Detail |
|---|---|
| **Base model** | All models extend `src/Models/Model.php`, a thin Eloquent base that only defines `saveQuietly()`. There is no audit-log package; the audit trail is the `user_*_id` columns observers set |
| **Table prefix** | `getTable()` prepends `config('laravel-crm.db_table_prefix')` (default `crm_`) |
| **External IDs** | Routes use `external_id` (UUID set by Observer on `creating`), not integer PKs |
| **Human IDs** | Observers auto-generate `lead_id`, `quote_id`, etc. (e.g. `L1001`) |
| **Scheduled times** | Task `start_at`/`due_at` and call/meeting/lunch `start_at` come from `datetime-local` inputs and are stored as **wall-clock time in the CRM timezone** (`timezone` setting → `config('laravel-crm.timezone')` → `UTC`, via `src/Support/CrmTimezone.php`), not the app timezone. `Task` casts them with `src/Casts/CrmLocalDateTime.php`, which reads them as the correct instant (so `diffForHumans()` works) and converts any `DateTimeInterface` written to them. In queries compare against `CrmTimezone::wallClock(now())`, never a bare `now()`. System timestamps (`completed_at`, `created_at`) stay in the app timezone. Changing the CRM timezone setting reinterprets existing scheduled times. To display a system timestamp, use `CrmTimezone::formatDateTime()` (CRM timezone + `date_format`/`time_format` settings); never hard-code a format |
| **Money** | Stored as integers ×100 in **every** currency; set via `setAmountAttribute`; display with `crm_money($amount, $currency)` (`src/Support/Money::format()`), never a bare `money()`, which reads an integer as ISO minor units and so shows JPY 100× too big and KWD 10× too small. `tests/Feature/CrmMoneyHelperUsageTest.php` fails the build on a bare `money(` under `src/` or `resources/`. Pass the document currency to `Money::toInteger()` / `LineAmount` so zero-decimal currencies (JPY) round to whole units. A quote, order, invoice or PO line's unit price must be an amount its currency can hold (`Money::fitsCurrency()`, enforced by the `CurrencyPrecision` rule in the forms and the API): refuse a typed fraction of a yen or third decimal of a dinar, round a price the CRM fills in. Only a price carried over from a quote to an order or an order to an invoice, in the same currency, is kept as it was agreed. Every currency is stored to 2 decimals, so 3-decimal ones (KWD) refuse a third decimal, also in the Pay drawer, product and variation prices (`CurrencyPrecision::storedOnly()`, which leaves yen alone). An editable money input in a document currency gets its mask decimals from `Money::inputDecimals()`, or the digit is dropped before anything can refuse it |
| **Encryption** | Sensitive fields (names, emails, phones) encrypted via `HasEncryptableFields` trait; declared in `$encryptable` |
| **Observer bypass** | Use `saveQuietly()` (defined on base Model) to skip observers/events |
| **Multi-tenancy** | `BelongsToTeams` trait + `BelongsToTeamsScope` add global scope to `currentTeam` when `laravel-crm.teams=true`. A signed-in user with CRM access and no `currentTeam` sees no records (settings: only the install's own); guests, the console and users with neither CRM access nor a team are not scoped, and nor are users with no team on `laravel-crm.portal.*` routes. `Authenticate` and `HasCrmAccess` are Livewire persistent middleware, so component updates are checked like the page |
| **Products** | `Product` → `ProductVariation` → `ProductPrice`. `Product::productPrices()` is product-level rows only; variation prices also carry `product_variation_id`. Lines (deal, quote, order, invoice, PO) have an optional `product_variation_id`: price with `Product::unitPriceFor($variation, $currency)` (falls back to the product price), label with `displayName()` / `displayCode()` (`HasProductLineName`), never `->product->name` |
| **Custom fields** | `HasCrmFields` trait on relevant models; values stored in `FieldValue` records |

## UI Stack

- **Tailwind CSS v4** + **DaisyUI v5** (`@plugin "daisyui"` syntax in `resources/css/app.css`)
- **MaryUI** (`robsontenorio/mary`) — use `<x-mary-*>` components for UI elements
- **Livewire 3** with `#[Url]` attributes for query-string binding
- **Toast notifications** via `Mary\Traits\Toast` (already in `HasLeadCommon` and similar traits)
- **Icons**: ForkAwesome (`<x-forkawesome-*>`), Boxicons (`<x-bx-*>`), FontAwesome (`<x-far-*>` / `<x-fas-*>`)
- **JS globals**: `sortablejs` (kanban drag-and-drop), `vanilla-picker` (color picker), `Chart.js` (dashboard charts) on `window`
- **Rich text**: TinyMCE 7 for email template and campaign editors
- **Blade components** with `crm-` prefix: `crm-header`, `crm-delete-confirm`, `crm-board-card-menu`, `crm-index-toggle`, `crm-phones`, `crm-emails`, `crm-addresses`, `crm-searchable-select` (long fixed lists such as countries), `crm-custom-fields`, `crm-note`, `crm-timeline-item`
- All translatable strings: `ucfirst(__('laravel-crm::lang.key'))` — add keys to `resources/lang/`
- Theme: two DaisyUI themes (`light` / `dark`); primary `#05b3a9`, secondary `#6505B3`, accent `#B34105`

## Routing & Access Control

- All routes prefixed by `config('laravel-crm.route_prefix')` (default `crm`), named `laravel-crm.*`
- Protected by `auth.laravel-crm` middleware + Laravel Policies
- Public portal (no auth): `/p/quotes/{external_id}`, `/p/invoices/{external_id}`
- Chat widget embed: `/p/chat/{publicKey}` — served as iframe HTML, registered in `src/Http/chat-embed-routes.php` outside `web` middleware (no CSRF/session)
- Module toggles: `config('laravel-crm.modules')` array; Blade directives `@hasleadsenabled`, `@hasdealsenabled`, etc.
- Settings singleton: `SettingService` at `laravel-crm.settings`; shared to all views via `SettingsComposer`
- Subdomain support: `config('laravel-crm.route_subdomain')` (optional)

## Adding a New CRM Entity

1. Migration in `database/updates/` as a real timestamped `.php` file (not a `.stub`, and no service provider entry) with `crm_` prefix, include `external_id`, `team_id`, `user_created_id`, `user_updated_id`
2. Model in `src/Models/` extending base `Model`
3. Observer in `src/Observers/` — set `external_id` (UUID) and auto-increment `*_id` on `creating`
4. Policy in `src/Policies/` — register in `ServiceProvider::$policies`
5. Service in `src/Services/` with `create()` / `update()` methods
6. Repository in `src/Repositories/` (thin wrapper)
7. Livewire components in `src/Livewire/{Entity}/`: `EntityIndex`, `EntityShow`, `EntityCreate`, `EntityEdit` + `Traits/HasEntityCommon`
8. Controller in `src/Http/Controllers/` returning views
9. Routes in `src/Http/routes.php` under a named group
10. Views in `resources/views/{entity}/`
11. Register Livewire components and Observer in `LaravelCrmServiceProvider`

## Key Integrations

- **Xero**: `dcblogdev/laravel-xero` (pinned 1.1.3) — **optional**, in `suggest` + `require-dev`, not `require`. Every published version caps `guzzlehttp/guzzle` at `^7.9.3`, so having it in `require` made the package uninstallable on Guzzle 8 (i.e. a stock Laravel 13.32+ app). Because the `Dcblogdev\*` classes may be absent, **every runtime reference to one must go through `src/Support/XeroIntegration.php`** (`installed()` / `connected()`); a bare `Xero::isConnected()` is a fatal error on an install without the package. `tests/Feature/Support/XeroIntegrationTest.php` fails the build for any file under `src/` or `resources/` that reaches a `Dcblogdev\` class — by imported alias or fully qualified — without calling `XeroIntegration::installed()`/`::connected()` somewhere in that file. Imports and parameter type hints are exempt (PHP resolves neither eagerly, which is why `XeroTokenObserver` is safe). Comments are stripped with PHP's tokenizer before either half of the check runs, so naming the gate in a comment or docblock does not count as calling it. The check is per file, not per line, so a file that already has a legitimate guarded call will not flag a second unguarded one — keep new call sites inside an existing guard. Invoice and purchase-order line items take `ItemCode` / `Description` from `src/Support/XeroLineItem.php` (a variation's code only when a synced `XeroItem` already has it; variations are never created as Xero items). Mirror models in `src/Models/Xero*.php`; sync via observers; settings managed via `src/Livewire/Settings/Integrations/Xero/`
- **ClickSend SMS**: `src/Services/ClickSendService.php` — SMS campaign dispatch; settings keys `clicksend_username`, `clicksend_api_key`, `clicksend_default_from`
- **Spatie Permissions**: `laravel-crm.teams=true` requires Spatie teams mode. Roles and permissions are seeded by `LaravelCrmTablesSeeder`. With teams on, the seeded roles are shared rows with a null `team_id`, and a team has its own copy only of a role it changed. Look one up with `Role::resolveForTeam($name, $teamId)`, never by `team_id` or bare name; change one through `src/Services/RoleService.php`, which makes the copy. `src/Support/SharedRoles.php` must stay on the query builder: it has to run on installs where loading Spatie's roles runs out of memory. A team's copy keeps the id of the newest permission it has been offered in `roles.crm_permissions_seen` (`SharedRoles::SEEN`), and `SharedRoles::bringUpToDate()` gives it only newer ones: make a copy with `SharedRoles::copyForTeam()`, which sets it
- **PDF**: `barryvdh/laravel-dompdf` and `mpdf/mpdf` for quotes/invoices
- **Flash notifications**: `php-flasher/flasher-laravel` for non-Livewire flash messages

## REST API

The package ships a Sanctum-authenticated JSON REST API mounted at `/crm/api/v2` (under `laravel-crm.route_prefix`). It exposes 8
resourceful entities (`leads`, `products`, `organizations`, `people`, `deals`, `quotes`, `orders`,
`invoices`) with full CRUD, a `products/{product}/variations` sub-resource,
plus 3 auth routes (`POST auth/token`, `GET auth/me`,
`DELETE auth/token`).

Tokens can be issued via `POST /crm/api/v2/auth/token` or via the ops command
`php artisan laravel-crm:api-token <email> --name="..."`. The named rate limiter
`laravel-crm-api` enforces 60 req/min/user (authenticated) and 30 req/min/IP (unauthenticated).
Multi-tenancy uses the optional `X-Team-ID` header. `SetApiTeamContext` has a middleware priority before
`SubstituteBindings`, so the record in the URL and the user's roles come from the header's team. The API's
`XeroTenant` is in its own group, `laravel-crm.api.xero`, which the routes list after `laravel-crm.api.team`.
Keep both orders: without them a record of one team is checked against the permissions of another.

`LARAVEL_CRM_API_ENABLED=false` (`laravel-crm.api_enabled`, default `true`) skips registering the API routes, so they 404. It is independent of `user_interface`. The key is top-level, not under `api`, because `mergeConfigFrom` only merges the top level and a host's published `api` block would hide a nested key.

See **[docs/api.md](docs/api.md)** for the full reference: install steps, auth flow, required
headers, endpoint matrix, error format, rate limits, and worked examples.
