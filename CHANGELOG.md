# Changelog

All notable changes to Portico are documented here. The format is loosely based on
[Keep a Changelog](https://keepachangelog.com/).

Versions are annotated git tags on `main` (`vMAJOR.MINOR.PATCH`). Since 1.0.0 Portico follows
semantic versioning: a major release may break an existing install, a minor release adds
features (and may include a database migration), and a patch release is fixes only. The `0.x`
releases below could carry small breaking changes in a minor release.

## [Unreleased]

### Added

- **Auctions, groundwork** (migration): the tables, money and permissions for running an auction at an
  event, with no screens yet (they follow). An event can be marked as having an auction, with
  numbered lots; a lot's winner is recorded by bidder number, which is the member's member number;
  one checkout takes everything a bidder won as a single payment on the register with the method's
  fee, and a Manager+ can reverse one (a negative row; the lots go back to unpaid). Auction money is
  its own Auction line in the box summary, envelope reminder, variance math, Register Shifts and the
  revenue chart. Nothing changes until the Auctions feature flag, which comes with the screens, is on. The reporting account reads
  payments through a new `analyst_auction_payments` view.
- **Auction lots on the event page** (Manager+): an Admin turns on "Auction at this event" on the
  event form, and the event gets an Auction lots tab to list what's offered: a lot number (next in
  line by default, unique within the event), what it is, who donated it, and whether it sells at the
  silent or the live auction. The tab shows each lot's winner, bid and whether it's paid. A lot with
  a winner can't be deleted and a paid one can't be edited.
- **Auction page** (Front of House, Door+) and the **Auctions** feature flag (off by default): on an
  auction night, record each lot's winner by bidder number (the member's member number) and winning
  bid, with the name shown as you type, then **Check out a bidder**: one payment for everything they
  won, through the register picked on the Check-In Desk, with the method's fee. "Won but not paid"
  lists who still owes. A Manager+ can reverse a checkout with a reason. Training mode applies.
- **Bidder numbers at the door**: at an auction event the Check-In Desk shows "Bidder #N" on the
  member's card and in the check-in message, and the kiosk adds "Your bidder number is N" to its
  welcome (scan again to see it). **Print bidder signs** on the Auction page prints a sign with the
  number and name for everyone checked in or prepaid. N is the member number, so nothing is handed
  out or written down at the desk.
- **Printable bid sheets**: **Print bid sheets** on the Auction page and on the event's Auction lots
  tab prints one page per silent lot, with its lot number, title and donor filled in and 20 lines
  for bidder number and bid, plus a blank sheet for a lot added on the night. Bidding stays on paper.
- **Desk note** (migration): a Manager+ can write a note on a member's page that the Check-In Desk
  shows to everyone there, Door included, whenever that member is picked. An optional last day
  takes it down by itself. It's information only and never affects admission or price. The
  Manager-only Notes and hospitality note still never show at the desk.
- **Staff schedule history survives archiving.** Staffing, Staff schedule, My shifts and the grid
  keep showing an archived event's shifts, who was scheduled and who worked, as long as it was
  archived after it started, as every auto-archived event is. Before, a past week went blank a
  month on, once the auto-archive put its events away. Those shifts stay read-only, and an event
  called off (archived before it began) still drops off.
- **Price tier counts on the event page** (Manager+): a "Price tiers" table under the event lists each
  tier with its price, who can pick it (anyone, or who attended its qualifying events), and how many
  visits are prepaid and not yet arrived, arrived, and in total. Visits sold at a tier since deleted
  are counted under the name they were sold at. Shown only on an event with tiers.
- **Price tiers unlocked by attending another event** (migration): a tier on the event form can
  list qualifying events under "Only for people who attended", e.g. one or more training nights
  before a prepaid event. Only members who checked in at any one of them are offered that tier.
  A prepay they never arrived for doesn't count. The desk, the Prepay List and Attendance tabs, and
  `CheckInService` all enforce it, with no override. The desk names what unlocks a tier it isn't
  offering, and the prepay bulk upload skips and logs such a row. Comps record the cheapest tier
  the member may have, and Duplicate copies each tier's qualifying events. A tier with none listed
  is open to everyone, as before.
- **Wrong desk PINs are recorded** in a new append-only `desk_pin_failures` ledger (migration):
  each wrong PIN, the one that locks an approver out, and each try refused while locked, with the
  login at the desk and whether it was for a comp or a Desk Undo. Analytics → Operations shows them
  by approver as **Wrong desk PINs**, with lockouts and how many desk logins tried. Before this,
  wrong tries lived only in the cache.
- **Analytics: door discounts and price tiers** on the Revenue tab: each door discount given in the
  period with what came off entry, and visits by price tier with the average tier price. Each shows
  once the club has set one up.
- **Analytics: payment methods corrected at the desk** join "Corrections at the desk", with the money
  moved between methods, once one has been fixed.
- **Analytics: Desk Undo and desk PIN approvals** on the Operations tab: what was undone by kind
  and the money it moved, how many undos a Manager approved with a PIN, and each approver's comps
  (with the entry waived) and undos, an event's showrunner marked as such. A new read-only
  **Desk undos** list under Records (Manager+) shows every member's undos, filterable by kind,
  who undid it, PIN approval and date; the tile opens it.

### Changed

- **`docs/DEPLOYMENT.md` lists hardware requirements** (§0 Hardware): minimum and recommended
  server specs, why the load is light, a UPS and spare machine ahead of a faster CPU, and what the
  desk stations, kiosk tablet and staff phones need. §1 PHP now also suggests `memory_limit = 256M`.
- **The nightly backup no longer holds the database dump in memory.** `backup:database` has
  mysqldump write straight to disk (`--result-file`) and gzips that file a megabyte at a time, so a
  growing database can't run it out of PHP memory (a 300 MB dump now backs up under a 64 MB limit).
  Both files are written under temporary names and renamed only when complete, so a failed or
  interrupted dump never leaves a truncated backup, or replaces an earlier one from the same day.
  The backup folder briefly needs room for the uncompressed dump.
- **Desk undos** (Records list and a member's tab) hides **Payment method** and **Kept with it**
  by default, so the reason and approver fit without scrolling sideways; the column toggle shows them.
- **Auto-depart is now marked** (`attendance.departed_automatically`, migration), and Analytics
  leaves those departures out of length of stay: they record when the event ended, not when the
  person left. Any other change to a departure clears the mark. Earlier auto-departs are marked by
  the migration where the departure equals the event's end time or the arrival.
- The desk-refund count on Analytics now uses the same "standing refund" rule as the desk itself
  (`PaymentCorrection::standingDeskRefund()`), instead of its own copy of it.

## [1.3.0] — 2026-12-15

**Training mode, Desk Undo, price tiers, and staff suggestions.** Training mode now practices on
copies of real events with made-up members for every situation at the door, and has its own cash
box, so a trainee can run a whole night without touching anything real. A new Desk Undo screen takes
back a desk mistake: a refund, a departure, a subscription or day-pass sale, or a whole check-in.
Comp and Desk Undo reach is set once for the club, with a Manager's (or, optionally, the event
showrunner's) desk PIN approving what a Door login can't do alone. Events can have named price tiers
and can opt out of subscription coverage. Staff can suggest improvements and vote on them. Also: a
minimum number of visits before bringing a guest, an optional drop before closing the box,
automatic archiving of past events, bulk uploads for the Comp List, skills, staffing and task lists,
Managers issuing vouchers, a tidier navigation rail with one **Club setup** entry, and US spelling
throughout. The nightly backup no longer runs out of memory after writing the dump.

**Upgrading from 1.2.0:** run `scripts/deploy.ps1` without `-SkipNpm` or `-SkipMigrate`: there are
18 new migrations, and the desk's new views need `npm run build` for their styles.
`composer install --no-dev` brings in Laravel 13.46, Filament 5.12.5 and Livewire 4.4.12, with no new
packages. PHP stays at 8.4.27 or later. No new `.env` keys. A limited analyst account needs the new
`event_price_bands` grant (`docs/DEPLOYMENT.md` §4a). Every new flag is off by default: Desk Undo,
*Require a drop before closing the box*, *Archive events automatically*, *Suggest an improvement*
and *Showrunners approve comps at their own event*. To archive automatically, register the daily
`scripts/run-archive-ended.bat` task (`docs/DEPLOYMENT.md`) and then turn the flag on. Changes to tell
staff about: the setup catalogs moved under **System → Club setup** (old addresses redirect), the
**Staff** rail group is now **My work** and **Staff admin**, and Managers can now issue vouchers.

### Added

- **Practice cash box in training mode.** Training mode used to offer no cash at all unless a real box
  was open, and Open Box only showed "simulated", so trainees could never practice taking cash. Training
  mode now has its own practice box: open it, take cash, record drops and other payments, and close it
  with a count that says over or short. It's kept for the session only, nothing is saved, and the
  register's real box is neither shown nor touched while training.

- **Training mode has practice people.** Alongside the practice events, training mode now has
  made-up members named "Practice: …" for every situation at the door. Six are already checked in to
  the main practice event, so the checked-in list shows every icon: a subscriber, someone who bought
  a subscription that visit, a first visit, a guest with their sponsor, someone on the watchlist,
  someone recently off it, and cash and card payments. The rest wait to be checked in: pays at the door,
  can buy a subscription, a subscriber with nothing to pay, under the alcohol age, under age, on the
  watchlist, banned, suspended, deceased, a new sign-up missing details, missing paperwork, a comped
  category, paid ahead, and the event's host. Search "Practice" at the desk to find them. They,
  their visits and their subscriptions are hidden everywhere outside training mode: member lists,
  reports, analytics, capacity, and the analyst views. Needs `migrate` (`is_training_example` on
  `members`, `attendance`, `subscriptions`; recreates `analyst_members` and `analyst_attendance`).
  Analysts reading `subscriptions` directly should add `WHERE is_training_example = 0`.

- **Training mode practices on example events.** In training mode the Check-In Desk's Event picker
  offers "Practice: …" copies of the latest real event of each event type (same fees, price tiers and
  add-ons, open for check-in now) instead of tonight's events, so a trainee can't confuse practice
  with the real door. As before, nothing done in training mode is saved. The copies are refreshed
  each time someone enters training mode and are hidden everywhere else (Events list, reports, kiosk,
  scheduled tasks). Needs `migrate` (`events.is_training_example`). Analysts querying `events`
  directly should add `WHERE is_training_example = 0`.

- **Showrunners approve comps at their own event.** A new Feature Flag, **Showrunners approve comps at
  their own event** (off by default). With it on, where a desk login needs a Manager's PIN to comp,
  the event's own showrunner can approve instead: their login, linked to the member set as the
  event's showrunner, sets a desk PIN on **My account** and appears as *Name (showrunner)* in the
  desk's **Approved by** picker. They can approve any active reason, but only at their own event and
  never a Desk Undo. Comped entries already count for nothing in the showrunner's payout, and
  *Comp approved by* on the event's Attendance tab shows who approved each one. The desk fields are
  renamed *Approved by* and *Approver PIN*. Needs `migrate` (`membership_settings`).

- **Access change log on each staff login.** A user's page (Users, Admin+) gains an **Access change
  log** tab: every change to the login's role, *Comp any reason without a PIN*, *Desk Undo for any member
  without a PIN* or *Active* switch, from what to what, who made it and when, including the role and any non-default
  access an account was created with. Append-only, like the other audit trails; console writes
  (seeders, `data:reset`) log nothing, and `data:reset` keeps the log. Needs `migrate`
  (`user_access_changes`).

- **Comp and Desk Undo access at the desk, with a Manager's PIN.** Two new Membership Settings under
  Check-In Desk (Admin+ changes them, Managers see them) set what every Door login may do.
  **Comp entry at the desk**: *Door-allowed reasons only* (the default, so upgrading changes nothing),
  *Any reason, with a Manager's PIN*, or *Any reason*. **Desk Undo for any member**: *Not allowed*
  (the default: only the login's own last member, within the undo window), *With a Manager's PIN*, or
  *Allowed* (undo like a Manager: any member checked in tonight, past the window, voiding a paid
  check-in included). A trusted login can go further on its own: its Users page has *Comp any reason
  without a PIN* and *Desk Undo for any member without a PIN* (shown for Door only). Where a PIN is
  needed, the desk shows **Approved by** and **Approver PIN** for a comp (**Approving Manager** and
  **Manager PIN** on Desk Undo): a Manager+ picks their name and types the 4-6 digit desk PIN they set
  on **My account** (their sign-in password is never typed at the desk). A wrong PIN refuses the whole
  action; five wrong PINs lock that Manager's approvals for 15 minutes. The visit records who approved
  (*Comp approved by*, on the event's Attendance tab, next to a new *Comp reason* column), and the
  member's Desk undos tab shows *Approved by*. Needs `migrate` (`membership_settings.desk_comp_access`
  and `desk_undo_access`; `users.desk_comp_without_pin`, `desk_undo_without_pin` and `desk_pin`;
  `attendance.comp_approved_by`, also in `analyst_attendance`; `desk_undos.approved_by`).
- **Visits needed before bringing a guest:** a new Membership Settings field under Guests. A
  member can register a guest at the Check-In Desk only once they have that many arrived visits
  before tonight (tonight's doesn't count; `prior_visits` does). The desk shows "Cannot bring a
  guest yet — needs N visits before tonight (has M)" in place of the button. Blank (the default)
  means no minimum, so upgrading changes nothing. Needs `migrate`
  (`membership_settings.min_visits_before_guests`).
- **Vote on suggestions:** a new **Suggestions** page (Staff, Volunteer+, with *Suggest an
  improvement* on) lists every suggestion with its status and the note left with it, most votes
  first and open ones by default, without saying who sent it. **+1** adds a vote and pressing it
  again takes it back; nobody votes on their own. Votes show in a new column on Reports &
  suggestions. Needs `migrate` (`issue_report_votes`).
- **Suggest an improvement:** every signed-in role, Showrunner included, gets *Suggest an
  improvement* in the user menu. A suggestion keeps only the note, the page it was sent from (ids
  taken out of the path) and the sender's role, and rings the bell for every active Manager+. It
  lands next to the desk's problem reports under the renamed **Reports & suggestions** (Records,
  Manager+), which now has Kind and Status columns and shows open items by default. Manager+ sets
  either kind to New, Considering, Planned, Done or Not doing with an optional note, kept in a new
  append-only `issue_report_status_changes` ledger, and the sender gets a bell each time it really
  changes. *Post to GitHub* sends a suggestion without a snapshot. Behind a new Feature Flag
  (*Suggest an improvement*), off by default; needs `migrate`.
- **Require a drop before closing the box:** once a box has taken any cash payment, the desk's
  Close Box stays hidden (with a short note saying why) until a drop is recorded, so the envelopes
  leave the box before the final count. A box that took no cash closes as usual, and the close is
  re-checked server-side. Behind a new Feature Flag (*Require a drop before closing the box*), off
  by default; needs `migrate`.
- **Archive events automatically:** a new daily `events:archive-ended` command
  (`scripts/run-archive-ended.bat`) archives each event once it ended more than a set number of
  days ago (*Membership Settings → Archive events after (days)*, 30 by default), recorded as the
  system user, so the Events list keeps to what's current. The wait keeps an event's tabs open for
  late corrections and approvals; upcoming events are never touched, archived events still count
  in every report, and Unarchive puts one back. Behind a new Feature Flag, off by default; register
  the scheduled task to use it. Migration.
- Check-In Desk: where the Discount picker would be, a line says why it isn't there: no entry
  fee for this event, pick a price tier first, or no door discounts switched on. A club that has
  never set up a discount sees nothing. The closed "Payment options" fold's summary now names the
  discount too ("subscription, add-ons, discount, voucher, comp"), since it was easy to miss there.
  No migration.
- Showrunner commission on a tiered event: attendees are numbered in arrival order, and each
  payout band's rate applies to the tier prices its own attendees paid, rather than the event's
  entry fee (which a tiered event never charges). A subscription-covered attendee counts when their
  own tier's price exceeds the subscription credit. The Showrunner Payouts report and the event's
  payout panel show "By price tier" and each band's total, e.g. "4 paying $240.00 in tier prices ×
  10%". Events without tiers are unchanged. No migration.
- Price tiers: an event can have several named entry prices (e.g. "Sliding scale" $20, "Supporter"
  $60), added on the event form. A tiered event is priced only from the tier the patron picks;
  its entry fee is never offered. At the Check-In Desk a "Price tier" picker appears under Event,
  empty for each new member, and the desk shows no Due and no Check in button until one is picked.
  The server refuses a check-in without one. A subscription's credit comes off whichever tier is
  picked. The Prepay List and Attendance tabs require a tier too; the prepay bulk upload takes the
  tier's name in column C, and skips and logs a row without a valid one. The Comp List and approved
  comp requests record the cheapest tier. The kiosk and sign-in check-in send these patrons to the
  desk. Each visit keeps its tier (`attendance.price_band_id` and `price_band_name`, also in
  `analyst_attendance`), and Duplicate copies an event's tiers. Needs a migration; the limited
  analyst account needs the new `event_price_bands` grant (DEPLOYMENT.md §4a).
- An event can be set so subscriptions don't cover it ("Subscriptions cover this event", on the
  event form, on by default): subscribers pay the full entry and add-on prices, priced as if they
  had no subscription. Comped categories, the host, private-rental spots and day passes still
  apply. The Check-In Desk says so under the Due total, and the kiosk turns these subscribers away
  to the desk since they owe money. Needs a migration.
