# Configuring Portico for your club

`php artisan migrate:fresh --seed` ships a deliberately small starter set — membership
categories, an `event_types` list, example subscription plans, a few `comp_reasons`,
paperwork types, and payout tiers. **Almost everything below is edited in the admin panel
at runtime** by a Manager, Admin, or Owner — no code change, no redeploy. Set the handful
of `.env` values, then work through the settings screens once.

See also: [`README.md`](../README.md) (install), [`docs/DEPLOYMENT.md`](DEPLOYMENT.md) (LAN
deployment), [`docs/BLUEPRINT.md`](BLUEPRINT.md) (the domain rules), and
[`docs/FEATURES.md`](FEATURES.md) (feature inventory).

---

## Name & branding

- **`APP_NAME`** in `.env` — used in the browser tab, mail, and as the panel brand by
  default.
- **Displayed organization name** on `/admin/membership-settings` (`org_name`, Owner only)
  — overrides the panel brand shown in the sidebar without touching `APP_NAME`. Leave it
  blank to fall back to `APP_NAME`.
- **Organization logo** on the same page (`org_logo_path`, Owner only) — PNG, JPG or WebP up
  to 1 MB, shown instead of the name in the panel header and on the login page, and in place
  of the Portico wheel on the kiosk screen. Pick one that reads on both light and dark
  backgrounds. Stored on the `public` disk under `storage/app/public/branding`, so it needs
  `php artisan storage:link` (the deploy script runs it). Leave empty to show the name.
- The admin footer links to the canonical Portico repository. If you deploy a **modified**
  version, the AGPL requires you to offer that source to your users — point the link at
  your own fork (`resources/views/filament/admin/footer.blade.php`).

## Roles & their labels

Seven fixed, nested roles — `Showrunner ⊂ Volunteer ⊂ DM ⊂ Door ⊂ Manager ⊂ Admin ⊂
Owner` — enforced with plain Laravel policies and gates keyed on `users.role`. There is no
permissions package and the hierarchy is not configurable.

What *is* configurable is the **display name** of each role. `/admin/role-labels`
(Manager+) aliases what staff see without changing the enum cases, the hierarchy, or a
single gate. `Showrunner` and `DM` ship with generic defaults ("Event Lead" and "Monitor")
precisely so a club that dislikes that jargon can rename them.

Create real staff accounts under **Users** (`/admin/users`, Admin+) and stop using the
seeded admin login for day-to-day work.

## Settings screens

All are Manager+ unless noted. In the left nav they share one entry, **Club setup** (under System, `/admin/club-setup`), whose own side menu groups them exactly as listed here. The rail shows Club setup only to someone who can open at least one of them.

### Desk & Money

| Screen | What it's for |
|---|---|
| **Subscription Plans** | Regular / Pool plan price and per-visit credit, effective-dated — edit the price and a new row takes effect without rewriting history. |
| **Payment Methods** | The tender types offered at check-in. `code` is immutable once created (historical rows store it). `requires_register_shift` marks a method that needs an open cash drawer and counts toward reconciliation. `one_time_only` marks a method usable once per member ever (e.g. a promo). `icon` (picked from a short list) shows beside what someone paid in the desk's Checked in tonight list; blank shows none. |
| **Add-Ons** | Priced extras sold at check-in (room rental, sleepover, …). `subscribable` gives an add-on a monthly plan + day pass (this is how Pool works). `is_overnight` keeps a guest visible on Active Patrons past their event. An add-on can be waiver-gated via Paperwork Types. |
| **Comp Reasons** | The reasons a Manager can waive one visit's entry fee. Ships with Presenter, Volunteer, and Guest of a staff member. A `grants_voucher_amount` auto-issues a reward voucher once that event ends (run `vouchers:grant-comp-rewards`). |
| **Door Discounts** | Fixed amounts Door staff can take off one visit's entry at check-in, e.g. *Food donation — $5*. Comes off the entry still owed after subscription credit or a comp, never below zero; pool and add-ons are not discounted. Each use is snapshotted on the visit (`attendance_discounts`). Manager+ edits the list; with none active, the desk's Discount field is hidden. |
| **Registers** | The physical cash drawers/tills. Only relevant if `register_shifts_enabled`. |
| **Rooms** | Rooms a member can book for a private rental at the Check-In Desk: an hourly rate, how many people the price includes, a fee for each extra person (per hour or once), and the minimum and maximum hours. Bookings keep the prices they were made at. Turn a room off rather than deleting it. Only shown while Private room rentals is on (Feature Flags). |

