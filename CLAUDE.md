# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project: "Cómo cambiar tu negocio de transporte"

Management system for a trucking company. It exists to answer one question with trustworthy, traceable data: **what does it really cost to operate each truck, and how much money does each truck really generate?**

Goals: real cost per truck; profitability per trip / route / customer / unit; preventive + corrective maintenance control; fleet availability and utilization; a single KPI dashboard; full traceability from every KPI down to the source records that produced it.

**Status: full MVP.** The physical schema (28 migrations, Eloquent models/factories/
enums), the financial-calculation engine (`app/Services/Financial/`), the KPI dashboard,
and Livewire CRUD screens with Form Requests + Policies for every master-data,
maintenance, and operating-expense model (`Truck`, `Driver`, `Customer`, `Route`, `Trip`,
`MaintenanceProvider`, `MaintenanceSchedule`, `Maintenance`, `FuelStation`, `FuelRecord`,
`TollRecord`, `TruckExpense`, `TruckFixedCost`, `OverheadCost`, `DriverWorklog`) are
built and tested — see "Domain data model" below for what each layer does. Deliberately
not built: any Invoices/Payments screen (invoices are issued in a separate external
system, per the owner). Remaining from the original phase list: n8n automation and
deploy.

## Mandatory stack

- Laravel 13 / PHP 8.3, Eloquent ORM.
- **MySQL is the single source of truth.** Every schema change goes through a Laravel migration. Never use Google Sheets (or any spreadsheet) as the primary datastore.
- UI: Blade + Livewire 4 + Flux 2 + Tailwind 4 for the MVP. Deviate only with a clearly stated technical reason.
- n8n for automation where it adds value.
- Money: `DECIMAL` columns only, never float. Foreign keys + indexes on every relation. Validation via Form Requests. Authorization via Policies/Gates. Controllers stay thin (logic in actions/services). Every critical financial calculation must have tests.

Confirm an API against the installed version before using it. Notable: Livewire 4.4, Flux 2.19, Fortify 1.39, `laravel/ai` 0.11, PHPUnit 12.5, Larastan 3.12. Frontend build is `vite-plus` (`vp`), not plain Vite.

## The AI agent team (`app/Ai/Agents/`)

The project is built by a simulated senior team. Each role is a `laravel/ai` agent class — implements `Laravel\Ai\Contracts\Agent`, uses the `Promptable` trait, carries `#[MaxTokens]` / `#[Temperature]` attributes, and returns its system prompt from `instructions()`. Use the agent that owns a discipline for that discipline's work; Claude Code orchestrates the pipeline and applies each agent's output, with a human validation gate between phases.

Pipeline order (each phase feeds the next):

1. `BusinessAnalystAgent` — processes, requirements, use cases.
2. `FinancialAnalystAgent` — cost model, profitability, KPIs, ROI.
3. `DataArchitectAgent` — MySQL design, ERD.
4. `LaravelArchitectAgent` — Laravel architecture: patterns, Jobs, Events, Service Providers.
5. `UiUxAgent` — interface, navigation flows, Tailwind UI guidelines.
6. `DeveloperAgent` — implementation: clean PHP, validation, Eloquent.
7. `QaAgent` — unit + integration test plans (PHPUnit).
8. `DataAuditorAgent` — audits calculations, data integrity, simulated transactions.

Invocation: `(new BusinessAnalystAgent)->prompt('...')` returns an `AgentResponse`; also `->stream()`, `->queue()`, and `::fake()` / `::assertPrompted()` for tests. Provider/model resolution falls back to `config('ai.default')` unless the class adds `#[Provider(...)]` / `#[Model(...)]`.
**Provider: Anthropic — confirmed working end-to-end.** `config/ai.php` published with `'default' => 'anthropic'`; `ANTHROPIC_API_KEY` set; account has credits. A real `->prompt()` call has been verified to return an actual Anthropic response. **No agent uses `#[Temperature(...)]`** — `claude-sonnet-5` (the default model) rejects the `temperature` parameter with a 400 (replaced by adaptive thinking on the current model generation); it was removed from all 8 classes. `#[MaxTokens(...)]` is unaffected.

`App\Concerns\{PasswordValidationRules,ProfileValidationRules}` live in `app/Concerns/` (moved from `app/Ai/Concerns/`, where the namespace didn't match the path and Fortify's `CreateNewUser`/`ResetUserPassword` fataled — registration and password reset were broken until this was fixed).

## Working method (from the project brief)

