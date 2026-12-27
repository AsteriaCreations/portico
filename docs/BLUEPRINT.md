# Portico — Design Blueprint

*Standalone Laravel + Filament application. Schema, fee logic, admission rules, and roles.*

Target stack: current Laravel + Filament v5 (PHP 8.4+), MySQL 8 / MariaDB. DDL below is MySQL/MariaDB flavour.

Portico was built to replace a single shared spreadsheet a member club used to run its
door. Several schema decisions below are explained by reference to "the legacy
spreadsheet" — that context is kept because it motivates the design, not because the
spreadsheet matters to a new install. Dollar figures ($60 regular, $25 credit, $15 pool)
are **example seed values**, editable at runtime via the Plans and Membership Settings
screens — never hardcoded.

---

## Entity map

```
        users (staff: showrunner / volunteer / dm / door / manager / admin / owner)
          │ checked_in_by
          ▼
categories ─< members ─< attendance >─ events >─ event_types
                 │            ▲            (entry_fee + optional pool_fee;
                 │            │ prices from    event_type = analytics label)
                 ├─< subscriptions        plans (regular = $25 credit · pool = full)
                 │   (regular→entry, pool→pool component)
                 └─< vouchers             (account-credit ledger; redeemable on
                     (issued by Admin,      behalf of another member)
                      redeemed by any role)
```

Four core tables (categories, members, events, attendance) plus supporting tables added in discussion: **users** (who did it), **subscriptions**, **plans** (editable fees), **event_types** (an analytics label for events), and **vouchers** (account-credit ledger).

---

## What changed from the legacy spreadsheet

- **Events are rows, not columns.** The spreadsheet's date columns become `events`; every filled grid cell becomes an `attendance` row.
- **Pool is an additive per-event component, not a separate event.** An event carries an `entry_fee` and an optional `pool_fee`; a single check-in can draw on *both* subscriptions at once.
- **Events are categorised for analytics.** An `event_type` (manager-managed lookup) tags each event — Social, Pool Social, Class, and so on — so attendance and revenue can finally be sliced by kind. It is a *label only*, never a fee input.
- **DOB is the single source of truth.** The old "Under21 Until" column is gone — both the hard **under-18 block** and the **under-21 flag** derive from `dob`.
- **Color-coded states become explicit flags** (watchlist, banned, deceased, missing paperwork).
- **"Attended 20xx" and "Most Recent Subscription Month" are no longer stored** — they're a `COUNT` and a `MAX`.
- **Fees are editable data**, not hardcoded — held in `plans` with effective dates.

---

## Schema (DDL)

```sql
-- VOLUNTEERS who sign in. Role drives every permission.
CREATE TABLE users (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(80)  NOT NULL,
  email       VARCHAR(120) NOT NULL UNIQUE,
  password    VARCHAR(255) NOT NULL,                 -- Laravel-hashed
  role        ENUM('showrunner','volunteer','dm','door','manager','admin','owner') NOT NULL DEFAULT 'door',
  active      BOOLEAN NOT NULL DEFAULT TRUE,
  created_at  TIMESTAMP NULL, updated_at TIMESTAMP NULL
);

-- MEMBERSHIP CLASS (one per member)
CREATE TABLE categories (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(40) NOT NULL UNIQUE,           -- example seed set: Owner, Manager,
                                                     -- Emeritus, Staff, Former_Staff, SH,
                                                     -- Irregular, Prospective, Guest.
                                                     -- Editable via the Categories screen;
                                                     -- only Prospective/Guest/Irregular are
                                                     -- load-bearing in code (protected names).
  description VARCHAR(255),
  is_comped   BOOLEAN NOT NULL DEFAULT FALSE,        -- free entry (Owner/Emeritus/Staff)
  sort_order  INT NOT NULL DEFAULT 0,
  active      BOOLEAN NOT NULL DEFAULT TRUE
);

-- MEMBERS
CREATE TABLE members (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  member_number     INT UNIQUE,                      -- the club's member "#"; system-assigned
  username          VARCHAR(60) NOT NULL UNIQUE,
  preferred_name    VARCHAR(60),
  first_name        VARCHAR(60),                     -- captured at Prospective completion
  last_name         VARCHAR(60),
  email             VARCHAR(120),
  category_id       INT NOT NULL,
  sponsor_id        INT,                               -- self-referential; the member responsible for a Guest they brought
  date_vetted       DATE,
  prior_visits      INT UNSIGNED NOT NULL DEFAULT 0, -- visits before these records (import/Manager); see below
  dob               DATE,                            -- SOURCE OF TRUTH for 18 & 21 cutoffs
  is_active         BOOLEAN NOT NULL DEFAULT TRUE,
  subscription_eligible BOOLEAN NOT NULL DEFAULT FALSE,
  -- signed forms/waivers are tracked per-signing in member_paperwork now
  -- (see paperwork_types) -- the old single paperwork_date column was
  -- backfilled into a "Standard Paperwork" row and dropped
  -- status flags (were cell colors) --
  on_watchlist      BOOLEAN NOT NULL DEFAULT FALSE,
  watchlist_reason  VARCHAR(255),                    -- MANAGER-ONLY
  watchlist_review_on DATE,                          -- when an Owner decides; NULL => stays on indefinitely
  watchlist_probation_start DATE,                    -- set by an Owner's "remove with probation" (see below)
  is_banned         BOOLEAN NOT NULL DEFAULT FALSE,
  ban_reason        VARCHAR(255),                    -- MANAGER-ONLY
  probation_override_start DATE,                    -- manual override; NULL => basis is the first entry (see below)
  missing_paperwork BOOLEAN NOT NULL DEFAULT FALSE,
  is_deceased       BOOLEAN NOT NULL DEFAULT FALSE,   -- blocks admission, same as is_banned
  hospitality_note  VARCHAR(120),
  desk_note         VARCHAR(255),                    -- written by Manager+, shown to Door+ at the desk; informational only
  desk_note_until   DATE,                            -- last day the desk shows it; NULL => until cleared
  notes             TEXT,                            -- MANAGER-ONLY
  kiosk_token       VARCHAR(64) UNIQUE,              -- what the member's kiosk QR carries; never in a form, never serialized
  kiosk_token_generated_at TIMESTAMP NULL,
  kiosk_token_emailed_at TIMESTAMP NULL,         -- last real email of this code; cleared when it is replaced
  created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  FOREIGN KEY (category_id) REFERENCES categories(id),
  FOREIGN KEY (sponsor_id)  REFERENCES members(id)
);
-- on_probation is NOT a stored column — it's derived (Member::isOnProbation()):
--   on probation while today < (probation_override_start ?? date of first entry) + probation_period_days (config, default 90)
--   first entry = earliest attendance.checked_in_at (a prepaid-but-not-arrived row doesn't count),
--   the visit where a new member first does paperwork. date_vetted plays no part.
--   prior_visits > 0 (visits before these records) and no override => never on probation, never a
--   first visit (Member::isFirstVisit(), the new-member badge); counted toward eligibility with no window.
--   reporting-only: never affects admission or pricing.
-- Watchlist review is derived too (Member::isWatchlistReviewDue()): due while
--   on_watchlist and watchlist_review_on <= today. Manager+ sees a count on the
--   Members nav badge; only an Owner resolves it (remove / extend / keep on).
-- Watchlist probation (Member::isOnWatchlistProbation()), tracked separately
--   from the new-member probation above: while off the watchlist and
--   today < watchlist_probation_start + MembershipSetting::watchlistProbationDays().
--   membership_settings.watchlist_probation_mode picks the rule:
--     'same' (default) -> probation_period_days, and blocks guests exactly when
--                         new-member probation does (! guests_allowed_during_probation)
--     'custom'         -> watchlist_probation_days / watchlist_probation_blocks_guests
--     'off'            -> no watchlist probation
--   A desk/Active Patrons flag only -- never affects admission.

-- WATCHLIST REVIEWS — append-only record of each Owner decision on a
-- watchlist entry. The on/off flip itself is still logged in
-- member_status_changes.
CREATE TABLE watchlist_reviews (
  id                 INT AUTO_INCREMENT PRIMARY KEY,
  member_id          INT NOT NULL,
  decision           ENUM('removed','extended','kept_indefinitely') NOT NULL,
  previous_review_on DATE,
  new_review_on      DATE,                             -- set only for 'extended'
  probation_started  BOOLEAN NOT NULL DEFAULT FALSE,
  notes              VARCHAR(255),
  decided_by         INT NOT NULL,
  created_at         TIMESTAMP NULL,                   -- append-only: no updated_at, no edit/delete path
  FOREIGN KEY (member_id)  REFERENCES members(id),
  FOREIGN KEY (decided_by) REFERENCES users(id)
);

-- BAN EXCEPTIONS — a one-time exception admitting a specific banned member to
-- a specific event without lifting the ban itself (e.g. a re-introduction to
-- decorum at a newbie night). Surfaces at the door as a WARN, not a silent OK.
CREATE TABLE ban_exceptions (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  member_id   INT NOT NULL,
  event_id    INT NOT NULL,
  granted_by  INT NOT NULL,
  reason      VARCHAR(255),
  created_at  TIMESTAMP NULL,                        -- append-only: no updated_at, no edit/delete path
  UNIQUE (member_id, event_id),
  FOREIGN KEY (member_id)  REFERENCES members(id),
  FOREIGN KEY (event_id)   REFERENCES events(id),
  FOREIGN KEY (granted_by) REFERENCES users(id)
);

-- MEMBER STATUS CHANGES — append-only audit trail for is_banned/on_watchlist
-- changes: who changed it, to what, when, and why. Edit access to those two
-- fields stays Manager+, except that taking someone OFF the watchlist is
-- Owner-only (enforced by the same observer). Written by a model observer,
-- not a form.
CREATE TABLE member_status_changes (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  member_id   INT NOT NULL,
  status      ENUM('banned','watchlist') NOT NULL,
  value       BOOLEAN NOT NULL,                       -- the new state being set
  reason      VARCHAR(255),
  changed_by  INT NOT NULL,
  created_at  TIMESTAMP NULL,                        -- append-only: no updated_at, no edit/delete path
  FOREIGN KEY (member_id)  REFERENCES members(id),
  FOREIGN KEY (changed_by) REFERENCES users(id)
);

-- EVENT TYPES — descriptive taxonomy for analytics (manager-managed lookup; NOT a pricing input)
CREATE TABLE event_types (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(40) NOT NULL UNIQUE,           -- Social, Pool Social, Class, Private Rental, Meeting, Special
  description VARCHAR(255),
  sort_order  INT NOT NULL DEFAULT 0,
  active      BOOLEAN NOT NULL DEFAULT TRUE
);

-- EVENTS — two independent optional charges; concurrent same-day events allowed (no unique on date)
CREATE TABLE events (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  event_date    DATE NOT NULL,
  starts_at     DATETIME,                            -- additive to event_date; also widens the check-in picker's "current" window for an event spanning midnight
  ends_at       DATETIME,                             -- once past, the comp list's voucher rewards become grantable (vouchers:grant-comp-rewards)
  checkin_closes_at DATETIME,                       -- no new check-ins (desk or kiosk) once past; defaults from ends_at (see "Check-in close time")
  name          VARCHAR(80),                         -- 'Sunday Pool Social', etc.
  event_type_id INT,                                 -- FK -> event_types (label / analytics ONLY, not a fee input)
  entry_fee     DECIMAL(8,2) NOT NULL DEFAULT 0,     -- regular admission; 0 => pool-only event; never charged once the event has price tiers
  comped_entry_fee DECIMAL(8,2),                     -- what comped categories pay for entry here; NULL => free (the usual comp), capped at entry_fee
  pool_fee      DECIMAL(8,2) NOT NULL DEFAULT 0,     -- Pool add-on's price for this event; 0 => pool closed / none (see add_ons below)
  workday_voucher_amount DECIMAL(8,2),               -- workday: voucher granted after the event to each attendee who stayed workday_min_hours; NULL => ordinary event
  workday_min_hours DECIMAL(4,2),                    -- workday: hours from checked_in_at to departed_at that earn the voucher; set together with workday_voucher_amount
  door_prepay_enabled BOOLEAN NOT NULL DEFAULT FALSE, -- lets this event surface at the check-in desk ahead of its own date
  subscriptions_apply BOOLEAN NOT NULL DEFAULT TRUE,  -- FALSE => no subscription (Regular or add-on) covers this event; subscribers pay full price
  showrunner_id INT,                                  -- FK -> members; the member running this event (Showrunner role's comp-list nominations, Admin-approved)
  host_id       INT,                                  -- FK -> members; automatically free entry at THIS event when they check in (see "Host")
  notes         VARCHAR(255),
  archived_at   TIMESTAMP NULL,                       -- NULL = active; set = retired, history kept (see "Archived events")
  archived_by   INT,                                  -- FK -> users; who archived it (cleared on unarchive)
  created_by    INT,
  created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  FOREIGN KEY (created_by)    REFERENCES users(id),
  FOREIGN KEY (event_type_id) REFERENCES event_types(id),
  FOREIGN KEY (showrunner_id) REFERENCES members(id),
  FOREIGN KEY (host_id)       REFERENCES members(id),
  FOREIGN KEY (archived_by)   REFERENCES users(id)
);
-- has_entry = entry_fee > 0 · has_pool = pool_fee > 0 (both derived, not stored)

-- Optional named entry prices for one event; see "Price tiers"
CREATE TABLE event_price_bands (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  event_id   INT NOT NULL,                           -- FK -> events, ON DELETE CASCADE
  name       VARCHAR(60) NOT NULL,                   -- 'Sliding scale', 'Supporter', ...
  price      DECIMAL(8,2) NOT NULL,
  sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_event_band (event_id, name),
  FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE
);
-- A tier offered only to members who arrived at one of these events; see "Price tiers"
CREATE TABLE event_price_band_qualifiers (
  id                  INT AUTO_INCREMENT PRIMARY KEY,
  event_price_band_id INT NOT NULL,                  -- FK -> event_price_bands, ON DELETE CASCADE
  event_id            INT NOT NULL,                  -- FK -> events (the qualifying event), ON DELETE CASCADE
  created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE KEY uq_band_qualifier (event_price_band_id, event_id)
);
-- Event cost is fixed — creating, editing, archiving, or deleting an event is Admin+ only (EventPolicy).
-- Archived events: out of the check-in desk, Active Patrons, the Showrunner screen and the
-- default events list; read-only, with every attendance/payment/comp row kept. A past event
-- can always be archived, an upcoming one only while it has no attendance. Delete is allowed
-- only for an event nothing references (no attendance, comp requests, day passes or ban
-- exceptions); otherwise archive. With the auto_archive_events flag on, events:archive-ended
-- (daily) archives events that ended more than auto_archive_events_after_days (default 30) ago,
-- archived_by = the system user; an event without ends_at counts from its event_date.
-- starts_at must be on event_date; fees are >= 0.
-- starts_at/ends_at are nullable at the DB level (the ~111 events that predate this
-- feature stay null) but the EventForm requires both going forward, ends_at after starts_at.

-- OCCUPANCY ADJUSTMENTS — append-only ledger of known departures (or
-- corrections) reducing the building's effective occupancy for a given
-- night; attendance rows are never rewritten, so a departure can't be
-- "un-counted" any other way. See "Prepay events" below.
CREATE TABLE occupancy_adjustments (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  for_date    DATE NOT NULL,
  delta       INT NOT NULL,                          -- negative = departures freeing up room
  reason      VARCHAR(255),
  recorded_by INT NOT NULL,
  created_at  TIMESTAMP NULL,                        -- append-only: no updated_at, no edit/delete path
  FOREIGN KEY (recorded_by) REFERENCES users(id)
);
-- This ledger stays purely anonymous ("N people left, don't know exactly
-- who"). Departing a specific, known person instead sets attendance.departed_at
-- (see below) via the Active Patrons page — CapacityService::occupancy()
-- excludes departed rows from its attendance COUNT the same way this ledger's
-- SUM already reduced it. Both mechanisms coexist; see the code for details.

-- ADD_ONS — editable catalog of chargeable extras, including Pool. `kind='entry'`
-- marks the one protected row every Regular subscription targets (so plans/
-- subscriptions can reference one NOT NULL add_on_id FK for every target,
-- Entry included — a nullable "no target" case would break the unique index
-- below, since SQL treats two NULLs as non-colliding). `subscribable` gates
-- whether this add-on participates in the coverage engine (comp/subscription/
-- day-pass) at all; a non-subscribable add-on is a flat, always-full-price
-- extra (Private room rental, Sleepover) tracked only via attendance_add_ons,
-- never through PricingService. `priced_per_event` means the price varies by
-- event (Pool, from events.pool_fee) rather than one flat catalog `price`.
CREATE TABLE add_ons (
  id               INT AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(60) NOT NULL UNIQUE,
  kind             ENUM('entry','addon') NOT NULL DEFAULT 'addon',
  priced_per_event BOOLEAN NOT NULL DEFAULT FALSE,
  price            DECIMAL(8,2),                     -- NULL when priced_per_event
  subscribable     BOOLEAN NOT NULL DEFAULT FALSE,
  max_per_night    INT,                               -- building-wide cap (e.g. one rentable room); NULL = unlimited
  is_overnight     BOOLEAN NOT NULL DEFAULT FALSE,     -- extends sponsor accountability / Active Patrons visibility past midnight
  description      VARCHAR(255),
  sort_order       INT NOT NULL DEFAULT 0,
  active           BOOLEAN NOT NULL DEFAULT TRUE
);

-- SUBSCRIPTIONS — monthly, tied to a calendar month
CREATE TABLE subscriptions (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  member_id     INT NOT NULL,
  add_on_id     INT NOT NULL,                        -- what this covers: the entry add-on, or a subscribable one (e.g. Pool)
  covered_month DATE NOT NULL,                        -- first day of covered month (e.g. 2026-07-01)
  amount_paid   DECIMAL(8,2) NOT NULL DEFAULT 0,
  voucher_coverage DECIMAL(8,2) NOT NULL DEFAULT 0,      -- voucher credit spent on this month; amount_paid is the money taken (see Vouchers)
  paid_on       DATE,
  recorded_by   INT,
  comp_source   VARCHAR(50),                          -- e.g. 'manager_monthly_perk'; NULL for a normal paid sub
  notes         VARCHAR(255),                          -- audit detail, e.g. "gifted to <member>"
  created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE (member_id, add_on_id, covered_month),
  FOREIGN KEY (member_id)  REFERENCES members(id),
  FOREIGN KEY (add_on_id)  REFERENCES add_ons(id),
  FOREIGN KEY (recorded_by) REFERENCES users(id)
);

-- PLANS — editable, effective-dated fee settings (manager-managed)
CREATE TABLE plans (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  add_on_id      INT NOT NULL,                       -- what this plan prices: the entry add-on, or a subscribable one
  price          DECIMAL(8,2) NOT NULL,              -- e.g. 60.00 entry · 15.00 pool (seed defaults, editable)
  credit         DECIMAL(8,2),                       -- per-visit credit (e.g. 25.00 for entry); NULL = full coverage instead
  effective_from DATE NOT NULL,
  effective_to   DATE,                               -- NULL = current
  created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  FOREIGN KEY (add_on_id) REFERENCES add_ons(id)
);

-- ATTENDANCE — the join + a self-auditing entry price record. Every other
-- chargeable (Pool, and any other subscribable add-on) is its own
-- attendance_add_ons row below, not a second hardcoded pair of columns here.
CREATE TABLE attendance (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  member_id         INT NOT NULL,
  event_id          INT NOT NULL,
  checked_in_by     INT,                             -- WHICH volunteer (attribution)
  checked_in_at     TIMESTAMP NULL,
  departed_at       TIMESTAMP NULL,                  -- set from the Active Patrons page; excluded from CapacityService::occupancy()
  -- ENTRY component snapshot --
  entry_fee         DECIMAL(8,2) NOT NULL DEFAULT 0, -- snapshot of event.entry_fee, or of the price tier's price
  price_band_id     INT,                             -- FK -> event_price_bands ON DELETE SET NULL; the tier sold, NULL on an untiered event
  price_band_name   VARCHAR(60),                     -- the tier's name then, kept if the tier is renamed or deleted
  entry_coverage    DECIMAL(8,2) NOT NULL DEFAULT 0, -- comp, regular-subscription credit, or a manager's per-visit comp
  entry_covered_by  ENUM('none','comp','regular_subscription','legacy_import','event_comp') NOT NULL DEFAULT 'none',
  comp_reason_id    INT,                             -- set only when entry_covered_by = 'event_comp' (see Comp reasons)
  -- settlement --
  voucher_coverage  DECIMAL(8,2) NOT NULL DEFAULT 0, -- account-credit applied after subscription coverage (see Vouchers)
  amount_paid       DECIMAL(8,2) NOT NULL DEFAULT 0, -- (entry_fee-entry_coverage) + every add-on line's (fee-coverage) - voucher_coverage
  payment_method    VARCHAR(30),
  prepaid_ahead     BOOLEAN NOT NULL DEFAULT FALSE,  -- paid before the event's night (desk prepay or Prepay List); its cash is held for the event, outside the box (see "Prepaid cash")
  on_behalf_note    VARCHAR(120),                    -- guest / paid-for-by breadcrumb
  notes             VARCHAR(255),
  created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL,
  UNIQUE (member_id, event_id),
  FOREIGN KEY (member_id)     REFERENCES members(id),
  FOREIGN KEY (event_id)      REFERENCES events(id),
  FOREIGN KEY (checked_in_by) REFERENCES users(id),
  FOREIGN KEY (comp_reason_id) REFERENCES comp_reasons(id)
);

-- ATTENDANCE_ADD_ONS — one row per add-on charged on a visit, name/price
-- snapshotted at purchase time (never rewritten by a later catalog edit).
-- `price` is the amount actually paid for the line (fee-coverage), the same
-- meaning for a flat item or a subscribable one, so it always folds straight
-- into attendance.amount_paid. `fee`/`coverage`/`covered_by` are only ever
-- set for a subscribable add-on's line (Pool, at launch) -- null/0/null for
-- an ordinary flat add-on, which never goes through PricingService at all.
CREATE TABLE attendance_add_ons (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  attendance_id INT NOT NULL,
  add_on_id    INT,                                  -- nullable: survives the catalog row being deleted later
  name         VARCHAR(60) NOT NULL,
  price        DECIMAL(8,2) NOT NULL,
  fee          DECIMAL(8,2),
  coverage     DECIMAL(8,2) NOT NULL DEFAULT 0,
  covered_by   ENUM('none','comp','subscription','day_pass','legacy_import'),
  is_overnight BOOLEAN NOT NULL DEFAULT FALSE,
  created_at   TIMESTAMP NULL,
  FOREIGN KEY (attendance_id) REFERENCES attendance(id),
  FOREIGN KEY (add_on_id)     REFERENCES add_ons(id)
);

-- COMP REASONS — extensible list of reasons a specific visit's entry was waived
-- (e.g. "House Sub"), editable settings data rather than a hardcoded enum —
-- distinct from a member's own comped category, which is permanent (see
-- Categories above). Only ever waives the ENTRY component; pool is priced
-- independently. Manager+ can add to this list as new reasons come up.
CREATE TABLE comp_reasons (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(60) NOT NULL UNIQUE,           -- e.g. "House Sub", "Presenter"
  description VARCHAR(255),
  grants_voucher_amount DECIMAL(8,2),                -- NULL = no automatic voucher; else granted once the event ends (vouchers:grant-comp-rewards)
  sort_order  INT NOT NULL DEFAULT 0,
  active      BOOLEAN NOT NULL DEFAULT TRUE
);

-- VOUCHERS — append-only account-credit ledger; no stored balance (SUM(amount) per member = balance)
CREATE TABLE vouchers (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  member_id     INT NOT NULL,                         -- whose balance this row affects
  amount        DECIMAL(8,2) NOT NULL,                 -- positive = issued, negative = redeemed
  reason        VARCHAR(255) NOT NULL,                 -- never blank — see Vouchers below
  attendance_id INT,                                    -- set on redemption rows: the visit this covered
  subscription_id INT,                                  -- set on redemption rows that paid toward a subscription month
  recorded_by   INT NOT NULL,                            -- who performed the transaction
  created_at TIMESTAMP NULL,
  FOREIGN KEY (member_id)     REFERENCES members(id),
  FOREIGN KEY (attendance_id) REFERENCES attendance(id),
  FOREIGN KEY (subscription_id) REFERENCES subscriptions(id),
  FOREIGN KEY (recorded_by)   REFERENCES users(id)
);

CREATE INDEX ix_attendance_event  ON attendance(event_id);
CREATE INDEX ix_attendance_member ON attendance(member_id);
CREATE INDEX ix_events_date        ON events(event_date);
CREATE INDEX ix_events_type        ON events(event_type_id);
CREATE INDEX ix_subs_lookup        ON subscriptions(member_id, add_on_id, covered_month);
CREATE INDEX ix_vouchers_member    ON vouchers(member_id);
```