- A Desk Undo screen (and an "Undo…" button on the Check-In Desk) takes back a desk mistake on
  the last member you served: a refund given by mistake checks them back in, paid (a reversing
  payment correction, with the refund's behavior note retracted), and a departure recorded by
  mistake puts them back in the building. Door+ within the desk refund window while the register
  shift is open; Manager+ for any member tonight. Capacity-checked, a reason is required, each
  undo is kept on the member's new Desk undos tab, and the Owners are notified. An undone refund
  counts again for showrunner and instructor pay and drops out of the Analytics refund count.
  Behind the new `desk_undo_enabled` flag, off by default. Needs a migration.
- Desk Undo also takes back a subscription (every month of a bundle, as one sale) or a day pass
  sold by mistake, with the money handed back from the open shift. Refused while a visit still
  relies on it, when voucher credit paid for it, or for a subscription made by converting a paid
  entry. The rows are deleted with a full snapshot kept on the undo; this is the one place a day
  pass is ever removed.
- Desk Undo can also undo a whole check-in: the visit is voided (deleted with a snapshot) so the
  member can check in fresh, and staff hand back what it still holds, transaction fee included.
  Works on a refunded visit too: its refund, the refund's reversal and behavior note, and any
  payment method correction move to the undo (`desk_undo_id`, with `attendance_id` now nullable on
  those three tables) instead of being lost, and show on the member's Desk undos tab. A subscription
  or day pass that only this visit used is undone with it. Refused for a prepaid, Prepay or Comp
  List, voucher-paid, comp-request or converted visit, or one with a behavior note of its own. The
  success message links back to the desk with the member picked. The Payment corrections list now
  labels a reversal "Refund undone". Needs a migration.

- The Skills page takes two bulk uploads, each with a template and a check-only dry run: add skills
  to the catalog (Manager+), and tag members with active skills (Admin+, like tagging by hand).
  Tags are only ever added, never removed; existing skills and tags are skipped.
- Staffing takes a bulk upload of Setup and extra shifts across many events: download a template,
  check a file first (a dry run that returns every row's result), then upload. Each row names the
  event by date (and by name when two share a date), with the same rules as adding one shift by
  hand. Standard shifts are still set on each event. Manager+.
- Task lists take a bulk upload: download a template, check a file first (a dry run that returns
  every row's result, including any task area it would create), then upload. Each row is a task for
  an active shift role, with an optional area (created if new), details and sort order. Tasks
  already on a role's list are skipped. Manager+.
- An event's Comp List takes a bulk upload, like the Prepay List: download a template, check a
  file first (a dry run that returns every row's result), then upload. Each row is a member and an
  active comp reason, with optional notes, and gets the same rules as adding one comp by hand.
  Manager+.

### Changed

- On-screen text and docs use US spelling throughout: "Practice on…" and "Practicing?" on the desk's training banners, "Color" and "Gray" for event timeline categories, "labeled" envelopes, a kiosk code that "wasn't recognized", and the same in the docs. The training box trait is now `PracticesCashBox`. A translation keyed on the old English needs its key updated.
- CI runs the Pest suite in parallel on both SQLite and MariaDB, and a new push to a pull request
  cancels that branch's older, still-running CI run.
- Each CI test suite is split across three runners (every third test file each). The required check names are
  unchanged: a gate job under each name passes only when all of its shards do.
- Managers can now issue and correct vouchers on the Vouchers page, and use its template, file check and
  bulk upload. These were Admin+ only. The ledger stays append-only.
- The left rail's **Staff** group is split in two. **My work** (open) holds each person's own pages:
  My shifts, My tasks, My availability and Suggestions. **Staff admin** (collapsed by default) holds
  Staffing, Staff schedule, Shifts worked, Shift roles, Task lists, Task proposals and Task areas.
  Who can open each page is unchanged. A browser that already remembers which groups it collapsed
  shows Staff admin open until it is collapsed once.
- The 13 setup catalogs (Subscription Plans, Payment Methods, Add-Ons, Comp Reasons, Door
  Discounts, Registers, Rooms, Categories, Paperwork Types, Skills, Event Types, Event Timeline
  Categories, Showrunner Payout Tiers) leave the left rail for a single **Club setup** entry under
  System. Its side menu keeps them grouped as Desk & Money and Members & Events. Their addresses
  move under `/admin/club-setup/` (for example `/admin/club-setup/plans`), and the old addresses
  redirect there. Who can open each catalog is unchanged.

### Fixed

- **Exit training mode leaves straight away.** Clicking it still opened the "Enter training mode"
  dialog after the earlier fix, because the dialog's own heading and text kept it showing. It is now
  hidden while training mode is on.

- **The training mode button says the right thing.** Right after turning training mode on, the
  Check-In Desk's button still read "Enter training mode", and clicking "Exit training mode" asked to
  confirm *entering* it. The label, colour and confirmation now follow the current state. The training
  banner now points to the "Practice: …" events and people instead of saying nothing shows on the roster.

- **The nightly backup no longer fails after writing the backup.** With the emergency roster on, a
  club of a few thousand members ran PHP out of memory (the default 128 MB) while writing the roster,
  after the `.sql.gz` was already safely written. That crash couldn't be caught, so the whole job
  reported failure. Now the backup is recorded as a success before the roster runs. The dump output is
  freed first, the roster step gets up to 512 MB, and the roster loads only the columns it prints.

- **My account's desk PIN hint now mentions Desk Undo.** The hint under *Desk approval PIN* said it
  approved only comps; since per-person Desk Undo access it approves those undos too.

- **Five wrong Manager PINs now really lock approvals.** The desk checked the PIN inside the check-in's
  database transaction, so with the database cache store (the default) a refused check-in's rollback
  also erased the wrong try, and the lockout never engaged. The PIN is now checked before the
  transaction opens.

- Filament's published `public/` assets now match the locked Filament 5.12.5 (the Dependabot bump in #326 left them at 5.12.4,
  so `php artisan filament:assets` on deploy left a dirty tree). The Inter font files from older
  versions are removed: the panel preloads the first `*-latin-wght-normal-*.woff2` it finds, which was
  a stale one.

- Filament's published `public/` assets now match the locked Filament 5.12.4. The bump left them at
  5.12.0, so `composer install` on a deployed box rewrote them and the next `deploy.ps1` refused to run
  on a dirty working tree.

## [1.2.0] — 2026-11-22

**Analytics, event timelines, and fixes at the door.** The Analytics page is rebuilt around one
period with *Overview*, *Revenue*, *Members*, *Events*, *Subscriptions* and *Operations* tabs.
Event timelines (off until a club turns them on) let a showrunner lay out the night on a day grid,
with a public display screen for the door. At the desk: door discounts (such as $5 off for a food
donation), *Correct payment method* for a visit recorded as paid the wrong way, and an optional
hourly job that departs everyone still checked in once an event has ended. A category can be
exempted from the one-time payment limit. A same-day event can no longer be checked into before
its start time.

**Upgrading from 1.1.0:** run `scripts/deploy.ps1` without `-SkipNpm` or `-SkipMigrate`: there
are 5 new migrations, and the desk and Analytics views need `npm run build` for their styles.
`composer install --no-dev` brings in Laravel 13.43, Filament 5.11.4 and Livewire 4.4.9, with no new
packages. PHP stays at 8.4.27 or later. No new `.env` keys. New settings and flags default to the
old behavior: Event timelines and *Depart everyone when an event ends* are off, and no category is
exempt from the one-time limit. *Correct payment method* has no flag and is there for Door staff
straight away. To use auto-depart, register the hourly `scripts/run-depart-ended.bat` task
(`docs/DEPLOYMENT.md`) and then turn the flag on. One behavior change to tell desk staff about: a
same-day event now appears on the desk only from its start time, less the event window buffer.

### Added

- **Correct payment method at the desk:** Door staff can fix a visit recorded as paid the wrong
  way (say Venmo when the patron really paid cash) with a new *Correct payment method* button on
  tonight's paid visit. They pick how it was really paid and give a reason. The amount stays the
  same; only the method changes, so the register's cash and electronic totals move to match. Each
  fix is logged (append-only, shown on the member page as *Payment method corrections*) and the
  Owners are notified. A one-time method moved off a visit is freed again. Not for a visit paid
  ahead or on a closed shift, and a subscription or day pass bought in the same check-in isn't
  changed. Migration.
- **Depart everyone when an event ends:** a new hourly `events:depart-ended` command
  (`scripts/run-depart-ended.bat`) marks anyone still checked in as departed once an event has
  ended and the event window buffer has passed, stamped with the event's end time, so they stop
  counting toward occupancy and leave Active Patrons. Overnight stays, prepays who never arrived and
  workday events (their reward is paid on hours worked) are left alone.
  Behind a new Feature Flag, off by default; register the scheduled task to use it.
  Migration.
- **Door discounts:** a fixed amount Door staff can take off one visit's entry at check-in, for
  example $5 off for bringing a food donation. Managers keep the list (*Desk & Money → Door
  Discounts*: name, amount, active). The desk's new *Discount* field takes it off the entry still
  owed after any subscription credit or comp, never below zero, before vouchers; pool and add-ons
  are not discounted. Each use is snapshotted on the visit and shown on the event's Attendance tab.
  The field stays hidden until a discount is active. Migration.
- **Categories:** a new *Exempt from the one-time payment limit* setting. Members in a category with
  it on can pay entry or a day pass with a one-time payment method (such as Venmo) on every visit,
  and no "used" note is added to their record. Off by default, so the limit still applies
  everywhere after an update; a club can turn it on for Guest, for example. Migration.
- **Analytics: one period for the whole page, and tabs.** A *Period* picker at the top (this or last
  week, this or last month, this quarter, this year, last 12 months, or custom dates) now drives
  every figure that covers a span of time, and the widgets are grouped into *Overview*, *Revenue*
  and *Members* tabs; only the open tab runs its queries. The trend charts show the twelve weeks
  or months ending with the chosen period and repeat their numbers as a table for screen readers.
  The page opens on *This week*, so the tiles read as before; the charts now open by week rather
  than on a fixed 12 months (pick a longer period for months). No migration.
- Analytics *Overview* gains a headline for the chosen period: visits, different visitors,
  first-time visitors, revenue and Regular subscribers, each against the same stretch of the
  period before (a week or month still under way is compared as far as it has run). *Revenue*
  gains *How it was paid*, the period's takings by payment method. Several tiles now open the
  list behind them: first-time visitors, subscribers, a category's members, vouchers, register
  shifts. The Members list has a *First visit* date filter and Subscriptions a *Covers the month
  of* filter. No migration.
- Analytics gains an *Events* tab: every event held in the chosen period side by side (headcount,
  how that sits against the usual for its type over the last twelve months, first-timers,
  subscribers, comps, prepaid no-shows, revenue and revenue per head), sortable, filterable by
  type, each row opening the event, with *Export (CSV)*. Below it, the average night by event type
  and by day of the week. Private rentals and events still to come are left out. No migration.
- Analytics *Members* tab gains retention: whether first-time visitors come back within 30, 60 and
  90 days (counted only once those days are up), a month-by-month cohort grid of who keeps coming
  back, what became of guests, where the active membership stands from record to subscriber, and
  a list of regulars who have stopped coming (at least 3 visits and none in 90 days by default,
  both adjustable; never banned, deceased or inactive members) with *Export (CSV)*. No migration.
- Analytics gains a *Subscriptions* tab for the Regular subscription: the month's subscribers split
  into new, renewed and came back, how many did not renew (and that as a share of the month
  before), a twelve-month chart of the same, how much use subscribers got (visits, who never came,
  entry fees covered per subscriber against the price of a month), and how many active members
  could subscribe today and haven't, linking to a new Members filter. The subscriber counts tile
  moves here from *Revenue*. No migration.
- Analytics gains an *Operations* tab for the door: how full the building got each night (the most
  people inside at once, replayed from check-ins, departures and anonymous departures, against the
  venue capacity), when people arrive by hour, how long they stay (from recorded departures, with
  how many that is), and how people were checked in (desk, kiosk, prepaid, staff checking
  themselves in, imported records). The event comparison gains a *Most inside* column and CSV
  field. Times of day use only visits checked in through the app, never imported history. No
  migration.
- The *Operations* tab also gains the staff side: corrections at the desk (visits removed, entries
  turned into subscriptions, desk refunds, cash given for electronic payments), register variance
  by who closed the shift, staff shifts worked and task-list ticks (when staff scheduling is on),
  and conduct: behavior notes net of retractions, bans and watchlist changes, as tiles and a
  trend. Counts and amounts only, never a member's name, a reason or a note's text. No migration.
- **Event timelines** (Feature Flags, off by default): an event's showrunner, or an Admin+, lays
  out what happens when on an *Event timeline* day grid bounded by the event's start and end.
  Each item has a *Timeline category* (Admin+) saying who sees it: Public, or staff from a given
  role up. Migration: two new tables, seeded with *Public* and *Event staff*.
- Event timelines for the rest of the staff: Volunteer+ read a current or upcoming event's timeline
  (the categories they see), *Show public only* shows it as attendees would and *Print* prints
  what's shown, and a *Tonight's timeline* Dashboard widget shows what's on now and up next.
- A display screen for tonight's public timeline at `/kiosk/timeline`, for a TV or tablet by the
  door: what's on now and next at each event (private rentals left out), reloading every minute.
  Needs no sign-in or device link; it shows Public items only. *Display screen* on the Event
  timeline page opens it.
- A red "now" line across the Event timeline grid while the event is on, with the time, moving on
  by itself every 30 seconds.

### Fixed

- **Check-In Desk:** an event later today could be checked into at any time of day, because
  "today's event" meant its whole calendar day. A same-day event now joins the desk's event picker
  only from its start time, less the Membership Settings event window buffer, and the desk, the
  kiosk, *Mark arrived* and check-in on sign-in all refuse it until then, even with a forged event.
  It still stays on the desk until the end of the day once it has ended. A door-prepay event later
  today is still offered, as a prepay with no arrival time. An event with no start time is
  unchanged.
- **Event timeline:** clicking *Delete* on an item and then *Cancel* on "Delete this timeline item?"
  closed both dialogs but left the item's dialog open behind the scenes, so leaving the page then
  asked "Leave site?" with nothing unsaved. The confirmation now opens on top of the item's
  dialog, and *Cancel* goes back to it.
- Analytics charts gave every series the same colour, so the stacked revenue bars and the
  subscriber chart couldn't be told apart. Each series now has its own colour from a
  colour-blind-safe palette (Okabe-Ito). Count axes no longer step in odd numbers (9, 18, 27...).
- Analytics *Operations* and *Events* tabs were slow on a year of data (3.5 s and 1.7 s on 7,800
  visits). Operations no longer parses every visit's timestamps with Carbon, and the Events
  roll-ups by type and weekday no longer run the comparison table's per-visit first-timer count
  (now 0.4 s and 0.6 s).

### Documentation

- **`docs/MAINTAINING.md`**, a guide for whoever looks after the Portico repository: its GitHub
  settings, what CI checks, a pull request review checklist, dependency updates and the PHP
  platform pin, issues and security reports, releases, recurring chores and handing over.
- **`SUPPORT.md`** says where to ask a question, report a bug or report a security problem. The
  issue templates are now forms, and blank issues point to Discussions or a private security
  report instead.
- The README's setup notes that SQLite works for a quick local look (MariaDB or MySQL for a
  club's real install). Found on a fresh-clone install run-through, which otherwise went cleanly.

## [1.1.0] — 2026-11-15

**Staff scheduling, private room rentals, and a door that keeps working when the system
doesn't.** New, all off until a club turns them on: staff scheduling with availability, a
published schedule, shift check-in, a monthly requirement and role task lists; private room
rentals booked and paid at the desk; a desk refund soon after check-in; an emergency door roster
written beside each backup. The kiosk is easier on a tablet's battery and shows each result
across the whole screen, with an optional sound. `docs/ADOPTING.md` is new, for a club running
Portico as its own system.

**Upgrading from 1.0.0:** run `scripts/deploy.ps1` without `-SkipNpm` or `-SkipMigrate`: there
are 25 new migrations and the kiosk script needs `npm run build`. `composer install --no-dev`
brings in Laravel 13.42, Filament 5.11.2 and PhpSpreadsheet 5.11 (which adds one new package,
`phpoffice/wmf`). PHP stays at 8.4.27 or later. Two new `.env` keys, both optional:
`BACKUP_EMERGENCY_ROSTER` and `SOURCE_CODE_URL` (`.env.example`). New settings and flags default
to the old behavior, with one exception:

- **The Cleaning Checklist moves into role task lists.** Its two screens (*Cleaning Checklist*
  and *Cleaning Tasks*) and the user *Capabilities* tab are gone. Every cleaning task and its
  history moves to a *Cleaning Crew* shift role that isn't scheduled, everyone who had the
  Cleaning Crew capability gets that role, and *Staff scheduling* is turned on if the checklist
  was in use. Staff find the same list under *My tasks*. The migration drops `cleaning_tasks`,
  `cleaning_task_completions` and `user_capabilities` after copying them, so take a backup first
  (deploy.ps1 does not). We've released this as a minor version rather than a major because
  nothing is lost and the feature carries over, though it does remove screens.

Also behaving differently: comping an entry that a subscription, comped category or the host
already covered now keeps that coverage and records only the reason (see Changed).

### Added

- **`SOURCE_CODE_URL`** sets where the panel footer's "Source code" link points, so a club running
  a modified copy can point it at its own source without editing a shared file. Defaults to this
  repository. No migration, no npm build.
- **Emergency roster for a night the system is down.** With `BACKUP_EMERGENCY_ROSTER=true` in
  `.env`, each `backup:database` run also writes `roster/<prefix>-roster.xlsx` beside the
  backups: every member with the door's decision (*OK*, *Do not admit*, *Notify …*, *Paperwork
  needed*), the under-age flag and this month's subscription. No ban or watchlist reason, date
  of birth, notes or email. `php artisan roster:export` writes it on demand. Off by default. No
  migration, no npm build.
- **Kiosk: a result you can see and hear without reading.** After a scan the whole kiosk screen
  takes the result's colour, with a large check mark or exclamation mark so it doesn't depend on
  colour. *Kiosk plays a sound with each result* on Membership Settings (`kiosk_result_sound`,
  default off) adds a rising chime for "checked in" and a lower falling tone for anything that
  needs the desk; some tablets stay silent until the screen has been tapped once. Migration: one
  `membership_settings` column. Needs an npm build.
- **Kiosk: easier on the tablet's battery.** The kiosk asks the camera for a small, slow picture
  and uses the browser's own QR reader where there is one (Chrome on Android; jsQR otherwise).
  *Kiosk camera rests after (seconds)* on Membership Settings (`kiosk_idle_seconds`, default 0 =
  never) turns the camera off when no code has been held up for that long and shows "Tap to check
  in"; a tap turns it back on. While it rests, a code sent with "Show on kiosk" can take up to 10
  seconds to appear. Migration: one `membership_settings` column. Needs an npm build.
- **Tasks on Shifts Worked.** *Tasks done* (task-list ticks that month) and *Off-shift tasks*
  (done on a shift the person wasn't on) sit beside the shift counts, so a Manager can see who
  goes beyond when granting the voucher. Someone who only did tasks (Cleaning Crew) is listed
  too. No migration.
- **Task proposals and votes.** On *My tasks*, *Propose a task* suggests a task for a role you
  work; the others who work that role vote it up or down (not their own, and pressing your vote
  again takes it back). *Task proposals* (Staff section, Manager+, with a count of those waiting)
  shows the votes and *Approve* (onto the standard list, with its area and order) or *Decline*
  (with a reason). Manager+ is notified of each proposal and the proposer of the decision.
  Migration: `role_task_votes`. No npm build.
- **My tasks: ticking role task lists, and Cleaning folds in.** *My tasks* (Staff section) shows
  the list for each shift of yours that's running (from an hour before it starts to an hour
  after it ends) and for other running shifts of roles you can work, where a tick counts as
  extra. A role that isn't scheduled works its list weekly. Each task is done once per shift or
  week, shows who did it, and can be undone by that person while it's still on; *History* lists
  your own ticks. **The Cleaning Checklist is replaced:** its tasks and their history move to a
  *Cleaning Crew* shift role that isn't scheduled (weekly, following the schedule week, not the
  club week), everyone with the Cleaning Crew capability gets that role, and Staff scheduling is
  turned on if the checklist was in use. The capability system (only ever Cleaning Crew) and the
  Cleaning Tasks screen are removed. Migration: `role_task_completions`; drops `cleaning_tasks`,
  `cleaning_task_completions`, `user_capabilities`. No npm build.
- **Task lists per shift role (first part).** *Task lists* (Staff section, Manager+) keeps each
  shift role's standard tasks, optionally grouped by *Task areas* (Bathrooms, Main floor…) with
  notes on how each area is handled. Shift roles gain *Put on event shifts*: turn it off for a
  role such as Cleaning, which then gets no shifts, availability or staffing counts and works its
  list weekly. Ticking tasks, staff proposals and votes follow. Migration: `scheduled` on
  `shift_roles`, `task_areas`, `role_tasks`. No npm build.
- **Staff schedule grid, and Off / Out.** *Grid view* on My shifts (published weeks) and the
  Staff schedule (drafts too) lays the week out like the club's paper schedule: Open and Close
  columns for each night that has them, a row per role, setup, resets and other shifts on
  the right, weekday shifts underneath, and *Print*. My availability asks, for each night, *If
  you're not on a shift this night*: **Off** (I'll be there) or **Out**; the grid lists both.
  Migration: `shift_presences`. No npm build.