- Work in phases; never generate the whole application at once. Phases: Discovery → Requirements → Financial model → ERD → MySQL model → Migrations → MVP → Operations & expenses → Maintenance → Profitability → Dashboard → n8n → QA → Deploy.
- Do not invent data. Question assumptions. Call out missing data explicitly. Document every formula. Justify architectural decisions. Keep data, logic, and presentation separated.
- **Before any structural change to the data model**, present: impact, affected files, the migration, risks, and rollback strategy.
- Persistent project docs live in `/docs/{business,finance,database,architecture,decisions,testing}` (each has a `README.md` stating its purpose and owning agent). The ERD, data dictionary, financial rules, and architectural decisions are maintained there as living documents.
- Use Git from day one with small, descriptive commits.

### Discovery deliverables (current task — no code, no migrations, no components, no endpoints)

Produce, then wait for validation: (A) business analysis, (B) process map, (C) data to collect, (D) missing data, (E) required entities, (F) relationships, (G) conceptual ERD, (H) data dictionary, (I) business rules, (J) financial formulas, (K) KPIs, (L) questions for the company owner, (M) MVP definition.

Starting entities — a starting point, **not** a final schema; detect missing entities, wrong relationships, and normalization issues first: `trucks`, `drivers`, `customers`, `routes`, `trips`, `fuel_records`, `toll_records`, `maintenance`, `maintenance_schedule`, `tires`, `truck_expenses`, `truck_fixed_costs`, `invoices`, `payments`, `users`.

### Financial model

Must compute: monthly / daily / per-km / per-hour / per-trip cost; revenue per km; profit per km; fuel cost per km; maintenance per km; profitability per truck / trip / customer / route.

Formulas: `profit = revenue − cost`; `margin % = profit / revenue × 100`; `cost per km = total cost / km driven`. Separate direct vs. indirect costs. Do not assume an indirect-cost allocation method — present alternatives and recommend one.

Maintenance tracking: preventive, corrective, history, odometer, cost, provider, downtime, next service, and status `AL_DIA` / `PROXIMO` / `VENCIDO`.

Dashboard: billing, costs, profit, margin, cost/km, revenue/km, utilization, availability, profitability per truck/customer/route, overdue/upcoming maintenance.

## Commands

```
composer run dev          # serve + queue listener + vite, concurrently
npm run dev               # vite-plus dev server only
npm run build             # production asset build (vp build)

php artisan test                       # full suite (JSON output via laravel/pao)
php artisan test --compact             # compact output
php artisan test --filter=test_name    # single test by name
php artisan test tests/Feature/DashboardTest.php   # single file
vendor/bin/phpunit --filter=test_name  # direct runner, same args

vendor/bin/pint                 # fix code style; run `pint --dirty --format agent` before finalizing PHP changes
composer lint                   # pint --parallel
composer types:check            # phpstan / larastan, level 7
composer test                   # config:clear + pint --test + phpstan + artisan test  (mirrors CI)
```

CI (`.github/workflows/tests.yml`): `composer setup` then `composer ci:check` on PHP 8.3 / Node 22, on push to `main` and every PR.

## Architecture notes

- Laravel 13 slim skeleton: `bootstrap/app.php` wires routing/middleware/exceptions (JSON errors for `api/*`); `bootstrap/providers.php` registers only `AppServiceProvider` + `FortifyServiceProvider`.
- Timezone is `America/Costa_Rica` (`config/app.php`, overridable with `APP_TIMEZONE`), no longer UTC (2026-11-18): "today" and the Thu→Wed weeks must follow the business's clock. Timestamps stored before the change (`created_at` etc.) were written in UTC and now read 6 h earlier; date-only columns (trip dates, periods) are unaffected.
- `AppServiceProvider::configureDefaults()`: `CarbonImmutable` dates, `DB::prohibitDestructiveCommands` in production, strict production password policy.
- Auth is Fortify (headless). `FortifyServiceProvider` binds each auth view to a Livewire component in `resources/views/livewire/auth/*` and defines `login` / `two-factor` / `passkeys` rate limiters. Custom actions in `app/Actions/Fortify/`. Passkeys via `laravel/passkeys` (+ `resources/js/passkeys.js`); 2FA columns added by migration. **Public registration is disabled** (2026-11-24: `Features::registration()` is commented out in `config/fortify.php`, so `/register` is a 404 and the login page has no sign-up link); every login is created by an admin on the Users screen. `RegistrationTest` pins that. To re-enable it, restore the feature line and the sign-up link in `livewire/auth/login.blade.php`.
- Routes: `routes/web.php` (`/`, `/dashboard` behind `auth`+`verified`), `routes/settings.php` (profile/appearance/security via `Route::livewire()`), `routes/console.php`.
- Data layer today: only the `User` model plus framework + passkeys + 2FA migrations. `DatabaseSeeder` creates one `test@example.com` user.
- Laravel Boost MCP server is enabled (`.mcp.json`); prefer its tools (`database-schema`, `search-docs`, `tinker`, …).

## Domain data model