### Members & Events

| Screen | What it's for |
|---|---|
| **Categories** | Membership categories and their flags (`is_comped` = never charged entry; `one_time_payment_exempt` = may pay entry with a one-time payment method on every visit). **Prospective, Guest, and Irregular are protected** — business logic matches them by name, so they can't be renamed or deleted (everything else about them is editable). |
| **Paperwork Types** | Waivers/forms a member signs. `required`, `renewal_months`, and `gates_add_on_id` (e.g. a Pool Waiver that gates the Pool add-on). |
| **Skills** | A tag catalog (e.g. "First aid", "DJ"). Assigning a skill to a member is Admin+; editing the catalog is Manager+. |
| **Event Types** | Social, Class, Munch, … Each event picks one. Its **Instructor Pay Rates** tab sets per-head instructor pay (only if `instructor_payouts_enabled`). |
| **Shift Roles** | The jobs staff are scheduled for (Door, DM, Bar, Setup…) and who can work each, separate from login roles. Admin+, only shown while Staff scheduling is on. Turn a role off rather than deleting it; one with shifts on events can't be deleted. Turn off *Put on event shifts* for a role that isn't scheduled, such as Cleaning: it works its task list weekly. |
| **Task lists** | Each shift role's standard tasks (Staff admin, Manager+), optionally in an area. A scheduled role's list is worked each shift, an unscheduled role's each week. |
| **Task proposals** | Tasks staff proposed for their roles (Staff admin, Manager+), with the up and down votes from others who work the role. Approve one onto the standard list, or decline it with a reason; the proposer is notified either way. |
| **Task areas** | Where tasks are done (Bathrooms, Main floor…), with notes on how each is handled (Staff admin, Manager+). |
| **Showrunner Payout Tiers** | Headcount bands for the Showrunner's commission (only if `showrunner_payouts_enabled`). Percentage bands stack like tax brackets on the entry fee (e.g. attendees 36–100 at 10%, 101+ at 15%), or on an event with price tiers on what each attendee in the band paid, numbered by arrival; a voucher band pays a flat amount for a small event (e.g. up to 35). |

### System

| Screen | What it's for |
|---|---|
| **Users** | Staff accounts and their role. Password strength is enforced; you can't lock yourself or the last Owner out. "Require password change at next login" forces a user to set a new password before doing anything else in the panel. How far Door logins reach at the desk is set once for the club on Membership Settings (below). For one trusted Door login, **Comp any reason without a PIN** and **Desk Undo for any member without a PIN** let it do either on its own, like a Manager. Managers set their 4–6 digit desk PIN on **My account**; five wrong tries lock it for 15 minutes. With the **Showrunners approve comps at their own event** feature flag on, an event's showrunner (a login linked to the member set as its showrunner) can also set a desk PIN and approve a comp at that event only, never a Desk Undo. |
| **Feature Flags** | Turn optional features on/off — see below. |
| **Membership Settings** | The operational tunables — see below. |
| **Role Labels** | Per-role display-name aliases — see "Roles" above. |
| **Technical** | Environment info and last-run status of the scheduled commands, with buttons to run the backup and comp-reward jobs on demand. |
| **Upstream Updates** | Admin+, only shown if this fork tracks an upstream remote (see below). Shows pending upstream commits, and optionally a button to trigger a deploy. |

## Membership Settings

`/admin/membership-settings` (Manager+). Every value is seeded from a sensible default; you
rarely need to touch most of them.

![Membership Settings](screenshots/membership-settings.jpg)

### Organization

