# Hostlinks Plugin — Changelog

---

## v2.11.74 — 2026-12-22

### Event edit API
- New `GET` and `PATCH /wp-json/hostlinks/v1/events/{id}` update any field the edit-event form can save. Existing endpoints and key scopes are unchanged. Grant the new `events` scope only to keys meant for this.

---

## v2.11.73 — 2026-12-18

### Calendar month totals
- An event can be excluded from the monthly header totals. Its card still shows its own paid and free counts, and it is labeled "Excluded from monthly totals." Cvent sync and reports are unchanged.

---

## v2.11.72 — 2026-12-15

### Host URL
- Editing an event and clearing Host URL fills it with the Marketing Ops event page plus that event's ID. Auto-generate on the edit form fills the field before save.
- Settings → General can replace Host URLs on events that start today or later. Past events, deleted events, and Web / Sign-in URL are left as they are.

---

## v2.11.71 — 2026-12-11

### Settings width
- Settings stays inside the admin column. The card no longer spills past the right edge and the page no longer scrolls sideways.

---

## v2.11.70 — 2026-12-11

### Settings contrast
- Settings tabs and action buttons use dark text and a visible border on the white card. Add actions use the solid blue button.
- Settings tables use a gray header and a light row stripe. The old dark gray zebra striping is gone.

---

## v2.11.69 — 2026-12-11

### Settings width
- Settings uses the full admin width on a wide screen. The card and tab content are no longer capped at a fixed pixel width.

---

## v2.11.68 — 2026-12-11

### Settings and Plugin Info
- Both pages use the Events list card layout.
- GWU Event Pages has an “Already installed on the main site” check. When it is on, the download-latest prompt is hidden.

---

## v2.11.67 — 2026-12-11

### Host URL auto-fill
- A blank Host URL is filled with the Marketing Ops event-detail page plus `?event_id={eve_id}` on create, bulk save, link save, and CVENT sync. A value already entered is left as-is. Web / Sign-in URL is unchanged.

---

## v2.11.66 — 2026-12-11

### Surveys companion
- Plugin Info can install and activate Hostlinks Surveys, the Feedback survey add-on.

---

## v2.11.65 — 2026-11-24

### EmailCraft ingest window 360 → 730 days
- Upcoming-events snapshot pushed to EmailCraft now includes the next **730** days of public classes (was 360). Cap raised from 500 to 1000 events.

---

## v2.11.64 — 2026-11-17

### CVENT Sync header
- Status key sits in the top-right column beside API calls, Dry Run, and the Events / Sync Log tabs.

---

## v2.11.63 — 2026-11-17

### CVENT Sync status key
- Events tab shows a status key for Needs Review, Auto-matched, Manual, Session, No Candidates, Unlinked, and Private + CVENT.

---

## v2.11.62 — 2026-11-17

### Events list workflow
- Search no longer submits Update/Apply on Enter.
- Editing a row auto-checks it; leaving the page with unsaved edits prompts to save.
- Delete asks for confirmation.
- Links button shows a mark when a URL is empty, unless that link is marked Ignore in the modal.

---

## v2.11.61 — 2026-11-17

### Events list toolbar
- Year/month selectors sit in the center of the header; bulk Update/Apply is on the left and search on the right.

---

## v2.11.60 — 2026-11-17

### Events list: card layout and Links modal
- Default columns are Location, Date, Type (color badge), Paid, Free, Zoom, Marketer, Instructor, Hide, Proj. Total, Links, and Actions.
- HOST / Roster / REG / Web / Email URLs and Zoom Time open from a **Links** button in a modal (full URL, Open, Copy, Save).
- Copy event moved to the row ⋮ menu. Bulk Update/Delete, search, year/month, and inline location/date/type/paid/free stay.

---

## v2.11.59 — 2026-11-16

### Admin: rounded buttons
- Hostlinks admin screens use the same 8px corner radius as Hostlinks Zoom for buttons, selects, and text fields.