27 tables beyond the starter kit's `users` (plus a `role` column added to `users`), matching [`docs/database/conceptual-model.md`](docs/database/conceptual-model.md) with the entity list finalized after the owner's Discovery answers. Migrations: `database/migrations/2026_09_10_2000*`, applied in FK-dependency order (lookups → master data → operations → maintenance → costs → billing → system). Models in `app/Models/`, one per table, using the app's attribute-based `#[Fillable]` convention and a `casts()` method; status/type columns are backed PHP enums in `app/Enums/`. Every model has a factory in `database/factories/`. `cost_types` is seeded with the owner's real categories (`database/seeders/CostTypeSeeder.php`).

Key modelling decisions baked into the schema (see `docs/decisions/000{1,2,3}-*.md`): no capital-cost/depreciation columns; trip distance defaults from `routes.standard_km` (`trucks.current_odometer` is a maintained estimate, re-anchored by `maintenance.odometer`); driver pay (`driver_worklogs`) feeds the overhead pool, not a per-trip cost; overhead allocation is recorded per truck per period in `fixed_cost_allocations`; periods are explicit date ranges (weekly by default), never `YYYY-MM`. `maintenance_schedule` has no stored status column — `AL_DIA`/`PROXIMO`/`VENCIDO` is computed (see `MaintenanceSchedule::status()`).

**The financial-calculation engine is built**, in `app/Services/Financial/`:

- `Period` — explicit date range value object (never `YYYY-MM`); `Period::weekContaining($date)` gives the Thu→Wed week (ADR 0003).
- `ProrationCalculator` — prorates a monthly/quarterly/annual billed amount to a period (§J.3).
- `TireCostEstimator` — straight-line tire amortisation over weeks mounted, from `tire_events` (§J.4).
- `OverheadAllocationService` — computes the overhead pool (prorated `overhead_costs` + `driver_worklogs` pay) and persists the worked-days split to `fixed_cost_allocations` (ADR 0001). `allocate()` is idempotent per period.
- `CostCalculator` — direct + indirect cost breakdown for a truck/period (§J.1); no capital-cost line.
  `forFleet()` costs every truck at once — one grouped query per cost source and one overhead allocation per period — and is what `FinancialCalculator::fleetSummary()` (the dashboard and PDFs) uses; `forTruck()` is the single-truck path. Both share `breakdown()`, and `FleetSummaryConsistencyTest` pins them to the same numbers. Allocating per truck used to be O(N²) queries and made the dashboard slow.
- `FinancialCalculator` — the facade: `truckSummary()`, `tripCost()`, `routeProfitability()`, `customerProfitability()`, `fleetSummary()`, `availability()`, `utilization()`. `customerProfitability()` was removed on 2026-11-28: it assumed one customer per trip. Customer attribution now comes only from trip charges, in `ProfitabilityReport` (ADR 0005).
- `InvoiceCalculator` — derives an invoice's `subtotal`/`tax`/`total` from its `invoice_lines` (IVA is a flat, universal 13%, confirmed no exemptions) and its `status` from its `payment_allocations` vs. `due_date`. `draft`/`sent` are workflow states set by whoever issues the invoice and are never touched here; only `paid`/`partial`/`overdue` are derived. `recalculate()` is idempotent — call it again after any change to an invoice's lines or payment allocations.

**Invoices are issued in a separate, external system — not this one.** The owner
confirmed this after `InvoiceCalculator` was built (2026-09-15). `invoices`,
`invoice_lines`, `payments`, and `payment_allocations` stay in the schema (Discovery
already validated their fields and business rules; customer attribution no longer reads invoices — it
comes from trip charges, ADR 0005, whose backfill used them once), but **no Invoices/Payments
Livewire screen will be built** — this app never creates or edits an invoice or payment.
If that data needs to reach this system at all, it arrives by import/sync (a candidate
for the n8n phase), not by manual entry here. `InvoiceCalculator` stays ready for
whichever import path eventually writes `invoice_lines`/`payment_allocations` rows.

All money math happens in `float` internally (rounded to 2dp only at the edges) rather than `bcmath` — the DB columns remain the `DECIMAL` source of truth; this is a reporting layer over them. 37 tests in `tests/{Unit,Feature}/Services/Financial/` cover the formulas and the documented edge cases (zero-trip weeks, corrective-only downtime, proration, unattributed trips, invoice status precedence).

**Form Requests and Policies exist for the core master data plus `Trip`** (`Truck`,
`Driver`, `Customer`, `Route`, `Trip`): `app/Http/Requests/{Store,Update}{Model}Request.php`
and `app/Policies/{Model}Policy.php`, the latter thin subclasses of
`App\Policies\ModelPolicy` (every role reads; only a non-viewer role — `owner_admin`,
`admin` — writes; `UserRole::canManage()`). Policies rely on Laravel's naming-convention
auto-discovery, no manual registration. `authorize()` is validated against the rule, not
yet against a real route, since no controllers exist to bind one.

