# LESSONS

> No-script fallback. Python is not installed on this host, so `scripts/lessons.py` did not write this file. Candidate only: not confirmed, do not load as guidance yet.

## Confirmed (load these at Specify/Design)

_none_

## Candidates (under observation - do NOT load as guidance yet)

### L-001 - Prefer include: [] over files: [] for an empty TypeScript program

- signal: `spec_deviation` · recurrence: 1 feature(s) · scope: `front/tsconfig.json` · harmful: 0
- features: harness-l2
- evidence: `front/tsconfig.json` SPEC_DEVIATION in `.specs/features/harness-l2/validation.md` (TypeScript 5.9 exits 2 with TS18002 on `files: []`)
- last seen: 2026-09-28

### L-002 - Availability lookups on the enum `day_of_week` also match the previous weekday on MySQL

- signal: `bug_found` · recurrence: 1 feature(s) · scope: `back/app/Services/SlotOccupancy.php`, `ProfessionalController` · harmful: 0
- features: mvp-3-blocks
- evidence: `whereIn('day_of_week', [(string) $d, $d])` on a MySQL enum column also matches the member at index `$d`, so Tuesday returned Monday's rows too (18 slots instead of 9 in `ProfessionalBlockTest`). Pre-existing; not fixed in MVP-3. Tests that count slots must keep weekdays apart.
- last seen: 2026-12-17

### L-003 - `php artisan test` inside the dev container wipes the MySQL dev database

- signal: `environment` · recurrence: 1 feature(s) · scope: `docker-compose.dev.yml`, `back/phpunit.xml` · harmful: 1
- features: mvp-3-blocks
- evidence: the container env sets `DB_CONNECTION=mysql`; running `php artisan test` there ran `RefreshDatabase` against the dev DB (seed data gone after each run). Run tests with `docker exec -e DB_CONNECTION=sqlite -e DB_DATABASE=:memory: zenspa-api php artisan test`.
- last seen: 2026-12-17

### L-004 - The suite is not green on SQLite at HEAD

- signal: `test_gap` · recurrence: 1 feature(s) · scope: `back/tests/Feature/AdminAvailabilityTest.php` · harmful: 0
- features: mvp-3-blocks
- evidence: `AdminAvailabilityTest::test_admin_can_create_availability` asserts `08:00:00` but SQLite stores `08:00`; CI uses SQLite, the earlier MVP verifications ran on MySQL. Pre-existing, not part of MVP-3.
- last seen: 2026-12-17

### L-005 - A `datetime:Y-m-d H:i` cast also changes how SQLite stores the value

- signal: `bug_found` · recurrence: 1 feature(s) · scope: `back/app/Models/ProfessionalBlock.php` · harmful: 0
- features: mvp-3-blocks
- evidence: the custom cast stores `2026-10-05 13:00`; SQLite compares text, so a bound `13:00:00` made `13:00 < 13:00:00` true and hid the wrong slot. Bind with the same `Y-m-d H:i` format.
- last seen: 2026-12-17

### L-006 - The husky pre-commit hook needs Node on the machine that commits

- signal: `environment` · recurrence: 1 feature(s) · scope: `.husky/pre-commit` · harmful: 0
- features: mvp-3-blocks
- evidence: committing from the Ubuntu copy ran `npm run lint` through the Windows npm over a UNC path and failed; Node is not installed in Ubuntu (sudo needs a password).
- last seen: 2026-12-17

### L-007 - A page can be untested against the real API shape and never have rendered real data

- signal: `bug_found` · recurrence: 1 feature(s) · scope: `front/src/pages/BookingDetailsPage.jsx` · harmful: 0
- features: mvp-4-cancel-refund
- evidence: the details page expected a flat `service` string and `professionalName`; the API sends objects, so it went blank. A mocked page test using the same wrong shape hid it; only the reviewer's stub of the real response showed it. Build front tests with the shape the API returns.
- last seen: 2026-12-17

### L-008 - Small config and copy gaps left as notes in the MVP-4 review

- signal: `note` · recurrence: 1 feature(s) · scope: `back/config/booking.php`, `.env.example` · harmful: 0
- features: mvp-4-cancel-refund
- evidence: `BOOKING_CANCEL_HOURS_AHEAD` is not in `.env.example`; a non-numeric value becomes 0 (no deadline); the message reads "1 horas" when the limit is 1; admin update writes status and refund in two transactions; a client cancel checks status outside the lock.
- last seen: 2026-12-17

### L-009 - A method the tests allow can still be blocked by the browser (CORS)

- signal: `bug_found` · recurrence: 1 feature(s) · scope: `back/config/cors.php` · harmful: 0
- features: mvp-5-professional-agenda
- evidence: `PATCH /professional/bookings/{id}` passed every feature test but failed in the browser ("Failed to fetch") because `allowed_methods` had no PATCH. Only a real click found it; `CorsPatchTest` now asserts the preflight. Any new HTTP verb needs a preflight check.
- last seen: 2026-12-17

### L-010 - Notes left open in the MVP-5 review

- signal: `note` · recurrence: 1 feature(s) · scope: `ProfessionalAgendaController`, `/agenda` · harmful: 0
- features: mvp-5-professional-agenda
- evidence: the owner check of the PATCH runs before the lock and is not repeated on the re-read row (an admin moving the booking meanwhile); an invalid `status` answers in English; `/agenda` has no header or link back; `user_email` matches case-sensitively on SQLite and not on MySQL; the admin form's PUT sends the whole `pro` object.
- last seen: 2026-12-17

## Quarantined (failed when applied - ignore)

_none_