- **Shift Roles: a warning before turning a role off.** Switching *Active* off says how many
  shifts the role has on upcoming events and how many have people scheduled, since turning it
  off leaves them there. Once it's off, *Remove unstaffed upcoming shifts* clears the ones
  nobody is on (staffed ones stay). No migration.
- **Staff scheduling: a voucher for going beyond.** On Shifts Worked, a Manager+ can *Grant
  voucher* to anyone who worked beyond the monthly requirement, on their linked member
  record. The amount starts at the shifts beyond × *Voucher per extra shift* (Membership
  Settings) and can be changed, with an optional note. Once per person per month; the page
  shows *Granted $X*, or *No member record linked* when there's nowhere to put it.
  Migration: `shift_rewards`, `membership_settings.staff_extra_shift_voucher_amount`.
- **Staff scheduling gets its own Staff section** in the navigation: My shifts, My
  availability, a new *Staffing* page, Staff schedule, Shifts Worked and Shift Roles.
  *Staffing* (Manager+) lists each schedule week's events with a summary of their shifts
  ("Open: Desk 2, DM 1 · Close: Desk 1") and how many spots are filled; picking one opens its
  shifts below. This replaces the Staffing tab on each event.
- **Staff scheduling: shifts worked and the monthly requirement.** A scheduled shift is marked
  worked when the person signs in from an hour before it starts until it ends (a toast says
  so), or by a Manager+ with *Who worked* on the Staffing page, which also records
  someone who covered. A new *Shifts Worked* page (Manager+) shows each person's shifts
  worked a month against the *Monthly shift requirement* (Membership Settings, default 3):
  short, met, and how many beyond it. Shift roles get *Counts toward the monthly
  requirement* (turn off for Host). Migration: three `shift_assignments` columns,
  `shift_roles.counts_toward_requirement`, `membership_settings.staff_monthly_shift_requirement`.
- **Staff scheduling: Managers enter availability for staff.** For staff who don't use the
  app yet, Manager+ can open *My availability*, pick a *Person* from the roster, and answer
  for them. Every answer and week note records who entered it, and the page shows *Entered
  by …* when it wasn't the person themselves. Migration: `entered_by` on
  `shift_availabilities` and `shift_week_notes`.
- **Staff scheduling: staffing per event.** Each event's *Staffing* tab (Manager+) sets its
  standard shifts, either *Open and Close* (Close starts 30 minutes before Open ends, set by
  *Handover between Open and Close*, and runs to the end) or one shift for the whole night
  (the default on the *One-shift nights* chosen in Membership Settings), with how many people
  each role needs on each. *Setup* and *Extra* shifts (e.g. late cover, 11pm–2am) are added
  with their own times and a label, and shifts read "Desk – Open", "Setup" everywhere. A
  shift role can be *Anyone can work it* (Setup). Changing the numbers keeps whoever is
  scheduled and refuses a change that would drop them. A duplicated or repeated event copies
  the shifts. This replaces the per-event-type shift lists. Migration: `shift_slots.kind` and
  `label`, `shift_roles.open_to_all`, two `membership_settings` columns; drops
  `shift_templates`.
- **Staff scheduling, part 4: My shifts.** Staff read the published schedule on a new *My
  shifts* page (Front of House): one schedule week at a time, every shift with who's on it and
  any open spots, their own marked *You* and listed at the top. A week that isn't published
  yet shows nothing. The publish and change notifications gain *View schedule*, opening that
  week. No migration.
- **Staff scheduling, part 3: the Staff schedule.** Admin+ builds each schedule week on a new
  *Staff schedule* page (Front of House): every shift lists the people who can work its role
  with what they said (Preferred, Available, no answer, No, in that order). A shift takes no
  more people than it needs, and nobody can be on two overlapping shifts. Staff see nothing
  until *Publish week*, which notifies everyone on it with their shifts and locks that week's
  availability; after that, adding or taking someone off a shift notifies them. Migration:
  `shift_assignments` and `schedule_weeks`.
- **Staff scheduling, part 2: My availability.** Anyone with a shift role gets a *My
  availability* page (Front of House): for each shift of their roles in a schedule week,
  *Preferred*, *Available* or *No*, plus a note for the week. Answers can change until the
  shift starts. Needs *Staff scheduling* on. Migration: `shift_availabilities` and
  `shift_week_notes`.
- **Staff scheduling, part 1: shift roles and shifts.** A new *Shift Roles* list (Admin+) for
  the jobs staff are scheduled for (Door, DM, Bar…), separate from login roles, with who can
  work each one, and each event's shifts. A *Staff schedule week starts on* setting
  sets the schedule's week, separate from the club's. Availability and the schedule itself
  follow. Off by default: *Staff scheduling* on Feature Flags. Migration: four new tables and
  two `membership_settings` columns.
- **Refund a visit at the desk.** For someone who leaves straight after checking in, the
  Check-In Desk gets a "Refund visit" button (Door+) for a short time after check-in: 30
  minutes by default (*Desk refund window*, Membership Settings), while the visit's register
  shift is open. Everything paid for the visit is refunded and the shift's expected cash drops
  to match. The visit stays on the member's record, marked departed and can't be marked
  returned; the reason, required, is saved as a behavior note; it's listed under Payment
  corrections as a *Desk refund*; and the Owners are notified. A refunded visit doesn't count
  toward the showrunner's or instructor's pay. Visits paid ahead or with voucher credit, and
  anything past the window, are left to a Manager; a subscription or day pass bought at the
  same check-in isn't refunded. Off by default: *Door can refund a visit soon after check-in*
  on Feature Flags. Migration: two `membership_settings` columns, and
  `payment_corrections.subscription_id` becomes optional.

- **Visits before these records.** A new member field, *Visits before these records*
  (`members.prior_visits`, Manager+ on the member form, an optional last `prior_visits` column
  on the member upload), holds visits a member made before the club started using Portico, e.g.
  from an old spreadsheet. A member with any isn't treated as new: no first visit (so no
  after-close first-visit exception), no "New member — first visit" badge on the roster or
  Active Patrons, and no probation unless a Manager sets a probation start. The count also goes
  toward subscription eligibility, unless Membership Settings sets an eligibility window (these
  visits have no dates). Before, an imported long-standing member with no visit in the
  imported range looked brand new on their next visit, and their probation started that
  night. Migration: adds the column and to the `analyst_members` view.

- **Private room rentals, part 4: checking the group in.** Pick the rental as the event at the
  desk and check people in as usual. The room's included people, or the headcount booked when
  that's more, get in free, first come, first served, with the renter (host) counting as one;
  their visits are recorded as a new *Private rental* coverage. After that each person pays the
  rental's extra-person charge (its event's entry fee), which a subscription doesn't cover and
  the paid-entry correction can't convert. What attendees pay at a rental's door counts as
  **Rental** revenue in the box, Register Shifts and the monthly chart, not Event. A line under
  **Due** shows how many covered spots are used and what the next person pays. With *Private
  rentals can bring guests* on, only the renter registers guests at their rental, and the
  nightly guest limit doesn't apply there (probation still does); off, guests can't be
  registered there and a Guest-category member is turned away ("Private rentals are for members
  only"). Normal admission and capacity still apply. Migration: widens
  `attendance.entry_covered_by` and `instructor_pay_rates.entry_covered_by` (the
  `analyst_attendance` view is recreated unchanged). This completes private rentals.

- **Two voucher balances on one check-in.** With *Apply from a different member's balance*
  picked, the desk now also offers *From [member]'s own balance* when the attendee has credit
  of their own. The attendee's credit is spent first and the other member's covers what's
  left, each capped at its balance and at what's due (entry/pool first, then any subscription
  bought in the same check-in). Picking the other member fills in both amounts, and changing
  the attendee's share re-suggests the other. Before, picking another member replaced the
  attendee's own balance, so a member short of the fee couldn't top it up from a friend's.
  Each balance gets its own ledger row; the reason goes on the other member's. No migration.

- **Private room rentals, part 3b: payment.** On the day of a rental, **Collect payment** on the
  renter's member card takes the booking's total through the desk's register like any desk sale:
  cash only while a box is open, and the method's transaction fee added on top. Rental money is
  its own **Rental** amount wherever takings are split: the desk's box summary, the close-box
  envelope reminder ("Private rentals: $..."), the variance math, a Rental column on Register
  Shifts (hidden by default), and a Rental series on the monthly revenue chart (shown once a club
  uses rentals). A paid booking can't be changed or cancelled by Door; Manager+ gets **Cancel and
  refund**, which needs a reason and gives back everything paid by the method picked (cash out
  of the open box). The Private Rentals list shows a booking as Paid. Migration: adds the
  append-only `private_rental_payments` ledger (refunds are negative rows). It also adds an `analyst_private_rental_payments` view (every column but the
  refund `reason`); an existing `portico_analyst` account needs
  `GRANT SELECT ON <portico>.analyst_private_rental_payments` (`docs/DEPLOYMENT.md` §4a).
- **Private room rentals, part 3a: change and cancel.** A renter's upcoming bookings now list on
  their member card at the desk, and a new Door+ **Private Rentals** page (Front of House) lists
  every booking, upcoming by default, filterable by room. Both offer **Change** (move the date
  or start time, or change the hours or headcount, with the same checks as booking and the
  overlap re-checked, priced at the rates the booking was made at, its event following) and
  **Cancel booking** (frees the room and archives the rental's event so it drops off the desk;
  refused once anyone has checked in to it). Training mode saves neither. No migration.