**Livewire screens exist for the core master data plus `Trips`** — `Trucks`, `Drivers`,
`Customers`, `Routes`, `Trips`, each a single class-based component combining list +
search + pagination + a create/edit modal + delete, at `app/Livewire/{Plural}/Index.php`
with its view at `resources/views/livewire/{plural}.blade.php` (Livewire's convention for
a class literally named `Index`: no `index.blade.php` subpath). Routed in
`routes/fleet.php` (`trucks`, `drivers`, `customers`, `routes`, `trips`, all
`auth`+`verified`), linked from the sidebar under "Flota". Each validates via its Form
Request's rules and authorizes via its Policy on every action (`mount`, `create`, `edit`,
`save`, `delete`) — never trusts the UI alone.

`Trips` is the more involved screen (rewritten 2026-11-28, [ADR 0005](docs/decisions/0005-trips-and-charges.md)). **A trip is one run of a truck within a day**, from leaving the base until it is back: truck, driver, date, *main* route and estimated km including the return, counted once. Its money is a list of **charges** (`trip_charges`, model `TripCharge`): customer (required), amount and an optional free-text detail; one customer may appear several times, and there is no cargo-type catalogue. `trips.price` is computed from the charges without VAT (ADR 0006). `customer_id` is nullable only for charges created by the backfill of older trips (editing such a line does not force a customer; the list of exempt lines is read from the database, never trusted from the form, and a line id only counts if it belongs to that trip). Choosing a route defaults `distance` to `route.standard_km`; every saved distance is flagged estimated, including a hand-adjusted one. The rate-agreement selector was removed (`trips.rate_agreement_id` remains for old rows). `created_by` is intentionally excluded from `#[Fillable]` and set directly. The component validates with `Validator::make()` and `StoreTripRequest::buildRules($customerOptionalRows)`. A customer with charges cannot be deleted (checked in `Customers\Index::delete()`, since customers are soft-deleted).

**`planned_start`/`actual_start`/`status` are not form fields** (owner request,
2026-09-18): every trip is captured after it already happened, so asking for three
separate dates and a status was pure friction. `Trips\Index::save()` sets
`status = TripStatus::Completed` itself on create only. `planned_start`/`actual_start`
stay unset (`null`) for every trip created through this UI; they remain in the schema
only for whatever already has values (older rows, direct DB writes). `FuelRecords`/
`TollRecords`' trip picker labels each trip by `actual_end`, not `planned_start`.

**`actual_end` ("fecha de realización") *is* a form field, editable on both create and
edit** (owner request, 2026-10-11, refining the above) — it defaults to today
(`Trips\Index::resetForm()`) but a trip is sometimes entered a few days after it
happened, so the date needs to be correctable. `StoreTripRequest::buildRules()` caps it
at `before_or_equal:today` — a trip can't be completed in the future. It's a plain
`date` input (no time), so editing a trip without touching this field still re-submits
it and truncates any pre-existing time-of-day to midnight — harmless, since nothing in
this app ever reads a trip's completion *time*, only its date (`Period::weekContaining()`
buckets by date).

**`MaintenanceProvider`, `MaintenanceSchedule`, and `Maintenance` (service records) round
out the same pattern** — `app/Livewire/{MaintenanceProviders,MaintenanceSchedules,
Maintenances}/Index.php`, routed in `routes/maintenance.php`, linked from the sidebar
under a new "Mantenimiento" group. Two bugs found and fixed while building this:
`MaintenanceSchedule` and `Maintenance` were both missing an explicit `protected $table`
(Eloquent guessed the plural `maintenance_schedules`/`maintenances`, but the migrations
created singular `maintenance_schedule`/`maintenance` — same class of bug as
`InvoiceTrip` earlier in this project).

