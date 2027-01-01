# Portico — Feature Inventory

A flat list of what's built, by area. For *why* each works the way it does, see the
commit history and [`BLUEPRINT.md`](BLUEPRINT.md).

CORE ENGINES
------------
- Admission Policy — single-source decision engine: bans, deceased status, watchlist warnings, club-configurable age-of-majority/alcohol-flag-age checks (18/21 by default), ban exceptions, missing-paperwork capture
- Pricing Service — comp categories, subscription coverage (regular + pool), vouchers, per-event comp, add-ons, pool day passes
- Capacity Service — building-wide occupancy tracking across concurrent events, configurable venue capacity

CHECK-IN DESK
-------------
- Member-first check-in flow with live running price total
- Prospective member identity capture and promotion to Irregular
- Subscription payment collection at check-in (eligibility-gated)
- Standalone subscription purchase (independent of event check-in)
- Voucher redemption (account credit, cross-member; one check-in can spend the attendee's own credit first and then another member's)
- Per-event comp (Manager+ waives one visit's entry fee; Door too, with a reason an Admin marked door-allowed, or per login on the Users page: any reason, optionally only with a Manager's desk PIN, the approver recorded on the visit)
- Door discounts (Door+ takes a fixed amount off one visit's entry, e.g. $5 for a food donation; Manager+ keeps the list)
- Event Add-Ons (room rental, sleepover — priced extras)
- Pool day pass (single-visit pool coverage); the desk form starts on the event picked on the page
- Guest registration (sponsor-gated, full identity capture); can be switched off, optionally allowed during probation, and optionally capped per member per night
- Appears-under-21 enforcement on guest registration and Prospective promotion (DOB required only when checked)
- Overnight guest tracking (room rental / sleepover add-ons) — sponsor stays accountable, guest stays visible on Active Patrons until checked out, regardless of calendar days
- Prepay events (pay ahead of the event date)
- Prepaid cash held for the event, outside the register: it comes off the box's expected close, gets its own envelope per event at close-out, and the event's Prepay List tab and the desk on the night show how much is held
- Back check-in / "mark arrived" roster for prepaid and comped attendees
- Payment method icons — each method's icon (Payment Methods, picked from a short list; shipped methods get a starting one) shows beside the amount paid in the desk's Checked in tonight list, named for screen readers and on hover
- Auto-derived arrival time based on event's live/prepay status
- Register/cash box shift tracking (open/close, drops, misc. payments)
- Cash for an electronic payment — someone pays by Venmo (or another non-cash method, plus its fee) and gets the same amount in cash from the box; comes off the expected close, listed apart from takings, not revenue; Manager+ undoes a mistake with a negative row, optionally reversing the duplicate's fee; append-only `cash_exchanges` ledger (cash_exchanges_enabled, default off)
- Miscellaneous (off-book) payment recording
- Confirm-paperwork flow for missing-paperwork members
- Mark-as-returned (undoes an accidental or premature "Depart" without a new attendance row)
- Desk Undo screen (and an "Undo…" button on the desk) — takes back a mistake on the last member you served: a refund (checked back in, paid, via a reversing payment correction), a departure, a subscription or day pass sold by mistake, or a whole check-in (the visit is voided so they can check in fresh; a sale only that visit used goes with it). Door+ within the desk refund window on an open shift, Manager+ for any member tonight (and a Door login given that reach on the Users page, optionally only with a Manager's desk PIN, the approver recorded); reason required, each undo kept on the member's Desk undos tab with a snapshot, Owners notified; append-only `desk_undos` ledger (desk_undo_enabled, default off)
- Configurable per-method transaction fee (e.g. a processor surcharge), folded into
  amount charged at check-in, subscription purchase, or day-pass purchase
- Club-configurable member display name (preferred name / full name / username)

ACTIVE PATRONS (LIVE FLOOR VIEW)
---------------------------------
- Real-time roster of every arrived, non-departed patron across all currently-active events at once
- Recorded departures (anonymous headcount from the Dashboard + named, per-person via Active Patrons)
- Watchlist icon column + "watchlist only" filter for at-a-glance floor monitoring
- Visit notes — mutable, ephemeral (e.g. a clothing description), never surfaced once the patron drops off the live roster
- Behavior notes — append-only, permanent, tiered visibility: the author always sees their own note in full; another Volunteer sees only a count; DM and Door see every note's full text but not who wrote it; Manager+ sees full text and authorship
- Behavior-note history / oversight — Manager+ reviews every behavior note on a member (relation manager on Members), Admin+ reviews every behavior note written by a given user (relation manager on Users); a permanent audit trail that outlasts the live roster
- Behavior-note retraction — Manager+ can retract any behavior note, and its author their own, with a required reason (member's Behavior notes tab, or "Retract behavior note" on Active Patrons). The note leaves Active Patrons but stays on the audit trails marked retracted; the retraction is its own append-only row
- Member skill badges — skills assigned to a member render as chips on the live roster, visible to anyone who can see the page (Volunteer+)
- Signed-in staff noted alongside checked-in patrons — Volunteer+ users currently signed into the system (session-based) are flagged as "in the building" even when they haven't generated a check-in of their own

MEMBER MANAGEMENT
------------------
- Members, Categories, Plans, Event Types as full CRUD resources
- System-assigned member numbers
- Ban / watchlist / deceased / missing-paperwork status tracking
- Bulk "Require paperwork" action on the Members table (e.g. rolling out a new waiver) — flags each selected member individually so the audit trail still logs every change
- Time-boxed suspensions (banned_until) with auto-expiry
- One-time per-event ban exceptions
- Computed probation status (derived, not stored)
- Append-only audit logs: status changes, username changes
- Username rename (audited, race-safe) — Manager+ from the member's page; optionally Door from the Check-In Desk (Feature Flags, off by default)
- Event follows the member at the Check-In Desk — picking a different member resets Event (tonight's one, blank when events overlap, or the one they're already on tonight); the Check in button names the event (Feature Flags, on by default)
- Preferred name change from the Check-In Desk — Manager+, or Door once the club turns it on (Feature Flags, off by default)
- Kiosk QR codes (Feature Flags, off by default) — show, print or email a member's code from the Check-In Desk or their page; Manager+ can replace a lost one, or email this month's opted-in subscribers in resumable batches from Subscriptions
- Kiosk check-in — a tablet by the door (`/kiosk`) reads a member's QR code with its camera and admits a $0-due subscriber with an Ok admission decision, recorded as the system user with the `kiosk` payment method; everyone else is sent to the desk, with a Door+ alert when staff must act. An Admin links the tablet once from Feature Flags ("Set up a kiosk tablet"). Optionally ("Show codes on the kiosk", off by default), staff can send a member's code to the tablet from the desk for 60 seconds, for the member to photograph.
- Check in staff on sign-in — a login linked to a member (My account or Users) checks that member in to the single event running right now (inside its start-to-end window, give or take the event window buffer) when they owe nothing (subscription, comped category, host, free event), recorded as that login with no payment method; otherwise a toast + bell tells them to go to the desk and the Door+ staff signed in are alerted (staff_login_checkin_enabled, default off)
- Report a problem from the desk — saves the desk's state with personal details left out (member as a keyed pseudonym an Owner can match back), for Manager+ to read and copy as JSON under Reports & suggestions (issue_reports_enabled, default off); a bell for Manager+ on each new one, and an optional Manager-clicked "Post to GitHub" (ISSUE_REPORTS_GITHUB_REPO/TOKEN in .env)
- Suggest an improvement — a user-menu item for every role (suggestions_enabled, default off) that saves a note plus the page and role, bells Manager+, and lands under Reports & suggestions; Manager+ sets a status (New / Considering / Planned / Done / Not doing, append-only history, open items shown by default) on suggestions and problem reports alike, and the sender is notified of each change; a Volunteer+ Suggestions page lists suggestions without their sender, most votes first, for staff to +1 (not their own; take it back by pressing again)
- Private room rentals (Feature Flags, off by default) — Manager+ Rooms list (hourly rate, people included, extra-person fee per hour or once, min/max hours) and a logged "No private rentals" member flag with a reason; Door+ books a room for the selected member at the Check-In Desk (date, start time, whole hours, headcount, live total; overlap and blocked-member checks); each booking gets its own event with the renter as host, left out of the kiosk, check-in on sign-in and the desk default; Change / Cancel booking from the renter's member card or the Door+ Private Rentals list (re-priced at the booked rates, overlap re-checked; cancel archives the event, refused once anyone checked in); Collect payment on the day at the desk (register shift, cash needs an open box, method fee added) into an append-only `private_rental_payments` ledger, shown as its own Rental line in the box summary, envelope reminder, variance math, Register Shifts and monthly revenue chart; paid bookings locked, Manager+ Cancel and refund with a reason
- Auctions (Feature Flags, off by default): Admin+ marks an event as having an auction; Manager+ lists its lots (number, title, donor, silent or live) on the event page; on the night the Door+ Auction page records each winner by bidder number (the member number) and winning bid, with a live name lookup, and **Check out a bidder** takes one payment for everything a bidder won through the register (cash needs an open box, method fee added) into an append-only `auction_payments` ledger, shown as its own Auction line in the box summary, envelope reminder, variance math, Register Shifts and the revenue chart; "Won but not paid" filter; winners editable until paid; Manager+ Reverse checkout with a reason (negative row, lots back to unpaid); "Bidder #N" on the desk member card and check-in message and in the kiosk's welcome at an auction event; printable bidder signs (number and name) for everyone checked in or prepaid; printable silent auction bid sheets, one per silent lot plus a blank one
- Desk note — Manager+ writes a note on the member's page, with an optional last day; the Check-In Desk shows it to Door+ whenever that member is picked. Informational only, never blocks check-in
- Bulk member recategorization
- Guest follow-up tracking — filter new guests not yet sent the club's follow-up (with a registered-date range), export them, and bulk-mark them sent (who and when recorded), which moves them to Irregular
- Email opt-in flag + bulk email CSV export
- Member status extract (filtered CSV export)
- Member skill tracking — a Skills catalog (Manager+) plus a member-to-skills association; assigning a skill to a member sits behind a dedicated Admin+ gate, above the Manager+ bar for the rest of member editing

EVENTS
------
- Event CRUD with fixed cost (Admin-only edits)
- Archive / unarchive events (Admin+): retires an event from the desk and default list, read-only, history kept; delete only for an event with nothing recorded; optional auto-archive N days (default 30) after an event ends, as the system user (events:archive-ended, timer-driven, flag off by default)
- Events list: start time, arrivals count, Upcoming / Past and Archived filters
- Concurrent same-day events
- Midnight-spanning event detection (buffered window)
- Door-prepay flag for future-dated events
- Price tiers: several named entry prices on one event (e.g. sliding scale), the desk must pick one; a tier can be unlocked only for members who attended one of its qualifying events (e.g. a training night)
- Showrunner assignment per event
- Per-event add-on binding — which flat, non-subscribable add-ons (room rental, sleepover, …) the Check-In Desk offers for a given event
- Comp List (Manager-added comped attendees) distinct from Prepay List
- Comp-list due-date reminder + overdue indicator
- Per-event comp list cost breakdown (foregone entry revenue by reason, arrived attendees only)
- Event-ended notification (email + in-app) to Owner(s) and the assigned Showrunner, with an attendance/revenue summary (events:notify-ended, timer-driven, idempotent)
- Auto-depart at event end: anyone still checked in is marked departed at the event's end time once its window buffer has passed, skipping overnight stays, unarrived prepays and workday events (events:depart-ended, timer-driven, flag off by default); such a departure is marked (`attendance.departed_automatically`) and left out of Analytics length of stay

SHOWRUNNER COMP REQUESTS
-------------------------
- Showrunner nominates a member for comp on their assigned event
- Freeform reason support, resolved into a real reason at approval
- Admin/Owner approval queue with real-time notifications
- Excludes banned members (honoring granted exceptions)
- Event must be current/future (no reaching into past events)

SHOWRUNNER & INSTRUCTOR PAYOUTS
---------------------------------
- Showrunner commission: bracketed by headcount, like tax brackets. Each percentage band pays its rate × the event's entry fee for the attendees numbered inside it (e.g. 36–100 at 10%, 101+ at 15%); a flat voucher band covers small events. Headcount = paid-at-door entries plus subscription-covered ones when the fee exceeds the subscription credit; comped entries (staff categories, per-event comps, the host) never count. On an event with price tiers, attendees are numbered in arrival order and each band's rate applies to the tier prices its own attendees paid; a subscription-covered attendee counts when their tier's price exceeds the credit. Configurable via Showrunner Payout Tiers
- Showrunner Payouts report (Manager+): every past event's commission, headcount and working, with a filtered total; opens on events with a showrunner, "All events" for re-checking history; Payout filter (commission only / voucher only); CSV export of whatever the filters match
- Per-event-type instructor pay — configurable pay rate per event type, per coverage-source bucket (Instructor Pay Rates on Event Types), multiplied by arrived attendees in each bucket
- Both shown as read-only, Manager+ widgets on the event edit page; reporting/liability only, never auto-issued
- Instructor pay at the desk — the Check-In Desk shows tonight's running instructor payout to Door+; "Pay instructor" in the Cash box records the cash handed over (prefilled, editable, once per event; the calculated figure is snapshotted), which comes off the box's expected cash so close-out balances; Manager+ can add a signed correction with a reason; append-only `instructor_payouts` ledger; the event page shows what was paid
- Independently feature-flagged (showrunner_payouts_enabled, instructor_payouts_enabled)

ROLE TASK LISTS
--------------------------
- Each shift role has a standard task list (Task lists, Manager+), optionally grouped by Task areas with notes on how each area is handled
- Task list bulk upload (Manager+, with a template and a check-only dry run): one task per row for an active shift role, with optional area (created if new), details and sort order; tasks already on the list are skipped
- My tasks: tick tasks on a shift that's running (once per shift; ticking someone else's shift of a role you can work counts as extra), or weekly for a role that isn't scheduled (Cleaning Crew), with a history of what you did

EVENT TIMELINES
--------------------------
- Event timeline (Feature Flags, off by default): the event's showrunner (until it ends) or an Admin+ lays out its run of show on a day grid bounded by the event's start and end — click to add, click an item to change or delete it, overlaps side by side, plus an in-order list
- Timeline categories (Admin+): color, and Public (attendees) or seen by staff from a chosen role up; seeded Public and Event staff
- Volunteer+ read current and upcoming timelines (only the categories they see); Show public only + Print for a sheet to post
- Tonight's timeline Dashboard widget: now and up next at each running event, polling every minute
- Display screen (`/kiosk/timeline`): tonight's public timeline full screen for a TV or tablet by the door, no sign-in, reloads every minute

VOUCHERS & COMP REWARDS
-------------------------
- Append-only voucher ledger (account credit)
- Automated comp-reward vouchers (e.g., presenter comps) via scheduled command

ROLES & PERMISSIONS
---------------------
- Seven-tier role hierarchy: Showrunner < Volunteer < DM < Door < Manager < Admin < Owner
- DM — a further level of trusted volunteer above Volunteer, still short of Door's check-in/payment access; sees full behavior-note text on Active Patrons without authorship
- Server-side policy enforcement (not just UI hiding)
- Monthly Manager & Owner subscription perk (non-monotonic exception)
- Forced password change — an Admin+ can flag a user account so its next sign-in is redirected to a dedicated change-password screen before anything else in the panel is reachable
- One-click password reset — a random, readable temporary password shown once to pass on; signs the account out everywhere and forces a change at next sign-in
- Rank rule for staff accounts — nobody edits, resets, deletes or grants a role above their own (only an Owner manages Owners; while there's no active Owner, an Admin may grant Owner)

REPORTING & ANALYTICS
------------------------
- Analytics page in tabs (Overview, Revenue, Members, Subscriptions, Events, Operations) with one period picker for the whole page: this or last week, month, quarter, year, last 12 months, or custom dates
- Tonight's attendance overview
- Period headline: visits, different visitors, first-time visitors, revenue and Regular subscribers, each compared with the same stretch of the period before
- Revenue by payment method for the chosen period
- Event comparison for the chosen period (headcount against the usual for its type, first-timers, subscribers, comps, prepaid no-shows, revenue, revenue per head), with CSV export, plus the average night by event type and by day of the week
- Retention: first-visit return rate (30/60/90 days), month-by-month cohort grid, guest conversion, record-to-subscriber funnel, and a lapsed-regulars list with adjustable thresholds and CSV export
- Subscription health: new, renewed, returned and not-renewed subscribers per month with a twelve-month chart, subscriber usage against the price of a month, and members who could subscribe and haven't (with a Members list filter)
- Door and operations: nightly peak occupancy against capacity, arrivals by hour, length of stay (leaving out departures stamped by auto-depart), and check-in channel mix (desk, kiosk, prepaid, staff self check-in, imported); peak occupancy also on the event comparison
- Staff and conduct: desk corrections (including payment methods fixed at the desk), Desk Undo by kind (with how many needed a PIN), desk PIN approvals by approver (comps with the entry waived, and undos; an event showrunner marked as such), wrong desk PINs by approver (with lockouts and how many desk logins tried; every refusal kept in an append-only `desk_pin_failures` ledger), register variance by who closed, staff shifts worked and task ticks, and conduct counts (behavior notes, bans, watchlist) with a trend
- Tiles that open the list behind them (first-time visitors, subscribers, a category's members, vouchers, register shifts, desk undos); a club-wide Desk undos list under Records (Manager+), filterable by kind, who undid it, PIN approval and date; Members list "First visit" filter and Subscriptions "Covers the month of" filter
- Per-event-type and per-category breakdowns for the chosen period
- Revenue, attendance and new-member trends by week or month (Event/Subscription/Rental/Other), each repeated as a table for screen readers
- Voucher liability (outstanding credit owed)
- Subscription overview (active counts + revenue)
- Add-on revenue breakout
- Door discounts given by discount, with what came off entry; visits by price tier, with the average tier price
- Comp cost aggregation by reason
- Register variance trend
- Membership growth/composition (new members, category mix)
- Register shift revenue breakdown (Event/Subscription/Other)

SETTINGS & CONFIGURATION
---------------------------
- Membership Settings page (subscription threshold and optional eligibility window, probation period and guests-during-probation, venue capacity, opening float, event window buffer, week start, age of majority / alcohol-flag age, watchlist notify label, House Policy wording for the desk's banned / watchlist / under-age bars (Admin+), email-required-at-sign-up, currency code, PII-hide default)
- Owner-only organization display name — rebrands the admin panel (header/tab/login) for a club running this software under its own name; falls back to the default app name when unset
- Feature Flags page (vouchers, add-ons, showrunner comp requests, manager perk, suspensions, pool, prepay, day passes for later events, register shifts, cash envelope reminder on closing the box, cash for electronic payments, showrunner payouts, instructor payouts, visit notes, behavior notes, guests); turning one on sends setup reminders to the notification bell, linking to each screen still needing setup
- Role Labels page — relabel any of the seven role names for display (e.g. rename "Showrunner"/"DM" to a club's own terminology) without touching the underlying permission hierarchy
- Payment Methods settings (with register-shift requirement flag, and whether each method is offered at the Check-In Desk — "Other" is off by default)
- Comp Reasons settings (with optional voucher-grant amount)
- Add-Ons catalog (with overnight-stay flag)
- Categories settings (with protected-name safeguards)
- Skills catalog

DATA IMPORT/EXPORT
---------------------
- Prepay List bulk upload
- Skills bulk uploads on Skills (each with a template and a check-only dry run): add skills to the catalog (Manager+), and tag members with active skills (Admin+, the same gate as tagging by hand; tags are only ever added); existing skills and tags are skipped
- Shift bulk upload on Staffing (Manager+, with a template and a check-only dry run): Setup and extra shifts across many events, one per row (event date, plus its name when two share a date); standard shifts stay on each event's Set standard shifts; a shift already on its event is skipped
- Comp List bulk upload (Manager+, with a template and a check-only dry run) — each row names a member and an active comp reason; anyone already on the list is skipped
- Staff account bulk upload (Admin+, with a template) — each new account gets a random temporary password, downloaded once as a CSV, and must choose its own at first sign-in; existing emails are skipped
- Member status CSV export
- Bulk-email list CSV export

OPERATIONS
------------
- Nightly database backup job
- Member & event data reset (`php artisan data:reset`, or Owner-only on the Technical page
  behind a typed confirmation) — backs up first, then deletes every member, event and their
  history while keeping staff accounts and configuration; nothing is deleted if the backup fails
- Demo data seeder for local development
- Windows Task Scheduler-driven commands (no Laravel scheduler)
- `scripts/deploy.ps1` — one-command update on a Windows box (stop server, pull, install
  dependencies, migrate, rebuild caches, restart)
- Upstream Updates page (Admin+, opt-in) — shows pending commits from a configured
  upstream remote; a "Run update now" button triggers a deploy via an already-registered
  Windows Scheduled Task, fully detached from the request
- Optional local-HTTPS support for the Apache deploy tooling (`-EnableTls` on
  `setup-apache.ps1`, plus a client-side local-CA trust helper)
- HSTS header sent automatically once a request is served over HTTPS