| Setting | Default | Notes |
|---|---|---|
| Displayed organization name | *(blank)* | Panel brand override — see "Name & branding". |
| Organization logo | *(none)* | Owner only. Replaces the name in the panel header, the login page and the kiosk — see "Name & branding". |
| Language | *(blank — server default, English)* | The admin panel's language for everyone on this install. Lists only languages that have a `lang/{code}.json` translation file; with none installed, English is the only choice. Names you enter yourself (categories, comp reasons, plans, …) are never translated. |
| Currency code | `USD` | A 3-letter ISO 4217 code, used everywhere a money figure is shown — the check-in desk's live totals, every Analytics widget, and every money column in the admin panel. |
| Week starts on | *(blank — follows the language; Monday in English)* | First day of the club's week, for the "This week" and "Last week" periods and the weekly trends on Analytics. |
| Staff schedule week starts on | *(blank — same as Week starts on)* | First day of each week on the staff schedule (e.g. Thursday for a Thursday–Wednesday rota). Only matters with Staff scheduling on. |
| One-shift nights | *(none)* | Days whose events get one whole-night shift by default instead of Open and Close (e.g. Sunday–Thursday). Any event can be changed on Staffing. |
| Handover between Open and Close (minutes) | 30 | Close starts this long before Open ends, so the shifts overlap. |
| Monthly shift requirement | 3 | Shifts each staff member is expected to work a month, counted on Shifts Worked. 0 = no requirement. |
| Voucher per extra shift | *(blank)* | What **Grant voucher** on Shifts Worked starts at, per shift beyond the requirement; the Manager can change it each time. Blank: they type the amount. |

### Admission & membership

| Setting | Default | Notes |
|---|---|---|
| Age of majority | `18` | `AdmissionPolicy` blocks a member below this age outright. Jurisdiction-specific. |
| No-alcohol / mark-hand age | `21` | A member below this age (but at or above "Age of majority") is admitted but flagged. Set equal to "Age of majority" to disable the flag. |
| Subscription eligibility threshold | `5` | Attended-events count that unlocks a subscription. |
| Count attended events from the last (months) | *(blank — all-time)* | Only events attended within this many months count toward the threshold. A member flagged "Subscription eligible" by hand stays eligible. |
| Probation period (days) | `90` | Never blocks admission or changes pricing. A member on probation can't register a guest, unless "Allow guests during probation" (Guests) allows it. |
| Require email at sign-up | on | Whether the Check-In Desk requires an email when a Prospective finishes sign-up or a guest is registered. Name is always required. |

### Guests