- **Private room rentals, part 2: booking at the desk.** With *Private room rentals* on, Door+
  gets **Book a private rental** on the Check-In Desk member card. Pick a room, a date (today
  or later), a start time, whole hours within the room's limits and how many people are coming;
  the dialog shows the room cost, extra people and total before you book. Booking is refused for
  a member with "No private rentals" set or whom the admission check would turn away (banned,
  deceased, under the age of majority on that date), and when that room is already booked for
  any part of that time. Each booking keeps the room's prices as they were and adds its own event
  (the renter is its host, so gets in free), which the desk can pick for check-in. The kiosk,
  check-in on sign-in and the desk's default event ignore rental events, so a rental alongside
  the night's event never looks like two events at once. Collecting payment, changing or
  cancelling a booking, and checking the group in come in the next parts. Until then a rental
  event charges everyone but the renter the extra-person fee at check-in. Migration: adds
  `private_rentals`. An existing `portico_analyst` account needs
  `GRANT SELECT ON <portico>.private_rentals` (`docs/DEPLOYMENT.md` §4a).
- **Private room rentals, part 1: rooms.** A new Feature Flag, *Private room rentals* (off by
  default), adds a Manager+ **Rooms** list under Desk & Money. Each room has an hourly rate, how
  many people its price includes, a fee for each extra person (per hour or once), and the
  minimum and maximum hours it can be booked for. Members get a Manager+ **No private rentals**
  flag with a required reason, logged in their status history. A Membership Settings toggle,
  *Private rentals can bring guests* (on by default), decides whether a rental group may include
  non-members. Desk booking comes in the next part. Migration: adds `rooms`,
  `members.rentals_blocked` and `rentals_blocked_reason`, `rentals_blocked` in
  `member_status_changes.status`, and two `membership_settings` columns. An existing
  `portico_analyst` account needs `GRANT SELECT ON <portico>.rooms` to read rooms
  (`docs/DEPLOYMENT.md` §4a).

- **Door-allowed comp reasons.** An Admin can mark a comp reason "Door staff can comp with this
  reason" (e.g. "Brought donation items" for a donation drive). Door staff then get the comp
  checkbox at the desk, offered only those reasons, so a donation night doesn't need a Manager
  at the door. Off for every existing reason; only Admins can turn it on. Migration: adds
  `comp_reasons.door_allowed`.
- **Voucher only if entry was already free.** A comp reason with a voucher can now give it only
  to members whose entry was already covered (subscription, comped category, host). With one
  "Brought donation items" reason, members who would have paid get in free, and members already
  at $0 get the voucher instead. Migration: adds `comp_reasons.voucher_only_if_already_covered`.

### Changed

- **Fewer database queries on the Staff pages.** Shifts Worked no longer recounts the month for
  every row to decide whether to show *Grant voucher* (25 → 5 queries for 20 staff), My tasks
  checks your roles once instead of per shift (29 → 19), My availability asks its permission
  once per request (16 → 9) and the Staff schedule looks up the week's publication once
  (17 → 14). A test keeps Shifts Worked and My tasks from growing per row again.

- Dependencies: Filament 5.11.0 → 5.11.2, Laravel 13.39 → 13.40, Boost 2.10.4, plus their
  Symfony/league patch releases; republished Filament assets under `public/` included.
  `composer.json` now pins `config.platform.php` to 8.4.27, the PHP that CI and the
  recommended install run, so Composer and Dependabot only pick packages that install there
  (endroid/qr-code 6.2 needs PHP 8.5, so it stays on 6.1). Raise the pin when the install's
  PHP is upgraded.
- Dependencies: Filament 5.8.3 → 5.11.0 and Laravel 13.34 → 13.39, plus minor dev-tool bumps
  (Dependabot). The republished Filament assets under `public/` are included. Nothing changes
  for staff. Filament now delivers toasts through a per-session mailbox instead of reading them
  on page load, so the tests that read a toast's text now use a shared `sentNotifications()`
  helper (`tests/Pest.php`). Deploy as usual; `composer install` runs `filament:upgrade`.
- **A comp no longer rewrites an entry that was already free.** Comping a subscriber whose credit
  already covers the fee (or a comped-category member, or the host) now keeps the visit's real
  coverage and only records the reason. Before, the visit turned into a comp, which dropped it from
  the showrunner's headcount and counted the full fee as comp cost. Partly covered entries are
  comped as before.

### Fixed

- **The Guest flag shows only on a guest's first night.** The desk's checked-in roster and Active Patrons used to mark someone as a guest (with their sponsor) on every visit until their follow-up moved them out of the Guest category. Now the flag is only for the night they first come, like New member.
- **Signing in only checks staff in during the event.** With staff sign-in check-in on, it used to check a linked login in to any event dated today, so signing in that afternoon for a 9 PM event did it. Now it needs the event's own start-to-end window, give or take the event window buffer; an event with no start or end time is never auto-checked.
- **My tasks: Propose a task opens its dialog.** The page only shows its table on History, and Filament leaves a table page's dialogs to the table, so on the tasks view the button did nothing.
- **My shifts: every row lines up.** A day's shifts now have the same four columns whether or not a row has a "spots open" or "You" badge.
- **Staffing: readable times.** Start and end times show as "Fri Nov 13, 9:00 PM" instead of "2026-11-13 21:00:00", on Staffing and an event's shift list.
- **Issue reports: the snapshot's first line is no longer indented.** Copying it still gives the plain JSON.
- **Active Patrons: Sort by names the default.** It shows "Arrival time, Descending" instead of "-"; a sort chosen this session is still kept.
- **Editing a user no longer asks "Leave site?" with nothing changed.** The password box started as empty on the server and "" in the browser; it now starts as "", and Chrome no longer offers the signed-in Admin's own password there.
- **Instructor payouts stop showing once the event has ended.** The desk's "payout so far"
  line and *Pay instructor* stayed up until midnight, so a class over at 9pm was still on
  offer at 11. They now go once the event's end time passes. A Manager can still use
  *Correct instructor payout* on a payout already made for the rest of the day. An event with
  no end time keeps showing all day, as before.

- **Spending another member's voucher credit at the desk.** Picking a different member under
  "Apply from a different member's balance" now fills in the amount from that member's balance,
  as it already did in tests. In the browser it kept the attendee's own (often $0) amount, so
  the Due line didn't drop and Check in still asked for a payment method. No migration.
- **No arriving at a prepay event before it starts.** The desk shows a door-prepay event ahead
  of its date so prepayments can be taken, but "Mark arrived" (on the member card and in the
  Prepaid, awaiting arrival table) also worked then, putting the member in the event's
  headcount early. It is now disabled, with the reason in its label, until the event is
  running: the same rule a walk-in check-in already follows. No migration.
- **Removing a visit updates the Event page's payout figures.** After a visit was removed
  from an event's Attendance, Prepay List or Comp List tab, the Showrunner payout, Instructor
  payout and comp cost panels below kept counting it until the page was reloaded. They now
  redraw straight away. No migration.
- **"In the building" counts only people who have arrived.** On the Dashboard and Active
  Patrons, prepays still on their way were counted as in the building, so a night with 147
  prepays read "147/200 in the building" before anyone walked in. While prepays are
  outstanding the line now reads, for example, "0 in the building · 147 prepaid not yet
  arrived · 147/200 spots taken". The capacity cap is unchanged: a prepay still holds its spot,
  so walk-ins stop at the same number as before. No migration.

### Documentation

- **`docs/ADOPTING.md`: running Portico as your club's own system.** Why to use a private
  repository rather than a GitHub fork, what belongs to your club and what stays shared, the
  `.env` keys that make it yours, taking each release with a merge commit, GitHub settings, and
  offering changes back. Linked from the README and `DEPLOYMENT.md`.

## [1.0.0] — 2026-10-29

**The first stable release.** From here on Portico follows semantic versioning: see
`CONTRIBUTING.md` "Versioning & releases" for what counts as breaking.

**Upgrading from 0.4.0:** first upgrade PHP to **8.4.27 or later** (see Security) and re-copy
`scripts/apache/portico.conf` (or rerun `setup-apache.ps1`). Then run `npm run build` (new logos
and desk views) and `php artisan migrate` (10 new migrations), then `php artisan storage:link`
for the club logo. Run `composer install --no-dev` too (security updates to Livewire,
PhpSpreadsheet and symfony/mime; no new packages). `scripts/deploy.ps1` does all of this; don't
pass `-SkipNpm` or `-SkipMigrate`. New settings and flags default to the old behavior, except:
the desk now puts Event back to tonight's event for each new member
(`reset_desk_event_on_member_change`, on by default), a subscriber with nothing due checks in on
one click, and the under-21 bar's wording changed (see Changed). Posting issue reports to GitHub
needs two new, optional `.env` keys (`.env.example`).

### Added

- **Post an issue report to GitHub.** Each new desk report rings the bell for every active
  Manager+. With `ISSUE_REPORTS_GITHUB_REPO` and `ISSUE_REPORTS_GITHUB_TOKEN` set in `.env`, a
  Manager opening a report gets **Post to GitHub**: they check the title and note (sent as
  written, so take out any name) and it opens an issue with the snapshot, linked from the
  report. Never automatic. Needs `php artisan migrate`; the box needs internet to post.
- **Report a problem from the desk** (Feature Flags, off by default). A "Report a problem"
  button on the Check-In Desk saves what the desk is showing (the event, the choices made, the
  admission decision, the price, capacity, settings and the member's situation) with names,
  contact details, date of birth, notes and ban/watchlist reasons left out. The member is a
  keyed code that only an Owner can match back on that installation. Manager+ reads and copies
  them under Records > Issue reports. Needs `php artisan migrate`.
- **Check in staff when they sign in** (Feature Flags, off by default). Signing in with a login
  linked to a member checks that member in to tonight's event when they owe nothing: a
  subscription, a comped category, the host or a free event. Recorded as that login, with no
  payment method. Money due, two events at once, check-in closed or full, a prepay not yet
  marked arrived, or a watchlist or ID check tells them to go to the desk (a notice and the
  bell, never the reason) and notifies the Door staff signed in. Needs `php artisan migrate`.
- **Link your own member record from My account.** A login with no linked member can type
  its member username, pick it and Save. Members already linked to another login are not
  offered, and neither is any event's showrunner, so a self-link can never open Showrunner
  comp requests. Once linked, the field is read-only; only an Admin changes it (Users).
  No migration. Every other active Manager, Admin and Owner gets a bell notification
  naming the login and the member, with a link to the member.
- **House Policy wording for the desk's status bar.** A new House Policy section on
  Membership Settings lets a club set its own headline and "what to do" line for four
  situations: banned, on the watchlist, under the age of majority and under the no-alcohol
  age. `:age` and `:label` fill in the configured age and the watchlist's notify label. Blank
  keeps the shipped wording, so nothing changes on upgrade. Wording only: who gets in is
  still `AdmissionPolicy`'s decision. Admin and Owner can change it; Managers see it
  read-only. Needs `php artisan migrate`.
- **Cash for an electronic payment.** The desk's Cash box can record someone paying by Venmo
  (or another non-cash method) and getting the same amount in cash, e.g. for change. The cash
  comes off the box's expected count; the electronic money is listed apart from the night's
  takings on the box summary, the close message and the Register Shifts variance math, and is
  not revenue. A method with a transaction fee adds it to what they send. Door+ records one; a
  Manager+ undoes a mistake with a negative amount and a reason, ticking "Reverse the fee too"
  to take back a duplicate's fee as well. Append-only `cash_exchanges`
  ledger, shown on each register shift. Behind the `cash_exchanges_enabled` flag, off by
  default. Needs `php artisan migrate`.
- **Portico logo.** Browser tabs now show the Portico wheel (`public/favicon.ico` was an empty
  file), and iPhones and iPads use it as the home-screen icon (`public/apple-touch-icon.png`).
  The panel and login footer show a small Portico logo linking to the source code, with a white
  version in dark mode, and the README opens with it. The club's own name in the panel header is
  unchanged. Needs `npm run build`.
- **Organization logo.** An Owner can upload the club's logo (PNG, JPG or WebP, up to 1 MB) on
  Membership Settings, next to the displayed name. It replaces the name in the panel header and
  on the login page, and the Portico wheel on the kiosk screen; replacing it deletes the old
  file. Empty by default, so nothing changes until one is uploaded. Needs `php artisan migrate`
  and `storage:link` (the deploy script runs both).
- **Vector Portico logo.** The Portico logo and wheel now ship as SVG files
  (`public/images/portico-*.svg`), so the footer, kiosk and README logos stay sharp at any size.
  Browsers that support it get an SVG favicon (`public/favicon.svg`), and `favicon.ico` and the
  home-screen icon were redrawn from the new artwork.

### Changed

- **A subscriber with nothing due checks in on one click.** When a Regular subscription
  covers entry and the Due total is $0, the desk's Check in button records the visit at once
  (arrival time now, no payment method, no notes) instead of opening the dialog. Anything
  still owed, any other $0 visit, or a watchlist acknowledgement still opens it.
- **The desk's under-21 bar says "Under 21 — mark hand, no alcohol", once.** It used to read
  "Check ID — under 21, no alcohol, mark hand", with the same words listed again underneath.
  ID is checked once, when the date of birth goes in; after that the bar's job is the hand
  mark. The flag is still listed under any other headline (a watchlist warning, say). Before an
  event is picked, an under-21 member now gets this amber bar instead of a green "No flags
  yet", and a member under the age of majority gets the red "Do not admit". The Membership
  Settings field is now labelled "No-alcohol / mark-hand age".
- **Buy Day Pass starts on the desk's event.** The day pass form's Event now starts on the
  event picked on the Check-In Desk, when a pass can be sold for it, instead of blank. It can
  still be changed to another night. No migration.
- **Payment method icons on the desk.** The Check-In Desk's Checked in tonight list shows an
  icon beside what each person paid, for the method they used (banknotes for Cash, a phone for
  Venmo, a gift for Comp and so on), named for screen readers and on hover. Each method's icon
  is picked from a short list on Payment Methods; the migration gives the shipped methods a
  starting one. Needs `php artisan migrate`; no npm build.
- **The desk asks for the event again for each member.** Picking a different member on the
  Check-In Desk puts Event back to what a fresh page shows: tonight's event, or blank when
  several events overlap. If the member is already on exactly one of tonight's events
  (prepaid, comp list or checked in), that one is picked for them. A pick made for one person,
  one of two overlapping events or a later event for a prepayment, no longer carries over to
  the next. The Check in button and its toast now name the event ("Check in to Social").
  Behind the new `reset_desk_event_on_member_change` flag, on by default. Needs
  `php artisan migrate`.
- **No reason needed to spend your own voucher balance.** At the desk (check-in and the
  subscription sale), the Reason box now appears only when the credit comes from another
  member's balance. A member spending their own gets "Redeemed at the desk" on the ledger.
- **The kiosk screen shows the Portico wheel** above the club name and "Self check-in". It is
  decorative (empty `alt`), so screen readers skip it. No build or migration needed.
- **Membership Settings is grouped into sections** — Organization, Admission & membership,
  Guests, Watchlist, Events & check-in, Check-In Desk, Members list & Active Patrons, Kiosk and
  Updates & deploy — instead of one long list. The last two start collapsed. Same fields, same
  permissions, one Save button; `docs/CONFIGURING.md` follows the same order.
- **`CONFIGURING.md` covers every setting again.** It now lists the three kiosk flags, the two
  cash-hold/envelope flags, and the Membership Settings added since v0.3.0: guest follow-up
  category, check-in close times and the first-visit exception, the six kiosk timings and
  limits, watchlist probation, the desk display name and staff roles on Active Patrons. Docs
  only.

### Fixed

- **A member the door would turn away can't be put on the Prepay or Comp List.** Adding a
  banned member (with no ban exception for that event), a deceased member, or one under the
  age of majority on the event's date is now refused with the same reason the desk shows.
  Before, they took a capacity slot (and, on the Prepay List, a payment) and were only
  stopped when marked arrived. A bulk prepay upload skips and logs them. No migration.

### Security

- **Livewire, PhpSpreadsheet and symfony/mime updated for security fixes** (lock file only:
  Livewire 4.4.3 → 4.4.8, PhpSpreadsheet 5.9.0 → 5.10.0, symfony/mime 8.1.7 → 8.1.10).
  PhpSpreadsheet reads the spreadsheets staff upload (prepay and voucher bulk uploads), and
  its fixes close XXE and runaway-memory holes in that reader (CVE-2026-108357, -108358,
  -108359) and an SSRF bypass (CVE-2026-108360). symfony/mime fixes email header injection
  (CVE-2026-45070). The Livewire fix is for `#[Authorize]`/`#[Json]`, which Portico doesn't
  use. Run `composer install --no-dev`; no migration or build.
- **PHP 8.4.27 is now the minimum for production.** Earlier PHP 8.4 builds are open to
  unauthenticated remote code execution in PHP itself (CVE-2026-109618 and CVE-2026-109619,
  "php2shell"), whatever the app code does. Upgrade PHP on the server and restart Apache. The
  shipped Apache configs now also turn off `session.upload_progress`, which Laravel never uses.
  Re-copy `scripts/apache/portico.conf` (or rerun `setup-apache.ps1`) to pick it up.

## [0.4.0] — 2026-10-19

**Upgrading from 0.3.0:** run `composer install` (new package `endroid/qr-code`), `npm install &&
npm run build` (new front-end package `jsqr`; the panel theme and the kiosk screen changed), and
`php artisan migrate` (36 new migrations; the app's database user now needs `CREATE VIEW`, which
`GRANT ALL` includes). `scripts/deploy.ps1` does all three; don't pass `-SkipNpm` or
`-SkipMigrate`. New settings default to the old behavior, except where an entry below says
otherwise: day passes are sold only for tonight's events, "Other" is no longer offered at the
desk, probation starts on the first entry, and marking a guest's follow-up sent moves them to
Irregular. If your club set its own showrunner commission tiers, re-check them (see Changed).
Kiosk check-in stays off until turned on at Feature Flags; the tablet needs HTTPS for its camera,
and emailing kiosk codes needs real mail (see `docs/DEPLOYMENT.md`).

### Added

- **Reporting views for the limited read-only account.** Six `analyst_*` views (`members`,
  `attendance`, `member_status_changes`, `comp_requests`, `users`, `membership_settings`) hold
  only the columns that account may see, so an analyst can `SELECT *` from them; the old
  column-level grants refused `SELECT *` on those tables. `DEPLOYMENT.md` §4a now grants the
  views instead. **Migration:** creates the views; the app's database user needs `CREATE VIEW`
  (included in `GRANT ALL`). An existing limited account keeps working; recreate it with the
  new script to switch.

- **Kiosk timings and the kiosk-code email batch are club settings, each defaulting to what
  Portico already did.** **Migration:** five `membership_settings` columns. **Needs `npm run
  build`** (the kiosk script reads its times from the page now).
  - **Kiosk screen times** (Membership Settings): how long the tablet shows "checked in" /
    "already checked in" (`kiosk_result_seconds`, 4), any other result (`kiosk_problem_result_seconds`,
    7), and how long it ignores the same code held up again (`kiosk_same_code_cooldown_seconds`, 8).
  - **Kiosk scans allowed per minute** (`kiosk_requests_per_minute`, 30): the kiosk rate limit, per
    tablet and endpoint. It can be raised for a busy door, never lowered below 30, so the
    show-code poll always fits.
  - **Kiosk codes emailed per click** (`kiosk_code_email_batch_size`, 50): the batch "Email kiosk
    codes" sends; lower it if a slow mail server times the page out. `KioskCodeMailer::BATCH_SIZE`
    is replaced by `KioskCodeMailer::batchSize()`.

- **Three more club settings, each defaulting to what Portico already did.** **Migration:** four
  `membership_settings` columns.
  - **Subscription cash in its own envelope** (Feature Flags, on). Off, the close-box envelope
    reminder puts subscription cash in the night's envelope, listed as its own amount.
  - **Move a guest on when their follow-up is sent**, and **Category after follow-up**
    (Membership Settings: on, Irregular). A club can send welcomed guests to another category, or
    leave them as Guests. **Mark follow-up not sent** moves back to Guest anyone still in that
    category. A deleted category falls back to Irregular.
  - **Kiosk "Show on kiosk" time** (Membership Settings, 60 seconds; 10–300). How long the tablet
    shows a member's code.
- **Three club-policy settings, each defaulting to what Portico already did.** Upgrading changes
  nothing until a club flips one. **Migration:** three `membership_settings` columns.
  - **Kiosk admits subscribers only** (Feature Flags, on). Off, the kiosk also lets in anyone else
    who owes nothing tonight, such as a comped category or the event's host. Anyone with money to
    pay, or anything for staff, still goes to the desk.
  - **Let a first visit check in after close** (Membership Settings, on). Off, an event's check-in
    close applies to everyone at the desk, first visits included.
  - **Hold desk prepay cash for its event** (Feature Flags, on). Off, cash the desk takes for a
    later event stays in tonight's box and counts toward tonight's close-out. Cash already held
    stays held, and Prepay List cash is always held.

- **Close Box offers the drop.** When no drop has been recorded yet and cash came in, Close Box
  shows what the envelopes should hold (the envelope reminder's breakdown when that flag is on,
  otherwise the total) and a **Record a drop for the envelopes before closing** checkbox, off by
  default. Ticking it shows the drop amount, pre-filled with that total; closing then records the
  drop first ("Envelopes at close"), so the final count is just what stays in the box. Never offered
  once a drop exists, and re-checked at submit.
- **No payment method on a $0 check-in.** The desk's Check in modal stops asking for a payment
  method when nothing is due, and `CheckInService` records none for a $0 visit, so a stale or
  forged pick can't read as cash taken or spend a one-time method (the kiosk's own code is kept).