**This DDL covers the core domain plus a few early additions** (`ban_exceptions`, `member_status_changes`, `occupancy_adjustments`, `comp_reasons`). It is not kept in lockstep with every table added since — `payment_methods`, `comp_requests`, `add_on_day_passes`, `miscellaneous_payments`, `registers`/`register_shifts`, `membership_settings` (incl. its feature-flag columns), `member_username_changes`, `skills`/`member_skill`, `showrunner_payout_tiers`/`instructor_pay_rates`, `attendance_behavior_notes`/`behavior_note_retractions`, `paperwork_types`/`member_paperwork`, `payment_corrections`, and `visit_removals` are all real, in-use tables that this block doesn't define. **Migrations under `database/migrations/` are the source of truth for the schema** — read those for the current shape of any table.

Note the **snapshot columns**: a check-in records how each component's price was reached *at that moment*, so later fee changes never rewrite history. Entry lives on `attendance` itself; every other chargeable a visit draws on (Pool, and any other subscribable add-on) is its own `attendance_add_ons` row — a single shared shape for "a charge that can be comped/subscribed/day-passed," rather than a second hardcoded pair of columns per new chargeable. `voucher_coverage` is a further, independent settlement line on `attendance` — it discounts the *combined* total still due after entry and every add-on line's own coverage, not a specific component (see Vouchers below).

---

## Fee pipeline (per attendance row)

Runs once per check-in. Entry is priced on its own; every **subscribable**
add-on (Pool, at launch — see "Add-ons" below) is priced independently of
entry and of every other add-on, each drawing on its own subscription/
day-pass/comp coverage. A non-subscribable add-on (a rentable room, a
sleepover) never runs through this pipeline at all — flat price, always
charged in full, folded straight into `amount_paid`. `event_type` plays no
part here.