---

## v2.11.58 — 2026-11-16

### Fix: stop sending unsupported expand=venues
- Event App `GET /events` and `GET /events/{id}` only support `expand=image`; `expand=venues` was a no-op that Cvent flagged.
- Venue name/city/region are read from the event payload (`venues[0].name`, `venues[0].address.city` / `regionCode`).
- `expand=attendee` on order items is unchanged.

---

## v2.11.57 — 2026-11-09

### Fix: full sync no longer re-fetches every attendee
- Identity is reused from `hostlinks_cvent_order_regs` (and an in-request cache) when name/email already exist.
- `GET /attendees/{id}` runs only for **new** registrants not yet stored on that event (expand=attendee is usually an id stub).
- Full sync should return to ~event/order-item traffic instead of ~1 call per person.

---

## v2.11.56 — 2026-11-06

### Frontend Updated stamp control
- CVENT Settings → **Frontend Updated stamp**: Off / First full sync of day / All syncs (default: first full).
- First-full mode freezes the Upcoming/Past Events `Updated:` time at the first full sync each day; incremental and single-event syncs do not move it.

---

## v2.11.55 — 2026-11-06

### New: CVENT Sync Log
- **Sync Log** tab on CVENT Sync: last 24 runs with source, mode, API calls, and changed-count totals.
- Select a run to see per-event before/after paid/free deltas (filter: all vs changed only).
- History recorded for scheduled, Sync All, Incremental, and single-event syncs (live runs only).

---

## v2.11.54 — 2026-11-06

### New: Incremental CVENT sync (up to 5 daily slots)
- Schedule slots support **Full** or **Incremental** mode (max 5/day).
- Incremental: list recent attendees (`after`/`before`), then sync only linked Hostlinks events that changed.
- Recommended schedule button: 10am full; noon / 2 / 4 / 6pm incremental.
- CVENT Sync page: **Run Incremental Sync Now**.
- Watermark tracks the last sync window for cheap mid-day runs.

---

## v2.11.53 — 2026-11-06

### New: Incremental CVENT sync probe
- Settings page: **Incremental Sync Probe** tries date-window attendees/orders strategies (read-only) and shows which event IDs map to Hostlinks — so we can validate a cheaper “today only” sync before building it.

---

## v2.11.52 — 2026-11-06

### New: Hostlinks Zoom on Plugin Info
- Companion block for **Hostlinks Zoom** (`spkldbrd/hostlinks-zoom`) with install/activate, installed vs latest GitHub version, and one-click install from the latest release zip.

---

## v2.11.51 — 2026-11-05

### Fix: Multi-time daily sync advances to the next slot
- After a morning run, the scheduler now queues the next base time (e.g. 2:00 PM) instead of jumping to tomorrow’s morning.
- Each cron event stores its slot so early offset fires (7:53 for an 8:00 base) still skip that slot.

---

## v2.11.50 — 2026-11-05

### Fix: Updated stamp shows time without re-sync
- If the stamp was still date-only, pull time from the last CVENT auto-sync log when available.
- Full auto/manual sync always refreshes the stamp with date + time.

---

## v2.11.49 — 2026-11-05

### Change: Updated stamp includes time
- Toolbar “Updated:” shows date and time (e.g. `11/05 10:14 am`) after auto or manual CVENT sync.

---

## v2.11.48 — 2026-11-05

### Improve: Daily Totals registrant modal
- Loading state shows a spinner while rows load.
- Event name links to the CVENT event home page (`evtstub`) in a new tab.

---

## v2.11.47 — 2026-11-05

### New: Multiple daily CVENT sync times
- Schedule up to **3 sync times per day** on the CVENT settings page (Add/Remove).
- Free-tier API warning plus today’s usage, remaining budget, and estimated daily calls based on scheduled runs.
- Scheduler stores measured API calls per auto-sync for better estimates.