- **Colorblind-friendly colors (per user).** A new **Colorblind-friendly colors** switch on My
  account swaps the panel's green/red/amber/blue for the colorblind-safe Okabe-Ito palette, for
  that user only: good is blue, bad is vermillion (orange-red), warnings orange, and info reddish
  purple. Everything colored follows, including the Check-In Desk's status line and the roster
  icons. Saving reloads the page so the change shows straight away. It works alongside the earlier
  pass that gave every color an icon or words. New column `users.colorblind_palette` (run `migrate`);
  no `npm run build`.
- **Nothing relies on color alone (colorblind pass).** Everywhere a color carried meaning on its
  own, it now comes with a shape or words too. The Check-In Desk's status line starts with an
  icon for its verdict (check, warning triangle, no-entry sign). Register variance shows an
  up/down/check icon on Register Shifts, and the dashboard total says "Balanced", "Over" or
  "Short". The Technical page's scheduled-job cards say "Running normally" or "Overdue", each with
  an icon. A due watchlist review gets a warning icon and "Review due" on hover in the Members list,
  and a **Due** badge on the Owner's "Review watchlist" button. Signed amounts on Payment
  corrections and Vouchers get up/down icons. No migration, no `npm run build`.
- **Watchlist icons on the checked-in roster and Active Patrons.** The Check-In Desk's checked-in
  roster marks a watchlisted member with an amber eye icon, and a member on watchlist probation
  (recently taken off the watchlist) with a grey eye-slash, both listed in the roster's icon key.
  Active Patrons, which already badged **Watchlist**, adds a grey **Recently off watchlist** badge
  with the same eye-slash. Each icon has its own shape, so none relies on color alone. Only the
  status shows, never the reason (still Manager+). No migration; the roster's new icon color needs
  `npm run build`.
- **Active Patrons: New subscription badge and guest sponsor.** A patron who paid for an entry
  subscription with tonight's visit gets a green **New subscription** badge with the same ticket
  icon as the desk's checked-in roster, and hovering a guest's badges shows who they're a guest
  of, as on the roster. Both screens now share one rule for the subscription icon
  (`Attendance::isSubscriptionPurchaseVisit()`). No migration.
- **Events: check-in close time.** Each event has a "Check-in closes at" time; after it the Check-In
  Desk hides "Check in" (saying when it closed), the kiosk shows "closed", and a check-in already
  on screen is refused when submitted. People already on the Prepay or Comp List can still be
  marked arrived, and prepays for later events are unaffected. Someone on their first visit (never
  marked arrived anywhere, e.g. a Prospective finishing paperwork) can still be checked in at the
  desk, which says why; the kiosk stays closed for everyone. Left blank, it defaults to an hour
  before the end for an event that runs past midnight and 30 minutes before otherwise; both are
  editable on Membership Settings, and the event form refills it when the end time changes.
  Events not yet over get the default when you migrate. New columns `events.checkin_closes_at`,
  `membership_settings.checkin_close_minutes_overnight` and `checkin_close_minutes_same_day`
  (run `migrate`).
- **Kiosk: show a member's code on the kiosk.** "Show codes on the kiosk" on Feature Flags (off by
  default, needs Kiosk check-in) adds a "Show on kiosk" button next to "Kiosk QR code" at the
  Check-In Desk (Door and up) and on the member's page. The kiosk tablet then shows that member's
  code for 60 seconds so they can photograph it with their phone, for a desk whose screen faces
  staff. It's sent only from the desk, never asked for at the tablet, and only while an event is
  running (when the kiosk is scanning); it's shown once, and a code replaced in the meantime never
  appears. Training mode sends nothing. The tablet collects it from a new `POST /kiosk/show-code`
  behind the same device cookie as a scan, and the kiosk rate limit now counts each endpoint
  separately so this never uses up the scans' budget. New column
  `membership_settings.kiosk_show_code_enabled` (run `migrate`); the kiosk screen changed, so the
  update needs `npm run build`.

- **Events: workday vouchers.** Give an event a workday voucher amount and a minimum number of
  hours, and everyone who stays at least that long (check-in time to recorded departure) gets
  that voucher automatically once the event ends, from the same scheduled
  `vouchers:grant-comp-rewards` task that grants comp rewards. Record each worker's departure on
  Active Patrons; someone with no departure gets nothing until a Manager fills in the new
  **Departed at** field on the event's Attendance tab. A visit earns one reward at most: a
  comped worker whose comp reason grants a voucher gets that one only. Duplicating an event
  carries both fields. **Migration:** adds `events.workday_voucher_amount` and
  `events.workday_min_hours` (nullable; existing events are unchanged).

- **Events: a Staff entry fee.** Leave it blank and comped categories (Owner, Manager, Emeritus,
  Staff) get in free as before. Set it and they pay that amount for entry at that event instead
  (never more than the entry fee); Pool and other add-ons stay comped. Duplicating an event
  carries it over. These entries are still recorded as comp, so they don't count toward the
  showrunner's commission headcount and instructor pay treats them as comp, same as before.
  **Migration:** adds `events.comped_entry_fee` (nullable; existing events are unchanged).

- **Showrunner Payouts: a Payout filter.** "Commission only" leaves out nights that fell in the
  flat voucher tier; "Voucher only" shows just those. The total follows the filter.

- **Showrunner Payouts** report (Records, Manager+, behind `showrunner_payouts_enabled`): every
  past event's commission with its headcount and how the amount adds up, plus a total for the
  filtered events. It opens on events that had a showrunner; **All events** shows what every
  night would have paid, which helps re-check imported history. A date range filter narrows it.
- `docs/DATA_DICTIONARY.md`: what every table and column means for someone querying the data,
  the traps to avoid (what `amount_paid` includes, ledgers, computed statuses, datetime
  "dates"), the derived rules as SQL, common report queries, and which columns are personal
  data. `docs/DEPLOYMENT.md` §4a covers read-only database accounts: a full one, and a limited
  one that can't see personal data.
- **Duplicate** on the Events list now carries the start and end times over: pick the new date
  and both move onto it, keeping the event's length, so an event that runs past midnight still
  ends the next day. Moving an event's date on the edit form does the same. A new **Repeat**
  choice in the same window creates a run of copies at once: weekly, every 2 weeks, or monthly on
  the same weekday (the 2nd Friday stays the 2nd Friday; a 5th weekday a month lacks becomes that
  month's last one), up to 26 events. A date that already has the same event (same name and type)
  is skipped and listed in the confirmation.
- The Check-In Desk's cash box summary now lists the money taken electronically (Venmo, PayPal,
  card, ...) per payment method, since the Event / Subscription / Other figures above it count
  every method but only the cash is in the box. **Close Box** lists the same totals, even when the
  envelope reminder is off or no cash came in, so the night can be checked against each payment
  app's own record.