| Setting | Default | Notes |
|---|---|---|
| Allow guests during probation | off | Lets a member still on probation register a guest at the Check-In Desk. |
| Max guests per member per night | *(blank — no limit)* | How many new guests one member may register in a night, counted from when they checked in (a late event doesn't reset it at midnight). Returning guests who check in under them don't count. |
| Visits needed before bringing a guest | *(blank — no minimum)* | How many arrived visits a member needs before tonight's to register a guest. Tonight's visit doesn't count, so 2 means from their third visit on. Visits from before these records (`prior_visits`) count. |
| Move a guest on when their follow-up is sent | on | When a guest is marked "follow-up sent" on the Members list, moves them out of Guest into the category below. Off, they stay a Guest and only the follow-up is recorded. |
| Category after follow-up | *(blank — Irregular)* | Where a guest goes once their follow-up is sent. If the chosen category is later deleted, Irregular is used. |
| Private rentals can bring guests | on | Lets the people in a member's private rental include non-members, registered at the desk as the renter's guests (only the renter can register them there, the nightly guest limit doesn't apply, and probation still does). Off, everyone in the group must already be a member: a Guest-category member is turned away at a rental. Only matters while Private room rentals is on. |

### Watchlist

| Setting | Default | Notes |
|---|---|---|
| Watchlist: who staff notify | *(blank — uses `WATCHLIST_NOTIFY_LABEL`)* | Where staff post a heads-up before admitting a watchlisted member; the desk shows "Notify …" and asks staff to confirm. Blank falls back to the `.env` value (default "the staff channel"). |
| Watchlist probation | Same as new-member probation | When an Owner takes a member off the watchlist, they can start a probation, and staff see "Recently off watchlist" at the desk and on Active Patrons. "Same as new-member probation" uses the probation period and guest rule above; **Custom** sets its own length in days and whether it blocks guests (off by default: informational only); **Off** disables it. |

### House Policy

What the Check-In Desk's status bar says, in the club's own words, for four situations: **banned**, **on the watchlist**, **under the age of majority** and **under the no-alcohol age**. Each has a **Headline** (the bar's big line, up to 120 characters) and a **What to do** line under it (up to 255). Every field starts blank, which keeps the shipped wording (shown as the field's placeholder), so upgrading changes nothing. `:age` fills in that situation's age from Admission & membership, and `:label` the watchlist's "who staff notify".

It's wording only. Who gets in, the bar's color and the watchlist's "I have notified" tick-box don't change. A deceased member and a banned member's one-night exception keep the shipped wording. Everyone at the desk sees this text, so don't put names or ban/watchlist reasons in it; those stay Manager+ as before. **Admin and Owner** can change it; a Manager sees it read-only.

### Events & check-in

| Setting | Default | Notes |
|---|---|---|
| Venue capacity | *(blank)* | Building-wide occupancy cap across concurrent events. **Blank = not enforced.** |
| Event window buffer (minutes) | `15` | Slack around an event's start/end for the check-in picker (also handles an event running past midnight). |
| Check-in closes before the end: overnight / same-day events (minutes) | `60` / `30` | The default check-in close time for a new event, this many minutes before it ends; "overnight" is an event that runs past midnight. Each event can override it. After the close, the desk and kiosk take no new check-ins; marking prepaid arrivals still works. Changing this doesn't move events already saved. |
| Desk refund window (minutes) | 30 | How long after someone checks in the desk's "Refund visit" is offered, and how long Door can use Desk Undo. After that a Manager handles it. Only matters with "Door can refund a visit soon after check-in" or "Desk Undo screen" on. |
| Let a first visit check in after close | on | The desk can still check in someone on their first visit (e.g. a new member finishing paperwork) after check-in has closed. Off, check-in closes for everyone. The kiosk is always closed after close. |
| Archive events after (days) | `30` | How long after an event ends "Archive events automatically" archives it. Until then its tabs stay open for corrections, visit removals and comp approvals. Only matters with that flag on. |

### Check-In Desk

| Setting | Default | Notes |
|---|---|---|
| Searchable member fields | `Username` | Which fields the member search boxes match on, and what shows in member dropdown labels. |
| Check-in desk display name | Preferred name | What the desk shows once a member is selected (greeting line, checked-in roster, voucher labels, sponsor note): preferred name, full name or username. Falls back to username when the chosen field is blank. |
| Default cash drawer opening float | *(blank)* | Pre-fills the opening count when a shift is opened. |
| Comp entry at the desk | Door-allowed reasons only | Which comp reasons every Door login may use: *Door-allowed reasons only*, *Any reason, with a Manager's PIN* (any other reason needs a Manager, or tonight's showrunner where allowed, to pick their name and type their desk PIN at the desk; the visit records who approved), or *Any reason*. Admin+ changes it; Managers see it. A trusted login can be let comp any reason without a PIN on the Users page. |
| Desk Undo for any member | Not allowed | Whether Door logins can undo like a Manager (any member tonight, past the undo window, voiding a paid check-in included): *Not allowed*, *With a Manager's PIN*, or *Allowed*. Admin+ changes it. A trusted login can be let do it without a PIN on the Users page. |

### Members list & Active Patrons

| Setting | Default | Notes |
|---|---|---|
| Hide personal info by default on the Members list | on | Whether the Members table masks name/DOB/email until "Show personal info". |
| Show staff roles on Active Patrons | on | Active Patrons notes which staff are signed in ("Also in the building"). Off lists their names without each person's role. |

### Kiosk (collapsed)

| Setting | Default | Notes |
|---|---|---|
| Kiosk "Show on kiosk" time (seconds) | `60` | How long the kiosk tablet shows a member's code sent with "Show on kiosk" (10–300). Only matters while "Show codes on the kiosk" is on. |
| Kiosk "checked in" message time (seconds) | `4` | How long the kiosk shows "checked in" / "already checked in" before it's ready for the next person. |
| Kiosk problem message time (seconds) | `7` | How long the kiosk shows any other result, such as "see staff" or "code not recognized". |
| Kiosk ignores a repeated code for (seconds) | `8` | So a code still held up to the camera isn't scanned twice. A different code scans right away. |
| Kiosk camera rests after (seconds) | `0` | Saves the tablet's battery: after this long with no code held up, the kiosk turns its camera off and shows "Tap to check in"; a tap turns it back on. `0` keeps the camera on all night. |
| Kiosk plays a sound with each result | off | A rising chime when someone is checked in, a lower tone when they need the front desk. The tablet's own volume sets how loud; some tablets stay silent until the screen has been tapped once after the page loads. |
| Kiosk scans allowed per minute | `30` | The kiosk's rate limit; past it, the tablet asks the member to wait. It stops anyone guessing codes. Can't go below 30. |
| Kiosk codes emailed per click | `50` | How many subscribers one click of "Email kiosk codes" (Subscriptions) sends to. Lower it if a slow mail server times the page out. |

### Updates & deploy (collapsed)

| Setting | Default | Notes |
|---|---|---|
| Upstream remote / branch | *(blank)* / `main` | A git remote already added on the server (this app never runs `git remote add` itself) that this fork tracks for updates. |
| Deploy Scheduled Task name | *(blank)* | The exact name of a Windows Scheduled Task, already registered on the server, that "Run update now" fires — see [`docs/DEPLOYMENT.md`](DEPLOYMENT.md) §7 "Web-triggered updates". |

## Feature Flags

`/admin/feature-flags` (Manager+). Every flag defaults **on** except the ones marked *(default off)* below: an
opt-in desk behavior, the kiosk (it needs a tablet set up first), or the upstream-update pair,
which has nothing to do on a fresh install with no upstream remote configured. **A flag stops *new* writes
— it never hides data already collected**, so turning one off after use leaves existing
records intact and reviewable.

![Feature Flags](screenshots/feature-flags.jpg)

Turning a feature **on** sends whoever saved it a notification (the bell) for each setup step it still needs, such as a Pool price or a linked waiver, with an **Open** button to the right screen. Steps already done are skipped.

| Flag | Off means |
|---|---|
| Vouchers | No Vouchers resource and no voucher redemption at check-in. |
| Event Add-Ons | No Add-Ons resource and no add-on selection at check-in. |
| Showrunner comp requests | No Showrunner Comp Requests page or Comp Requests tab on Events. |
| Showrunners approve comps at their own event | *(default off)* Only a Manager's PIN approves a comp for a Door login set to *Any reason, with a Manager's PIN*. When on, the event's own showrunner (a login linked to the member set as its showrunner) can also set a desk PIN on My account and approve a comp at that event, any active reason, never a Desk Undo. Comped entries don't count toward their payout. |
| Manager & Owner subscription perk | No monthly free-subscription grant from the Subscriptions list. |
| Suspensions | No "Suspended until" date on a banned member — permanent bans only. |
| Pool | No pool fee on events, Pool subscriptions, or pool day passes for anything newly created (existing pool coverage is untouched). |
| Door-ahead prepay | No per-event "Allow prepay ahead of the door" toggle or Prepay List tab. |
| Register shift tracking | No cash-drawer section at check-in and no Register Shifts / Registers resources. |
| Cash envelope reminder | *(default off)* Closing a box shows only the variance. When on and cash was collected, the confirmation stays up and tells staff to envelope the night's cash with its Entry / Other amounts and the event(s) or date, with subscription cash and each event's prepaid cash in envelopes of their own. Reminder only, nothing saved. |
| Cash for electronic payments | *(default off)* Adds "Cash for an electronic payment" to the desk's Cash box: someone pays by Venmo (or another non-cash method) and gets the same amount in cash. The cash comes off the box's expected count and the money received is listed apart from takings; it isn't revenue. A method's transaction fee is added to what they send. No effect while register shift tracking is off. |
| Subscription cash in its own envelope | The envelope reminder puts subscription cash in the night's envelope, listed as its own amount, instead of a separate envelope labeled with the date. Only changes what the reminder says; no effect while the reminder is off. |
| Hold desk prepay cash for its event | Cash the desk takes for a later event stays in tonight's box and is counted with it. When on, it goes in that event's prepay envelope and the box's expected count leaves it out. Only affects payments taken from then on. Cash recorded on an event's Prepay List is always held for the event. |
| Showrunner door commission | No Showrunner Payout Tiers resource or commission breakdown on events. |
| Instructor per-head pay | No Instructor Pay Rates tab on Event Types or instructor payout breakdown. |
| Patron visit notes | No visit-note column on Active Patrons. |
| Patron behavior notes | No adding new behavior notes on Active Patrons (existing ones stay reviewable by Manager+). |
| Guests | No "Register a guest" on the Check-In Desk. Guests already registered keep their records and can still check in. |
| Day passes for later events | *(default off)* The Check-In Desk sells a day pass (e.g. Pool) only for tonight's events. When on, it also offers any upcoming event; that money goes into tonight's box, not held for the event. |
| Door can rename usernames | *(default off)* Only Manager+ can rename a username, from the member's page. When on, Door gets a "Rename username" button on the Check-In Desk, and each Door rename notifies every active Manager+. |
| Pick the event again for each member | *(default on)* On the Check-In Desk, picking a different member puts Event back to tonight's event, or blank when several events overlap, unless the member is already on exactly one of tonight's events (then that one). Stops one person's event carrying over to the next. Off, Event stays on the last pick. |
| Door can refund a visit soon after check-in | *(default off)* Adds "Refund visit" to the Check-In Desk for someone who leaves straight after checking in (within the Membership Settings window, default 30 minutes, while the shift is open). Everything paid for the visit is refunded; the visit stays on record, marked departed, with the reason as a behavior note; Owners are notified. Visits paid ahead or with voucher credit go to a Manager. |
| Desk Undo screen | *(default off)* No Desk Undo. When on, a Desk Undo screen (and an "Undo…" button on the Check-In Desk) takes back a mistake on the last member you served: a desk refund given by mistake (they're back in, paid; collect the money again), a departure recorded by mistake, a subscription or day pass sold by mistake (hand the money back), or a whole check-in (the visit is voided so they can check in fresh; a subscription or day pass only that visit used goes with it). Door staff can undo within the desk refund window (Membership Settings) while the register shift is open; Managers and above can pick any member checked in tonight. Visits paid ahead, on the Prepay or Comp List, paid with vouchers or with a behavior note of their own go to a Manager's usual tools. Each undo needs a reason, is kept on the member's Desk undos tab, and the Owners are notified. |
| Archive events automatically | *(default off)* Events are archived only by hand. When on, the daily `events:archive-ended` task archives each event once it ended longer ago than "Archive events after (days)" (30 by default), recorded as the system user. Upcoming events are never touched; archived events still count in every report, and Unarchive puts one back. |
| Door can change preferred names | *(default off)* Only Manager+ can change a preferred name (member page, or the desk button). When on, Door gets a "Change preferred name" button on the Check-In Desk too. Not logged. |
| Kiosk check-in | *(default off)* No kiosk: no "Kiosk QR code" button at the desk or on the member page, and the kiosk page answers "not found". When on, a member scans their code at a tablet and is let in only when they owe nothing; anyone else is sent to the desk. With it on, Admin+ gets a **Set up a kiosk tablet** button on this page, which makes the link to open on the tablet; making a new one stops a tablet already set up until it opens the new link. Setting up the tablet: [`docs/DEPLOYMENT.md`](DEPLOYMENT.md) "A kiosk tablet". |
| Check in staff when they sign in | *(default off)* Signing in does nothing extra. When on, a login linked to a member (My account or Users) checks that member in to tonight's event when they owe nothing: a subscription, a comped category, the host or a free event. Money due, two events at once, check-in closed or full, or a watchlist or ID check tells them to go to the desk (a notice and the bell) and notifies the Door staff signed in. Signing in when no event is running does nothing. |
| Report a problem from the desk | *(default off)* No button. When on, the Check-In Desk has **Report a problem**: staff describe what went wrong and it saves what the desk is showing, without names, contact details, date of birth, notes or reasons, under Records > Reports & suggestions (Manager+). Reports already saved stay readable with it off. A new report rings the bell for every active Manager+. To let a Manager post a report as a GitHub issue, set `ISSUE_REPORTS_GITHUB_REPO` (`owner/name`) and `ISSUE_REPORTS_GITHUB_TOKEN` (a fine-grained token for that one repository with only Issues: Read and write) in `.env`, then `php artisan optimize`. |
| Suggest an improvement | *(default off)* No menu item. When on, every signed-in role has **Suggest an improvement** in the user menu (top right). It saves the note with the page it was sent from and the sender's role, rings the bell for every active Manager+, and appears under Records > Reports & suggestions. There Manager+ uses **Change status** (Considering, Planned, Done, Not doing) on any suggestion or problem report, with an optional note; the sender gets a notification each time the status changes. The list shows open items by default. Volunteer+ also gets **Suggestions** (My work): every suggestion, without who sent it, with its status and the note left with it, most votes first; **+1** adds a vote (again takes it back), never on your own. Suggestions already saved stay readable with it off. |
| Staff scheduling | *(default off)* No staff scheduling pages in the navigation. When on, Admin+ sets up shift roles and who can work each (or *Anyone can work it*, for Setup). **Staffing** (Staff admin, Manager+) lists each schedule week's events with their shifts; picking one sets its standard shifts — **Open and Close** (Close starts the handover time before Open ends and runs to the end) or **one shift for the whole night** (the default on the *One-shift nights* in Membership Settings) — with how many people each role needs, plus **Setup** and **Extra** shifts with their own times and label. A duplicated or repeated event copies the shifts. Anyone with a shift role gets **My availability** (My work): for each shift of their roles, one schedule week at a time, *Preferred*, *Available* or *No*, plus a note for the week; an answer can be changed until the shift starts or its week is published. Manager+ can open it too and pick a **Person** to enter availability for someone who doesn't use the app; each answer shows who entered it. Each night with an event also asks *If you're not on a shift this night*: **Off** (I'll be there) or **Out** (I won't be). Admin+ gets **Staff schedule** (Staff admin): each shift's picker lists the people who can work its role with their answer, best first; a shift takes no more people than it needs and nobody can be on two overlapping shifts. Staff see nothing until **Publish week**, which notifies everyone on it with their shifts; after that each change notifies the person it affects. Staff read the published week on **My shifts** (My work; anyone with a shift role or a shift, and Admin+): every shift with who's on it and open spots, their own marked *You* and listed at the top. A week that isn't published shows nothing. The notifications' **View schedule** opens the week on My shifts. **Grid view** (My shifts, and the Staff schedule with drafts) lays the week out like the paper schedule: Open and Close columns for each night that has them (usually Friday and Saturday), a row per role, setup, resets and other shifts on the right, weekday one-shift nights underneath, and who's Off or Out each night; **Print** prints it. A scheduled shift is marked **worked** when the person signs in from an hour before it starts until it ends, or by a Manager+ with **Who worked** on the Staffing page (which can also add someone who covered). **Shifts Worked** (Staff admin, Manager+) shows each person's shifts worked a month against the *Monthly shift requirement*: short, met, and how many beyond it. Only roles with *Counts toward the monthly requirement* (Shift Roles; off for e.g. Host) count. For anyone beyond it, a Manager+ uses **Grant voucher** to recognize it: a voucher on their linked member record (the amount pre-filled from *Voucher per extra shift*, editable, plus a note), once per person per month. Needs Vouchers on and the login linked to a member. |
| Private room rentals | *(default off)* No Rooms list and no private rental booking. When on, Manager+ sets up rooms and their prices, and a "No private rentals" flag appears on members (Manager+, with a reason, logged). Door+ gets **Book a private rental** on the Check-In Desk member card: room, date, start time, whole hours and how many people are coming, with the total shown before booking. A member with "No private rentals" set, or who couldn't get in at all (banned, under the age of majority), can't book, and a room can't be booked twice at the same time. Each booking adds its own event for that time, with the renter as host; the kiosk, check-in on sign-in and the desk's default event ignore it. The renter's upcoming bookings list on their member card, and every booking is on the Door+ **Private Rentals** page (Front of House); both offer **Change** (date, start time, hours, headcount, at the prices it was booked at) and **Cancel booking** (frees the room and archives the rental's event; refused once someone has checked in). On the day of the rental, **Collect payment** on the member card takes the total through the desk's register like any desk sale (cash only with a box open, the method's fee added); the box, envelope reminder, variance math, Register Shifts and the monthly revenue chart show it as its own **Rental** amount. A paid booking is locked: Manager+ can **Cancel and refund** it from the member card, with a reason, the money going back out by the method picked. The group checks in to the rental's event at the desk: the room's included people, or the headcount booked when that's more, get in free (*Private rental* coverage), first come, first served, with the renter counting as one; after that each person pays the extra-person charge, which a subscription doesn't cover and which counts as Rental revenue. Below Due, the desk shows how many covered spots are used. Admission and capacity work as usual. |
| Auctions | *(default off)* No auctions. When on, an Admin can turn on **Auction at this event** on an event's form, and a Manager lists its lots on the event page under **Auction lots** (lot number, what it is, who donated it, silent or live). On the night, Door+ uses the **Auction** page (Front of House): record each lot's winner by bidder number, which is the member's member number, with the winning bid, as it sells or from the bid sheet at close (typing the number shows whose it is). **Check out a bidder** adds up every lot they won and takes one payment through the register picked on the Check-In Desk (cash only with a box open, the method's fee added); the box, envelope reminder, variance math, Register Shifts and the revenue chart show it as its own **Auction** amount. A winner can be changed until the lot is paid; a Manager+ can then **Reverse checkout**, with a reason, giving the money back and leaving the lots unpaid. At an auction event the Check-In Desk shows **Bidder #N** on the member's card and in the check-in message (numbering a member who has none), and the kiosk adds "Your bidder number is N" to its welcome, so a member can scan again to find it. **Print bidder signs** on the Auction page prints one sign, big number and name, for everyone checked in or prepaid. **Print bid sheets** (Auction page and the event's Auction lots tab) prints one paper bid sheet per silent lot, with its number, title and donor filled in and 20 lines for bidder number and bid, plus a blank sheet for anything added on the night. Bidding itself stays on paper. Training mode applies. Turning it off hides the page and stops new lots, but lots already recorded stay on their event. |
| Kiosk admits subscribers only | The kiosk also lets in anyone else who owes nothing tonight, such as a comped category or the event's host. When on, only a member with an active subscription for the event's month. Anyone with something to pay, a watchlist or ID check is always sent to the desk. Needs Kiosk check-in. |
| Show codes on the kiosk | *(default off)* No "Show on kiosk" button. When on, staff can put a member's code on the tablet for them to photograph (time set on Membership Settings); anyone at the tablet can see it while it's up. Needs Kiosk check-in. |
| Upstream update checking | *(default off)* No Upstream Updates page and no scheduled git fetch. Only useful if this fork tracks an upstream remote. |
| Web-triggered deploy | *(default off)* No "Run update now" button on Upstream Updates. Also needs a Deploy Scheduled Task name configured and a Scheduled Task registered on the server — see [`docs/DEPLOYMENT.md`](DEPLOYMENT.md) §7 "Web-triggered updates". |

