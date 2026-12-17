verified_sha: 4d3767c5347349adec482eb9a7e33d17a8e9babf

# Review: MVP-5 professional agenda

Verdict: matches the request and the plan. No problem confirmed by a probe, no `differs` row.

How checked: read every changed backend and frontend file against the request, the roadmap text, the criteria and each reply in `## Answers` (Q1-Q7); ran the backend suite on SQLite (238 passed) and `npx vitest run` (59 passed); sent a CORS preflight for `PATCH` to the running API; used the running SPA with `window.fetch` stubbed in the browser (no login and no write reached the dev database; the real `GET /user` with a fake token returned 401 and the SPA cleared the login and went to `/login`).

## Findings

None. No probe was needed: nothing I suspected of losing or misstating money or data was left unexplained by the code.

Checked and found right:
- Replies: Q1 e-mail field in the admin form (field "E-mail do usuário" shows the saved e-mail on reopen, sends `""` when emptied, shows the API 422 text in the modal); Q2 no time limit (cancel of a past booking and conclusion of a future one are both allowed in code); Q3 and Q6 `client_name`, `client_email`, `service_name`, no price or payment; Q5 no start-time rule; Q7 admin without link gets 403 on `/professional/*`, `blocks[]` read-only.
- Browser, as a linked professional (stubbed): header shows "Minha agenda" and the link opens `/agenda` with the date at today, the professional's name, the block, three bookings; "Concluir" only on `confirmado`, "Cancelar" on `pendente`/`confirmado`; cancel asks `window.confirm`; the row shows the new status; a stubbed 422 message shows on the page and leaves the row alone.
- Must never, every path: `user_id` is in `$hidden`, so every Professional serialization (public list, bookings with `professional`, admin create/update) omits it; the live `GET /professionals` returns no `user_id` or `user`; `User` is only serialized through `AuthController::payload` (adds `professional_id`) or the admin `user:id,name,email` relation. The paths that set `cancelado` are the client cancel, admin cancel, admin `PUT` status and the new `PATCH`; all refund through `refundOnce` under the professional lock, and the new `PATCH` re-reads the status under the lock before `concluído` or cancel. The only path that sets `concluído` besides it is admin `PUT` (existing, admin only).
- CORS: `PATCH` is in `allowed_methods`; the live preflight for `PATCH /api/professional/bookings/1` with `authorization,content-type` returns 204 with `Allow-Methods` including `PATCH` and the headers allowed. The SPA sends only Content-Type, Accept, Authorization.

## Notes

- Race, not probeable deterministically: `ProfessionalAgendaController::update` compares `professional_id` before the lock and does not compare it again on the re-read row; an admin moving the booking to another professional in that window (admin `PUT` locks the new professional, not this one) would let the old professional act on it once.
- Route order: for an unlinked user the `professional` middleware may run before or after model binding, so a nonexistent booking id could answer 404 or 403 for an unlinked caller; the plan lists both and does not rank them.
- A `status` other than `concluído`/`cancelado` (for example `confirmado`) answers 422 with Laravel's English message "The selected status is invalid.", which the SPA would show as is; the plan only asks for 422.
- `/agenda` renders no site header or link back (the `Header` is not part of the page), so a professional leaves it only by the browser back button; criterion 10 only asks for the link on the other pages.
- The admin professional modal lays out cramped against the left edge at 1024 px; it looks like the existing modal CSS, not this change.
- `user_email` match is a plain `where email =`; on SQLite (tests) it is case-sensitive, on MySQL not.
- The error banner in the professional modal moves the Save button down; harmless.
- `PUT` from the form sends the whole `pro` object (including `user`) back; the controller ignores keys outside the validated set, so nothing leaks into the row.