---

## v2.11.46 — 2026-11-05

### New: CVENT Sync Review admin alert
- When events have **Needs Review**, a red **CVENT Sync Review** item with a count bubble appears in the WordPress admin bar (admins only).
- Clicking it opens CVENT Sync filtered to those rows for manual linking.
- The Hostlinks → CVENT Sync submenu also shows the count badge.

---

## v2.11.45 — 2026-11-05

### Fix: Daily Totals registrant modal names + scroll
- Opening a day modal fills blank Name/Email/Company from CVENT (and saves them) when order-item expand had id-only stubs.
- Sync also fetches full attendee records when identity is missing.
- Modal list shows ~10 rows then scrolls inside the dialog.

---

## v2.11.44 — 2026-11-04

### Change: Reports default range is Past 30 Days
- Opening Reports with no query string now defaults to **Past 30 Days** (was 1 Year / months).

---

## v2.11.43 — 2026-11-04

### Fix: Day-over-Day Trends use order dates
- Past 14/30 Days marketer trends, summary cards, and Marketer Summary now use stored CVENT **order dates** (same source as Daily Totals), not event start.

---

## v2.11.42 — 2026-11-04

### Fix: Daily Totals hover label
- Bar tooltip dataset name is **Total** (was “Company total”).

---

## v2.11.41 — 2026-11-04

### New: Click Daily Totals bar for registrant list
- Click a Past 14/30 Days bar to open a modal: Name, Email, Company, Event, Paid/Free.
- Sync now stores registrant identity on order-date rows (DB 2.10) via `expand=attendee` on order items.
- Re-sync after update so names fill in (older rows may show — until then).

---

## v2.11.40 — 2026-11-04

### New: Daily Totals by CVENT order date
- CVENT sync stores each attendee’s earliest order/registration date (`hostlinks_cvent_order_regs`, DB 2.9).
- Past 14/30 Days **Daily Totals** bar chart uses those signup dates (company-wide). Day-over-day marketer chart remains by event start.
- After update, run a CVENT sync (or Sync All) to populate order dates.

---

## v2.11.39 — 2026-11-04

### New: Past 30 Days on Reports
- Reports range dropdown includes **Past 30 Days** (same daily bar chart + day-over-day marketer trends as 14 days).

---

## v2.11.38 — 2026-11-04

### New: Company daily bar chart on Past 14 Days
- Past 14 Days shows a **Daily Totals** bar chart (company-wide, not per marketer) with the value labeled on each bar. Toggles for Registrations / Paid / Events.

---

## v2.11.37 — 2026-11-04

### New: Past 14 Days on Reports
- Reports range dropdown includes **Past 14 Days**, showing daily registration / paid / event totals for each of the last 14 calendar days (inclusive of today).

---

## v2.11.36 — 2026-10-14

### Fix: blank admin screen after “Save to Hostlinks” from New Event Queue
- Add/Convert form POST now runs on `load-toplevel_page_booking-menu` (before admin HTML), so the redirect to the new event works instead of leaving an empty content area with menus only.
- Failed inserts show an error and return to the form instead of redirecting to `edit_event=0`.

---

## v2.11.35 — 2026-10-14

### New: Allow CVENT sync for private workshops
- Edit Event → **Allow CVENT sync** checkbox. Private marketer / `| Private` locations still skip by default; check this only when a private workshop also uses CVENT registration counts.
- DB: `cvent_allow_private` on `event_details_list` (DB version 2.8). Opted-in rows appear on CVENT Sync and are included in Sync All.

---

## v2.11.34 — 2026-09-23

### Enhancement: EmailCraft ingest window 180 → 360 days
- Upcoming-events snapshot pushed to EmailCraft now includes the next **360** days of public classes (was 180).

---

## v2.11.33 — 2026-09-18