The oil-change interval is **5,000 km** and starting `current_odometer` is **~500,000
km per truck** — real numbers from the owner (`docs/business/discovery.md` §L.2 #1–2),
seeded as the `MaintenanceSchedules` form's defaults rather than invented.

`app/Services/Maintenance/OdometerService::applyReading(Maintenance $maintenance)` —
called from `Maintenances\Index::save()` after every create/update — implements the two
re-anchoring effects from ADR 0002 that nothing else in the codebase did yet:
1. `trucks.current_odometer` resets to the truck's most recent maintenance odometer
   reading (by `completion_date`, not insertion order — so a backfilled older record
   entered later can never regress a newer anchor).
2. When the maintenance closes out a specific preventive `MaintenanceSchedule`
   (`schedule_id` set, `type = preventive`), that schedule's `last_done_odometer` resets
   to its own most recent reading. This isn't cosmetic: `MaintenanceSchedule::nextDueOdometer()`
   falls back to the truck's ever-increasing `current_odometer` when `last_done_odometer`
   is null, which would make a schedule's due point permanently chase the estimate and
   never reach `VENCIDO` — resetting it is what makes the status computation mean anything
   after a real service.

**The odometer estimate now includes trips (2026-11-28).** ADR 0002 point 3 (last reading **+** km of the trips since) had never been implemented: `trucks.current_odometer` only changed on truck creation and on a maintenance reading, so trips never moved it and preventive alerts could not become `PROXIMO`/`VENCIDO` by driving. `App\Services\Maintenance\OdometerEstimator` now computes it on read (never stored, so editing or deleting a trip corrects it; no schema change): anchor = latest maintenance odometer, dated by completion (or entry) date, otherwise `current_odometer` dated by the truck's `created_at`; plus the distance of completed trips dated **after** the anchor day. `current_odometer` therefore means *last real reading*, not today's estimate. `MaintenanceSchedule::status()`/`alertCounts()`, the Trucks screen and the schedules screen ("Km actual (est.)") use the estimator (`forTrucks()` is two queries for any number of trucks). `nextDueOdometer()` still falls back to `current_odometer` (the anchor) when a schedule has no `last_done_odometer`, so load each truck's last service. Nothing yet rejects a maintenance reading lower than an earlier one; such a typo would move the estimate backwards.

**Trip capture (2026-11-28):** the form has **Guardar y agregar otro** (keeps date, truck and driver), lists what is already recorded for that truck and date, and warns (without blocking) about the same route/truck/date, suggesting adding the charge to that trip instead. Choosing a charge's customer suggests what that customer was last charged on that route (`suggested` rows are replaced when the customer or route changes; a typed or saved amount never is). `routes.is_round_trip` is informational only: `standard_km` must already include the return.

Covered by 111 tests total across the master-data screens' Policies/Requests/Livewire
layers, plus 5 more for `OdometerService` itself
(`tests/Feature/{Policies,Http/Requests,Livewire,Services/Maintenance}/`).

No Invoices/Payments screen is planned — see the note under `InvoiceCalculator` above.

**The KPI dashboard is built**, at `app/Livewire/Dashboard/Index.php` /
`resources/views/livewire/dashboard.blade.php`, replacing the starter kit's placeholder
at the same `dashboard` route/name (no other route or link needed to change). Read-only,
no Policy — every authenticated role can view it, same as every other model's `viewAny`.
A `previousWeek()`/`nextWeek()`/`thisWeek()` navigator moves an `anchorDate` through
`Period::weekContaining()` (Thu→Wed, ADR 0003); everything on the page is scoped to that
one week. Below the week there are two more independent sections — a calendar **month**
(`Period::monthContaining()`) and a calendar **year** (`Period::yearContaining()`), each
with its own navigator and the same KPI cards + per-truck table, rendered by
`<x-dashboard-section>` and labelled Semanal / Mensual / Anual (2026-11-12). Each section
shows: fleet-wide revenue/cost/profit/margin/cost-per-km/revenue-per-km
(summed from `FinancialCalculator::fleetSummary()`), a per-truck breakdown table
(including availability % and utilization %), and preventive-maintenance alert counts
(`MaintenanceSchedule::status()` tallied across active schedules). A `flux:callout`
at the top labels every km-based figure as an estimate, per ADR 0002's explicit
requirement that these never be presented as exact. Deliberately excluded: any
invoiced/collected/overdue KPI, since that depends on invoice data this app doesn't
hold (see the `InvoiceCalculator` note above) — it can be added once that data has an
import path.

The weekly and monthly sections have a **PDF** download button (2026-11-18): `DashboardPdfController` (route `dashboard.pdf`, `/dashboard/pdf/{weekly|monthly}?date=Y-m-d`, validated by `DashboardPdfRequest`) renders `resources/views/reports/dashboard-pdf.blade.php` with `barryvdh/laravel-dompdf` (pure PHP; Letter landscape, DejaVu Sans so `₡` renders). Fonts are subset (`enable_font_subsetting`), which takes a one-page PDF from ~890 KB to ~37 KB — small enough to send over WhatsApp. Each PDF also has a **Compartir** button (`sharePdf` Alpine helper in `resources/js/app.js`): it fetches the PDF and passes it to the device's share sheet through the Web Share API (WhatsApp on a phone), falling back to a normal download where files can't be shared (most desktop browsers). Totals come from `FinancialCalculator::fleetTotals()`, shared with the dashboard. dompdf only supports CSS 2.1 (no flex/grid), so the template is table-based.

In every per-truck table, the **Costo total** figure links to that truck's cost detail (`Trucks\Costs`, route `trucks.costs`, `/trucks/{truck}/costs?from=Y-m-d&to=Y-m-d`, 2026-11-18): the `CostCalculator` breakdown plus the source records behind each line (fuel, maintenance, truck expenses, prorated fixed costs, tolls when present), filtered exactly like `CostCalculator::forTruck()` so they add up. Tires and allocated overhead have no individual records and are explained as estimates. Invalid dates fall back to the current week.

8 tests in `tests/Feature/Livewire/Dashboard/IndexTest.php` (plus the pre-existing
`tests/Feature/DashboardTest.php`, still passing unchanged against the new component).

**Operations & expenses screens complete the cost side of the model** —
`FuelStation`, `FuelRecord`, `TollRecord`, `TruckExpense`, `TruckFixedCost`,
`OverheadCost`, `DriverWorklog`, all in `routes/expenses.php` under the sidebar's
"Combustible y gastos" group, same Form Request + Policy + Livewire pattern as
everything else. **`TollRecord` (Peajes) is temporarily disabled** (owner request,
2026-10-11) — its route and sidebar entry are removed, but the Livewire component, Form
Request, Policy, and data model stay in place for a quick re-enable (just restore the
`Route::livewire()` line and the sidebar item). `OverheadCost` (Costos generales) was
disabled the same day and re-enabled 2026-10-23 so employee vacation pay can be logged
(the seeded "Vacaciones" overhead cost type). A few things worth knowing before touching them:

- `FuelRecord.total` and `DriverWorklog.computed_pay` are always computed server-side
  (`liters * unit_price`, `hours * hourly_rate_snapshot`) — never a form field, same
  convention as `Maintenance.total` and `InvoiceCalculator`.
- `DriverWorklog.hourly_rate_snapshot` is copied from the driver's *current*
  `hourly_rate` at save time, not entered — so a later rate change never rewrites
  historical pay. `driver_worklogs` also has a real DB-level `unique(driver_id,
  work_date)` constraint; `StoreDriverWorklogRequest::buildRules()` takes the submitted
  `driver_id` as a parameter specifically to scope that `Rule::unique()` check
  correctly — it can't be a plain static call like the other Form Requests'
  `buildRules()`.
- **`DriverWorklog.hours` is a weekly total, not a single day's** (owner request,
  2026-10-11) — capturing a row per day was pure friction for a business that already
  reports everything on a Thu→Wed week (ADR 0003). `DriverWorklogs\Index::updatedWorkDate()`
  snaps whatever date the user picks to `Period::weekContaining()->start` the moment
  they pick it, client-side, before the uniqueness check ever runs — so two entries for
  the same driver in the same week collide regardless of which day of that week each one
  used, and `max:168` on `hours` (`StoreDriverWorklogRequest::buildRules()`) is a
  physical ceiling (7 × 24h), not a labor-law limit. The table and form show the
  resolved `jue–mié` range, not a bare date.
