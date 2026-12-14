<h1>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="public/images/portico-logo-white.svg">
    <img alt="Portico" src="public/images/portico-logo.svg" height="60">
  </picture>
</h1>

A standalone member check-in and membership-management app for member clubs (built for a
club of ~1,000 members), replacing a single shared spreadsheet. It solves one core problem:
**concurrent multi-user check-in with per-event payment tracking** — several volunteers
checking members in at the door simultaneously, on the same night, without stepping on
each other's data.

![The Portico check-in desk](docs/screenshots/check-in-desk.jpg)

Full schema, fee logic, admission rules, and role permissions are specified in
[`docs/BLUEPRINT.md`](docs/BLUEPRINT.md) — read that first if you're changing business
logic. [`CONTRIBUTING.md`](CONTRIBUTING.md) has the working conventions for this codebase.

Where to look next:

- [`docs/FEATURES.md`](docs/FEATURES.md) — a flat inventory of what's built, by area.
- [`docs/ADOPTING.md`](docs/ADOPTING.md) — running Portico as your club's own system: your own repository, what's yours, taking each release.
- [`docs/CONFIGURING.md`](docs/CONFIGURING.md) — setting Portico up for your club.
- [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) — standing it up on a club LAN.
- [`docs/DATA_DICTIONARY.md`](docs/DATA_DICTIONARY.md) — what the tables mean, for analysts querying the data. Read-only database accounts for reporting (a full one, and a limited one that can't see personal data) are in [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) §4a.
- [`CHANGELOG.md`](CHANGELOG.md) — what changed, release by release.
- [`SUPPORT.md`](SUPPORT.md) — where to ask a question, report a bug or report a security problem.
- [`docs/MAINTAINING.md`](docs/MAINTAINING.md) — looking after the Portico repository: reviewing PRs, dependencies, releases.

> **License note:** Portico is [AGPL-3.0-or-later](LICENSE). If you run a modified version
> as a network service, you must offer your users the modified source. See
> [License](#license) below.

## Stack

- Laravel 13, PHP 8.4+
- Filament v5 (admin panel + a custom check-in page) — TALL stack
- MariaDB 10.6+ / MySQL 8
- Node (to build the admin panel's theme and the kiosk screen; see [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md))
- Pest for tests

## Setup

```bash
composer install
npm install
npm run build
cp .env.example .env
php artisan key:generate
```

Set `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` in `.env` for your local MariaDB. (For a quick look
on your own computer, SQLite works too: set `DB_CONNECTION=sqlite`, point `DB_DATABASE` at the full
path of an empty file such as `database/database.sqlite`, and create that file. Use MariaDB or MySQL
for a club's real install.) Then:

```bash
php artisan migrate:fresh --seed
```

This seeds membership categories, a starter `event_types` list (Social, Pool Social, Class, Munch, Private Rental, Meeting, Special, Yoga), the Entry and Pool add-ons, example subscription plans (regular 60 / 25 credit, pool 15 / full coverage — all editable at runtime via the Plans and Membership Settings screens; the currency is a Membership Settings choice, `USD` by default), a starter `comp_reasons` list (Presenter, Volunteer, Guest of a staff member), paperwork types, and starter showrunner-payout and instructor pay-rate tiers, plus an inactive system user that exists only to attribute automated ledger entries. Every one of those is ordinary settings data you edit, rename, or deactivate to match your club. In `local`/`testing` the shipped `DatabaseSeeder` also creates an admin at `test@example.com` / `password`; outside those environments it instead requires `ADMIN_EMAIL` and `ADMIN_PASSWORD` in `.env` and refuses to seed a guessable credential.

Visit `/admin` to log in (`/` redirects there). `/admin/check-in` is the primary door-facing screen, and `/kiosk` is the optional self check-in screen for a tablet by the door (off until **Kiosk check-in** is turned on at Feature Flags; see "A kiosk tablet" in [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md)); everything else (Members, Events, Subscriptions, Plans, Event Types, Users, reports) is gated to Manager/Admin per the roles table below.

### Sample data for local development

`migrate:fresh --seed` only seeds the minimal lookup data above — no members, events, or attendance, so the admin panel looks empty at first. For a populated demo state to click around in:

```bash
php artisan db:seed --class=DemoDataSeeder
```

Adds ~70 members across every category (including a few banned/watchlisted/under-21/incomplete-Prospective ones), a dozen events spanning the last two months plus two upcoming, ~200 attendance rows, subscriptions, vouchers, comp requests (including a freeform one), and a couple of register shifts — plus login-capable users for every role (`demo-<role>@example.com` / `password`, except the Showrunner login at `demo-showrunner@example.com`). Not run by default, and never touches the minimal seed set `DatabaseSeeder` provides — safe to skip entirely for a production install. It's additive, not idempotent: run it once on a fresh database, and to re-seed, run `migrate:fresh --seed` first (a second run on an already-seeded database just prints a notice and does nothing).

### Verify your install

After `migrate:fresh --seed`, with the app served (see [Production / LAN deployment](#production--lan-deployment), or `php artisan serve` for a quick local look):

- `/admin/login` shows the sign-in page, styled. The panel works without `npm run build`, but the
  app's own screens (the Check-In Desk, Active Patrons, the help panels) then lose their spacing
  and colours, so build once after install and after any update that changes a view. The kiosk
  screen needs the build too; without it, `/kiosk` says so instead of scanning.
- Log in: `test@example.com` / `password` in `local`, or your `ADMIN_EMAIL` / `ADMIN_PASSWORD` otherwise.
- The **Dashboard** loads with an empty "in the building" widget.
- **Check-In Desk** shows the member/event pickers; **Analytics**, **Members**, and **Feature Flags** all render (empty until you add data, or run `DemoDataSeeder`).
- **Membership Settings** shows the tunables seeded from their defaults (eligibility threshold 5, probation 90 days, event window 15 min).

## Configuring Portico for your club

The seed is deliberately minimal. Nearly everything a club sets — plan prices, categories,
event types, comp reasons, payment methods, role display names, the operational tunables,
and which optional features are even on — is edited in the admin panel at runtime by a
Manager, Admin, or Owner, with no code change and no redeploy.

**[`docs/CONFIGURING.md`](docs/CONFIGURING.md)** walks through the `.env` values, every
settings screen, the feature flags, and a first-week checklist.

## Testing

```bash
./vendor/bin/pest
# or
php artisan test          # also clears config first

./vendor/bin/pest tests/Feature/PricingServiceTest.php --filter=some_test
```

Pest itself always runs against an in-memory SQLite database (`phpunit.xml`'s own `<env>` overrides), never your real `.env`. `.env.testing` exists separately for a different case: running an `artisan` command directly with `--env=testing` (e.g. to sanity-check a migration by hand) — without it, Laravel silently falls back to `.env` and points at your real dev database. `.env.testing` targets a disposable `database/testing.sqlite` instead; delete that file freely, `migrate:fresh` recreates it.

Coverage focuses on the two engines that encode house policy — `AdmissionPolicy` (who gets in) and `PricingService` (what they pay) — plus the role-authorization boundary between Door/Manager/Admin. See `CONTRIBUTING.md`'s Testing section for the specific cases these are expected to cover.

```bash
php vendor/bin/pint        # code style
```

## Roles

Seven nested tiers — `Showrunner ⊂ Volunteer ⊂ DM ⊂ Door ⊂ Manager ⊂ Admin ⊂ Owner` — enforced with plain Laravel policies/gates keyed on `users.role` (`app/Policies/`, plus gates like `view-sensitive-member-fields`, `grant-manager-subscription-perk`, `grant-event-comp`, `record-departures`, and several feature-flag-backed gates in `AppServiceProvider`). No permissions package. These names are the code's own case names, not fixed display text — a Manager+ can relabel any of the seven per install (`/admin/role-labels`) without touching the hierarchy or a single gate; Showrunner and DM ship with generic defaults ("Event Lead"/"Monitor") precisely so a club that prefers that jargon can alias it right back.

| Capability | Showrunner | Volunteer | DM | Door | Manager | Admin | Owner |
|---|:--:|:--:|:--:|:--:|:--:|:--:|:--:|
| Submit a comp request for the one event they're assigned to run (an Admin approves it) ‡ | ✓ | | | | | | |
| Record building departures (Dashboard headcount or a named patron on Active Patrons) | | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| Add visit notes and behavior notes on Active Patrons (each behind its own feature flag) | | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| See every behavior note's full text on Active Patrons — the author is shown to Manager+ only (below DM, you see just your own notes plus a count of the rest) | | | ✓ | ✓ | ✓ | ✓ | ✓ |
| Check members in, take payment, see the admit decision | | | | ✓ | ✓ | ✓ | ✓ |
| Complete a Prospective's name/email/DOB, promote to Irregular | | | | ✓ | ✓ | ✓ | ✓ |
| Collect a subscription payment *during check-in* (member must be subscription-eligible; fixed at the current plan price) | | | | ✓ | ✓ | ✓ | ✓ |
| Redeem voucher credit at check-in (own or another member's balance; partial amounts allowed) | | | | ✓ | ✓ | ✓ | ✓ |
| Open and close a register shift, record miscellaneous payments (register shifts are behind a feature flag) | | | | ✓ | ✓ | ✓ | ✓ |
| Pay tonight's instructor from the register box (instructor payouts are behind a feature flag) | | | | ✓ | ✓ | ✓ | ✓ |
| Show, print, or email a member's kiosk QR code (kiosk check-in is behind a feature flag) | | | | ✓ | ✓ | ✓ | ✓ |
| Rename a username or change a preferred name at the desk (Door only when the matching feature flag is on) | | | | ✓ | ✓ | ✓ | ✓ |
| See watchlist/ban reasons, notes, raw DOB | | | | | ✓ | ✓ | ✓ |
| Edit members, browse/edit any subscription record, view events, manage plans/event types/comp reasons, reports | | | | | ✓ | ✓ | ✓ |
| Use Analytics; edit Membership Settings, Feature Flags, and Role Labels | | | | | ✓ | ✓ | ✓ |
| Browse the voucher ledger | | | | | ✓ | ✓ | ✓ |
| Waive one visit's entry fee at check-in (per-event comp, e.g. a House Sub); Door only with a reason an Admin marked door-allowed, or as their login's comp access allows | | | | (✓) | ✓ | ✓ | ✓ |
| Choose which comp reasons Door may use | | | | | | ✓ | ✓ |
| Convert tonight's paid entry into a subscription, or remove a paid visit while its register shift is open (each needs a reason and is logged) | | | | | ✓ | ✓ | ✓ |
| Put a member on the watchlist and set its review date | | | | | ✓ | ✓ | ✓ |
| Manage an event's admin-run Prepay List (single add or bulk upload) | | | | | ✓ | ✓ | ✓ |
| Manage an event's admin-run Comp List (single add or bulk upload) | | | | | ✓ | ✓ | ✓ |
| Grant the monthly free regular subscription (self or gift to a member) † | | | | | ✓ | | ✓ |
| Create, edit, or delete events (incl. their fees, start/end times, and door-prepay flag), manage volunteer accounts, issue/correct voucher credit | | | | | | ✓ | ✓ |
| Approve or reject a comp request (Manager+ can see the queue on the event's Comp Requests tab) | | | | | | ✓ | ✓ |
| Associate a Skill with a member, by hand or by bulk upload (a Manager can edit or bulk-upload the Skills catalog itself, but not tag a member) | | | | | | ✓ | ✓ |
| Open the Technical page, and Upstream Updates when that flag is on — including "Run update now" once the deploy flag and task are configured | | | | | | ✓ | ✓ |
| Bulk upload staff accounts or vouchers; set up the kiosk tablet | | | | | | ✓ | ✓ |
| Change the club's displayed name (Membership Settings) | | | | | | | ✓ |
| Take a member off the watchlist; remove a paid visit after its register shift has closed | | | | | | | ✓ |
| Reset member & event data (Technical page; takes a backup first) | | | | | | | ✓ |

† Deliberately not monotonic — Admin sits between Manager and Owner in rank but can't grant this perk. See `docs/BLUEPRINT.md` "Monthly Manager & Owner Subscription Perk".

‡ Also deliberately not monotonic — only the Showrunner role itself can open the comp-request page, and only while the "Showrunner comp requests" flag is on. Higher roles review and approve requests from the event's Comp Requests tab instead.

Showrunner's entire surface is the comp-request page. Door's is the check-in desk, the Volunteer-level tools it inherits (Active Patrons and departures), and register shifts and miscellaneous payments; every Manager-level resource returns 403 for Door. Member names shown at the desk follow a club-configurable setting (`preferred_name` by default, or full name, or `username` — and it always falls back to `username` rather than showing a blank); legal name and email never appear outside the Members resource itself. Every Manager+-only capability above is enforced **server-side**, not just hidden in the UI — e.g. a forged check-in payload from a Door session can't apply a per-event comp or grant the subscription perk.

This table covers the roles' distinguishing capabilities, not an exhaustive feature-by-feature matrix — for the full picture (feature flags, per-event payouts, member skill tracking, and everything else added since), see [`docs/FEATURES.md`](docs/FEATURES.md), [`CHANGELOG.md`](CHANGELOG.md), and `docs/BLUEPRINT.md`.

**Subscription eligibility** (`Member::isSubscriptionEligible()`) gates who can subscribe at all, independent of role — including the monthly Manager & Owner perk, which waives price but not this rule: 5+ attended events all-time, or `subscription_eligible` manually set on the member (Manager+, via the Members resource). The threshold is the **Subscription eligibility threshold** on Membership Settings, default 5 (seeded from `SUBSCRIPTION_ELIGIBILITY_THRESHOLD` / `config('membership.subscription_eligibility_threshold')`).

## Screens

Populated with `DemoDataSeeder`'s sample data.

**Analytics** — attendance, revenue, retention, subscriptions, event-by-event comparison, door flow and desk/staff activity, for tonight and for any period you pick (a week, month, quarter, year, or custom dates), each set against the period before, with week-by-week or month-by-month trends, CSV export, and tiles that open the list behind the number.

![Analytics](docs/screenshots/analytics.jpg)

**Members** — the roster, with personal detail masked until you ask for it, CSV export, and bulk upload.

![Members](docs/screenshots/members.jpg)

## Production / LAN deployment

Everything below (Backups, Post-event notifications, Comp-reward vouchers) describes each recurring job on its own. Standing Portico up as a venue's network-reachable check-in server — a dedicated workstation on the club's LAN, multiple devices checking members in at once — is a separate, more involved process: network setup (DHCP reservation, local DNS, an isolated staff network), a from-scratch production install, optional local HTTPS, all the scheduled jobs registered on the real box, and a repeatable way to apply updates afterward. See [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) for the full checklist, plus `scripts/apache/` (a scripted Apache + `mod_php` setup on Windows) and `scripts/deploy.ps1` (one-command updates, optionally triggered from the **Upstream Updates** admin page).

Portico has no Laravel scheduler: every recurring job is a plain Artisan command you register on a timer. Besides the three below, `upstream:check` (optional — only for a fork that tracks an upstream remote) is covered in `docs/DEPLOYMENT.md` §3 and §7, along with the full cadence table.

## Backups

Nightly `mysqldump`, written to a folder that gets copied off the machine on its own (OneDrive/Dropbox/a network share) — never just left on the same disk as the live database.

```bash
php artisan backup:database
```

Writes a gzipped dump to `daily/` under the configured destination, additionally copies it to `monthly/` on the last day of the month (kept indefinitely — `daily/` is pruned to the last `BACKUP_RETENTION_DAYS`, default 30). Configure in `.env`:

```
BACKUP_DESTINATION="C:/Users/<you>/OneDrive/portico-backups"   # defaults to that path if unset
BACKUP_RETENTION_DAYS=30
MYSQLDUMP_PATH="C:/Program Files/MariaDB 12.3/bin/mysqldump.exe"     # set this if mysqldump isn't on PATH — find yours under "C:/Program Files/MariaDB */bin/"
```

**Emergency roster (optional).** Add `BACKUP_EMERGENCY_ROSTER=true` and each backup also writes `roster/<prefix>-roster.xlsx` under the destination, replacing the last one: every member with the door's decision for them (*OK*, *Do not admit*, *Notify …* for the watchlist, *Paperwork needed*), the under-age flag, and whether they hold this month's subscription. It is for a night the system itself is down, and it travels off the machine with the backups. It never holds a ban or watchlist reason, a date of birth, notes or an email, but it does hold names, so it is off by default. `php artisan roster:export` writes it on demand.

**Register the nightly run in Windows Task Scheduler** (this app is never run via `php artisan serve` in production — see `CONTRIBUTING.md`):

1. Task Scheduler → Create Task.
2. General: run whether the user is logged on or not; run with the account that owns this project's `.env`.
3. Triggers: New → Daily, at a low-traffic time (e.g. 3:00 AM).
4. Actions: New → Start a program → `scripts\run-backup.bat` in this project's root, with **Start in** set to the project root.
5. Save, then right-click the task → Run, to confirm it works before trusting it to run unattended.

Output is appended to `storage/logs/backup.log` — check there if a night's backup didn't land.

**Test a restore periodically** — don't wait for a real emergency to find out a backup is bad:

```bash
gunzip -k path\to\backup.sql.gz
mysql -u root -p -e "CREATE DATABASE restore_test"
mysql -u root -p restore_test < path\to\backup.sql
# spot-check a few tables, then drop it
mysql -u root -p -e "DROP DATABASE restore_test"
```

One expected quirk when you diff a restore against the live database: `command_runs` will be one row short. `mysqldump` snapshots the database *before* `backup:database` writes its own "I just succeeded" row at the end of the same run, so that row can never appear in its own backup. Everything else should match exactly, `migrations` included.

## Post-event notifications

Emails and in-app-notifies the Owner(s), plus the event's own assigned Showrunner if it has one, shortly after an event ends — attendance count and revenue, nothing more. Admin isn't pushed anything; the same numbers are visible live on the event's own edit page once it's ended.

```bash
php artisan events:notify-ended
```

The email goes to each recipient's preferred contact email (set on **My account**; the sign-in email if blank), and is skipped for anyone who turned club email off there; the bell notification always arrives. Idempotent — `events.ended_notification_sent_at` is set once an event's been processed, so re-running (or running hourly) never double-sends. Needs a real mail transport configured in `.env` (`MAIL_MAILER=log` by default, which just writes to the log instead of actually delivering anything).

**Register the hourly run in Windows Task Scheduler**, same as the nightly backup above:

1. Task Scheduler → Create Task.
2. Triggers: New → Daily, repeat every 1 hour for a duration of 1 day.
3. Actions: New → Start a program → `scripts\run-notify-event-ended.bat` in this project's root, with **Start in** set to the project root.
4. Save, then right-click the task → Run, to confirm it works before trusting it to run unattended.

Output is appended to `storage/logs/notify-event-ended.log`.

## Comp-reward vouchers

`php artisan vouchers:grant-comp-rewards` grants a comp reason's configured voucher (`comp_reasons.grants_voucher_amount`) to every comped, arrived attendee once their event's `ends_at` has passed — e.g. a "Presenter" comp reason set to $25. The same run grants an event's **workday voucher** (`events.workday_voucher_amount`) to everyone who stayed at least its minimum hours, from check-in to recorded departure. Idempotent — never grants twice for the same attendance row, and a visit earns one reward at most.

```bash
php artisan vouchers:grant-comp-rewards
```

This app has no Laravel scheduler (same as backups above) — register it in Windows Task Scheduler on a timer (hourly is a reasonable default; adjust as needed), via `scripts\run-vouchers-grant-comp-rewards.bat`, the same way `backup:database` already is. Requires the system user seeded by `DatabaseSeeder` (`system@portico.internal` unless you set `SYSTEM_USER_EMAIL`; `active = false` — it exists purely as the ledger's `recorded_by`, and can never actually log in).

## Project status

Current release: **`v1.1.0`** — see [`CHANGELOG.md`](CHANGELOG.md). Portico follows semantic
versioning: a minor release may include a migration, and anything that can break an existing
install waits for a major release; see [`CONTRIBUTING.md`](CONTRIBUTING.md) "Versioning &
releases".

Built through the blueprint's step-by-step build order:

1. ✅ Migrations + seeders
2. ✅ Filament auth + panel; Members resource
3. ✅ Events, Subscriptions, Plans, Event Types resources
4. ✅ Attendance relation managers + `PricingService`
5. ✅ `AdmissionPolicy` + the check-in page
6. ✅ Role policies + reporting widgets
7. ✅ Backups, README, `.env.example`

The app has grown substantially since via many incremental slices — vouchers, guests, prepay / building-capacity, ban exceptions, per-event comp, feature flags, showrunner / instructor payouts, membership settings, member skill tracking, analytics, kiosk self check-in for subscribers, register-box cash handling (close-out envelopes, prepaid cash held for its event, audited payment corrections and visit removals), event check-in close times, a per-user colorblind-friendly palette, and more. The commit history is the detailed record; `CONTRIBUTING.md` covers the conventions and the architecture rules that hold across all of it.

Portico ships a **feature-flag mechanism** (`/admin/feature-flags`, Manager+) so a club can turn off the optional parts it doesn't use — vouchers, add-ons, the pool component, prepay, register shifts, the showrunner comp-request pipeline, showrunner and instructor payouts, the Manager/Owner perk, suspensions, visit and behavior notes, and guests — and opt in to the features that are off by default, such as kiosk check-in, letting Door rename usernames or change preferred names, the cash envelope reminder, upstream update checking, and the web-triggered deploy button. Flags stop new writes; they never hide data already collected. Turning one on sends a setup reminder to the notification bell for each step it still needs. [`docs/CONFIGURING.md`](docs/CONFIGURING.md) lists the flags and their defaults; the kiosk flags are covered in "A kiosk tablet" in [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md).

## License

Licensed under the [GNU Affero General Public License v3.0 or later](LICENSE) (AGPL-3.0-or-later). The AGPL's key difference from the plain GPL: running a modified version of this app on a server and letting others use it over a network counts as distribution, so the modified source must be made available to those users too. The admin panel footer carries a "Source code" link for exactly this reason — set `SOURCE_CODE_URL` in `.env` to point it at your own source if you deploy a modified version (see [`docs/ADOPTING.md`](docs/ADOPTING.md)).