### Enhancement: session-family Sync + Session Map auto-suggest
- **Sync** on any session-mapped Hostlinks row now syncs the whole family (all siblings sharing that CVENT UUID + session codes). Order items / sessions are request-cached so one click is far cheaper than Sync All.
- **Session map** pre-fills Hostlinks dropdowns using date + name matching (same calendar day and “Webinar N” / session code in the event name, or partial title overlap). Suggestions are shown for confirmation — nothing is saved until you click Confirm & save.

---

## v2.11.32 — 2026-09-18

### Fix: session-mapped CVENT sync no longer re-bootstraps
- Status `session` is now treated as a confirmed link (with `auto` / `manual`). Sync was falling into date-match bootstrap, flipping rows to Needs Review, overwriting the CVENT title, and never counting session enrollments.
- Rows that still have a Session Code are recovered on the next Sync (status restored to Session, correct umbrella title rewritten).

---

## v2.11.31 — 2026-09-18

### New: CVENT session-code map (1 CVENT event → N Hostlinks events)
- One CVENT registration with multiple sessions (e.g. Webinar 1 / 2 / 3) can feed separate Hostlinks events.
- On **CVENT Sync**, open **Session map** on a linked row: assign each Session Code to a Hostlinks event. Sync then counts only attendees enrolled in that session (a registrant in Webinar 1 and 3 counts on both Hostlinks rows).
- Requires CVENT app scopes `event/sessions:read` and `event/session-enrollment:read` (token cache bumped so scopes refresh).
- DB: `cvent_session_code` + `cvent_session_id` on `event_details_list` (DB version 2.7).

---

## v2.11.30 — 2026-09-18

### Enhancement: Copy event + tighter Events list inputs
- Events list rows now have a **Copy** icon next to Edit. Opens Add New Event prefilled from that event (CVENT link and Paid/Free cleared).
- Events list text/number/url inputs use `padding: 0 6px` so more text is visible in narrow columns.

---

## v2.11.29 — 2026-09-15

### New: EmailCraft ingest push
- Hostlinks POSTs the upcoming-events snapshot to EmailCraft (`/api/events/hostlinks-ingest`) from the server via `wp_remote_post()`. This replaces EmailCraft’s VPS GET of `/wp-json/hostlinks/v1/email-events`, which Imunify/Cloudflare was failing with 520.
- Settings live on **Settings → Automation API** (ingest URL + key stored in a WP option; key is not in git). Header is `X-EmailCraft-Ingest-Key` only — never `X-HL-Key`.
- Pushes after event create/update/delete/cancel (and related batch/CVENT/import writes), plus an hourly safety cron. Debounced (20s) with backoff on 401/503/429. Empty lists are not posted. Public GET `/email-events` is unchanged.

---

## v2.6.9 — 2026-04-10

### Fix: Marketing Ops settings label consistency
- Dropdown option "Admins & Marketing Managers" renamed to **"Admins & Marketing Admins"** in Settings → Marketing Ops.
- Description text updated to reference "Marketing Admins" and direct users to the correct "Marketing Admins section" under Marketing Ops → Settings → User Access.

---

## v2.6.8 — 2026-04-09

### Fix: Browser autofill protection on event edit fields
- Added `autocomplete="off"` to the **date range** (`evedate[]`) and **location** (`eve_location[]`) text inputs in the Events list inline-edit form (`booking.php`).
- Added `autocomplete="off"` to the **location** text input on the full-page Edit Event form (`edit-event.php`).
- Prevents Chrome/browser autofill from silently overwriting critical event fields when editing URL or other fields on the same row.

---

## v2.6.7 — 2026-04-08

### Enhancement: GWU Event Pages download link on Plugin Info page
- Added a **"Related Plugin — GWU Event Pages"** section to the Plugin Info admin page.
- Includes plugin name, description, GitHub repo link, and a **"⬇ Download Latest Release"** button linking to `github.com/spkldbrd/gwu-event-pages/releases/latest`.
- Intended for manual install on a separate WordPress site (not the same install as Hostlinks).