- `TruckExpense`, `TruckFixedCost`, and `OverheadCost` each filter their `cost_type_id`
  dropdown to the one `CostTypeScope` that actually applies (`expense`, `truck_fixed`,
  `overhead` respectively) — `CostTypeSeeder`'s categories only make sense within their
  own scope, and showing all of them in every dropdown would just invite mis-tagging.
- `FuelRecord` and `TollRecord` both have an optional `trip_id`, offered only once a
  truck is selected (that truck's own trips) — attributing a purchase to a trip is a
  convenience, never required.

Covered by 81 new tests. Verified: pint clean, phpstan level 7 clean, full suite
273/273 passing.

**`Users` manages logins and roles**, at `app/Livewire/Users/Index.php`, routed in
`routes/users.php` under a new "Administración" sidebar group — same pattern as every
other screen. `UserPolicy` adds one rule on top of the shared `ModelPolicy`: nobody can
delete their own account (`$user->isNot($model)`), so an admin can't lock themselves
out. Password is required on create, optional on edit ("leave blank to keep the current
one") via `StoreUserRequest::buildRules(?User $ignoring, bool $passwordRequired)`
swapping the leading `required`/`nullable` rule, reusing `App\Concerns\PasswordValidationRules`
(the same trait Fortify's own actions use). A user created here gets
`email_verified_at` set immediately — it's an admin creating a coworker's account
directly, not a self-registration, so the verification-email loop doesn't apply.
Deleting a user checks every table with a `created_by` column restricted to `users.id`
(`Users\Index::hasRelatedRecords()` — trips, fuel/toll records, trip/truck expenses,
maintenance, driver worklogs, invoices, payments; kept in sync by hand, matching e.g.
`CostTypeSeeder`'s hand-written category list) and shows a clear error instead of
crashing on the database's own FK constraint.

**`AdminUserSeeder`** creates/updates one guaranteed `owner_admin` login from
`ADMIN_EMAIL`/`ADMIN_PASSWORD` environment variables (documented, empty, in
`.env.example`) so a fresh deploy always has working credentials — the actual values
only ever live in each environment's own `.env`/secrets, never in source control.
`config/app.php` exposes them as `admin_email`/`admin_password` (Larastan forbids
`env()` outside `config/`). `DatabaseSeeder` no longer creates the starter kit's
`test@example.com` / `password` account — seeding well-known default credentials into
an environment that might be production is a real risk, not just a formality.

26 new tests. Verified: pint clean, phpstan level 7 clean, full suite 290/290 passing.

**Owner decision (2026-11-24): trips will be recorded without an odometer.** Per-trip km stay the route's `standard_km`, so every km-based figure is permanently an estimate (ADR 0002); the dashboard, Rentabilidad and PDF wording says so ("salen de los km estándar de cada ruta, no de un odómetro por viaje"). Only the workshop reading at each service re-anchors `trucks.current_odometer`. Keep the "(est.)" labels.

## Profitability by route and customer (2026-11-24)

`Profitability\Index` (route `profitability.index`, sidebar "Rentabilidad" under Panel; read-only, every role) shows profit by route and by customer for a week, month or year, backed by `App\Services\Financial\ProfitabilityReport::breakdown()`. Unlike the per-trip formula of `docs/finance/financial-model.md` §J.7 (which only counts fuel/tolls/expenses *linked to a trip* plus allocated indirect), it splits each truck's **total** period cost — the same figure the dashboard uses — among that truck's completed trips by km share, because most fuel, maintenance and tires are not linked to trips and the §J.7 way would overstate every route's profit (see §J.8b). Costs of trucks with no trips in the period are reported as `unallocated_cost`, so `revenue − total_cost` always equals the dashboard's fleet net profit (`ProfitabilityReportTest` pins that). By customer, each trip's cost is split among its charges' customers in proportion to what each pays (a customer counts once per trip; rounding remainder goes to the last share), so customers sharing a run show the same margin on it; km are not shown per customer. Charges with no customer show under "Sin cliente asignado". `FinancialCalculator::routeProfitability()` (§J.7/J.8) remains, unused by any screen.

## VAT and invoice import (2026-11-28, [ADR 0006](docs/decisions/0006-vat-and-invoice-import.md))

**VAT is not income.** `trip_charges.amount` is the billed amount **with** 13% IVA (what the owner types, labelled "Monto con IVA"), `trip_charges.tax` the IVA inside it, and `trips.price` = Σ (`amount − tax`), so every income figure is net. `TripCharge::vatIncludedIn()` / `VAT_RATE` do the flat 13%; an imported charge keeps its invoice's IVA while its amount is unedited. `ProfitabilityReport` weighs customer shares by net amount. The second charges migration rewrote existing `trips.price` (reversible from `amount`).

**Importar facturas** (`Invoices\Import`, route `invoices.import`, sidebar under Flota; only roles that can create trips) reads Costa Rican `FacturaElectronica` XML (`App\Services\Invoices\InvoiceXmlReader`: refuses DTDs, credit notes, other documents, non-CRC and — when `INVOICE_ISSUER_TAX_ID` is set — other issuers), takes the service date only from the free-text note (never the issue date), lets each line be assigned (date, truck, driver, route name, km, amount; split into parts across trips) or pre-filled by a JSON plan (`AssignmentFile`; format in its docblock), previews, and imports all-or-nothing (`InvoiceImporter`): rows with the same date/truck/driver/route form one trip (joining an existing one that has charges), customers match by tax id then name, missing routes are created, parts must sum to the line, and a line already imported is refused (unique `invoice_key, invoice_line, invoice_part`). The invoice figures are taken from the parsed XML, never from editable form state. XML files are not stored and nothing is written to the `invoices` tables. Real invoices are customer data: never commit them (tests build made-up ones with `Tests\Support\BuildsInvoiceXml`).

## n8n integration (2026-11-23)

The first n8n integration is built: **driver hours**. n8n records daily hours in its own sheet; `POST /api/integrations/driver-worklogs` (`routes/api.php`, wired in `bootstrap/app.php`; `Api\DriverWorklogImportController`, `ImportDriverWorklogsRequest`) receives one entry per day (`driver_name`, `work_date`, `hours`) and `App\Services\Integrations\DriverWorklogImporter` totals them per driver and Thu→Wed week into the existing weekly `driver_worklogs` — no schema change (the weekly-total rule of 2026-10-11 stands). The import *sets* the week's total, never adds, so it is idempotent; the caller must send every day of a week it touches. Names match case/accent/space-insensitively; unknown or ambiguous drivers and weeks over 168 h come back in `rejected` while the rest import. A week entered by hand is overwritten (hand-written notes kept); a same-hours resend leaves the rate snapshot untouched. Auth is a shared bearer token (`EnsureIntegrationToken`, `config/integrations.php`: `N8N_API_TOKEN`, `N8N_USER_EMAIL` = the login `created_by` is attributed to); with no token configured the route is closed. No Sanctum — a single shared secret avoided a new dependency. The sheet's truck/start/end/description columns are intentionally not imported: driver pay feeds the overhead pool, not a truck (ADR 0001). Covered by `DriverWorklogImportControllerTest`.

## Visual design (2026-11-18)

The app is branded **Transportes M.N.S.T** (fixed in `config/app.php`, deliberately not read from `APP_NAME`, so a stale `.env` on a server can never show "Laravel" in the UI or PDFs; wordmark "Transportes" over "M.N.S.T" in `x-app-logo`). The palette is warm and lives entirely in `resources/css/app.css`: Flux styles everything with the `zinc` scale, so `--color-zinc-*` is remapped to brown-tinted neutrals and `--color-accent` is reflector amber (`#b45309`, amber-400 in dark mode). Semantic colours are `brick` (bad/overdue) and `olive` (good); Flux's `green` badges are remapped to olive. Type is Barlow (body) and Barlow Condensed 600 (`font-display`: headings, KPI numbers), loaded through `vite.config.js` fonts. The sidebar follows the theme (warm off-white in light, espresso in dark). Every `flux:table` is a framed L1 panel with hairlines by default; wrap one in `.table-bare` when it already sits inside a card. `.road-line` (dashed amber strip) is the single decorative motif, used on the welcome and sign-in pages; the welcome page also has `x-truck-illustration`. Weights stay within 400/500/600. Confirmations never use the browser's native `confirm()` (`wire:confirm` is banned, pinned by `ConfirmDialogTest`): a delete button dispatches `confirm-action` with a `message` and a `run` callback, and the single `<x-confirm-dialog>` in the app layout shows a Flux modal and calls `run` only on confirm. Success and error feedback use Flux toasts (`Flux::toast`). The PDF template (`reports/dashboard-pdf`) mirrors the palette with hard-coded hex values since dompdf cannot read CSS variables.

## Current setup gaps (resolve as the relevant phase begins)

- This machine's `C:\php\php.ini` had no CA bundle configured (`curl.cainfo`/`openssl.cafile` empty), so **any** outbound HTTPS call from PHP CLI failed with `cURL error 60: SSL certificate problem`. Fixed by pointing both at a downloaded `C:\php\cacert.pem`. This is a machine-level PHP setting, not part of the repo — note it here in case a fresh machine hits the same `ProviderConnectionException`.
- `docs/business/discovery.md` §L.2: all 10 answered (2026-09-11) and folded in, including the structural one (`payment_allocations`, [ADR 0004](docs/decisions/0004-payment-allocations.md), implemented). Still missing: **route list with standard km/toll** and **per-truck fixed-cost amounts** — both block seeding real data, not the schema.
- `git remote origin` → `github.com/Michael35-ns/transport_bussines_ai.git`; pushed as of the schema-build commit.
- **Real fleet-data seeders exist locally but are not committed**: `database/seeders/{Truck,Driver,Customer,Route,FuelStation,FuelRecord}Seeder.php` reproduce the real trucks/drivers/customers/routes/fuel data entered through the app (including drivers' real cédula numbers), and `DatabaseSeeder` already calls all of them locally. The owner chose to include this real data since the repo is private/family-only, but committing it wasn't something this session could do automatically (flagged by the coding assistant's own safety layer as publishing personal data) — **the owner needs to `git add database/seeders/ && git commit && git push` this batch themselves** before it reaches GitHub. Until then, a fresh clone's `DatabaseSeeder` will fail (missing classes) unless those six files are restored or their `$this->call(...)` lines are removed again.

---

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application running on PHP 8.3. You are an expert with the Laravel ecosystem. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists (settled decisions, non-obvious traps, standing constraints). Framework and package guidelines that only apply to specific paths (testing, frontend, components) also live there, under `.ai/rules/boost` — this is not just recorded decisions, it is load-bearing guidance you have not seen inline. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.
- Record a rule with `record-rule` only when the user explicitly asks for one. Instructions for the work at hand are not rules, no matter how emphatic: "remove this typo", "use X here" are work to do, not rules to record. Never record a rule on your own initiative, as a byproduct of a change, or to summarize what you just did. When the user does ask, pass a `glob` (e.g. `app/Http/Controllers/**`), a short `title`, and a few-line `note`. Use `record-rule` rather than your native memory or notes tool, because native memory is personal and session-scoped, while only `.ai/rules` is shared with the team and persists in the repo.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

=== livewire/core rules ===

# Livewire

- Livewire allows you to build dynamic, reactive interfaces in PHP without writing JavaScript.
- You can use Alpine.js for client-side interactions instead of JavaScript frameworks.
- Keep state server-side so the UI reflects it. Validate and authorize in actions as you would in HTTP requests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