- The Check-In Desk's "Checked in tonight" list now names each person the way the member picker
  does (the club's member search fields, such as username), so it matches what staff searched
  by. Hover over a name to see the desk display name (preferred name by default); on a phone it
  shows as a second line instead.
- The "Checked in tonight" list marks anyone who paid for a subscription with that visit (bought
  with the check-in, or by a later **Convert entry to subscription**) with a ticket icon labelled
  "Bought a subscription". A $0 subscription, such as the Manager perk, isn't marked.
- The "Checked in tonight" list also marks a guest (a person icon; hover for "Guest of" and the
  sponsor's name) and a new member: an Irregular on their first visit, which is the night a
  Prospective is promoted (a sparkles icon). **Active Patrons** shows the same two as **Guest** and
  **New member** badges, and its **Watchlist** and **Overnight** badges now carry icons too.
- A key above the "Checked in tonight" list says what each of its icons means (Guest, New
  member, Bought a subscription). It shows once someone is checked in.
- Voucher credit can now pay for a subscription bought at the Check-In Desk. Picking a Regular
  Subscription at check-in used to make the entry $0 and hide **Apply voucher credit**, because
  credit only paid toward entry and pool. Now it stays visible while anything is owed: credit goes
  to entry and pool first, then to the subscription (month by month for a bundle). Ticking it
  re-suggests an amount that includes the subscription. **Buy Subscription (no check-in)** has the
  same voucher fields. The register and revenue reports count only the money actually taken; a
  subscription the credit covers entirely is recorded under the Voucher payment method. Needs
  `php artisan migrate` (adds `subscriptions.voucher_coverage` and `vouchers.subscription_id`).
- **Save & promote to Irregular**, **Record new paperwork** and **Register a guest** on the
  Check-In Desk now have the **OK to email (bulk list)** toggle next to the email, so consent is
  captured at sign-up instead of needing a Manager to edit the member afterwards. Record new
  paperwork shows the member's current setting.
- Prepaid cash is now kept apart from the night it was taken until the event itself. Cash taken
  at the Check-In Desk for a future door-prepay event still counts as received on that shift,
  but comes off the box's expected close: the desk is told to put it in the event's prepay
  envelope, and the close-out envelope reminder lists one envelope per event, apart from the
  night's own. The box summary and the Register shifts list show it as **Prepaid**, separate
  from **Event**. Cash taken on an event's Prepay List counts toward the same held total. The
  Prepay List tab shows how much prepaid cash is held for the event, and on the night the
  desk's box summary shows what's held for tonight. Refunding a held prepay points at that
  cash, not a drawer. New `attendance.prepaid_ahead` and `visit_removals.prepaid_ahead`
  columns. Prepays recorded before this update stay in the box they were taken on.

- **Pay the instructor from the Check-In Desk.** For tonight's events whose type has Instructor
  Pay Rates, the desk now shows Door and up the running payout ("Sunrise Yoga instructor payout
  so far: $40.00 (5 people)") with its per-coverage breakdown. It updates as people check in.
  **Pay instructor** in the Cash box records the cash handed over. The amount starts at the
  calculated total but can be changed (e.g. rounding), and the calculated figure is kept beside
  it. Each event's instructor can be paid once; after that the desk shows who paid what and when.
  The payout comes off the box's expected cash, so the drawer still balances at close. The box
  summary and close-box envelope note show the amount paid out. A Manager can fix a wrong payout
  with **Correct instructor payout**: a further amount (negative if the instructor handed money
  back) with a required reason. With a correction on file, the desk and the event page also show
  the **net paid**. A payout corrected back to $0 shows as "reversed — not paid", the running
  payout reappears, and **Pay instructor** opens up again. The event page's Instructor payout box
  now shows what was paid at the desk. Paying needs an open box, and is off along with `instructor_payouts_enabled`.
  **Upgrading:** run `php artisan migrate` (1 new migration) and `npm run build`.
- **Check voucher file** on Vouchers (Admins and up): runs a voucher spreadsheet through the bulk
  upload's own rules without issuing anything, then downloads a results file. Every row is
  listed with the member it matched and either "OK" or the problem that would make the upload
  skip it: no such member, a bad amount, a blank reason, a voucher already on file, or a repeat of
  an earlier row in the same file. Fix the file, check again, then upload.
- Staff can turn club email off: **Email me club communications** on My account (Admins can
  set it on a user's form too). It's on by default, so nothing changes until someone turns it
  off. Off means no event-ended summary email, or any later staff email; the in-app notification
  (the bell) still arrives. Members' own "OK to email" setting is separate and unchanged.
  **Upgrading:** run `php artisan migrate` (1 new migration).
- **My account**, in the user menu (top right) for every role. Sign-in emails are often made-up
  names nobody reads, so you can now enter a **preferred email for communication**. The
  event-ended summary (today the only email staff get) goes there instead, and so will any staff
  email added later. Leave it blank to keep using the sign-in email. Changing it asks for your
  current password. Admins can set it on a user's form too. The sign-in email itself still changes
  only on the Users screen. **Change password** is now in the user menu too, so anyone can
  change their password whenever they like, not just when an Admin flags them.
  **Upgrading:** run `php artisan migrate` (1 new migration).
- Kiosk check-in, part 4: email members their kiosk QR code, so they don't have to come to the
  desk for it. "Email kiosk QR code" sits next to "Kiosk QR code" at the Check-In Desk (Door and
  up) and on the member's page; training mode sends nothing. "Email kiosk codes to subscribers"
  on Subscriptions (Managers and up) emails this month's subscribers who have an email address,
  are opted in to club email and haven't been sent their code yet. It sends 50 per click; click
  again for the next batch, and nobody gets it twice. Replacing a member's code makes them due
  again. The code is an image inside the email, not a link, so it works offline at the door.
  Until the server has real email (`MAIL_MAILER=log`), a single send only reaches the log and
  isn't counted, and the bulk send refuses to run. `docs/DEPLOYMENT.md` §5 now covers sending
  through a club Gmail account with an App Password. **Upgrading:** run `php artisan migrate`
  (1 new migration).
- Kiosk check-in, part 3: the kiosk screen at `/kiosk`, for a tablet by the door. It uses the
  tablet's camera to read a member's kiosk QR code, then shows "Welcome", "Already checked in"
  or "Please see the front desk" for a few seconds before scanning again. With no event running
  it says so, asks for no camera, and checks again every minute. An Admin links the tablet with
  the new **Set up a kiosk tablet** button on Feature Flags: it shows a link, also as a QR
  code, that is opened once on the tablet. The server checks the key and keeps it on the tablet
  as a cookie that page scripts can't read, and the key leaves the address bar. Setting up
  again issues a new key, and the old tablet stops working. Turning
  kiosk check-in on adds a bell reminder to do this. The page needs HTTPS (browsers allow the
  camera only there) and a front-end build; see "A kiosk tablet" in `docs/DEPLOYMENT.md`. New
  front-end package: `jsqr`. **Upgrading:** run `npm install && npm run build`, which
  `deploy.ps1` does unless `-SkipNpm` is passed.
- Kiosk check-in, part 2: the endpoint the kiosk tablet scans codes into (`POST /kiosk/scan`), so
  nothing changes until part 3's kiosk screen exists. A scan checks the member in only when
  everything is clear: exactly one event running, not already checked in, an admission decision
  with no warning or flag, room in the building, an active subscription for this month, and
  nothing to pay. The visit is recorded at $0 by the system user with a new **Kiosk** payment
  method, which is inactive so no picker offers it. Anyone else is told to see the front desk.
  When staff need to act (watchlist, ban, missing sign-up or paperwork, under the alcohol-flag
  age, building full), every active Door and up gets a bell notification naming the member; it
  never includes a watchlist or ban reason. The endpoint answers only with kiosk check-in on and
  the tablet's device secret (a cookie set when part 3 links the tablet), and is rate limited.
  **Upgrading:** run `php artisan migrate` (1 new migration).
- "Kiosk check-in" on Feature Flags (off by default), the first part of self check-in at a kiosk
  for subscribers. When on, the Check-In Desk (Door and up) and each member's page show a "Kiosk
  QR code" button. It opens the member's code with a link to a printable card, and a photo of
  the screen works too. The code is created the first time it's opened and reused after that, so
  a printed card keeps working. Managers and up can "Replace kiosk code" on the member's page
  when a card is lost, and the old one stops working straight away. The code only identifies
  the member: the kiosk itself (coming next) will re-check admission, subscription and capacity
  on every scan. Training mode shows an existing code but never creates one. **Upgrading:** run
  `composer install` (one new package, `endroid/qr-code`, which draws the codes using the
  already-required `gd` extension) and `php artisan migrate` (1 new migration).
- "Bulk upload users" and "Download user template" on Users (Admin+). Each row gives a name, email,
  role and optional linked member; rows follow the Users form's rules (unique email, only roles you
  may grant, a member not already linked) and bad rows are skipped and logged. Every new account
  gets a random temporary password, downloaded once as a CSV straight after the upload (never
  saved on the server), and must choose its own at first sign-in. An email that already has an account is skipped, so
  re-uploading a file never creates anyone twice.
- "Selectable at the Check-In Desk" on each payment method. The desk's payment pickers (check-in,
  subscription sale, day pass) offer only methods with it on. It's **off for "Other"** after
  upgrading, since picking Other at check-in still records the full entry as paid. "Record other
  payment" and the Manager edit forms still list every active method.
- "Door can rename usernames" on Feature Flags (off by default). When on, Door staff get a
  "Rename username" button for the selected member on the Check-In Desk. It uses the same
  duplicate check and audit log as the Manager rename on the member's page, updates the Member
  box to the new name straight away, and saves nothing in training mode. Each Door rename sends
  every active Manager, Admin and Owner a bell notification with the old and new username and who
  made the change.
- "Cash envelope reminder on closing the box" on Feature Flags (off by default). When a box closes
  with cash collected, the confirmation stays on screen and tells staff to seal the cash in an
  envelope labelled with its Entry / Subscription / Other split and the event(s) it covers (or the
  close date if there were no visits). Only cash payment methods count, and the split always adds
  up to the cash received. It's a reminder only; nothing extra is saved.
- Watchlist review dates. Manager+ can give a watchlist entry an optional review date (blank =
  stays on indefinitely); the Members nav badge counts entries whose date has arrived, with a
  matching table filter. An Owner resolves a review from the member's edit page: remove (optionally
  starting watchlist probation), extend to a new date, or keep on indefinitely. Each decision is
  kept in an append-only `watchlist_reviews` log.
- Watchlist probation, set on Membership Settings. By default it's the same as new-member
  probation (same length, same guest rule); a club can pick Custom (its own length and guest rule)
  or Off. A member on it shows "Recently off watchlist" at the Check-In Desk and on Active Patrons;
  it never changes the admit decision.
- Same-night "Convert entry to subscription" at the Check-In Desk (Manager+), for a
  subscription-eligible member who paid a door entry and then wants to subscribe. It records the
  subscription and re-prices the visit's entry with the subscription credit, on the visit's own
  register shift and payment method, and shows what to collect or refund. Every conversion needs a
  reason and is kept in an append-only `payment_corrections` log (Records → Payment corrections,
  and on the member's page). Active Owners are notified.
- Audited removal of a paid visit. "Remove" on an attendance tab takes a $0 visit off quietly, as
  before; a paid one needs a reason, is kept in an append-only `visit_removals` log (Records →
  Visit removals), and notifies active Owners. A Manager can do it while the visit's register shift
  is open (the refund comes out of that drawer); once it has closed, only an Owner can, and the
  closed shift's expected cash and variance don't change.

- **Change preferred name** at the Check-In Desk, next to **Rename username**: opens pre-filled
  with the member's preferred name; blank clears it. Managers and up always get it; Door only
  with **Door can change preferred names** on Feature Flags (off by default). Not logged, the
  same as editing it on the member's page; training mode saves nothing. **Migration:** adds
  `membership_settings.door_preferred_name_change_enabled`.
- **Active Patrons: Depart (already counted).** For someone already counted out by an anonymous
  departure on the Dashboard, this takes them off the list without lowering the count a second
  time (it records a +1 occupancy adjustment naming the member). It shows only while that night
  has an anonymous departure not yet matched to a person.
- **Register Shifts: the math behind a variance.** Clicking a shift's **Variance** opens the
  figures it came from: opening count, event / subscription / other cash, drops, instructor
  payouts, expected, counted and the difference, plus what was taken on the shift but isn't in the
  box (held prepay cash, electronic payments). An open shift shows the expected-so-far.
- **Showrunner Payouts: Export (CSV)** of everything the current filters and sort match, across
  all pages, with the same figures as the table. Amounts are plain numbers for a spreadsheet.
- **Bulk upload vouchers** and **Download voucher template** on Vouchers (Admin+), like the other
  bulk uploads: each row names a member (number or username), an amount and a reason; bad rows are
  skipped and listed. A row matching a voucher already on file is skipped, so re-uploading a file
  never credits anyone twice.
- **Reset member & event data**: `php artisan data:reset` and an Owner-only action on Technical,
  each requiring `RESET` to be typed. It takes a database backup first and deletes nothing if that
  fails, then clears members, events, attendance, subscriptions, vouchers, register shifts and the
  ledgers in one transaction. User accounts, configuration, settings and job history are kept.
- **Last check-in in the bell.** Each check-in leaves an entry in the notification bell for the
  staff user who took it, with the amount due, how it was paid and the event, so it can be checked
  after the toast fades. The next check-in replaces it; training mode writes nothing.
- **Unsaved changes warning.** Leaving a create or edit page, or closing an action modal, with
  changes not yet saved asks first. Membership Settings, Feature Flags and Role Labels do the same.

### Changed

- **Active Patrons: sort by arrival time.** The list now shows the newest arrivals first, like the
  desk's checked-in roster; it used to follow no set order. **Sort by** above the list switches to
  oldest first, and the choice is remembered for the rest of the sign-in. No migration.
- **The showrunner commission now works like tax brackets.** Each percentage tier pays its rate
  on the event's listed entry fee for each attendee numbered inside it, instead of one tier's
  rate on the whole door. With the default tiers (a $25 voucher up to 35 attendees, 36–100 at
  10%, 101+ at 15%), 150 paying attendees at a $20 event pay 65 × $20 × 10% + 50 × $20 × 15% =
  $280. Who counts is unchanged: paid-at-door entries, plus subscription-covered ones when the
  fee is above the subscription credit; comped entries (staff categories, per-event comps, the
  host) never count. Subscription visits imported from an old spreadsheet (`legacy_import`) now
  count the same as live ones; before, they never counted. Pool and add-on money no longer play any part, so the two "Showrunner
  commission includes pool / add-on revenue" settings are gone. **Migration:** an install still
  on the original default tiers has them moved from 0–34 / 35–100 / 101+ to 0–35 / 36–100 /
  101+ automatically. If your club set its own tiers, re-check them: a tier's range is now the
  attendee numbers it covers, both ends included.

- The Check-In desk reference card now explains the close-out envelopes (tonight's, subscriptions,
  and each future event's prepaid cash) and that day passes are for tonight's events only.

- The Check-In Desk's **Buy Day Pass** now only offers tonight's events. A pass sold for a later
  event went into tonight's box with nothing tying it to that event. A club that does sell them
  ahead can turn on **Day passes for later events** on Feature Flags (off by default). New
  `membership_settings.day_pass_future_events_enabled` column.

- The close-box envelope reminder now gives subscription cash its own envelope, labelled
  "Subscriptions" with the close date. The night's envelope holds entry and other cash only.

- The Prepay List's **Payment method** is now a pick from the club's payment methods instead of
  free text, so a cash prepay can be recognised as cash.

- **Mark follow-up sent** on the Members list now also moves each guest to Irregular: once the
  club has welcomed them, they're a standard member. **Mark follow-up not sent** moves anyone still in
  Irregular back to Guest (someone recategorized since keeps their category), and the "already sent"
  follow-up filter now lists welcomed guests whatever their category. No migration.
- New-member probation now starts on the member's first entry (first arrived check-in, where a new
  member first does paperwork) instead of Date Vetted, which no longer affects probation. A member
  who has never been in isn't on probation; "Probation start override" still wins when set. No
  migration: probation is computed, so every member's status moves to the new rule on deploy.
- A member flagged missing paperwork is now re-recorded at the Check-In Desk, not just ticked off.
  "Confirm paperwork on file" became "Record new paperwork": it opens the member's preferred name,
  first/last name and email pre-filled for staff to check against the new paperwork (plus DOB if
  they appear under 21), then records the Standard Paperwork signing and clears the flag. Door can
  do this, the same bounded write as completing a Prospective's sign-up; the category is unchanged.
  The desk's status line now reads "Record new paperwork to admit" (not "Finish sign-up to admit")
  for such a member, and flags them "Missing paperwork".
- New members start out active. The Members form's "Is active" switch now defaults on, matching
  the database default; before, a member created without touching it was saved inactive.
- Deleting a visit no longer bypasses the rules. The row Delete on every attendance tab is now
  "Remove", and the bulk delete only removes visits with nothing paid. A visit that has voucher
  activity, behavior notes, a comp request or a payment correction can't be removed at all, with a
  message saying why; before, that crashed with a database error. **Upgrading:** run
  `php artisan migrate` (1 new migration).

- Only an Owner can take a member off the watchlist, on every save path. Manager+ can still put
  members on it. **Upgrading:** run `php artisan migrate` (4 new migrations; nothing changes
  until someone sets a review date, and probation only starts when an Owner removes someone with
  it ticked). An install that already set its own watchlist probation length keeps it as Custom.
- Amount paid and payment method are now read-only on every attendance edit form (a member's
  Attendance tab, and an event's Attendance, Prepay List and Comp List tabs). A hand edit there
  silently changed a register shift's expected cash. **Upgrading:** run `php artisan migrate`
  (1 new migration).
- `/` now redirects to the admin panel (the sign-in page when signed out) instead of showing
  Laravel's stock welcome page. The welcome page, the empty `resources/css/app.css` and
  `resources/js/app.js`, and the Vite font setup only it used are removed, so `npm run build`
  now builds just the panel theme. That also ends the build-time download of a web font from
  Bunny Fonts and the "optimized font fallbacks require fontaine" warning. The panel is
  unaffected: Filament ships its own font.

- **Voucher as the payment method.** When voucher credit leaves nothing to pay on a check-in, the
  visit is recorded with a new **Voucher** payment method instead of whatever the desk had picked,
  so a visit with no money taken can't read as Cash. A partly vouchered visit keeps the desk's
  method. **Migration:** adds the `voucher` payment method (inactive, never offered at the desk),
  skipped if the club already has one coded or labelled "Voucher".
- **Active Patrons on a phone** shows a compact card per person: Watchlist / Overnight as badges
  beside the name, one line for the event and arrival time, and **Visit note**, **Behavior note**
  and **Depart** as buttons. The list shows 25 per page instead of 5.
- The Check-In Desk's "not yet subscription-eligible" line and the pool day-pass waiver note now
  sit above the **Sell a subscription or day pass** fold, which is left out when there's nothing
  to sell. Actions that don't apply (**Record a waiver signature**, **Convert entry to
  subscription**, **Mark as returned**) are hidden instead of showing as disabled buttons.
- **Accessibility and locale pass.** The desk's status text meets WCAG AA contrast in light and
  dark mode. Upstream Updates announces only a new deploy result (with absolute times), and the
  Dashboard's Record Departures count is announced when it changes. Numbers in the payout widgets
  and the checked-in roster line up, and those tables flip for right-to-left languages. Dates and
  times follow the install's locale (e.g. day-month order and a 24-hour clock in French); English
  is unchanged. The panel footer is translated, and the event-ended email sets its `lang`.
- **Fewer database queries.** The settings row, the desk's selected member and event, and the
  desk's live price are each read once per request or render; the Members list loads probation
  dates with the page; the polling register box (35 → 28 queries) and Active Patrons (18 → 14)
  drop repeats. No behavior change.
- **Internal:** the Check-In Desk's subscription sales, day passes and guest registration go
  through services (`SubscriptionBundleService::sell()`, `AddOnDayPassService::sell()`,
  `GuestRegistrationService::register()`), and its cash-box, member, sales and arrival actions
  move into traits. No behavior change.

### Fixed

- **Cash can no longer be taken outside every box.** With no box open, the desk hid Cash but
  let a paid check-in or subscription sale go through with no payment method, so cash taken
  that way was counted in no box. The desk now requires a method whenever money changes hands
  (a desk subscription paid by voucher excepted), and the field says why Cash is missing until
  the box is opened. While register shifts are on, the Subscriptions list's **Bulk subscription
  purchase** no longer offers Cash either: that sale belongs to no box. No migration.
- **Instructor payout waits for the class to start.** The desk's **Pay instructor** button and
  "instructor payout so far" line counted any event dated today, so from midnight on, a class
  later that day showed up during the night before's overnight event. An event with a start time
  now appears only once it has started (less the event window buffer); one with no start time
  keeps the whole-day rule.
- **Member pickers no longer show every search field in every result.** Turning on more
  "Searchable member fields" (e.g. name and email) used to add each one to every result's label.
  Now a label shows one identifier, the first enabled field the member has (usually the
  username). At the Check-In Desk a search result also shows whichever other enabled field matched
  what was typed, so staff can see why it came up. Email only ever shows to Manager and up, even
  when it's what matched. This also shortens the checked-in roster, the event/subscription/voucher
  pickers and the Showrunner Payouts list. No migration.
- **Comp-reward vouchers:** a comped attendee who spent a voucher at that visit now still gets
  their reward. The "already rewarded" check used to count the spent (negative) voucher.

- Ticking **Apply voucher credit** on the Check-In Desk fills in the suggested amount the first
  time. Right after picking a member or event, the first tick left **Voucher amount to apply**
  empty; only unticking and ticking again filled it.
- The Check-In Desk's **Prepaid, awaiting arrival** list now follows the event picker. It lagged
  one pick behind: switching from a future prepay event to tonight's showed the future event's
  prepays under tonight, and switching back showed tonight's (usually no one).
- Managers can now manage an event's Prepay list and Comp list. Editing an event is Admin-only,
  and the edit page was the only way to reach those tabs, so in practice only Admins could fill
  them. Events now have a **View** page: Managers open it from the Events list (row click or
  **View**), see the event's fields read-only, and use the Attendance, Prepay list and Comp list
  tabs as before. Archived events stay read-only there too. Admins still get **Edit**.
- An event's View page no longer shows the edit page's warning that "changing the fees won't
  change what they paid": nothing can be changed there.
- After **Save & promote to Irregular** at the Check-In Desk, the member card now shows
  **Irregular** straight away. It kept saying Prospective until the page was reloaded.
- Several behavior notes on one visit now show one per line on Active Patrons, newest first.
  They used to run together into a single line, with nothing showing where one note ended.

- "Run backup now" and "Reset member & event data" on Technical no longer show a bare "error"
  page when the backup folder can't be created or written. They now say "Backup failed" or
  "Reset failed — nothing was deleted", naming the folder and the Windows account that couldn't
  write to it, and the reason also shows on the Scheduled Jobs panel. This usually happens
  because those buttons run as the web server's account (often `LocalSystem`), not the nightly
  task's account; see "Backups" in `docs/DEPLOYMENT.md`. The reset was never at risk: it
  deletes nothing unless the backup succeeds.

- "Run update now" on Upstream Updates no longer shows "Error while loading page" while the update
  runs. The update stops the web server, so the page's automatic refresh fails until the server is
  back. The page now says the server is restarting and that it will reconnect on its own. The
  update itself was never affected.

- Paying a check-in from **another member's voucher balance**: the suggested amount now comes from
  that member's balance (capped at what's due) and follows a change of payer. Before, it used only
  the attendee's own balance, so an attendee with none couldn't check in that way and one with a
  small balance had the rest charged as cash or card.

### Security

- `symfony/yaml` updated to 8.1.9 (CVE-2026-109413: a deeply nested YAML document could crash the
  process through unbounded recursion; fixed in 8.1.6). It's a dev-only package (via
  `laravel/boost`), and production installs use `--no-dev`, so nothing deployed was exposed.
  `composer audit` reported it; Dependabot didn't.