---

## v2.6.6 — 2026-04-08

### New: `hostlinks_event_created` action hook
- Added `do_action( 'hostlinks_event_created', $new_eve_id, $eve_start )` in two event-creation paths:
  - **`admin/booking.php`** — fires after a new event is manually inserted via the admin form.
  - **`admin/cvent-new-events.php`** — fires after a new event is inserted via the CVENT new-events importer.
- Enables companion plugins (e.g. Marketing Ops) to auto-provision tasks or records for new events without polling.

---

## v2.6.5 — 2026-04-08

### Enhancement: Custom user selection for "+ Event" button
- Added a **"Admin + selected users"** option to the "+ Event" button visibility dropdown in **Settings → Build Request Form**.
- When selected, a searchable multi-select user picker appears listing all WordPress users (display name + email).
- Selected user IDs are stored in `hostlinks_add_event_btn_users` option (array of WP user IDs).
- Admins (`manage_options`) always see the button regardless of the list.
- Applied consistently to both `[eventlisto]` calendar and `[hostlinks_reports]` Reports page.

---

## v2.6.4 — 2026-04-07

### Fix: Marketing Ops hub page detection not refreshing
- Added a **"↻ Re-scan Now"** button to **Settings → Marketing Ops** below the hub page detection status table.
- Detection results are cached for 24 hours. Clicking the button deletes the transient and immediately runs a fresh database scan.
- Fixes the case where the transient was set to "not found" before the Marketing Hub page was published, leaving it stuck for 24 hours.

---

## v2.6.3 — 2026-04-07

### New: One-click Marketing Ops companion plugin installer
- **Plugin Info page** now includes a **"Companion Plugin — Marketing Ops"** section showing live install status (Active / Installed-not-active / Not installed) with the installed version.
- When Marketing Ops is **not installed**: an **"⬇ Install Marketing Ops Now"** button fetches the latest release ZIP from GitHub (`spkldbrd/hostlinks-marketing-ops`) and installs it via `Plugin_Upgrader`.
- When installed but **not active**: an **"Activate"** button links directly to the WordPress plugin activation URL.
- Post-install redirect back to Plugin Info with a contextual success/error notice.
- New file: `includes/class-mktops-installer.php` — handles GitHub API fetch, upgrader invocation, and folder rename (same `fix_source_dir` approach as `class-updater.php`).

---

## v2.6.2 — 2026-03-05

### Enhancement: Marketing Ops button — "Admins & Marketing Managers" visibility mode
- Added a fourth visibility option (`admin_plus_mgr`) to the Marketing Ops button dropdown in **Settings → Marketing Ops**.
- When selected, the "📊 Marketing Ops" button is shown to WordPress admins **and** users recognised as Marketing Managers by the Marketing Ops plugin (`HMO_Access_Service::current_user_is_marketing_admin()`).
- Applied consistently to both the `[eventlisto]` calendar and the `[hostlinks_reports]` Reports page.
- Dropdown labels updated: "Admin only" → "WordPress Admins only" for clarity.
- Settings description updated to note that the Marketing Ops plugin must be active for the manager role to resolve.

---

## v2.6.1 — 2026-03-05

### New: Email URL field
- Added `eve_email_url` column to `event_details_list` (DB migration v2.2).
- **Events list (admin):** New "EMAIL URL" column in the event table with inline input in both the quick-edit form and the bulk-update form.
- **Add New Event form:** EMAIL URL field added.
- **Edit Event page:** EMAIL URL field added to the "URLs & Links" card.