## `.env` you'll actually set

Most of `.env.example` is stock Laravel. The values that matter for a real install:

```
APP_NAME="Your Club"
APP_ENV=production
APP_DEBUG=false
APP_URL=http://checkin.yourclub.lan
APP_TIMEZONE=America/Chicago          # your local zone

DB_DATABASE=portico
DB_USERNAME=portico
DB_PASSWORD=...

# Required outside local/testing — the seeder refuses to ship a guessable admin.
ADMIN_EMAIL=you@yourclub
ADMIN_PASSWORD=a-real-password

WATCHLIST_NOTIFY_LABEL="your #members channel"   # default for the watchlist warning; Membership Settings can override it
SYSTEM_USER_EMAIL=system@yourclub.internal       # attributes automated grants

BACKUP_DESTINATION="D:/backups/portico"          # a folder that syncs off the machine
BACKUP_PREFIX=yourclub
# MYSQLDUMP_PATH="C:/Program Files/MariaDB 12.3/bin/mysqldump.exe"

MAIL_MAILER=log     # deferred — post-event notifications only deliver once you wire a real transport
```

## Scheduled commands

Portico has **no Laravel scheduler**. Register each recurring job on a timer (Windows Task
Scheduler or cron) — see [`docs/DEPLOYMENT.md`](DEPLOYMENT.md) §3:

| Command | Cadence |
|---|---|
| `php artisan backup:database` | nightly |
| `php artisan events:notify-ended` | hourly |
| `php artisan vouchers:grant-comp-rewards` | hourly |
| `php artisan events:depart-ended` | hourly (only with "Depart everyone when an event ends" on) |
| `php artisan events:archive-ended` | daily (only with "Archive events automatically" on) |

## Your first week

1. Set real **Subscription Plan** prices and review **Categories** / **Event Types**.
2. Create real **Users** for your staff; stop using the seeded admin for daily work.
3. Review **Feature Flags** — turn off anything your club doesn't do.
4. Want to explore with realistic data first? Run `php artisan db:seed --class=DemoDataSeeder`
   **on a scratch database only** — never the one you'll go live on.