- Filament updated to 5.8.3. Before 5.8.2, managing app-based multi-factor authentication didn't
  ask for the password again (medium-severity advisory). Portico doesn't turn on Filament's MFA,
  so nothing was exposed, but the update clears the Dependabot alert.
- `laravel/framework` updated to 13.34.0 (Dependabot alert: XSS in the debug page, low severity,
  fixed in 13.30.0). It applies only with `APP_DEBUG=true`, which production shouldn't use.

## [0.3.0] — 2026-09-26

**Upgrading from 0.2.0:** run `php artisan migrate` (12 new migrations; every new setting defaults
to the old behavior), and build the front-end assets with `npm run build`, which the new panel
theme needs (`scripts/deploy.ps1` does both; don't pass `-SkipNpm` this time). Then run
`php artisan attendance:find-stray-fees` once: a read-only report of past check-ins charged a
transaction fee with nothing due (see Fixed).

### Added

- **Setup reminders when a feature is turned on.** Saving Feature Flags with a feature newly
  switched on sends the person who saved it a notification (the bell) for each setup step it
  still needs, with an **Open** button to that screen. For example, turning on Pool reminds you to
  set the Pool subscription price and link the Pool Waiver; Register shift tracking reminds you to
  add registers and mark cash as needing the register. Steps already done, and screens the person
  can't open, are skipped. The list lives in `App\Services\FeatureSetupReminders`. No migration.

- **Guest follow-up** on the Members list, for sending newly registered guests whatever the club
  sends them (welcome email, waiver, membership info). A **Guest follow-up** filter lists guests
  not yet sent it (or already sent), and a **Registered** date-range filter narrows by sign-up
  date. The **Mark follow-up sent** bulk action records when and by whom, skipping non-guests;
  **Mark follow-up not sent** undoes it. Manager+, like the rest of the list. **Export member list
  (CSV)** gains Registered, Sponsor and Guest Follow-up Sent columns. New
  `members.guest_followup_sent_at` / `guest_followup_sent_by` columns: **run `php artisan migrate`**.

- Membership Settings → **Max guests per member per night**: caps how many new guests one member
  may register at the Check-In Desk in a night. Counted from the member's check-in that night,
  so an event running past midnight doesn't reset it, and returning guests who check in under
  them don't count. At the limit, the desk shows "Guest limit reached" in place of **Register
  a guest**; the limit is re-checked with the sponsor's row locked, so two registers can't both
  go over. Blank means no limit, as before (`Member::hasGuestAllowanceLeft()`). New
  `membership_settings.max_guests_per_night` column: **run `php artisan migrate`**.

- Membership Settings → **Week starts on**: the first day of the club's week, for the "this
  week" Analytics figures and the Cleaning Checklist reset. Blank follows the language (Monday
  in English), which is what they always did. All week boundaries now go through
  `MembershipSetting::startOfWeek()` / `endOfWeek()`. New `membership_settings.week_starts_on`
  column: **run `php artisan migrate`**.

- Membership Settings → **Require email at sign-up**: turn off for a club that doesn't collect
  email at the door. The Check-In Desk then accepts a Prospective's sign-up or a new guest
  without one, and a Prospective with no email no longer counts as needing sign-up. On by
  default, so upgrading changes nothing. New `membership_settings.member_email_required`
  column: **run `php artisan migrate`**.

- Membership Settings → **Count attended events from the last (months)**: an optional window
  for subscription eligibility, so only recent attendance counts toward the threshold. Blank
  counts all-time, as before. The Check-In Desk's "(3/5 events attended)" note uses the same
  count (`Member::eligibilityAttendanceCount()`) and names the window when one is set. New
  `membership_settings.subscription_eligibility_window_months` column: **run `php artisan
  migrate`**.

- Membership Settings → **Watchlist: who staff notify**: set the "Notify …" channel name
  from the admin panel instead of `WATCHLIST_NOTIFY_LABEL` in `.env`. Blank keeps using the
  `.env` value, so upgrading changes nothing. Read through
  `MembershipSetting::watchlistNotifyLabel()`. New `membership_settings.watchlist_notify_label`
  column: **run `php artisan migrate`**.

- Feature Flags → **Guests**: turn off "Register a guest" on the Check-In Desk for a club
  that doesn't allow guests. Membership Settings → **Allow guests during probation**: lets
  a member still on probation register one. Defaults keep today's behavior (guests on,
  blocked during probation), and the rule lives in `Member::canSponsorGuests()`. New
  `membership_settings.guests_enabled` and `guests_allowed_during_probation` columns:
  **run `php artisan migrate`**.

- **A Filament panel theme** (`resources/css/filament/admin/theme.css`, registered with
  `->viteTheme()`). Filament's own stylesheet only contains its `fi-*` classes, so every
  Tailwind utility in the app's own views (`text-sm`, `mt-2`, `gap-4`, `grid`,
  `text-danger-600`, `sm:hidden`, …, 79 in all) had silently done nothing: the Check-In
  Desk's status rows, Active Patrons' header, several dashboard widgets and every "How to use"
  panel rendered with default browser styling. The theme compiles every class found under
  `app/Filament`, `resources/views/filament` and `resources/views/components`. **Deploy with
  `npm run build`** (`scripts/deploy.ps1` does it unless `-SkipNpm`); Node is no longer
  optional. The theme is only loaded once a build has produced it, so an install that never
  built assets keeps working exactly as before rather than failing on a missing Vite
  manifest. CI gains a job that builds the assets; tests run `withoutVite()`.
  `PanelCssGuardTest` now checks the theme scans every folder of panel views.

- Membership Settings → **Show staff roles on Active Patrons**: turn it off to list signed-in
  staff by name only in Active Patrons' "Also in the building" note, without each person's
  role. On by default, so upgrading changes nothing. New
  `membership_settings.active_patrons_show_staff_roles` column: **run `php artisan
  migrate`**.

- **Reset password** on a staff account (Users list and the user's edit page, Admin+):
  sets a random, readable temporary password (e.g. `Maple-Otter-4172!`, always passing the
  password rule), shows it once in a notification to pass on, signs the account out
  everywhere, and makes it choose its own password at next sign-in. Never available on
  your own account (use Change password) or one that outranks you. Deliberately not a
  shared default like "changeme", which anyone knowing the convention could use to sign in
  as a just-reset account first. New `App\Support\TemporaryPassword`,
  `User::resetToTemporaryPassword()` and `User::endSessions()`.

- **Archive events** (Admin+), instead of deleting them. An archived event leaves the
  check-in desk, Active Patrons, the Showrunner comp-request screen, day-pass sales and the
  default events list (an **Archived** filter shows it again), and becomes read-only: its
  form, tabs and comp-request approvals are locked, and a forged check-in is refused (in
  `CheckInService` too). Every attendance, payment and comp row is kept, and **Unarchive**
  restores it. A past event can always be archived; an upcoming one only while nobody is on
  it, so no prepayment is stranded. New `events.archived_at` / `archived_by` columns:
  **run `php artisan migrate`**. The ended-event summary skips an event archived before it
  ended; comp-reward vouchers are still granted for one archived after.

- The admin panel's language is now a per-installation setting (Membership Settings →
  Language, stored as `membership_settings.locale`; blank keeps the server default). Only
  languages with a `lang/{code}.json` translation file are offered, so English is the only
  choice until one is added. Translation keys are the English text (`__('Check-In Desk')`),
  so English needs no file. Conversion is incremental: the coverage/role/capability/payout
  enum labels, `AdmissionPolicy` decision messages, and the whole Check-In Desk (page,
  notifications, Blade views, roster and cash-box summary) and the Members, Categories, Events,
  Subscriptions, Plans, Vouchers, Add-Ons, payment methods, registers, comp reasons, paperwork
  types, skills, cleaning tasks, payout tiers and Users screens, the dashboard
  widgets, the remaining admin pages, and every screen's "How to use" panel are translatable, as are
  the event-ended email and its notification (rendered in the installation's language even
  when sent by the scheduled `events:notify-ended` command) and the user-guard error messages.
  Hand-written dates now use `translatedFormat()` so month names follow the language too.
  A guard test fails the build on a new screen missing its translation trait or shipping an
  unwrapped prose string. Names a club types itself (categories, plans, comp reasons, ...) are
  never translated. See CONTRIBUTING.md for the convention.
- Every Filament form field, table column, filter and action label is now looked up in the
  translator (one global default in `AppServiceProvider`), whether set with `->label()` or
  derived from the attribute name; Resource, Page and relation-manager model/navigation
  labels and titles do the same through small traits in `App\Filament\Concerns`, and the
  panel's navigation groups translate lazily so they follow the installation's language.

- The printable desk reference cards (Check-In, Active Patrons, Record Departures) are served at
  `/admin/desk-reference-cards` (sign-in required) and linked from the Dashboard, Check-In and
  Active Patrons help panels, each link jumping to its own card. Before, only someone with file
  access to the server could open them.
- Paperwork Types gets its "How to use this screen" panel, the one screen without one, and a
  test now fails the build if any admin screen ships without a panel.

- Age of majority and the check-ID/no-alcohol flag age (18/21 by default) are now
  club-configurable on the Membership Settings page, instead of hardcoded in
  `AdmissionPolicy` — both are jurisdiction-specific. Setting them equal disables the
  flag outcome entirely.
- Currency is now club-configurable on the Membership Settings page (a 3-letter ISO 4217
  code, default `USD`) instead of every dollar figure assuming USD. Applies everywhere a
  money figure is shown — the check-in desk's live totals and notifications, every
  Analytics widget, and every `->money()` table column across the admin panel (set via one
  panel-wide default rather than touching each column).

### Changed

- Users screen: a new account now requires a password change at first sign-in by default
  (whoever created it chose its password); the list gains an Active filter. Change
  password rejects reusing your current password, and signs out your other sessions while
  keeping this one.
- Events screen: the list gains a start-time column, an "Arrived" count (arrivals only,
  not prepays awaiting arrival) and an Upcoming / Past filter. An unnamed event is titled
  by its date and type ("Aug 1, 2026 — Social") instead of a bare "Event", in page titles,
  breadcrumbs, global search and the check-in desk's picker (new `Event::label()`). Editing
  an event that already has attendance shows a notice that recorded payments keep their
  price and subscription month. The ended-event Summary runs its query once, not three
  times.

- The check-in desk's recording transaction (subscriptions bought with the visit, the
  priced attendance row, add-ons, voucher draw, and the capacity and add-on-limit
  re-checks under the admission lock) moved out of the Check-In page into
  `App\Services\CheckInService`, so it can be tested and reused without Livewire. It takes
  the staff member as an argument instead of reading `auth()`. No behavior change; the
  page's existing tests pass unmodified, and `CheckInServiceTest` covers the service
  directly.