### New: Edit Event page (full-page admin editor)
- Replaced inline-only editing with a dedicated full-page edit form accessible via an "Edit" button on each event row in the Events list.
- Card-based layout matching the Event Request form style.
- Covers all event fields: dates, location, type, marketer, instructor, CVENT link, all URL fields (REG, WEB, EMAIL, Roster, Parking, Short URL), shipping details, host & venue info, additional details, host contacts (repeatable JSON rows), hotel recommendations (repeatable JSON rows), and max attendees.
- Google Places Autocomplete for venue and shipping address fields.
- Phone number auto-formatting.
- Label consistency: "TRAINER URL" renamed to "REG URL" to match the event list column label.

### New: Shipping Details
- Added optional "Shipping Details" collapsible card to the Event Request form and the Edit Event page.
- 10 new columns added to both `event_details_list` and `hostlinks_event_requests`: `ship_attn`, `ship_org`, `ship_street_1/2/3`, `ship_city`, `ship_state`, `ship_zip`, `ship_workbooks`, `ship_notes` (DB migration v1.9).
- Shipping details visible on the Event Request detail (admin review) page.

### New: Marketer Contact Details
- Added Full Name, Company, Phone, and Email fields to Marketer records (DB migration v2.0).
- Editable on the Marketers admin page and displayed in the marketer list table.

### Fix: "TRAINER URL" → "REG URL" label consistency
- The Edit Event page previously labelled the `eve_trainer_url` field as "Trainer URL". Renamed to "REG URL" to match the Events list column header.

---

## v2.6.0 — 2026-02 (approx.)

### Expanded Edit Event page
- Added all fields from the Event Request form that were previously missing from the admin Edit Event page: `host_name`, `displayed_as`, `location_name`, full address fields, `special_instructions`, `parking_file_url`, `custom_email_intro`, `host_contacts` (JSON), `hotels` (JSON), `max_attendees` (DB migration v2.1).

---

## v2.5.99 — 2026-01 (approx.)

### New: Marketer Contact Details (initial)
- Added full name, company, phone, and email fields to the Marketers table and admin UI.

---

## v2.5.95 — 2025-12 (approx.)

### New: Marketing Ops integration
- One-time dismissible admin notice when the "Hostlinks Marketing Ops" companion plugin is detected but the integration is not yet configured.
- New "Marketing Ops" tab in Hostlinks Settings to control the "📊 Marketing Ops" button visibility (Disabled / Admin only / All Hostlinks users).
- "📊 Marketing Ops" button added to the `[eventlisto]` calendar navigation bar and the Reports page navigation bar.
- `get_event_request_form()` and `get_mktops_hub()` added to `class-page-urls.php`; corresponding URL override inputs added to General settings.

---

## v2.5.94 — 2025-12 (approx.)

### New: "+ Event" button on calendar
- Configurable "+ Event" button added to the `[eventlisto]` navigation bar, linking to the Event Request Form page.
- Visibility: Disabled / Admin only / All Hostlinks users — configurable in Settings → Build Request Form.

---

## v2.5.93 — 2025-11 (approx.)

### New: Event creation timestamp
- Added `eve_created_at` column to `event_details_list` (auto-populated with current timestamp on INSERT).
- All event-creation paths updated: manual add, quick-edit, CVENT import.

### Edit Event routing
- Added `?edit_event={id}` routing on `booking.php` to open the new dedicated Edit Event page.
- "Edit" button added to each row in the Events list table.

---

## v2.5.92 — 2025-11 (approx.)

### Shortcode access modes — consistency pass
- All Hostlinks shortcodes now listed on the User Access settings page, including those with fixed permissions.
- `[hostlinks_event_request_form]` changed from "Always Public" to configurable (default: Approved Viewers Only).

---

## v2.5.91 — 2025-10 (approx.)

### New: Registration Alerts on event calendar
- Visual border-glow alerts on upcoming event cards in `[eventlisto]` based on days remaining and paid registration count.
- Configurable thresholds, colors, and an optional triangle badge with tooltip.
- Suppressed automatically for "PRIVATE" marketer events.
- Dark mode support via `.wp-dark-mode-active` selector (compatible with "WP Dark Mode A11y" plugin).
- New admin settings page: **Settings → Registration Alerts**.