```
price(member, event, band = None):
    # A tiered event is priced only from the tier picked (see "Price tiers");
    # without one, or with another event's, it's a programming error.
    if band is not None:
        assert band.event_id == event.id
        entry = band.price
    else:
        assert not event.price_bands
        entry = event.entry_fee    # 0 on a pool-only event

    # Comp categories are free on everything subscribable — except entry
    # at an event with a comped_entry_fee, where they pay that (capped at entry)
    if member.category.is_comped:
        lines = [ (addOn, fee, fee, 'comp') for addOn in subscribable_add_ons()
                  if (fee := addOn.price_for(event)) is not None ]
        due = min(entry, event.comped_entry_fee) if event.comped_entry_fee is not None else 0
        return entry_fee=entry, entry_cov=entry - due, entry_src='comp',
               add_on_lines=lines, due=due

    month = first_of_month(event.event_date)

    # An event subscriptions don't cover prices every subscriber as if they
    # had none: no Regular credit, no add-on subscription. Comp categories
    # (above), the host, a private rental's spots and day passes still apply.
    if not event.subscriptions_apply:
        active_sub = lambda *_: False

    # ENTRY — the event's host is automatically free, ahead of any subscription
    if entry > 0 and event.host_id == member.id:
        entry_cov = entry ; entry_src = 'host'
    # ENTRY — Regular subscription, per-event $25 credit, floored at zero
    elif entry > 0 and active_sub(member, entry_add_on, month):
        entry_cov = min(entry, current_plan(entry_add_on).credit)   # 25
        entry_src = 'regular_subscription'
    else:
        entry_cov = 0 ; entry_src = 'none'

    # Every subscribable add-on priced for this event (Pool, at launch) —
    # day pass beats an active subscription beats nothing, same precedence
    # Pool always had.
    lines = []
    for addOn in subscribable_add_ons():
        fee = addOn.price_for(event)
        if fee is None: continue
        if has_day_pass(member, addOn, event):
            cov, src = fee, 'day_pass'
        elif active_sub(member, addOn, month):
            credit = current_plan(addOn).credit
            cov, src = (min(fee, credit) if credit is not None else fee), 'subscription'
        else:
            cov, src = 0, 'none'
        lines.append((addOn, fee, cov, src))

    due = (entry - entry_cov) + sum(fee - cov for (_, fee, cov, _) in lines)
    return entry_fee=entry, entry_cov, entry_src, add_on_lines=lines, due

# active_sub = a subscriptions row where member + add_on_id match
# and covered_month = the first-of-month of the event's date.
# subscribable_add_ons() = add_ons where subscribable AND active
# (Pool additionally drops out while the pool_enabled flag is off —
# see "Feature flags" — but that never affects pricing of an event that
# already has a nonzero pool_fee or coverage from an existing subscription,
# only whether NEW Pool commitments can be bought).
```

Coverage matrix (entry $8, pool $5 where present):

| Event shape | Nothing | Regular Subscription | Pool Subscription | Both |
|---|---|---|---|---|
| Entry only ($8) | $8 | $0 | $8 | $0 |
| Entry + pool ($8+$5) | $13 | $5 | $8 | $0 |
| Pool only ($5) | $5 | $5 | $0 | $0 |

Each subscription discounts only its own line. `entry_fee = 0` is a pool-only event; a pool event with no price for it produces no add-on line at all — no separate "type" needed for pricing. The `event_type` label plays no part in the math; fees come solely from `entry_fee` and each add-on's own price.

**Check-in desk flow**: member is looked up first — it alone determines admission decision, subscription eligibility, and guest-sponsor status — then event, since that only affects per-event price and capacity. Member status (raw ban/watchlist/deceased flags, subscription eligibility, Prospective identity-capture) shows the moment a member is selected, before any event is picked — only the *final* admission outcome (ban exceptions, age) and anything touching an attendance row need an event too. A subscription itself can be bought two ways: standalone against the member's account the moment they're selected (no event needed — `SubscriptionBundleService::purchase()`, the same mechanism `ListSubscriptions::bulkPurchaseAction()` already uses standalone, Manager+, for phone-order purchases; the check-in page's version is deliberately ungated, matching the existing "subscription collection at check-in is every role including Door" rule), or bundled into check-in itself via live, on-page subscription/per-event-comp/voucher state (not sealed inside a "Check In" confirmation dialog), so staff see the running total update as they pick things; `PricingService::previewWithSelections()` runs the same `price()` math above against a selected-but-not-yet-purchased option, without writing a speculative `subscriptions` row. Either way "Check In" itself is a small final-confirm step (payment method, notes) reading whatever coverage — bought standalone or picked live — is already in effect.

The event picker's "current" window (`CheckIn::eventSelectQuery()`/`defaultEventId()`) isn't `event_date` alone: an event's own `event_date` still matches for the whole calendar day regardless of its actual `starts_at`/`ends_at`, but an event that spans midnight would otherwise vanish from the picker the instant the clock passes 12am, since `event_date` no longer says "today." Widened with an additional check — is `now()` within `starts_at`/`ends_at`, plus `config('membership.event_window_buffer_minutes')` (default 15) of slack on each side, so staff can pull the event up a little before it officially starts and keep working it a little after it ends. `door_prepay_enabled` events are unaffected by any of this — that flag alone surfaces them, however far in the future their own `starts_at`/`ends_at` fall.

**Check-in close time.** `events.checkin_closes_at` is when the desk and kiosk stop taking new check-ins for a running event (`Event::isCheckInClosed()`): the desk hides "Check in" and says when it closed, the kiosk answers "closed", and `CheckInService` refuses a late submission inside its transaction. Marking arrived someone already on the Prepay or Comp List, departures, and prepays for a later event are unaffected. A member on their first visit (`Member::isFirstVisit()`: never marked arrived anywhere, and no `prior_visits`) can still be checked in at the desk after the close (`Event::isCheckInClosedFor()`), so a Prospective doing paperwork at the close isn't turned away; the desk says why. A club can turn this off with `membership_settings.first_visit_after_close_enabled` (Membership Settings, default on), and then the close applies to everyone. The kiosk stays closed for everyone either way. Left blank, it defaults on save (`Event::defaultCheckInClose()`): an event whose `ends_at` falls on a later day than `starts_at` closes `membership_settings.checkin_close_minutes_overnight` (default 60) before its end, any other `checkin_close_minutes_same_day` (default 30) before, never before `starts_at`. A club wanting check-in open to the end sets it to `ends_at`.

---

## Host (automatic free entry)

Each event can have one `host_id` (set on the event, Admin+ only — same edit bar as the rest of the event record). When the host checks in to the event they're hosting, their entry is free **automatically** — no comp request, no checkbox, nothing for staff at the desk to do. This is what distinguishes it from the two other "someone doesn't pay" mechanisms:

- **`categories.is_comped`** — permanent, applies to *every* event that member ever attends, regardless of who's hosting.
- **Per-event comp** (below) — a one-off decision a Manager+ makes *at check-in* for a specific visit, requiring a person to click a checkbox.
- **Host** — deterministic from the event record itself (`event.host_id == member.id`), exactly like `regular_subscription` coverage is deterministic from an active subscription. That's why it's baked directly into `price()` above rather than layered on as a separate `applyX()` step: it's a property of *this* member+event pair, not a per-visit staff decision.

Entry only, same as per-event comp — pool is priced independently (the host still needs a Pool subscription, or pays the pool fee, if the event has one). Checked ahead of the Regular subscription in the pipeline, so a host's own subscription (if they have one) is never needed to zero out their own event. Also distinct from **Showrunner** (`showrunner_id`, a separate role that can nominate *other* members for an Admin-approved comp on the event they're running) — Host is about the host's own entry, not anyone else's, and needs no approval step.

---

## Price tiers

An event can carry several named entry prices (`event_price_bands`, e.g. "Sliding scale" $20,
"Supporter" $60), for a night where the patron picks what they pay. An event without tiers is
untouched. With tiers:

- **The tier is a required choice, never a default.** `events.entry_fee` is never offered or
  charged. `PricingService::price()` throws `PriceBandRequired` for a tiered event priced without
  one of its own tiers, so no path can quietly fall back to it.
- **Check-In Desk:** a "Price tier" picker under Event, empty for each new member and cleared on
  every member/event change and after check-in. Until one is picked there's no Due figure ("pick a
  price tier first") and no Check in button. `CheckInService` re-checks it: a missing tier, or one
  from another event, refuses the check-in (`CheckInRefused`), even from a forged payload.
- **Prepay List / Attendance tabs** (event and member): the same required field, re-checked
  server-side (`PicksPriceBand`). **Prepay bulk upload:** the tier's name in column C (any case);
  a row with none, or an unknown name, is skipped and logged.
- **Comp List, approved comp requests, Comp List upload:** the comp waives entry, so the cheapest
  tier is recorded.