- The showrunner and instructor payouts, the event summary (event-ended email,
  notification and the event page's summary), and the Monthly Revenue chart now sum and
  compare money in integer cents, finishing the move off PHP floats for money.
  `ShowrunnerPayoutResult` and `InstructorPayoutResult` fields are `*Cents` ints, and
  `EventSummaryService` returns `revenue_cents`. **A percentage payout is now rounded once,
  to the cent, half-up** (new `Cents::percentOf()`); it was never rounded before, and only
  the display rounded it, half-even. So a payout landing exactly on a half cent shows 1¢
  more than it used to (15% of $10.30 is $1.545: now $1.55, previously shown as $1.54).
  `membership_settings.default_opening_float` is cast `decimal:2` like every other money
  column.
- A new `MoneyArithmeticGuardTest` fails the build on a `(float)` cast or a money-named
  `float` parameter, property or return type in `app/Services` / `app/Support`, with a
  commented allowlist for the safe ones; CONTRIBUTING.md gains the matching money rule. The
  event, comp-reason and prepay-list importers and the register drop/payment/count writes
  now store amounts via `Cents::toDecimal()`.
- `docs/DEPLOYMENT.md` is expanded with lessons from a real production go-live, and the
  network guidance is now router-agnostic: a vendor-neutral checklist (DHCP reservation,
  local DNS, isolated staff network, no WAN port-forward, verify segmentation) with UniFi
  as a worked example. Also new: which account should own the install, the `php.ini`
  gotchas (absolute `extension_dir`, the `bcmath`/`exif`/`zip` lines the Windows template
  lacks), the Apache VS17-vs-VS18 pairing note, Node and MariaDB notes, `schtasks.exe`
  examples, fuller mkcert/TLS steps, and a post-launch smoke-test checklist (§8). (It
  first described Node as optional; the panel theme under Added now needs `npm run build`,
  and the guide says so.)
- `README.md` brought up to date: current release (`v0.2.0`), the full feature-flag list,
  configurable currency and check-in display name, the complete seed set, the
  `SYSTEM_USER_EMAIL` override, the optional `upstream:check` job and one-command deploy
  tooling, and links to `docs/FEATURES.md`, `docs/CONFIGURING.md` and `CHANGELOG.md`.
- The README's Roles table audited against the policies and gates. Corrected: the
  comp-request submission row (Showrunner only, not every role), the "Door's entire surface
  is the check-in page" claim, the behavior-note visibility wording, and the subscription
  eligibility paragraph (the threshold is a Membership Settings value; there is no import
  command in Portico). Added the capabilities the table omitted: visit/behavior notes,
  register shifts and miscellaneous payments, Analytics and the Manager-level settings
  screens, comp-request approval, Skill assignment, per-user capabilities, the Technical
  and Upstream Updates pages, and the Owner-only club name.
- The printable desk reference cards and every screen's help panel were checked against the
  code and corrected. The Check-In card follows the current desk (status line first, payment
  taken in the Check in dialog) and adds Mark arrived, Mark as returned, training mode and the
  cash box. Field and tab names on Comp Reasons, Payment Methods and Members now match the
  screens, and panels now cover bulk uploads, Duplicate, the personal-info toggle, one-time
  payment methods and transaction fees.
- Example text, test literals and the deploy docs no longer carry identifiers from the private
  deployment Portico was extracted from.
- The CodeQL job skips private repositories, where uploading results needs a paid GitHub
  feature, so a private fork no longer fails CI on every push. Unchanged on public repos.
- Dependency updates: `concurrently` 9 → 10 (dev only), `actions/checkout` 4 → 7 and
  `actions/cache` 4 → 6 in CI.
- Test-suite reliability: `FeatureFlagsTest` passes under `--parallel`, and the payment-method
  and member test factories no longer produce values that can collide with a unique index or
  overflow a column (random failures seen only on MariaDB CI). Test data only.

### Fixed

- With the Pool feature flag off, the Check-In Desk still said "Pool unavailable — Pool
  Waiver missing or expired" and offered **Record a waiver signature**. The waiver prompt now
  only appears for an add-on that's actually in play: still on sale, or charged by tonight's
  event (an older event whose pool fee predates the flag being turned off). It no longer
  appears for an inactive add-on either.
- The Check-In Desk's **Due** line left out the price of a subscription bought in the same
  check-in. It showed only the entry left after the subscription's credit, while the member
  was charged that plus the subscription. Due now includes it, priced by the same rule as
  the charge (`SubscriptionBundleService::quoteCents()`). The "This month — $X" option also
  shows today's plan price, which is what's charged, rather than the event date's.
- An install with no active Owner could never get one. The seeder creates only an Admin,
  and the rank rule stopped anyone from granting a role above their own, so no one could
  grant Owner. Now, while there's no active Owner, an Admin may grant Owner, to another
  account or their own (`User::canGrantRole()`, used by the role picker, `CreateUser`
  and `UserObserver`). Once an Owner exists, the normal rule applies again.
- The Check-In Desk's "Checked in tonight" list showed everyone twice: once as a stacked
  card above the table, once in it. The phone-card and table layouts were switched with
  Tailwind's `sm:hidden` / `hidden sm:block`, which weren't in the panel's compiled CSS (the
  app had no Tailwind build for its own views until the panel theme under Added), so both
  always rendered. The roster
  now switches them with a small scoped `<style>` block, and a new `PanelCssGuardTest` fails
  the build on any panel view using a show/hide utility the compiled CSS lacks.
- Deleting an event that had any check-ins, prepays, comp requests, day passes or ban
  exceptions (singly or by bulk delete) failed with a server error on the database's
  foreign keys. Delete now only appears for an event with nothing recorded against it, bulk
  delete skips the rest, and those events can be archived instead.
- The check-in desk could record a prepayment for any past or future event through a
  forged `event_id`, as long as prepay was switched on for the club: the server-side
  re-check looked at the club setting, not the event's own "Allow prepay ahead of the
  door". It now requires both, matching what the event picker offers.
- An event's entry and pool fees accepted negative amounts and silently rounded a third
  decimal; both must now be zero or more, to the cent. An event's start could be on a
  different day from its event date, surfacing it at the desk on two nights; the start
  must now be on the event date (the end may still run past midnight). The events bulk
  upload skips and logs rows breaking either rule.

- A check-in that subscription credit plus a voucher covered exactly could still be
  charged the payment method's transaction fee (e.g. $20.30 entry, $20.00 credit, $0.30
  voucher: a $0.50 card fee recorded on a visit with nothing due). Pricing subtracted in
  PHP floats and left 7.2e-16 "due", which counted as money changing hands. Pricing and
  the check-in transaction now work in integer cents: `PriceBreakdown`, `AddOnPriceLine`
  and `CheckInResult` fields are `*Cents` ints, `PricingService::applyVoucher()` takes
  cents, and amounts are written to the database as exact decimal strings. **After
  upgrading, run `php artisan attendance:find-stray-fees`**: a new read-only report
  listing past check-ins charged a fee with nothing due, so the club can decide on
  refunds. It changes nothing.
- A register drawer that balanced to the cent could be reported as over or short by $0.00
  (e.g. $50.00 opening + $0.05 cash − $20.00 dropped, counted at $30.05), and counted as a
  "shift with variance" on the weekly widget: the expected-cash sums were done in PHP
  floats, leaving variances like 3.6e-15. About one in seven balanced drawers was affected.
  `RegisterShiftService` now sums in integer cents (new `App\Support\Cents` helper), and
  the desk's close-box message and the variance widget compare cents. Variance is never
  stored, so past shifts now show correctly too. First of the changes moving money
  arithmetic off floats.
- An add-on with a per-night limit (`max_per_night`, e.g. a single rentable room) could
  be sold past that limit by two registers at once. The desk's picker greyed a sold-out
  add-on out, but only for sales committed before the page last rendered. The limit is now
  re-checked inside the check-in transaction, under the same admission lock as venue
  capacity. The register that loses the race gets a "sold out for tonight" warning and
  nothing is recorded or charged; the add-on is not silently dropped from the sale.
- Two registers could admit two different members into the last spot under the venue
  capacity: each counted occupancy before either had committed. The capacity check now
  runs inside the check-in transaction, behind a row lock every admission takes
  (`CapacityService::lockForAdmission()`), so the second waits for the first and then sees
  it. The register that loses the race gets a "Building at capacity" warning, not an error
  page, and nothing is recorded or charged.
- A check-in rolled back by any database integrity error was reported as "Already checked
  in", even when no attendance row existed — for example, when another register sold the
  same member the same subscription month at the same moment. The member could then be
  waved through with nothing recorded. That message now appears only when the attendance
  row really exists; otherwise the desk says the check-in was not saved.
- CI now also runs the full Pest suite on MariaDB, not only migrations and seeds: SQLite
  has no row locks, so no locking guarantee was ever actually tested. The new
  `CheckInConcurrencyTest` stages real two-register races there.
- The check-in desk showed no under-21 note for a member who was also watchlisted, an
  unfinished Prospective or missing paperwork, since the note was only ever the status headline
  and those outcomes outrank it. It's now always listed with the member's flags, and appears
  before an event is picked (as of today).
- An eligible member was offered two subscription pickers at the desk, "Regular Subscription"
  and "Entry Subscription", and picking both bought two. `AddOn::subscribable()` returned the
  Entry row, which every caller already handles separately; it now returns ordinary add-ons only.

### Security

- An Admin could take over the Owner role: nothing compared the acting user's rank with
  the account being changed, so an Admin could promote anyone (themselves included) to
  Owner, and edit, deactivate, delete or set the password of an Owner account. Now nobody
  can change an account, or grant a role, above their own: `UserObserver` refuses it on
  every save (including a direct model update), `UserPolicy` hides Edit/Delete/Reset on
  higher-ranked rows and 403s their edit page, the role picker stops at your own role, and
  `CreateUser` refuses a forged higher role. An Admin still manages Admins and below; only
  an Owner manages Owners. The self-edit check reads your saved role, so changing your own
  role in the same save can't raise it.
- Repository hardening ahead of wider public use: `main` and `v*` release tags are now
  protected by rulesets (PR + passing CI required, no force-push or deletion, squash
  merge only); CI actions are pinned to commit SHAs with an explicit `contents: read`
  token scope; Dependabot version updates (composer, npm, GitHub Actions) and a CodeQL
  workflow (JS + workflow files — CodeQL has no PHP support) are added; and a
  `CODEOWNERS` file covers the authorization and deploy-script paths.
- `/storage/imports` is now gitignored, as a drop folder for files fed to an importer
  command (a roster export, say). Those files hold member names, emails and dates of
  birth, and unlike `storage/app` the folder wasn't ignored, so a broad `git add -A` could
  have staged one.

## [0.2.0] — 2026-09-17

### Added

- Forced password change: an Admin+ can flag a user account ("Require password change at
  next login" on the Users form) so its next sign-in is redirected to a dedicated
  change-password screen before anything else in the panel is reachable.
- `scripts/deploy.ps1` automates pulling down an update on a Windows box: stop the web
  server, `git pull --ff-only`, reinstall dependencies, migrate, rebuild caches, restart —
  see `docs/DEPLOYMENT.md` §7.
- Upstream update visibility: an opt-in `upstream:check` scheduled command periodically
  `git fetch`es a configured remote, and a new Admin+ "Upstream Updates" page shows which
  commits are pending — locally, no network call per page load. A "Run update now" button
  can trigger `deploy.ps1` via an already-registered Windows Scheduled Task, fully
  detached from the request. Both are inert and invisible until a fork configures them.
- The Check-In Desk's member display name (greeting, roster, voucher labels, sponsor
  note) is now club-configurable — `preferred_name`, full name, or `username` — instead
  of hardcoded to preferred name.
- Members table gains a "Require paperwork" bulk action, so a club rolling out a new
  waiver can flag a selected group as needing it re-confirmed, instead of toggling each
  member individually — each flip is still logged to the member status audit trail.
- Flat, non-subscribable add-ons (room rental, sleepover, …) can now be bound to specific
  events instead of being offered everywhere: a new "Available add-ons" field on the Event
  form (Admin+) controls which ones the Check-In Desk offers for that event.
- A per-event comp list cost breakdown (foregone entry revenue, grouped by comp reason)
  on the Event edit page, alongside the existing global/weekly Analytics figure.
- A configurable per-method transaction fee (e.g. a card-processor surcharge on Venmo,
  PayPal, or an electronic payment), folded into the amount charged at check-in, a
  standalone subscription purchase, or an add-on day pass.
- Staff can mark a departed patron as returned from the Check-In Desk, undoing an
  accidental or premature "Depart" without creating a new attendance row.
- Optional local-HTTPS support for the Apache deploy tooling: `setup-apache.ps1` gains
  `-EnableTls`/`-CertFile`/`-KeyFile`, plus a `scripts/client/install-local-ca.ps1` helper
  for trusting a self-issued CA (e.g. mkcert) on staff PCs — fully opt-in, verified
  end-to-end against a real Apache Lounge install.
- An HSTS header (`Strict-Transport-Security`) is now sent on any request actually served
  over HTTPS; absent otherwise, so a fork that hasn't done its own TLS cutover is
  unaffected.

### Changed

- The Feature Flags settings page groups its toggles into sections matching the admin
  nav groups, instead of one flat list.
- The Check-In Desk's two subscription-purchase surfaces are relabeled to make the
  difference clear: "Buy Subscription (no check-in)" for a standalone purchase vs.
  "... (covers tonight)" for the inline check-in option.
- The one-time-use restriction on Venmo/PayPal/electronic (`payment_methods.one_time_only`)
  now applies to entry-tier payments (check-in, day passes) only — it no longer blocks or
  flags a repeat subscription purchase made with the same method.

### Fixed

- "Buy Day Pass" no longer appears when no event, today or future, actually has a fee for
  that add-on.
- "Save & promote to Irregular" now captures `preferred_name`, matching the parallel
  guest-registration flow.
- `deploy.ps1`'s Apache service name is now configurable via a machine environment
  variable, and its pre-pull dirty-tree check no longer trips on an untracked file.
- The Upstream Updates page's git calls no longer fail with "dubious ownership" when the
  web server runs as a different OS account than the checkout's owner.
- `run-deploy.bat` passes an explicit project root, fixing a Task-Scheduler-specific
  failure where `$PSScriptRoot` came back empty.

## [0.1.0] — 2026-09-08

### Added

- Initial public release. Portico is a member check-in and membership-management app for
  member clubs — concurrent multi-user door check-in with per-event payment tracking,
  built on Laravel + Filament v5, licensed AGPL-3.0-or-later.
- Core engines, each the single source of truth for its decision: `AdmissionPolicy`
  (who gets in), `PricingService` (what they pay), `CapacityService` (building occupancy).
- Seven-tier role hierarchy; subscriptions; account-credit vouchers; guests as first-class
  member records; prepay events; per-event comp and admin comp lists; register-shift cash
  tracking; showrunner and instructor payouts; analytics; member skill tracking; an
  append-only audit trail for member status changes.
- Pool is modeled as an editable `add_ons` catalog row with a `subscribable` flag, not a
  hardcoded second pricing lane — any add-on a club marks `subscribable` gets a monthly
  plan, coverage, and a day pass through the same mechanism.
- Feature-flag mechanism (`/admin/feature-flags`, Manager+) to turn off optional features
  a club doesn't use. Flags stop new writes; they never hide data already collected.
- Per-install configuration without a code change: the displayed org name, watchlist
  notification wording, system-user address, backup filename prefix, and every operational
  tunable (`/admin/membership-settings`) are runtime settings or `.env` values.
- Deliberately minimal seed data plus an on-demand `DemoDataSeeder` for a populated
  local instance.
- Docs: [`docs/BLUEPRINT.md`](docs/BLUEPRINT.md) (schema and domain rules),
  [`docs/CONFIGURING.md`](docs/CONFIGURING.md) (set up Portico for your club),
  [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) (LAN deployment),
  [`docs/FEATURES.md`](docs/FEATURES.md) (full feature inventory).
- CI runs the full Pest suite on SQLite plus a `migrate:fresh --seed` smoke on MariaDB,
  the production target.

[1.3.0]: https://github.com/AsteriaCreations/portico/releases/tag/v1.3.0
[1.2.0]: https://github.com/AsteriaCreations/portico/releases/tag/v1.2.0
[1.1.0]: https://github.com/AsteriaCreations/portico/releases/tag/v1.1.0
[1.0.0]: https://github.com/AsteriaCreations/portico/releases/tag/v1.0.0
[0.4.0]: https://github.com/AsteriaCreations/portico/releases/tag/v0.4.0
[0.3.0]: https://github.com/AsteriaCreations/portico/releases/tag/v0.3.0
[0.2.0]: https://github.com/AsteriaCreations/portico/releases/tag/v0.2.0
[0.1.0]: https://github.com/AsteriaCreations/portico/releases/tag/v0.1.0