---

## v2.5.90 — 2025-10 (approx.)

### Fixes
- Dark mode CSS selector corrected from `.dark` to `.wp-dark-mode-active` across `hostlinks-calendar.css` and `hostlinks-event-request.css`.
- Red alert glow visibility improved in dark mode: wider `box-shadow` spread and faint red background tint.
- GitHub release workflow corrections (PowerShell `&&` → `;` separator fix).

---

## v2.5.87 — 2025-09 (approx.)

### Fix: Critical error on calendar shortcode
- Fatal parse error caused by unclosed PHP tag in `shortcode/initial_eventlisto.php`. Fixed by adding missing `?>` before `<style>` block.

---

## v2.5.86 — 2025-09 (approx.)

### Fix: Media Library button on Roster settings
- "Choose from Media Library" button on the Roster settings page was not opening the WordPress media picker.
- Fixed by conditionally enqueuing `wp_enqueue_media()` in `class-assets.php` and guarding `wp.media` inside the click handler.

---

## v2.5.85 — 2025-08 (approx.)

### Roster: front-end page and auto-population
- Front-end `[hostlinks_roster]` shortcode page implemented.
- Access-controlled via `Hostlinks_Access` permissions.
- Auto-populates `eve_roster_url` when blank on event save/sync.
- Print-only output with customizable header, "(not for public view)" note, wide Sign In column, and formatted phone numbers.
- Loading spinner with 600ms fade-in delay.
- Admin-only "Refresh Roster" button for cache bypass.
- Company logo displayed via **Settings → Roster** (uses WordPress Media Library).

### Roster: WordPress cron auto-pull
- Cron job fires 5 days after event end to permanently cache the final roster for past events.

---

## v2.5.84 — 2025-08 (approx.)

### Roster: permanent caching for past events
- Completed rosters (past events) are cached permanently; upcoming/current events cached 24 hours.

---

## v2.5.83 — 2025-07 (approx.)

### Roster: optional Email/Phone columns and API efficiency
- Toggle columns added: Email, Phone (hidden by default; phone auto-formatted).
- Roster API calls reduced from per-attendee to batch order-item + `expand=attendee` approach.

---

## v2.5.81 — 2025-07 (approx.)

### New: Admin Roster Report page
- On-demand, print-ready roster accessible from the Events list per event.
- Fetches live CVENT attendee data.

---

## v2.5.80 — 2025-06 (approx.)

### New: Year-over-Year marketer summary card
- New "Year over Year" card on the Reports page for active marketers.
- Displays total and average registrations per class for the last 4 calendar years.

---

## v2.5.x — 2025 (various)

- Reports page: This Month / Last Month / Last 3 Months / Current Year / Custom Range date filters.
- Chart.js registration trend charts.
- Public event list shortcode `[public_event_list]`.
- CVENT import: auto-set Zoom location/marketer/instructor for webinar events.
- CVENT import: `eve_tot_date` format corrected to `YYYY/MM/DD - YYYY/MM/DD`.
- Plugin Info page: added shortcode reference table.
- Import/Export: column rename mapping (`eve_trainner_url` → `eve_trainer_url`, `eve_sign_in_url` → `eve_web_url`).

---

## v2.5.0 — 2025 (initial tracked version)

- Initial migration from theme-based code to standalone plugin.
- Custom DB tables: `event_details_list`, `event_marketer`, `event_type`, `event_instructor`, `hostlinks_event_requests`.
- Admin menu: Events, Marketers, Instructors, Event Types, CVENT Sync, New CVENT Events, Settings, Plugin Info.
- Front-end shortcodes: `[eventlisto]`, `[oldeventlisto]`, `[hostlinks_reports]`.
- GitHub auto-update via `class-updater.php`.
- CVENT OAuth 2.0 integration with auto-match scoring algorithm.