- **Tiers unlocked by another event** (`event_price_band_qualifiers`): a tier can list qualifying
  events, e.g. one or more training nights ahead of the event. It is then offered only to a member
  who arrived (`checked_in_at` set) at **any one** of them; a prepay they never arrived for doesn't
  count, so they must attend first. No tier lists means open to everyone. The rule lives in
  `EventPriceBand::isAvailableTo()` (`Event::priceBandsFor()` for all of an event's tiers at once)
  and has no override: the desk picker and the Prepay List / Attendance tabs offer only the tiers
  the member may have, with a hint naming what unlocks the rest; `CheckInService` and
  `PicksPriceBand` refuse a locked tier even from a forged payload; the prepay bulk upload skips and
  logs the row. A comp records the cheapest tier the member may have (the event's cheapest if every
  tier is locked to them). Deleting a qualifying event drops it from the list, and a tier left with
  none opens to everyone. Duplicate copies each tier's qualifying events.
- **Event page** (Manager+, `EventPriceTierWidget`): visits per tier, prepaid and not yet arrived /
  arrived / total, with who can pick each tier; a deleted tier's visits count under their recorded
  `price_band_name`. Training-example visits are left out.
- **Kiosk and sign-in check-in** can't ask, so a tiered event sends the patron to the desk, even
  a subscriber who would owe nothing.
- **Coverage:** everything in the fee pipeline applies to the tier's price: a Regular
  subscription's credit comes off whichever tier is picked, a comped category's
  `comped_entry_fee` is capped at it, the host and a rental spot cover it in full.
- **Showrunner commission:** there's no one entry fee, so attendees are numbered in arrival order
  (`checked_in_at`) and each percentage band's rate applies to the sum of the tier prices
  (`attendance.entry_fee`) its own attendees paid. A subscription-covered attendee counts when
  their own tier's price exceeds the credit. An event without tiers keeps the listed-fee rule.
- **History:** each visit keeps the tier (`attendance.price_band_id`, and `price_band_name` in case
  it's renamed or deleted); `entry_fee` keeps its price. Editing or deleting a tier changes nothing
  already recorded. Duplicate copies the source event's tiers (`EventDuplicator`), since the form's
  Repeater, like the add-on picker, only saves through a page.

---

## Per-event comp (waiving one visit's entry)

Distinct from a member's own comped category (`categories.is_comped` — permanent, applies to everything that member ever attends): this is a **Manager+** decision to waive **one specific visit's entry fee**, e.g. a member who worked that event as a "House Sub." Every add-on line is priced independently — a comped entry doesn't touch pool or any other add-on.

A separate, explicit step layered on top of `price()` above, the same shape as applying voucher credit — not baked into the pipeline itself, since it's a one-off decision about a visit, not a property of member+event:

```
applyEventComp(breakdown):
    if breakdown.entry_cov >= breakdown.entry_fee: return breakdown   # already free: keep its coverage
    return entry_fee=breakdown.entry_fee,
           entry_cov=breakdown.entry_fee, entry_src='event_comp',   # full override
           add_on_lines=breakdown.add_on_lines,   # untouched
           due = breakdown.due - (breakdown.entry_fee - breakdown.entry_cov)
```

Overrides whatever `price()` computed for an entry that still owes something — nothing, a partial regular-subscription credit, or a comped category's reduced `comped_entry_fee`. **An entry already fully covered** (a subscription whose credit covers the fee, a comped category, the host) **is left as it is**: the comp waives nothing, so the visit keeps its real coverage. A subscriber's visit stays subscription revenue (still counted in the showrunner headcount) and isn't reported as comp cost. The reason is still recorded, so a reason's voucher can still be granted. `comp_reason_id` (optional) records why, from the extensible `comp_reasons` list — a manager can add a new reason as one comes up; it's editable settings data, not a hardcoded enum, same pattern as `event_types`/`plans`. Enforced server-side (not just a hidden checkbox): the check-in page only *applies* the comp if the submitting user passes the `grant-event-comp` gate (Manager+), regardless of what's in the submitted payload.

**Voucher only if entry was already free.** A comp reason with a voucher amount can also set `voucher_only_if_already_covered`. `vouchers:grant-comp-rewards` then grants that reason's voucher only to visits whose entry was already covered (not `event_comp`). One "Brought donation items" reason then gives a would-be payer free entry and an already-free member a voucher instead. Off by default, so every existing reason still rewards every comped visit.

**Door-allowed reasons.** An Admin+ can mark a comp reason `door_allowed` (e.g. "Brought donation items" for a donation-drive night). Door staff then see the comp checkbox at the desk, offered *only* those active reasons, and can comp with them without a Manager present. The gate takes the chosen reason (`Gate::allows('grant-event-comp', [$reason])`): Manager+ passes with any reason; Door passes only with an active, door-allowed one, so a forged payload naming any other reason, or none, is still ignored. Below Door never passes. Only Admin+ can change `door_allowed` (`manage-door-comp-reasons` gate, enforced on every save path by `CompReasonObserver`); it defaults off, so upgrading never widens who can comp.

**Comp access at the desk.** One club-wide setting decides which comp reasons Door logins may use: **Comp entry at the desk** on Membership Settings → Check-In Desk (`membership_settings.desk_comp_access`, `App\Enums\DeskCompAccess`, Admin+ to change, `manage-desk-access`; read-only for a Manager): **Door-allowed reasons only** (the default), **Any reason, with a Manager's PIN**, or **Any reason**. It applies to every Door login alike. An Admin+ can still trust one Door login to comp with any reason without a PIN, on the Users page (**Comp any reason without a PIN**, `users.desk_comp_without_pin`). `User::deskCompAccess()` combines the two. Door-allowed reasons stay open to every Door login whatever this says, and Manager+ always comps with any reason (`User::canCompWith()`). (Until 2026-12 this was a three-way choice on every login, `users.desk_comp_access`; the upgrade turned *Any reason* into the login's own switch and made the club setting *with a Manager's PIN* if any login had that.) Under *with a Manager's PIN*, picking any other reason shows *Approved by* and *Approver PIN* at the desk: an active Manager+ picks their name and types the 4–6 digit desk PIN they set on **My account** (hashed in `users.desk_pin`, set only with their current password). `CheckInService` checks it through `DeskApprovalService` before the comp gate, which then takes the approver as a third argument (`Gate::allows('grant-event-comp', [$reason, $approver])`). A wrong or missing PIN refuses the whole check-in, so nothing is saved or charged, rather than quietly charging in full; five wrong PINs lock that Manager's approvals for 15 minutes (rate limiter `desk-pin:{id}`). The visit records the approver in `attendance.comp_approved_by`, shown as *Comp approved by* on the event's Attendance tab. With the `showrunner_comp_approval_enabled` flag on (off by default), the event's own showrunner may approve too (`User::canApproveCompAt()`): a login linked to the member in `events.showrunner_id` that has set a desk PIN (My account offers the field while they run a current or upcoming event). The picker is *Approved by* and lists them as *Name (showrunner)*; `DeskApprovalService::approve()` takes the event as `compEvent` and the gate as a fourth argument, so the PIN is good for a comp at that event only, any active reason, never a Desk Undo. A showrunner approving gives up their own payout: comped entries never count toward it.

**Desk Undo reach.** The same Manager PIN approval covers the Desk Undo screen. Door undoes only for the last member they served, within the desk refund window; Manager+ for any member tonight, at any time. The club gives Door logins the Manager reach with **Desk Undo for any member** on Membership Settings → Check-In Desk (`membership_settings.desk_undo_access`, `App\Enums\DeskPermission`, Admin+ to change): **Not allowed** (the default), **With a Manager's PIN**, or **Allowed**; an Admin+ can trust one Door login with it on its own on the Users page (**Desk Undo for any member without a PIN**, `users.desk_undo_without_pin`). `User::deskUndoAccess()` combines the two. This includes voiding a paid check-in, which is how a visit is removed from the desk. Under *With a Manager's PIN*, `DeskUndoService::needsApproval()` asks for the PIN only when the undo reaches past the login's own limits (another member, or something older than the window); a wrong or missing one refuses the whole undo, and `desk_undos.approved_by` records who approved, shown on the member's Desk undos tab and in the Owners' notification. The PIN is checked before the transaction opens: the wrong-try count lives in the cache (a database table by default), which a rollback would erase. Every refusal for a wrong PIN or a lockout is also written to the append-only `desk_pin_failures` ledger (approver, the login at the desk, comp or Desk Undo), which Analytics → Operations reports as **Wrong desk PINs**.

**Access change log.** Every change to a staff login's role, per-person desk switches (`desk_comp_without_pin`, `desk_undo_without_pin`, and any per-person desk setting added later; rows for the retired `desk_comp_access` / `desk_undo_access` still read) or Active switch writes one append-only `user_access_changes` row: the login, the field, the old and new value, who changed it, when. `UserObserver` writes it on every save path, after its guards (a refused change logs nothing); creating an account logs its role and any access beyond the defaults, with no old value. It shows read-only on the user's page (**Access change log**, Admin+). No edit or delete for anyone (`UserAccessChangePolicy`); console writes log nothing, as with the other ledgers. `data:reset` keeps it, with the logins.

---

## Door discounts (a fixed amount off one visit's entry)

A partial counterpart to the per-event comp: a fixed amount off entry for one visit, e.g. **$5 off for bringing a food donation**. The amounts are editable data in a **Manager+** list, `door_discounts` (`name`, `amount`, `sort_order`, `active`), never constants. At check-in, **Door+** (`apply-door-discount` gate) may pick one; the desk hides the field while no discount is active, so an empty list is the off switch and there is no feature flag.

Layered on top of `price()` after the per-event comp and before vouchers:

```
entryDiscountCents(breakdown, discount):
    owed = breakdown.entry_fee - breakdown.entry_cov - breakdown.voucher_cov
    return max(0, min(discount, owed, breakdown.due))

applyDiscount(breakdown, applied):
    return breakdown with due = max(0, breakdown.due - applied)   # coverage untouched
```

It comes off **entry still owed only**: after subscription credit, a comped category or a per-event comp, never below zero. A fully covered entry gets nothing off, and pool and add-ons are never discounted. Vouchers then cover what's left. What came off is an append-only `attendance_discounts` row (`attendance_id` unique, `door_discount_id`, `name` and applied `amount` snapshotted), and `amount_paid` is already net of it. So entry due on a row is `entry_fee − entry_coverage − voucher_coverage − discount`. A discounted entry can't be converted to a subscription (`EntryCorrectionService`). The kiosk and check-in on sign-in never apply one. CheckInService re-reads the discount, so a forged, inactive, or unpermitted choice is ignored.

---

## Payment corrections (same-night entry → subscription)

Standard procedure is that a recorded payment isn't changed. The one sanctioned exception: a subscription-eligible member who paid a normal door entry and comes back **the same night** wanting to subscribe instead. A **Manager+** does it from the Check-In Desk ("Convert entry to subscription", `correct-entry-payment` gate). It is never a hand edit: `amount_paid`/`payment_method` are read-only on every attendance edit form.

`App\Services\EntryCorrectionService` owns the rules and the write. A visit qualifies only if all of these hold:
- the event is currently active;
- the member has arrived;
- it was a plain paid entry (fee > 0, no coverage, no voucher, no per-event comp);
- the member is eligible and has no entry subscription for that month;
- a plan is in effect;
- its register shift isn't closed;
- it hasn't been corrected before.

The correction posts to the **visit's own register shift and payment method**, so the drawer stays exact with no report changes:

```
subscription row   = current plan price, covered_month = event's month
attendance         : entry re-priced with the Regular credit;
                     amount_paid = old amount_paid - old entry due + new entry due
                     (add-ons, pool lines and any transaction fee untouched; no new fee)
net                = subscription + new entry due - old entry due
                     > 0 collect, < 0 refund
```

Each one writes an append-only `payment_corrections` row with these fields:
- `attendance_id`, `subscription_id`, `register_shift_id`, `payment_method`
- `old_amount_paid`, `new_amount_paid`, `subscription_amount`
- `net_amount`, signed
- `reason`, required
- `corrected_by`, `created_at`

Every active Owner gets a notification. Manager+ reviews them under Records → Payment corrections and on the member's page.

**Desk refund.** `App\Services\DeskRefundService` lets Door+ refund a visit at the Check-In Desk ("Refund visit") for someone who leaves straight after checking in. It's behind `membership_settings.desk_refunds_enabled` (Feature Flags, default off) and only within `desk_refund_window_minutes` (Membership Settings, default 30) of `checked_in_at`. The visit stays: `amount_paid` goes to 0 (everything paid on it, add-ons and fee included), `departed_at` is set, and "Mark as returned" is no longer offered. The refund is a `payment_corrections` row with no `subscription_id`, `subscription_amount` 0 and `net_amount` = −the refund, on the visit's own shift and method, so the drawer's expected cash drops through the usual SUMs. The reason, required, is also written as a behavior note on the visit while behavior notes are on. Every active Owner is notified. Refused (left to a Manager) when the shift has closed, the visit was paid ahead or used voucher credit, it already has a correction, or nothing was paid. A subscription or day pass bought in the same check-in is its own record and isn't refunded. A refunded visit still counts as a visit (first visit, probation, eligibility) but not toward the showrunner's or instructor's pay (`Attendance::notDeskRefunded()`).

**Correct payment method.** `App\Services\PaymentMethodCorrectionService` lets Door+ (gate `correct-visit-payment-method`, no flag) fix how tonight's paid visit was paid ("Correct payment method" on the Check-In Desk), for a visit recorded as one method (say Venmo) that was really paid another (cash). Only `attendance.payment_method` changes; `amount_paid` stays, since that is what the patron was asked for and handed over, so the register shift's SUMs move the money between cash and electronic with no other change. Each fix writes an append-only `payment_method_corrections` row (old and new method, amount, reason, who, shift), not a `payment_corrections` row, so it never reads as a refund. Every active Owner is notified. Offered methods are the desk's methods minus the current one and Comp, minus a one-time method the member already spent on another record, and minus cash methods when the visit has no register shift. Moving a visit off a one-time method frees it (the lock is read from the visits); moving one onto it spends it. Refused when the event isn't currently active, the member hasn't arrived, nothing was paid, the visit was paid ahead, it was a voucher or kiosk visit, or its shift has closed. A subscription or day pass bought in the same check-in isn't changed. A visit with a method correction can't be removed.

---

## Removing a visit

`App\Services\VisitRemovalService` is the only way an attendance row is removed. The row action on every attendance tab is "Remove". The bulk delete is limited by `AttendancePolicy::delete()` to $0 visits.

- **$0 visit** (a prepay or Comp List entry taken off, a duplicate): Manager+, no reason, no log, as it always was.
- **Paid visit, register shift still open (or no shift):** Manager+. A reason is required. The desk refunds it from that drawer, so the shift's expected cash drops by `amount_paid`.
- **Paid visit, shift already closed:** Owner only, reason required. `RegisterShiftService` adds the removal back (`after_shift_closed`), so a closed shift's expected cash, variance and revenue never change after the fact. Any refund happens outside the drawer.
- **Never removable:** a visit with voucher activity, behavior notes, a comp request or a payment correction. Those are append-only histories of the visit; the action is hidden and the service refuses with a message.

Each paid removal writes an append-only `visit_removals` snapshot. The attendance row itself is gone, so the snapshot stands in for it:
- `member_id`, `event_id`, `register_shift_id`, `payment_method`, `amount_paid`
- `checked_in_at`, `after_shift_closed`, `prepaid_ahead`
- `reason`, `removed_by`, `created_at`

Every active Owner gets a notification. Manager+ reviews removals under Records → Visit removals. A removal counts as recorded activity, so the event can then only be archived, not deleted.

A paid prepay whose cash is held for its event (see "Prepaid cash" below) is refunded from that held cash, not a drawer: the desk set it aside when it was taken, and the shift's expected cash already leaves it out.

---

## Prepaid cash (held for the event, outside the box)

Money paid ahead of an event is kept apart from the night it was taken until the event itself. A visit is `attendance.prepaid_ahead` when it's written:
- at the desk for an event that isn't currently active and whose `event_date` is after today (a `door_prepay_enabled` event). A door-prepay event drops off the desk once it has ended (`Event::currentOrFutureQuery()`), so the desk never writes a visit for a past one. With `membership_settings.hold_desk_prepay_cash` off (Feature Flags, default on), no desk visit is "ahead" and that cash stays in tonight's box too; rows already written keep their flag;
- from the event's Prepay List, single add or bulk upload, always.

The flag is a snapshot (arrival later sets `checked_in_at`, so it can't be read back from that). Rows written before the column existed are all `false`, so no closed shift's numbers moved.

**Box side (`RegisterShiftService`).** Prepaid cash taken on a shift is in `cashReceived` (it did come in there) and comes straight back off `expectedClosingCount` as `heldPrepayCashCents()`: it goes into that event's own envelope, so the box balances without it. `revenueBreakdown()`/`cashRevenueBreakdownCents()` give it its own `prepay` bucket, out of `event`; the cash breakdown still sums to `cashReceived`. A prepay removed after its shift closed is added back to the held figure as well (`visit_removals.prepaid_ahead`), so the closed shift's numbers never move. The close-box envelope reminder names one envelope per event (`heldPrepayCashByEventCents()`), apart from the night's own envelope (entry and other cash) and the subscription envelope (subscription cash, labeled with the close date).

**Event side (`PrepayCashService`).** The held cash for an event is the `SUM(amount_paid)` of its cash-method (`requires_register_shift`) `prepaid_ahead` visits, from the desk or the Prepay List, arrived or not. Derived, never stored: a refunded prepay drops out on its own. The Prepay List tab shows it, and the desk's box summary shows it for the event(s) running tonight. Non-cash prepays are tracked the same way but there is no cash to hold. A subscription sold alongside a prepay is subscription money and stays in the box.

Revenue reporting is unchanged: the Monthly Revenue chart already counts a visit in the month the member arrives (`checked_in_at`), i.e. the event's month.

---

## Add-ons (chargeable extras, some subscribable)

`add_ons` is one editable catalog for two different shapes of "extra charge":

- **Flat, non-subscribable** (the default — e.g. Private room rental, Sleepover): one catalog `price`, opt-in via a checkbox at check-in, always charged in full. Never touches `PricingService` at all — comp, subscriptions, and vouchers only ever apply to entry and to subscribable add-on lines (vouchers also to a subscription purchase), never to these. Recorded as an `attendance_add_ons` row with `fee`/`coverage`/`covered_by` left null — the row exists purely as a snapshot of what was sold and for how much.
- **Subscribable** (`subscribable = true` — Pool, at launch): participates in the same coverage engine entry does. A `plans` row can target it (`add_on_id`), a member can hold a `subscriptions` row covering it for a given month, and a one-time `add_on_day_passes` row can cover it for exactly one event. Coverage precedence is day pass, then an active subscription, then nothing — identical to entry's own host-then-subscription-then-nothing order, just without the host case. Priced automatically whenever the event has a price for it — no checkbox, the same "no staff action required" behavior Pool always had.

A subscribable add-on can additionally be `priced_per_event = true` (Pool is the only one today) — its price comes from a per-event source (`events.pool_fee`) instead of one flat catalog `price`, since not every event has a pool. A day pass only ever makes sense for a `priced_per_event` add-on: a flat add-on's price never varies by event, so "buy just today's coverage" is identical to just checking the flat-add-on box that visit. The desk sells a day pass only for tonight's events (`Event::currentQuery()`), re-checked server-side; `membership_settings.day_pass_future_events_enabled` (Feature Flags, off by default) widens that to any event not yet ended. A pass sold ahead lands in that night's box with nothing tying it to the later event, unlike a prepaid entry (see "Prepaid cash").

**Entry is modeled the same way, once removed** — the one protected `add_ons` row (`kind = 'entry'`, name "Entry", never renamable or deletable) is what every Regular subscription's `plans`/`subscriptions.add_on_id` actually points at. This is purely so those two tables get one clean NOT NULL foreign key for every target instead of a nullable "no target" case (which would silently break their `UNIQUE (member_id, add_on_id, covered_month)` index — SQL treats two NULLs as non-colliding, so a member could otherwise hold two "no-target" subscriptions for the same month with no constraint catching it). Entry's own fee logic — `event.entry_fee`, the host bypass, the per-visit credit — never reads anything off that row; only the subscription-lookup side is unified through it.

---

## Comp list & automated comp-reward vouchers

An event's **Comp List** (`CompListRelationManager` on `EventResource`, Manager+) is the admin-managed counterpart to the live check-in comp checkbox — pre-authorizing a member's comp ahead of the night rather than deciding it at the door. It uses exactly the same `PricingService::applyEventComp()` mechanism, so entry is fully waived and pool stays priced independently either way. Adding someone creates a real `Attendance` row ahead of time (`checked_in_at = null`, `comp_reason_id` set) — the same underlying shape as the Prepay List, so a comp-listed member automatically shows up in the check-in page's back-check-in roster and is capacity-gated the same way (adding to either list counts against the building immediately). The two lists stay disjoint by querying on `comp_reason_id`: Prepay List = `whereNull`, Comp List = `whereNotNull`. Both lists, and both lists' bulk uploads, refuse a member `AdmissionPolicy` would block for that event (banned without an exception, deceased, under the age of majority on the event's date), so no one takes a slot only to be turned away at the door. The Comp List's bulk upload (`CompListImporter`, Manager+, with a downloadable template and a check-only dry run) reads a member number or username, an active comp reason by name, and optional notes per row, prices each through `applyEventComp()` like the single add, and skips anyone already on the event's list, so a re-upload adds no one twice.

**Any `comp_reasons` row can optionally grant a voucher once the event ends** — `grants_voucher_amount` (nullable) generalizes the "comped presenters get a $25 voucher" rule to any reason the club wants to treat that way, rather than hardcoding "Presenter" in code. A new command, `php artisan vouchers:grant-comp-rewards`, finds every attendance row that (a) has a comp reason with a configured amount, (b) actually arrived (`checked_in_at` not null — a no-show on the comp list gets no reward), (c) belongs to an event whose `ends_at` has passed, and (d) hasn't already been granted a voucher (a *positive* `Attendance::vouchers()` row, checked via `whereDoesntHave`; a voucher spent at that visit is negative and doesn't count) — and creates one `Voucher` per qualifying row, `attendance_id` linking back to it (idempotency check, and a reuse of that FK beyond its original "redemption" meaning — it's really just "the attendance row this voucher relates to"). Attributed to a dedicated, non-authenticatable **system user** (`active = false`, so it can never log in — it exists purely as a valid `recorded_by`), since no human is present when a scheduled command runs.

**Workday events.** An event with both `workday_voucher_amount` and `workday_min_hours` set is a workday: the same command also grants that voucher to each attendee who arrived, has a recorded departure (`departed_at`, from Active Patrons), stayed at least the minimum hours (`checked_in_at` → `departed_at`), and whose event's `ends_at` has passed. Same system user, same `attendance_id` link and idempotency. One reward per attendance: comp rewards are granted first, so a comped worker whose reason grants a voucher gets only that one. A forgotten departure means no voucher; a Manager corrects the times on the event's Attendance tab and the next run picks it up.

**This app has no Laravel scheduler** — the only recurring job (nightly backup) is a plain Artisan command invoked directly by Windows Task Scheduler, not the `Schedule` facade. `vouchers:grant-comp-rewards` follows that exact same pattern rather than introducing new scheduling infrastructure.

---

## Subscription eligibility (who can subscribe)

Not every member can start a subscription on demand. A member is eligible for **any** plan — entry or a subscribable add-on like Pool — once:

- they've attended **5 events, all-time** (or within the last N months, if Membership Settings sets a window) — computed live from `attendance` (never stored as a count, per the "derived, never stored" rule), **or**
- `members.subscription_eligible` is manually set to `true`.

The manual flag is the override path — primarily for the eventual Excel migration, where a member's years of pre-system attendance won't exist as `attendance` rows, so they'd otherwise incorrectly read as "0 events attended" (see "Still open" below). One rule governs every plan, whatever it targets; the threshold is configurable (`config/membership.php`, defaults to 5), not hardcoded.

Enforced everywhere a subscription can be created: the check-in page's "pay subscription" option (any role — see Roles & permissions), the Subscriptions resource's create form (Manager+), and the monthly Manager & Owner subscription perk (see below) — the perk waives price, not this rule.

---

## Vouchers (account credit)

An append-only ledger of account credit per member — not a stored balance, to avoid the drift a stored total is prone to (especially when members are renamed). A member's available credit is always `SUM(vouchers.amount) WHERE member_id = ?`, computed live, never stored (same "derived, never stored" rule as everywhere else).

- **Issued** by Admin only: a positive-amount row, with a required `reason`. There are many ways to earn one (referral, promo, manual goodwill), so this is free text, not an enum.
- **Redeemed** by any role at the desk, as a negative-amount row linked to what it covered: the `attendance` row via `attendance_id`, or a subscription month bought at the desk via `subscription_id` (see "Paying for a subscription with credit" below).
- **Stackable, no expiry** — typically $25, credit accumulates and lasts until spent.
- **On-behalf-of redemption.** The balance drawn from doesn't have to belong to the member checking in — anyone with redemption rights (Door included) can apply a *different* member's credit to cover this visit (e.g. a manager spending their own balance on someone else's entry). Staff must type a `reason` for exactly this case — it's the only record of who a transfer was for. A member spending their own balance needs none; the row gets the default "Redeemed at the desk" (`Voucher::redemptionReason()`).
- **Corrections are new rows, never edits.** A wrongly-issued voucher is never updated or deleted; a Manager+ adds an offsetting negative row with a `reason` explaining the correction. `vouchers` has no update/delete path — Manager+ can view the ledger and issue or correct it (redemption at check-in is the one exception, open to every role — see Roles & permissions).

**Applying credit at check-in** is a separate, explicit step from the fee pipeline above — opt-in and partial amounts are allowed, not automatic:

```
after due is computed by price(member, event):
    if door/member chooses to apply credit:
        available = SUM(vouchers.amount) for the paying member (self or someone else)
        voucherApplied = door-entered amount, capped at min(available, due)   # partial allowed
        amount_paid = due - voucherApplied
        write vouchers row: amount = -voucherApplied, attendance_id = this visit, reason = required only when drawing on someone else's balance
```

`attendance.voucher_coverage` stores `voucherApplied` as the price snapshot — same rule as `entry_coverage` and each add-on line's own `coverage`: never recomputed later.

**Paying for a subscription with credit.** Credit also pays toward a subscription bought at the desk, either with a check-in or through the standalone "Buy Subscription". At check-in it goes to entry/pool first, then whatever is left of the entered amount goes to the subscription months in order. Each covered `subscriptions` row stores the split the same way as attendance: `amount_paid` is the money taken and `voucher_coverage` is the credit spent. Register reconciliation and revenue reports therefore keep summing `amount_paid` unchanged. A row the credit covers entirely is recorded under the Voucher payment method. Each covered month gets its own redemption row, linked by `vouchers.subscription_id` (and by `attendance_id` too, when it was bought with a check-in).

---

## Monthly Manager & Owner Subscription Perk

**Manager and Owner — not Admin.** The one deliberate exception to the "each tier contains the one below" rule (see Roles & permissions): this is a front-line perk, not extended to Admin, even though Owner otherwise outranks Admin. Owner's inclusion isn't a rank thing — Owner qualifies for the same reason Manager does, not because Owner sits above Admin in the hierarchy.

Once per calendar month, a Manager or Owner may create a **regular** subscription (targeting the protected `add_ons` entry row) at `amount_paid = 0`, for themselves or gifted to any *subscription-eligible* member, tagged `comp_source = 'manager_monthly_perk'` with `notes` explaining the grant (e.g. "gifted to jsmith92"). `recorded_by` is always the granting user, whether the subscription covers themselves or someone else. Each qualifying user (each Manager, each Owner) has their own independent monthly allowance — one grant per person, not one per club per month.

The beneficiary must pass the same "Subscription eligibility" check as every other subscription-creating path (see above) — this perk waives the *price*, not the eligibility rule.

No pre-issued or expiring row — eligibility is a **live check**, the same "derived, never stored" pattern as subscription eligibility above:

```
perk_available(user, month = current_month):
    return NOT EXISTS subscriptions row WHERE
        recorded_by = user.id
        AND comp_source = 'manager_monthly_perk'
        AND created_at BETWEEN start_of(month) AND end_of(month)
```

If a Manager or Owner doesn't use it in a given month, there's nothing to expire — the right simply doesn't carry forward ("use it or lose it" falls out of the live check; no cron job needed).

---

## Admission policy (decision, separate from price)

Returns an **outcome** (everyone at the door sees it) and a **reason** (manager-only). One class; the check-in page and any future API both call it.

```
decide(member, event):
    age = years_between(member.dob, event.event_date)  # resolved as of the event, not today; null if dob unknown

    if member.is_deceased:        BLOCK  "Member marked deceased"
    if member.is_banned:
        if a ban_exceptions row exists for (member, event):
                                  WARN   "Banned — one-time exception granted for this event"   reason=ban_reason   (needs acknowledge)
        else:                     BLOCK  "Do not admit"          reason=ban_reason
    if age != null and age < age_of_majority:     BLOCK  "Under {age_of_majority} — no admittance"
    if member.on_watchlist:       WARN   "Notify the staff channel"  reason=watchlist_reason   (needs acknowledge)
    if member is Prospective and identity incomplete:
                                  CAPTURE "Complete sign-up"      (Door fills fields → becomes Irregular)
    if age != null and age < alcohol_flag_age:     FLAG   "Under {alcohol_flag_age} — no alcohol, mark hand"
    otherwise:                    OK     "Cleared"
```

`age_of_majority` (default `18`) and `alcohol_flag_age` (default `21`) are club-configurable on the Membership Settings page, not hardcoded — both are jurisdiction-specific. Setting them equal disables the FLAG outcome entirely (nobody below the majority threshold ever reaches the flag check, since they're already BLOCKed).

Comp status affects **price**, not admission. The **decision** is public; the **reason string** is gated to Manager+. `on_probation`, watchlist probation, and `missing_paperwork` deliberately never appear here — they're reporting-only (watchlist probation shows at the desk as an informational flag).

---

## Roles & permissions

Seven tiers: Showrunner ⊂ Volunteer ⊂ DM ⊂ Door ⊂ Manager ⊂ Admin ⊂ Owner — each strictly containing the one below, simple to enforce with plain Laravel policies (no permissions package needed) — **except** the Manager/Owner subscription perk, the one deliberate hole in that hierarchy (see the dagger below). Showrunner, Volunteer, and DM all sit below Door and are deliberately narrow: Showrunner can only submit Admin-approved comp requests for the one event they're running; Volunteer can only record building departures from the Dashboard (see the "Record known departures" row below); DM is a further level of trusted volunteer — everything Volunteer can do, plus seeing a behavior note's full text regardless of who wrote it (see the § row below) — none of the three reaches check-in, payment, or anything else Door and up can do.

These are `App\Enums\Role`'s case names — the actual permission tier, gates, and everything the rest of this document means by "Manager+" etc. never changes. What staff *see* is separate: `Role::getLabel()` ships generic defaults for the two that read as one club's own jargon ("Showrunner" → "Event Lead", "DM" → "Monitor"; the other five are generic already), and any of the seven can be aliased per install — `App\Filament\Admin\Pages\RoleLabels` (Manager+), read back via `Role::displayLabel()`. A club that already uses "Showrunner"/"DM" (or wants something else entirely) sets its own label there; nothing about the hierarchy, a gate check, or the `users.role` column changes.

| Capability | Door | Manager | Admin | Owner |
|---|:--:|:--:|:--:|:--:|
| Check members in, take payment | ✓ | ✓ | ✓ | ✓ |
| See admit **decision** (block/warn/ok) | ✓ | ✓ | ✓ | ✓ |
| See member name, category, under-21 status | ✓ | ✓ | ✓ | ✓ |
| Complete a Prospective's preferred name/name/email/**DOB**, promote to Irregular | ✓ | ✓ | ✓ | ✓ |
| Collect a subscription payment *during check-in* (member must be subscription-eligible; fixed at the current plan price) | ✓ | ✓ | ✓ | ✓ |
| Redeem voucher credit *during check-in* (own or another member's balance; partial amounts allowed) | ✓ | ✓ | ✓ | ✓ |
| Record a register-box transaction outside the normal event/subscription flow (vendor payment, rental, donation) | ✓ | ✓ | ✓ | ✓ |
| See watchlist/ban **reasons**, notes | | ✓ | ✓ | ✓ |
| Read raw **DOB** (vs. just under-21 status) | | ✓ | ✓ | ✓ |
| Edit members, browse/edit **any** subscription record | | ✓ | ✓ | ✓ |
| Rename a member's username (audited — old/new/who/when logged); Door only from the Check-In Desk, and only once the club turns on "Door can rename usernames" at Feature Flags (off by default); a Door rename notifies every active Manager+ | (✓) | ✓ | ✓ | ✓ |
| Show or print a member's **kiosk QR code** (from the Check-In Desk or the member's page; only once the club turns on "Kiosk check-in" at Feature Flags, off by default). Replacing a code, so a lost card stops working, is Manager+ from the member's page | ✓ | ✓ | ✓ | ✓ |
| Browse the full voucher ledger (resource) | | ✓ | ✓ | ✓ |
| Edit fees/credits (`plans`), manage `event_types`, `comp_reasons`, `categories`, `payment_methods`, run reports | | ✓ | ✓ | ✓ |
| Waive one visit's entry fee (per-event comp), e.g. a House Sub; Door only with a reason an Admin marked door-allowed, or as their login's comp access allows | (✓) | ✓ | ✓ | ✓ |
| Choose which comp reasons Door may use (`door_allowed`) | | | ✓ | ✓ |
| Let one Door login comp with any reason, with or without a Manager's desk PIN (Users page) | | | ✓ | ✓ |
| Desk Undo for any member tonight, past the undo window, incl. voiding a paid check-in; Door only as the club's Desk Undo setting, or their own login's switch, allows (on its own, or with a Manager's desk PIN) | (✓) | ✓ | ✓ | ✓ |
| Convert tonight's paid entry into a subscription (audited payment correction; collect or refund the difference) | | ✓ | ✓ | ✓ |
| Remove a paid visit while its register shift is open (reason required, logged, Owner notified) | | ✓ | ✓ | ✓ |
| Remove a paid visit after its register shift has closed | | | | ✓ |
| Grant a one-time ban exception for a specific event; view the ban/watchlist change log | | ✓ | ✓ | ✓ |
| Put a member on the watchlist, set its review date, see reviews due | | ✓ | ✓ | ✓ |
| Take a member off the watchlist / resolve a watchlist review (remove, with optional probation; extend; keep on indefinitely) | | | | ✓ |
| Manage an event's admin-run Prepay List (single add or bulk upload) | | ✓ | ✓ | ✓ |
| Manage an event's admin-run Comp List (single add or bulk upload) | | ✓ | ✓ | ✓ |
| Record known departures, adjusting tonight's building occupancy ‡ | ✓ | ✓ | ✓ | ✓ |
| See a behavior note's full text, but not who wrote it § | ✓ | ✓ | ✓ | ✓ |
| Retract any behavior note (reason required; the note stays on the audit trail, marked retracted) ¶ | | ✓ | ✓ | ✓ |
| Grant the monthly free regular subscription (self or gift to a member) † | | ✓ | | ✓ |
| Create, edit, or delete events (incl. concurrent), including their fees, start/end times, and door-prepay flag; manage volunteer accounts | | | ✓ | ✓ |
| Issue voucher credit (positive-amount rows) / correct a wrongly-issued one | | | ✓ | ✓ |

† Deliberately **not** monotonic — Admin is the one tier in this table without a capability that both a lower tier (Manager) and a higher tier (Owner) have. Owner's inclusion isn't rank — Owner qualifies for the same reason Manager does, not because Owner outranks Admin. See "Monthly Manager & Owner Subscription Perk" above.

§ The real floor is DM, one level below Door — Volunteer (and Showrunner) only sees their own behavior note's full text plus a bare count of everyone else's. Manager+ sees the same full text as DM/Door, plus who wrote each note (`ActivePatrons::behaviorNotesSummary()`).

¶ The note's author (Volunteer and up) can also retract their own note, from Active Patrons. Notes are never edited or deleted: a retraction is its own append-only `behavior_note_retractions` row, and a retracted note drops off Active Patrons and its counts (`BehaviorNoteRetractionService`, `retract-behavior-note` gate, needs the behavior-notes flag on).

‡ Two surfaces, one gate: the admin Dashboard (`RecordDeparturesWidget`, anonymous headcount) and the Active Patrons page (`/admin/active-patrons`, departs one specific known person across every currently-active event at once). Neither lives on the check-in page, and the real floor for both is Volunteer, not Door — every tier from Volunteer up has it, same as every other row in this table, but this is the one capability Volunteer has that Showrunner doesn't.

Five subtleties this encodes: **Door has bounded write** (it may set the five identity fields, plus the bulk-email consent toggle (`email_opt_in`), on a Prospective or on a member flagged missing paperwork, and create one new `subscriptions` row during check-in if the member is eligible — nothing else); **DOB read ≠ DOB write** (Door enters it during sign-up but afterward sees only the derived under-21 flag); **collecting a subscription payment or voucher credit at check-in is not the same capability as the Subscriptions/Vouchers resources** — those are bounded, desk-level actions open to every role, while full browse/edit access to historical records stays Manager+ (issuing/correcting vouchers is Manager+ too); **the monthly subscription perk breaks the nested-role model** — Manager and Owner qualify, Admin doesn't, even though Admin sits between them in rank; and **Owner is a superset of Admin** in every other respect — everything Admin can do, Owner can also do, plus the perk.

---

## Derived — never stored, always computed

- **Attended 2026** → `COUNT` of attendance rows joined to events in that year.
- **Most recent subscription month** → `MAX(subscriptions.covered_month)` per member+type.
- **Under age-of-majority / under alcohol-flag-age** (18/21 by default, both club-configurable) → from `dob` vs. today.
- **Currently covered?** → does an active subscription of the matching type exist for the event's month.
- **Tonight's occupancy / door take** → `COUNT` / `SUM(amount_paid)` over tonight's event(s), `CapacityService::occupancy()` — a `COUNT` of every attendance row (prepaid or arrived — a prepay counts immediately) across all of a night's concurrent events, plus the signed `SUM` of that night's `occupancy_adjustments` (known departures). Never a stored total.
- **Attendance & revenue by event type** → `GROUP BY event_type_id` over attendance joined to events — the analytics the spreadsheet never captured.
- **Member's voucher balance** → `SUM(vouchers.amount)` per member — never a stored column.
- **A Manager or Owner's monthly subscription perk availability** → does a `subscriptions` row with `comp_source = 'manager_monthly_perk'` exist for that user this calendar month.
- **On probation** → `today < (probation_override_start ?? date of first entry) + probation_period_days` (config, default 90) — reporting-only, same "derived, never stored" shape as subscription eligibility and under-21.
- **Volunteer+ staff currently in the building** → `User::signedInStaffQuery()` — any `active`, Volunteer+ user with an unexpired `sessions` row (`last_activity` within `config('session.lifetime')`). No stored "checked in" flag for staff, who don't pass through the desk the way a patron does.

---

## Prospective → Irregular (the sign-up transition)

Per your definitions: Prospective = "vetted, never been here"; Irregular = "vetted, been here at least once." So the **first successful check-in is the transition.** At that check-in the Door volunteer captures preferred name, first name, last name, email (unless Membership Settings makes it optional), whether they consent to bulk email (`email_opt_in`), and — only if under 21 — DOB; on save, the member's category flips to Irregular. This is why Door needs bounded write.

The same form re-appears for a member flagged **missing paperwork** (`missing_paperwork`): new paperwork means re-recording who the member is, so "Record new paperwork" opens those identity fields pre-filled with what's on file (never the raw DOB, which Door can't read), with the same under-21 DOB rule. Saving updates the fields, records a Standard Paperwork signing in `member_paperwork`, and clears the flag, with no category change. These two forms are the only places Door touches DOB.

---

## Guests (a member walking in a plus-one)

A guest is a full `Member` row (category `Guest`) from the start — not a lighter-weight or temporary record. The gap this closed was that nothing at the desk could actually *create* one; the check-in page's member search only ever found existing rows.

**Registration is gated on the sponsor, not a new role rule.** A member (the "sponsor") must already be checked in for tonight's event — a prepaid-but-not-yet-arrived row doesn't count — and must not be `isOnProbation()`, before "Register a guest" appears on the check-in page at all. This is re-checked server-side in the action itself, not just hidden in the UI, matching the same never-trust-visibility-alone precedent as per-event comp's `grant-event-comp` gate. Once both hold, any role including Door can use it — this *is* Door's bounded write, same category as completing a Prospective's identity fields, and it deliberately bypasses `MemberPolicy::create`'s Manager+ gate the same way `saveAndPromoteAction` already bypasses `MemberPolicy::update` for a Prospective.

Registering a guest collects first/last name, optional email, bulk-email consent, and DOB only if the guest appears under 21 (mirroring the Prospective-capture convention above rather than inventing a new rule) — sets `category_id` to Guest, `sponsor_id` to the checked-in host, an auto-generated unique `username` (a walk-in guest has no pre-existing one), and a "Guest of {sponsor}" line in `notes`. The new guest is immediately auto-selected so staff can check them straight into the same event.

**Accountability is scoped to the night of the visit, not open-ended.** If a guest gets banned or put on the watchlist while they still have an attendance row checked in *that same day*, `App\Observers\MemberObserver` appends a note to the sponsor's own `notes` — the sponsor is only on the hook for what happened the night they brought the guest in, not anything that surfaces later and is unrelated to that visit.

Everything downstream of registration reuses existing mechanisms with no new code: filtering to "which Guests need the post-event welcome message" is the existing `category_id` filter on the Members table; "moving a welcomed guest to their standard class" happens when Manager+ marks the follow-up sent (the Members list's **Mark follow-up sent** bulk action, `Member::markGuestFollowupSent()`), which moves the guest to Irregular by default, or to the category chosen on Membership Settings (`membership_settings.guest_followup_category_id`, null meaning Irregular, as is a deleted category), or leaves them a Guest when `guest_followup_moves_category` is off (`MembershipSetting::guestFollowupTargetCategory()`); **Mark follow-up not sent** moves anyone still in that category back to Guest.

---

## Staff scheduling (shift roles and shifts)

Behind `staff_scheduling_enabled` (default off). A **shift role** (Admin+) (`shift_roles`) is a job on the schedule (Door, DM, Bar, Setup…), deliberately separate from login roles: a login role decides what someone can do in the app, a shift role is what they're scheduled to do, and a club needs jobs (Bar, Setup) that are no app permission. `shift_role_user` records who can work each role, and only those people are offered its shifts, unless the role is `open_to_all` (Setup), when everyone with any active shift role is (`ShiftRole::eligibleUsers()`).

**Staffing is per event** (the **Staffing** page, Manager+, `ShiftSlotService`; it embeds `ShiftSlotsRelationManager` for the picked event rather than living as a tab on each event, so staffing stays with the rest of staff scheduling), because what a night needs depends on the night, not its type. Each `shift_slots` row has a `kind`. The standard shifts are set together: **Open** runs from the event's `starts_at` to a handover the Manager picks, and **Close** starts `staff_handover_minutes` (default 30) before Open ends and runs to `ends_at`, so the two overlap; or one **Whole night** (`single`) shift, the default on the days in `staff_single_shift_days`. Each takes a count per standard role (every active role not `open_to_all`). **Setup** and **Extra** shifts (partial coverage, e.g. 11pm–2am) are added one at a time with their own times and an optional `label`, or many at once across events with the Staffing page's bulk upload (`ShiftSlotBulkImporter`: the same rules, each row matched to an unarchived event by date and, when two share it, name; a shift already on its event is skipped; standard shifts aren't uploaded); `ShiftSlot::displayName()` reads "Desk – Open", "Setup", "Door – Late cover". Changing the numbers updates rows in place, so assignments survive, and refuses any change that would drop or squeeze out someone already scheduled. A duplicated or repeated event copies its source's shifts, moved to its date, with nobody on them. (An earlier per-event-type template was dropped for this.) The schedule's week is `staff_schedule_week_starts_on`, null meaning the club's `week_starts_on` (`MembershipSetting::startOfScheduleWeek()`), because a rota's week (e.g. Thursday–Wednesday) needn't be the one Analytics uses. Weekly task lists (an unscheduled role such as Cleaning Crew) follow the schedule week.

**Availability.** Anyone with an active shift role, of any login role (`give-shift-availability`), answers on **My availability**: `shift_availabilities` holds *preferred* / *available* / *unavailable* per shift and person (no row = not answered), `shift_week_notes` a note per schedule week. `ShiftAvailabilityService` offers only the shifts of roles the person can work, on unarchived events, in the chosen week, and ignores any other slot id in a submission; a shift that has started, or whose week is published, is locked. Manager+ (`enter-staff-availability`) can answer for anyone on the roster (`ShiftAvailabilityService::roster()`), for staff who don't use the app; `entered_by` on both tables records who saved each answer and note, and the page shows "Entered by" when it wasn't the person themselves. A forged person id falls back to the signed-in user's own availability, or to nobody below Manager.

**Building and publishing.** Admin+ (`build-staff-schedule`) picks who works each shift on **Staff schedule**. `ShiftScheduleService::assign()` refuses the whole save if a shift gets someone who can't work its role, more people than its `headcount`, or someone already on an overlapping shift (this week's or any other); a started shift is left alone. A week is a draft until `publish()` writes its `schedule_weeks` row and bells (`sendNow`) everyone on it with their shifts; once published, every add or remove bells the person it affects. Publishing again does nothing.

**Reading it.** **My shifts** (`view-staff-schedule`: anyone with an active shift role or an assignment, and Admin+) shows a published week only (`ShiftScheduleService::publishedSlotsFor()`), so a draft never reaches staff: every shift, who's on it, open spots, and the viewer's own. The publish and change notifications link to it with `?week=`. **Grid view** (`ShiftGridService`, `<x-shift-grid>`, inline styles so it needs no theme build, with print CSS) is the club's paper layout: an Open and a Close column per event that has them (so a Thursday/Friday NYE week just gets those columns), roles as rows, Setup and Extra shifts on the right (a reset is an Extra labeled "Reset"), Whole-night shifts underneath, and per night the people not on any shift who answered **Off** (here anyway) or **Out** (`shift_presences`, given on My availability per event night, locked like the rest once the night passes or the week is published). The Staff schedule's grid includes drafts; My shifts' only published weeks.

**Shifts worked.** `shift_assignments.worked_at` marks a scheduled spot as worked (`ShiftWorkService`). Signing in (the same `Login` listener as staff check-in) marks any of the person's shifts running from an hour before start to the end, `worked_source = sign_in`; a Manager+ (`record-shifts-worked`) records **Who worked** once a shift has started, unticking no-shows and adding anyone eligible who covered (a new assignment, already worked), `worked_source = manager`, `worked_recorded_by` either way. The monthly count is worked assignments on roles with `counts_toward_requirement` (off for Host), by the month the shift starts in, against `staff_monthly_shift_requirement` (default 3, 0 = none), shown on **Shifts Worked**. Being an event's host isn't a shift, so it never counts. A person already signed in when a shift starts isn't caught by the listener; a Manager ticks them.

**Going beyond it.** There's no automatic reward: a Manager+ recognizes someone who worked beyond the requirement with **Grant voucher** on Shifts Worked (`ShiftRewardService`), because the point is that a person notices. The voucher goes on the login's linked member (`users.member_id`; none linked, no button, and the page says so), its amount pre-filled as shifts beyond × `staff_extra_shift_voucher_amount` and editable. `shift_rewards` (append-only, unique per user and month) records it, so a month is rewarded once, even if granted before the month ends.

**Task lists.** Each shift role has a list of tasks (`role_tasks`, the **Task lists** resource, Manager+), optionally grouped by **Task areas** (`task_areas`) whose notes say how an area is handled. A role with `scheduled` off (Cleaning) is never put on event shifts: the `ShiftRole::scheduled()` scope (active and scheduled) is what availability, staffing, the schedule, Shifts worked and *Anyone can work it* eligibility read, so such a role gets none of them. A scheduled role's tasks are worked once per shift, an unscheduled role's once per schedule week. A `role_tasks` row is `standard`, or `proposed` by staff and then approved (standard) or `declined` by a Manager+; Task lists shows standard tasks only. Its bulk upload (`RoleTaskBulkImporter`, Manager+, with a downloadable template and a check-only dry run) adds standard tasks by active shift role name, creating any task area not yet on file (the dry run lists each one it would create), and skips a task already on that role's list, so a re-upload adds nothing twice.

**Working the lists.** **My tasks** (`work-role-tasks`: an active shift role, while scheduling is on) is where tasks are ticked (`RoleTaskService`, `role_task_completions`). A scheduled role's task is ticked once per shift, on a shift running now (`EARLY_MINUTES` before its start to `LATE_MINUTES` after its end, so closing tasks count); anyone who can work the role may tick it, and someone not assigned to that shift is recorded `on_shift = false`, extra effort beyond their own shifts. An unscheduled role's task is ticked once per schedule week (`week_start`). Only the person who ticked can undo it, while its shift or week is still on. A task with ticks can't be deleted, only turned off. The old Cleaning Checklist (a `cleaning_crew` user capability plus `cleaning_tasks`) moved onto an unscheduled *Cleaning Crew* role by migration; the capability system, which only ever had that one capability, is gone.

**Proposals.** Anyone who can work a role proposes a task for it from My tasks (`RoleTaskProposalService::propose()`, a `role_tasks` row with `status = proposed`, `proposed_by`), which bells every other active Manager+. The others who can work the role vote it up or down (`role_task_votes`, one per person, changeable or withdrawn while it's proposed; never on your own). Votes are advice only: a Manager+ decides on **Task proposals**, approving it onto the standard list (with area and sort order) or declining it with a required reason (`decided_by`, `decided_at`, `decline_reason`), and the proposer is notified. A decided proposal takes no more votes.

**Tasks on Shifts Worked.** The page adds *Tasks done* and *Off-shift tasks* per person for the month (`RoleTaskService::countsFor()`, by `completed_at`), and lists anyone who ticked tasks that month even without a scheduled role. They're information for the Manager granting the voucher; they don't change the requirement count.

**Archived events stay on the schedule as history.** Staffing, Staff schedule, My shifts and the grid show an archived event's shifts, who was scheduled and who worked, when it was archived after it started (`Event::onStaffSchedule()`: `archived_at >= COALESCE(starts_at, event_date)`), which covers every event the auto-archive (`events:archive-ended`) puts away a month on. An event archived before it began (called off) stays out. Shown only: its shifts tab is read-only (`ReadOnlyWhenEventArchived`) and `ShiftScheduleService::isLocked()` treats an archived event's shifts as started, so nobody can be scheduled onto them. Availability, the shift bulk upload and the "upcoming shifts" counts look forward only and keep leaving every archived event out.

---

## Event timelines (run of show)

Behind `event_timelines_enabled` (default off). An event's timeline (`event_timeline_items`) is what happens when during it: a `title`, optional `description`, `starts_at` and an optional `ends_at` (none = a moment, "Raffle draw"), each between the event's own `starts_at` and `ends_at` (an event without both has no timeline). It's a plan, not a ledger: items are edited and deleted freely (`created_by`/`updated_by` kept), and go when the event is deleted. All rules live in `EventTimelineService`.

**Who edits.** The event's assigned showrunner (the login linked to `events.showrunner_id`, whatever its role) while the event is current or upcoming, and Admin+ for any unarchived event, past ones included (`edit-event-timeline` gate, the flag baked in; every write re-checks it). Manager can't, in line with event editing being Admin+.

**Who sees what.** Each item has a **timeline category** (`event_timeline_categories`, Admin+): a `color`, and either `is_public` (for attendees: the printed sheet and display screen, and every signed-in user) or a `min_role` (staff at or above it; none = the showrunner and Admin+ only). The showrunner of the event and Admin+ see every category. Seeded: *Public*, and *Event staff* (Volunteer and up). A category in use can't be deleted.

**The page.** **Event timeline** (Front of House) is a day view from the event's start to its end, hour lines and 15-minute click targets (`EventTimelineService::SLOT_MINUTES`): click empty space to add an item there, click an item to change or delete it; overlapping items sit side by side (`layout()`). *Add item* does the same from the keyboard, and an *In order* list under the grid reads the timeline as text. While the event is on, a red *now* line crosses the grid at the current time: `layout()` places it as the page loads and passes the event's bounds, and a few lines of Alpine move it every 30 s in the browser, so the page never polls (an open dialog is left alone). It's hidden in print. An event's View/Edit page has a *Timeline* link for whoever can edit it.

**Reading it.** Volunteer+ open any current or upcoming event's timeline read-only (`canView()`), seeing only the categories they're allowed. *Show public only* shows it through an attendee's eyes (`visibleCategoriesQuery(null)`), and *Print* prints what's on screen (print CSS hides the panel chrome and the click targets), so a public sheet is two clicks. The **Tonight's timeline** Dashboard widget (`EventTimelineNowWidget`, polls every 60 s) lists, per event running now (`Event::currentQuery()`) that has a timeline, what's on now (a span under way, or a moment in the last `SLOT_MINUTES`) and the next three (`nowAndNext()`).

**Display screen.** `GET /kiosk/timeline` (`EventTimelineDisplayController`, `kiosk.timeline`, in `routes/kiosk.php` so outside `web`, under `throttle:kiosk`) is tonight's public timeline full screen for a TV or tablet by the door: per event in `Event::currentQuery()->excludingPrivateRentals()`, what's on now and the next six, Public categories only (`publicDisplay()`), reloading itself every 60 s with a meta refresh and no script. It writes nothing and shows only what attendees may see, so like the scanner screen its only guard is the flag (404 when off); no device secret. *Display screen* on the Event timeline page opens it.

## Build order (thin vertical slices)

The app was built in thin vertical slices, in roughly this order — a useful reading order for the codebase:

1. Migrations for all tables (this DDL) + seeders: categories, a starter `event_types` list (Social, Pool Social, Class, …), and `plans` (Regular $60/$25, Pool $15/full — seed defaults).
2. Filament auth + panel; **Members** resource (CRUD).
3. **Events** and **Subscriptions** resources; **plans** and **event_types** settings screens.
4. **Attendance** as a relation manager; the two-component fee pipeline in one service class (`PricingService`).
5. The custom **check-in page**: search → decide (`AdmissionPolicy`) → capture-if-Prospective → price → record with `checked_in_by`.
6. Role policies applied across fields/columns/pages; reporting widgets (incl. by-event-type breakdowns).
7. Pest tests for the rule engine + fee pipeline; README, `.env.example`, backup job.

Everything after step 7 (vouchers, guests, prepay/capacity, ban exceptions, per-event comp, the comp list, feature flags, register shifts, member skills, analytics, …) landed as further incremental slices. The commit history is the detailed record.

---

## Testing the fee pipeline (Pest)

- comp category → $0 on any event.
- entry-only $20, Regular subscription → $0 · entry-only $40, Regular subscription → $15 · entry-only $40, no sub → $40.
- entry $8 + pool $5: both subs → $0 · Regular only → $5 · Pool only → $8 · nothing → $13.
- pool-only $5: Pool subscription → $0 · no sub → $5 · Regular subscription only → $5 (regular does nothing).

Each case asserts the stored `entry_coverage` / the pool add-on line's `coverage` / `amount_paid`, not just the total.

**Subscription eligibility**: fewer than 5 attended events and `subscription_eligible = false` → not eligible · 5+ attended events → eligible · `subscription_eligible = true` → eligible regardless of count · prepaid (`checked_in_at` null) attendance rows don't count toward the 5.

**Vouchers**: redeeming more than the available balance is rejected or capped at the balance · partial redemption leaves the remainder due · redeeming against a different member's balance debits that member, not the one checking in · balance is always `SUM(amount)`, never a stored column · a correction is a new offsetting row, never an edit to the original.

**Monthly Manager & Owner perk**: a Manager or Owner granting a second perk in the same calendar month is rejected · eligibility resets in a new month · Admin cannot grant the perk despite outranking Manager and sitting below Owner in every other respect · each qualifying user's allowance is independent of every other's · the perk always creates a `regular` subscription at `amount_paid = 0` · the beneficiary must be subscription-eligible, same as any other subscription.

**Historical attendance import**: re-running the same file is idempotent — no duplicate members, events, or attendance rows · a malformed fee-row header skips that entire event column · an unparseable per-cell amount skips just that cell without failing the row · `SH`/`VR` legend codes are recorded as `amount_paid = 0` with the coverage attributed to subscription/voucher respectively · the unrelated cash-reconciliation footer below the member rows is never read as member data · `--dry-run` writes nothing.

**Per-event comp**: waives entry over any partial coverage `price()` computed (a partial subscription credit, a comped category's reduced fee, or nothing) · an entry already fully covered keeps its own coverage, with the reason still recorded · a reason set to voucher only already-free entries skips visits the comp actually waived · pool stays priced independently, untouched by the comp · a Door submission cannot comp an entry even with a forged payload — the check-in action only applies it if the submitting user passes the `grant-event-comp` gate · Door can comp with an active door-allowed reason, but not with any other reason, an inactive one, or none · only Admin+ can mark a reason door-allowed.

**Host**: the designated host owes nothing on entry at their own event, with no staff action required · pool is still priced independently (a subscription or the pool fee applies as normal) · being the host of one event doesn't comp entry at any other event · host coverage is reported (`entry_covered_by = host`) even when the host also holds an active Regular subscription that would otherwise have covered it.

**Deceased blocks admission**: a deceased member is blocked at check-in, taking precedence over every other outcome including a ban exception.

**Ban exceptions**: a banned member with a `ban_exceptions` row for the specific event being checked into is warned (not blocked) and can check in after acknowledgement · an exception granted for one event does not cover a different event · the ban/watchlist audit log (`member_status_changes`) gets a row — capturing who, the new value, and the reason — whenever `is_banned` or `on_watchlist` changes on an authenticated save, and no row for an unrelated field edit or an unauthenticated (console) one · the log itself can never be edited or deleted, by anyone.

**Probation (computed)**: within the configured period of the member's first entry (first arrived attendance) → on probation · past it → not · a recent `date_vetted` or a not-yet-arrived prepay doesn't start it · `probation_override_start`, when set, replaces the first entry as the basis · never been in and no override → not on probation, no error.

**Guests**: "Register a guest" is hidden until the selected member is actually checked in tonight (hidden for a not-yet-selected member and for a prepaid/not-yet-arrived attendance) · hidden (and server-side rejected even via a forged call) when the checked-in host is on probation · registering requires `username`, `preferred_name`, `first_name`, `last_name`, and `email` (`username` validated unique, with a race-safe fallback for two registers claiming the same one at once — no more auto-generated username) and creates a Guest-category member with `sponsor_id` set and a "Guest of {sponsor}" note · the new guest is auto-selected and can be checked in immediately · any role including Door can register one, once their host qualifies · two guests with the same name get distinct usernames · banning/watchlisting a guest who's checked in tonight appends a note to the sponsor, but the same guest banned on an unrelated later date leaves the sponsor untouched, and lifting a ban never writes a note.

**Prepay events**: the check-in event picker only lists today's events plus any `door_prepay_enabled` event, regardless of date · a prepay for a future-month event prices and covers the subscription for *that* event's month, not today's · `checkInAction` is hidden once the building is at capacity, and a recorded departure restores it · `markArrivedAction` (and its per-row table equivalent) is never blocked by capacity, since that attendance row already counted the moment it was created · both are disabled (and refused server-side) until the event is running (`Event::isCurrentlyActive()`, the same rule as a walk-in check-in), so a prepay event shown ahead of its date takes prepayments but no arrivals · the back check-in table lists unarrived attendance for the selected event and requires acknowledgement inline for a watchlisted row, blocking outright (no state change) for a hard-blocked one · adding to the admin-managed Prepay List is rejected once at capacity, same as the check-in desk · adding to either list is rejected for a member AdmissionPolicy blocks for that event, and a ban exception for that event lets them on · bulk upload creates one row per valid identifiable member, skips and logs an unmatched identifier, a member already on the list, a blocked member, and rows past the capacity limit, and is idempotent on re-run · a Manager is forbidden from editing or creating an event; an Admin is not · `starts_at`/`ends_at` are required to create an event, and `ends_at` must be after `starts_at`.

**Prepaid cash**: a desk check-in for a future door-prepay event is `prepaid_ahead`; tonight's is not, and an ended door-prepay event takes no desk check-in · a Prepay List entry is always `prepaid_ahead` and takes a club payment method, not free text · prepaid cash is in a shift's `cashReceived` but off its expected close, so a box holding only prepaid cash balances at its opening count · the shift breakdowns put prepays in their own bucket and the cash one still sums to `cashReceived` · held cash is split per event for the close-box envelopes, and the night's own envelope total leaves it out · a prepay removed after close leaves the closed shift's expected, held, breakdowns and variance unchanged and drops out of the event's held cash; removed while open, it leaves the expected close unchanged · an event's held cash counts desk and Prepay List cash, arrived or not, and no card prepay or same-night visit · the refund prompt for held prepay cash points at the event's prepay cash, not a drawer.

**Comp list & comp-reward vouchers**: adding a member to the Comp List waives entry via `applyEventComp` regardless of prior coverage, leaves pool priced independently, and is rejected once at capacity, same as the Prepay List · the Comp List and Prepay List stay disjoint (a row appears in exactly one) · a comp-listed member shows up in the check-in page's back-check-in table like any other unarrived attendance · `vouchers:grant-comp-rewards` grants a voucher for a comped, arrived attendee once the event's `ends_at` has passed, but not before it ends, not when the comp reason has no configured amount, and not for a comp-listed member who never actually arrived · re-running the command is idempotent · the granted voucher's `recorded_by` is the dedicated system user.

**Volunteer role & Active Patrons**: the role hierarchy is six deep, `Showrunner ⊂ Volunteer ⊂ Door ⊂ Manager ⊂ Admin ⊂ Owner` · Volunteer+ can access Active Patrons, Showrunner cannot · the page lists arrived, non-departed patrons across every currently-active event at once, omitting prepays still awaiting arrival and other days' attendance · departing a patron marks `departed_at` on exactly that attendance row (it then drops off the table) and immediately reduces `CapacityService::occupancy()`, the same as a `RecordDeparturesWidget` adjustment · the watchlist icon and "Watchlist only" filter reflect `on_watchlist`.

**Member record polish**: `member_number` is system-assigned (`MAX(member_number) + 1`) for any member created by an authenticated request with no number already supplied, covering both the admin form and guest registration · left alone for an unauthenticated (console/import) create, and whenever a caller already supplies a value · the field is display-only on the form afterward. The bulk-email CSV export is scoped to `email_opt_in = true` AND a non-empty `email`; Manager+, inherited from the Members resource's own gate.

**Category / payment method settings, register cash tracking**: renaming or deleting a protected category (`Prospective`/`Guest`/`Irregular`, string-matched directly by business logic) is rejected, even via a bulk action, even by an Admin · a custom category is freely editable · a payment method's `code` (the literal value stored on historical `attendance`/`subscriptions` rows) is immutable after creation · a `requires_register_shift` payment method is unselectable with no register shift open, and counts toward `RegisterShiftService::cashReceived()`'s box reconciliation; a non-flagged one does neither · recording a miscellaneous payment (a vendor payment, a private rental, a donation — cash that never touches `Attendance`/`Subscription`) requires an open shift and folds its cash into reconciliation the same way · `revenueBreakdown()` splits Event/Subscription/Other correctly across every payment method, not just cash.

**Check-in arrival time / username rename**: `checked_in_at` is auto-set to `now()` for a live/today event and forced to `null` for a future `door_prepay_enabled` event even with a forged submitted value; the field itself is hidden on the form for a non-live event · a Manager can rename a member's username via a dedicated header action and the change is logged (old value, new value, who, when) · with `door_username_rename_enabled` on (Feature Flags, off by default), Door can do the same from the Check-In Desk for the selected member, through the same action (same duplicate check, same audit row; nothing saved in training mode), and every active Manager/Admin/Owner gets a bell notification naming the old and new username and who did it · a Manager+ rename notifies nobody · with it off, Door neither sees the button nor passes the `rename-member-username` gate, and the setting never reaches roles below Door · renaming to a username already taken by another member is rejected · the plain Member edit form can no longer change `username` directly · a console-driven username change writes no audit row · the audit log can never be updated or deleted, by anyone. A "Change preferred name" button on the desk follows the same shape: Manager+ always, Door only with `door_preferred_name_change_enabled` on (Feature Flags, off by default), re-checked server-side by the `change-member-preferred-name` gate; not logged (matching the member page); nothing saved in training mode.

**Kiosk QR code**: `kiosk_checkin_enabled` is off by default, and while it's off neither `manage-kiosk-token` (Door+) nor `replace-kiosk-token` (Manager+) passes, for anyone · opening "Kiosk QR code" for a member creates their code once (`Member::ensureKioskToken()`) and reuses it after that, so a printed card keeps working · in training mode the desk shows an existing code but never creates one · the printable card route only reads a code (404 for a member without one) and is forbidden below Door or with the flag off · "Replace kiosk code" (Manager+, member page only) issues a new code and the old one stops matching · `kiosk_token` can't be mass-assigned and never appears in a serialized member.

**Kiosk check-in (scan endpoint)**: `POST /kiosk/scan` sits outside the `web` group — no session, no CSRF, nobody signed in — so it is guarded instead by `VerifyKioskDevice` (404 while `kiosk_checkin_enabled` is off; 403 unless the tablet's device cookie matches the device secret, which is stored only as a SHA-256 and replaced by `MembershipSetting::regenerateKioskDeviceSecret()`) and a per-IP, per-endpoint rate limit (Membership Settings `kiosk_requests_per_minute`, default 30, never below 30 so the show-code poll always fits) · `KioskCheckInService` admits only when all of these hold: the code matches a member; exactly one event is running right now (never a future prepay-only event); the member has no visit on file for it; `AdmissionPolicy::decide()` is exactly `Ok`; `CapacityService::hasRoom()`; an active Regular subscription for the event's month, while `kiosk_subscribers_only` is on (Feature Flags, default on); and `PricingService::price()` leaves nothing to pay (so a $40 entry against a $25 credit or a pool fee owed goes to the desk, and so does a comped category without a subscription unless `kiosk_subscribers_only` is off) · an admitted scan writes the visit through `CheckInService`, attributed to the system user with the `kiosk` payment method (seeded inactive and off the desk, so no picker offers it) at $0 · Warn, Block, Capture and Flag (under the alcohol-flag age) all send the member to the desk and alert every active Door+ via `Notification::sendNow()`, as does a full building; the alert names the member and the decision's own message, never a Manager-only reason · no event, two events at once, an unknown or replaced code, no subscription, or money owed send the member to the desk with no alert · a missing system user writes nothing (logged). · the scanner page (`GET /kiosk`) is 404 with the flag off, needs no sign-in and starts no session, sets the device cookie (`VerifyKioskDevice::COOKIE`: HttpOnly, SameSite=Strict, path `/kiosk`) only when opened with a valid setup link, then redirects without the key; a wrong or old key links nothing; an unlinked tablet sees the setup message, never the scanner; a linked one shows the scanner only while an event is running (otherwise "closed", with no camera requested), and explains a missing front-end build rather than failing; how long it shows a result and ignores the same code held up again come from Membership Settings (`kiosk_result_seconds` 4, `kiosk_problem_result_seconds` 7, `kiosk_same_code_cooldown_seconds` 8, passed as data attributes) · only an Admin+ sees "Set up a kiosk tablet" on Feature Flags (and nobody with the flag off); it issues a new device secret, shows it once inside the setup link, and locks out the previous one · turning the flag on reminds an Admin to set the tablet up.

**Kiosk code email**: `KioskCodeMailer::send()` emails the member their code (created if missing) as a PNG embedded in the email, never a link, and marks `kiosk_token_emailed_at` only when `MAIL_MAILER` is a real transport (not `log`/`array`) · "Email kiosk QR code" (Door+ at the desk, Manager+ on the member page, `manage-kiosk-token`) is hidden for a member with no email and sends nothing in training mode · "Email kiosk codes to subscribers" (Manager+, `email-kiosk-codes`) sends one capped batch (`KioskCodeMailer::batchSize()`, Membership Settings `kiosk_code_email_batch_size`, default 50) to active, opted-in members with an email and an active Regular subscription this month who haven't been emailed this code, and does nothing without a real transport · a member the mail server refuses is reported and left pending, and the batch continues · replacing a code clears `kiosk_token_emailed_at`.

**Training mode example events**: entering training mode on the Check-In Desk (or reloading it while on) runs `TrainingExampleEvents::refresh()`: one "Practice: …" copy (`events.is_training_example`) of the latest real event of each event type (private rentals and dates more than 30 days ahead left out), with its fees, `subscriptions_apply`, add-ons and price tiers, no host or showrunner, no prepay, dated today and open from an hour ago for six hours. Each copy is updated in place, so another trainee's pick survives; an example whose type no longer has a real event is deleted. `TrainingExampleScope` (a global scope on `Event`) hides examples from every query unless the request's scoped `TrainingMode` says otherwise, which only `CheckIn::boot()` does, from the session's training flag; there the desk's own event queries narrow to examples only, while a past visit's real event still loads. Nothing the trainee does is saved; deleting an event type deletes its examples (and their practice visits) first.

**Training mode example members**: the same refresh then runs `TrainingExampleMembers::refresh()`, which keeps one made-up member per desk situation (username `practice.…`, preferred name "Practice: …", no member number, written quietly so no audit rows or notifications). Six are checked in to `TrainingExampleEvents::main()` (the copy of the latest real event of all) so the checked-in roster shows every icon: a subscriber ($0), someone who bought a subscription that visit (ticket), a first visit (new member, on probation), a guest with their sponsor, someone on the watchlist, someone recently off it (watchlist probation), with cash and card payments. The rest wait at the door: pays at the door, subscription-eligible, a subscriber with nothing to pay, under the alcohol age, under age, on the watchlist, banned, suspended, deceased, a Prospective missing identity, missing paperwork, a comped category, a prepaid visit to mark arrived, and the main event's host. Each visit is priced by `PricingService` like a real one. Their visits and subscriptions are deleted and rebuilt each refresh; the members are updated in place, and a real member already holding a practice username is never touched. `members`, `attendance` and `subscriptions` all carry `is_training_example` under the same `TrainingExampleScope`; the checked-in roster component reads the session's training flag in its own `boot()`. Raw `DB::table()` reads of those tables (Analytics, the event comp-cost widget) filter `is_training_example = 0` themselves, and so do `analyst_members` / `analyst_attendance`: **a migration that recreates either view must keep that `WHERE`.**

**Training mode practice box**: in training mode the Check-In Desk ignores the register's real box (`CheckIn::getOpenShift()` returns null, so its summary and actions are hidden and nothing is ever written to it) and offers a practice one instead (`PracticesCashBox`). Open Box starts it with an opening count; Cash is offered only while it is open, as with a real box. A practice cash check-in (due total plus the method's fee), day pass or rental payment, and a cash "Record other payment" add to it; a practice drop takes off; Close Box compares the final count with the expected one and reports over or short, following the drop-before-close rule. It lives in the session only (`checkin.practice_box`, per register, in cents): nothing is saved, and leaving training mode or signing out throws it away. A standalone subscription sale isn't counted into it.

**Paperwork & waivers**: `paperwork_types` is an editable Manager+ catalog (`/admin/club-setup/paperwork-types`) of the signed forms a club tracks — each with `required`, an optional `renewal_months` (null = one-time; 12 = renews yearly), and an optional `gates_add_on_id`. `member_paperwork` is an append-only log, one row per signing (no edit/delete path — `MemberPaperworkPolicy`); `Member::hasValidPaperwork($type)` reads the latest per type and checks the renewal window. A type with `gates_add_on_id` set (the **Pool Waiver** → Pool, seeded) blocks that add-on for a member without valid paperwork: `PricingService` drops the add-on's line entirely (no charge, `build()` untouched), `CheckIn` blocks a day-pass purchase server-side, and the check-in page shows a warning plus a **"Record a waiver signature"** action so staff can capture the signing at the desk (Door+, mirrors the Prospective-capture and confirm-standard-paperwork flows). The manual `missing_paperwork` flag and its Capture flow are unchanged — a lapsed *gating* waiver never blocks admission, only the gated add-on. Seeded types: **Standard Paperwork** (one-time, gates nothing) and **Pool Waiver** (annual, gates Pool).

**One-time payment methods**: `payment_methods.one_time_only` — a method flagged true (Venmo and PayPal, seeded; plus a neutral `electronic` code) may be used once per member, ever, but **only for entry-tier payments** — check-in itself and a per-event add-on day pass; using any one appends a dated note to `hospitality_note` and disables *all* one-time methods for that member thereafter, for entry (`Member::hasUsedOneTimeMethod()`, computed from attendance + day-pass history, never stored). It is deliberately **not** a gate on a subscription/membership purchase — a member may pay their membership by Venmo/PayPal/electronic any number of times, standalone (`CheckIn::purchaseSubscriptionAction()`) or via the Subscriptions resource's bulk purchase; "one-time" is a desk/entry rule, not a membership rule. Replaces the old hardcoded "Venmo is one use" rule.

**Payment methods at the desk**: `payment_methods.available_at_desk` (default true) — whether the Check-In Desk's payment pickers (check-in, standalone subscription sale, add-on day pass) offer the method at all (`PaymentMethod::deskOptions()`). Seeded **off for `other`**: picking "Other" at check-in still records the full entry as paid, so it invited double-counting money taken some other way (e.g. through "Record other payment"). A method that's off is still listed by "Record other payment" and the Manager+ attendance/subscription edit forms (`PaymentMethod::options()`), and a forged desk submission is rejected by the Select's own option validation.

**Payment method transaction fee**: `payment_methods.transaction_fee` — a flat per-transaction surcharge (Venmo/PayPal/electronic seeded at $2) modelling the real processor cost of accepting that method. Folded directly into the recorded `amount_paid` (attendance, subscription, or day-pass row) whenever that method is selected and the underlying total being charged is greater than $0 — never tracked as a separate ledger, so `RegisterShiftService`'s reconciliation needs no changes. Applied everywhere a payment method is selectable: check-in (`CheckIn::checkInAction()`), a standalone subscription purchase (`CheckIn::purchaseSubscriptionAction()` and `ListSubscriptions::bulkPurchaseAction()` — folded onto the first covered month's row for a multi-month bundle), and an add-on day pass (`CheckIn::purchaseAddOnDayPassAction()`). Not applied to a miscellaneous payment (`recordMiscPaymentAction()`), whose `amount` is a free-typed figure with no separate "price" to add a fee onto. `PaymentMethod::feeFor($code)`/`feeHelperText($code)` are the two entry points — the latter renders live next to a `payment_method` Select so staff see the fee before it's charged.

---

## Historical import

Portico ships no importer for any particular legacy system — every club's old
spreadsheet or database is shaped differently. If you write one, the schema gives you
what you need: `attendance` rows are price snapshots, so a historical row just needs
`entry_fee` / `entry_coverage` / `entry_covered_by` (use `legacy_import` as the
coverage source) filled in directly rather than run back through `PricingService`.
Recommended shape for such a command: a `--dry-run` flag, and skip-and-log any cell it
can't confidently parse rather than guessing — an import that silently invents data is
worse than one that tells you which 40 rows need a human.

---

## Operational non-negotiables

- Serve via a real web server (IIS/Apache + PHP or a container) — never `php artisan serve` in production.
- Nightly `mysqldump` written **off** the machine; test a restore once.
- Git repo is the source of truth; migrations rebuild the database from scratch; pin versions.
- The two domain engines — `AdmissionPolicy` (who gets in) and `PricingService` (what they
  pay) — live in exactly one place each. UI calls them; it never re-implements them.
