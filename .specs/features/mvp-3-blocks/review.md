verified_sha: 7158bb00cf2dcfd8e596ea2684ea414860159a55

# Review - MVP-3 blocks

Verdict: the build does what the request, the roadmap text and the plan's replies ask. No problem was confirmed by a probe, and there is no `differs` row.

Checked: the roadmap sentence by sentence, each quoted reply (Q1 to Q4) and criteria 1 to 19, `## Must never` rows 1 to 3 on every path, the backend suite (161 passed, 1 failed - the known `AdminAvailabilityTest > admin can create availability`), the frontend suite (28 passed), and the screens in the running app.

## Findings

None.

## Notes

- Screens: opened the availability tab as the seeded admin (this created a login token). Selecting a professional shows "Folgas e bloqueios" with a start/end/reason form, "Dia inteiro" and "Bloquear" buttons, and the list. The browser `fetch` was stubbed for POST and DELETE on `/blocks`, so nothing was written to the dev database. A stubbed 201 added the row, and the POST body was `starts_at` `2026-12-24 09:00`, `ends_at` `2026-12-26 18:00`, `reason` `Recesso`. A stubbed 422 with `booking_ids` [5, 9] showed "Existem agendamentos ativos nesse intervalo. (agendamentos: 5, 9)". I did not run the delete flow in the browser (it uses `window.confirm`).
- Day agenda: `GET /admin/agenda` was stubbed in the browser to return a block, and the screen shows "Bloqueio: 2026-10-05 13:00 até 2026-10-05 15:00 - Consulta" beside the 09:00 booking, with the blocked hours absent from the "Encaixar" list.
- Must never row 1: no block code writes to `bookings`. Block create and update refuse with 422 and `booking_ids` inside `SlotOccupancy::run`. `destroy` touches only the block.
- Must never row 2: `blocked()` runs inside `run` in `BookingController::store`, `AdminBookingController::store` and `update`, and block create and update take the same professional lock.
- Must never row 3: routes sit under `auth:sanctum` and `admin`. A block of another professional returns 404.
- Q1: `bookingIdsInInterval` counts only `pendente`, `confirmado` and `concluído` bookings that cross the interval and end after now. A booking that ends at the block's start does not count (half-open interval).
- Q2 and criterion 19: a status-only `PUT` from `cancelado` to an occupying status now goes through the lock, block and overlap checks. The `fitsWindow` check is skipped when the interval is unchanged, which matches "do not recheck the grid".
- Block update: a `PUT` that sends only `reason` skips the conflict check, which is correct because the interval is unchanged. The server checks that the end is after the start by comparing the merged values and returns 422.
- On SQLite, block datetimes compare as text. A block ending at 13:00 stored as `13:00:00` could look like it crosses a slot starting at `13:00`. The code stores minute precision, so it is fine, and MySQL is unaffected.
- Block times use the application timezone (`UTC` in `config/app.php`) with no conversion. This matches the plan's reply and the existing `isPast` behavior.
- Frontend: there is no edit form for a block. The plan asks for create and delete only (criterion 9), and the API supports `PUT`.
- Frontend: when the professional changes, the previous error message stays until the next action. Minor.
- Slot hiding uses the grid's `slot_duration`, and `POST` uses the service duration. This is as planned (criterion 3).
- Worktree: only the `tlc-spec-lean` skill files are uncommitted, and they are unrelated to this feature.
