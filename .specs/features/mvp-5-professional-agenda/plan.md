# MVP-5 — O profissional entra na própria agenda

**Approved**: 2026-12-17 - user: "Aprovo o plano"
**Settled mid-build:** none
**Review:** sent at dc9bf74
**Fix pass:** done - no changes needed (review.md: no findings; notes only)
**Break the plan:** round 1 - critical: 1, high: 3 - critical (editar outro campo do profissional apaga o vínculo porque o formulário só lê a lista pública) virou o `GET /admin/professionals` com `user`, a regra de que `user_email` ausente não muda o vínculo e o criterion 17; high 2 (fuso do servidor) fica como suposição 7 e fora de escopo, igual ao MVP-4; high 3 (SPA nunca relê o usuário) virou o criterion 18; high 4 (conclusão contra cancelamento, e cancelar horário já passado) virou o criterion 19, a regra de cancelar só antes do início (criterion 20) e a linha nova de Must never

## Problem

O profissional é só um cadastro, sem login. Quem opera a agenda é o admin: o profissional não vê o próprio dia e não encerra o atendimento, então a recepção marca `concluído` por ele. Para dar acesso hoje, a única opção é tornar a pessoa `is_admin`, o que mostra a agenda dos colegas, o caixa e todas as rotas administrativas.

A evidência é o roadmap (revisão 2026-09-30), MVP-5: "O profissional precisa ver o próprio dia e encerrar o atendimento, sem virar admin e sem ver a agenda dos colegas." Não há número de ocorrências nem prazo.

Quando isto entrar, o admin liga um usuário a um profissional, e esse usuário passa a ver só a própria agenda do dia em `/agenda`, conclui os atendimentos e cancela o próprio horário, sem acesso ao resto do painel.

## Must never

| Must never | Mechanism | Criterion |
| --- | --- | --- |
| O admin tira o acesso de um profissional sem perceber, só por editar outro campo dele | `PUT` sem `user_email` não mexe no vínculo, e o formulário lê o vínculo atual de `GET /admin/professionals` | 1, 17 |
| Um agendamento fica `concluído` e estornado ao mesmo tempo, quando a profissional conclui e a recepção cancela juntas | o `PATCH` confere o status de novo dentro do `SlotOccupancy::run`, com a linha travada, e a conclusão e o cancelamento passam pela mesma trava | 19 |
| Um profissional lê ou altera o agendamento de outro | toda consulta de `/professional/*` é filtrada por `professionals.user_id` do usuário autenticado e o `PATCH` compara o dono do agendamento antes de gravar | 6, 11, 12 |
| O vínculo de um profissional vaza para o público | `user_id` fica escondido na serialização do model e `GET /professionals` continua sem nenhum dado de usuário | 3 |
| Um usuário vira dois profissionais, ou um profissional tem dois usuários | índice único em `professionals.user_id` (door 1) e validação 422 antes de gravar | 2 |
| O profissional vê preço, forma de pagamento ou caixa, ou altera preço, serviço, caixa ou grade | a resposta da agenda lista só campos permitidos e o `PATCH` aceita só `status`; as rotas administrativas continuam com `admin` | 7, 15 |
| O profissional desfaz o que já foi concluído ou cancelado, ou põe o agendamento em outro status | o `PATCH` só aceita `confirmado` → `concluído` e `pendente`/`confirmado` → `cancelado`, tudo em 422 fora disso | 13 |
| Um cancelamento do profissional deixa o caixa errado | o cancelamento passa por `BookingCancellation`, que cria o estorno uma vez (MVP-4) | 12 |

## External behavior

None - nenhum terceiro é tocado: tudo roda no Laravel e no banco do projeto.

## Shape

Reusa o `BookingCancellation` do MVP-4 e as regras de ocupação do `SlotOccupancy`, e o mesmo padrão `auth:sanctum` + middleware por papel que já existe para o admin. As regras (quem é o profissional, o que cada status permite) rodam em controllers e num middleware, camada que os feature tests de `back/tests/Feature/` alcançam.

1. Admin `GET|POST|PUT /admin/professionals` com `user_email` -> `ProfessionalController` (exists) - o `GET` devolve cada profissional com o usuário ligado; o `POST` e o `PUT` resolvem o usuário, recusam se já estiver ligado a outro profissional e gravam `professionals.user_id` (door 1); sem `user_email` na requisição o vínculo não muda.
2. Login, registro e `GET /user` -> `AuthController` (exists) - devolvem `professional_id` do usuário, ou nulo (door 2); a SPA relê `GET /user` ao carregar.
3. `GET /professional/agenda` e `PATCH /professional/bookings/{id}` -> `EnsureProfessional` (new) - acha o profissional do usuário e responde 403 se não houver.
4. `EnsureProfessional` (new) -> `ProfessionalAgendaController` (new) - monta o dia só com os agendamentos do profissional e aplica o `PATCH` dentro de `SlotOccupancy::run`, relendo o status com a linha travada.
5. `ProfessionalAgendaController` (new) -> `BookingCancellation` (exists) - cancela e estorna uma vez.
6. A SPA em `/agenda` -> `ProfessionalAgenda` (new) via `api.js` (exists); `AuthContext` (exists) e `PrivateRoute` (exists) guardam a rota; o formulário de profissional do `AdminDashboard` (exists) grava o vínculo.

```mermaid
flowchart LR
    AD["1. ProfessionalController (exists)"] --> PR["professionals.user_id (door 1)"]
    AU["2. AuthController (exists)"] --> PR
    ADUI["6. AdminDashboard (exists)"] --> AD
    UI["6. ProfessionalAgenda + api.js + AuthContext + PrivateRoute (new)"] --> EP["3. EnsureProfessional (new)"]
    EP --> PA["4. ProfessionalAgendaController (new)"]
    PA --> BC["5. BookingCancellation (exists)"]
    EP --> PR
```

**Changes underneath**

| Front | What changes |
| --- | --- |
| domain | novo papel efetivo: profissional é o usuário ligado por `professionals.user_id`. `is_admin` segue sendo o único papel de admin; um usuário pode ser as duas coisas, mas as rotas `/professional/*` só valem para quem tem vínculo. Quem branca hoje em papel: `AdminMiddleware` e `PrivateRoute adminOnly`. |
| stored data | nada a migrar: `user_id` nasce nulo para todos os profissionais já cadastrados. |
| readers | `GET /user`, `POST /login`, `POST /register` (novo `professional_id`), `GET /professionals` (não pode mudar), o formulário de profissional do `AdminDashboard` e o cabeçalho do site |
| shared code | `ProfessionalController::store/update` e `AuthController::login/register/me` ganham o novo campo - callers (`grep -rn "adminCreateProfessional\|adminUpdateProfessional" front/src`): `AdminDashboard.jsx`. `Professional` model passa a esconder `user_id`. |

```mermaid
erDiagram
    User ||--o| Professional : "é"
    Professional ||--o{ Booking : "atende"
    User ||--o{ Booking : "marca"
```

New: relação opcional `User` 1–0..1 `Professional`. One-way constraints: `professionals.user_id` único e anulável (door 1).

States: none - o vínculo existe ou não; os status do agendamento seguem os quatro de sempre.

```mermaid
stateDiagram-v2
    pendente --> cancelado : profissional cancela
    confirmado --> concluido : profissional conclui
    confirmado --> cancelado : profissional cancela
```

## Surface

| Route | In | Out | Status | Who |
| --- | --- | --- | --- | --- |
| `GET /professional/agenda` | `date` em `Y-m-d`, obrigatório | `date`, `professional` (`id`, `name`), `bookings[]` (`id`, `time`, `status`, `client_name`, `client_email`, `service_name`) e `blocks[] do dia, só do profissional logado | 200, 401, 403, 422 | usuário ligado a um profissional; sem token 401, sem vínculo 403 |
| `PATCH /professional/bookings/{booking}` | `status` em `concluído` ou `cancelado` | o agendamento (`id`, `time`, `status`, `client_name`, `client_email`, `service_name`) | 200, 401, 403, 404, 422 | o profissional dono do horário; sem token 401, sem vínculo ou agendamento de outro 403 |
| `GET /admin/professionals` | - | lista de profissionais, cada um com `user` (`id`, `name`, `email`) ou nulo | 200, 401, 403 | admin; sem token 401, não-admin 403 |
| `POST /admin/professionals`, `PUT /admin/professionals/{id}` | acrescenta `user_email` opcional (nulo ou vazio desliga; ausente não muda) | acrescenta `user` (`id`, `name`, `email`) ou nulo | 200 ou 201, 401, 403, 422 | admin; sem token 401, não-admin 403 |
| `POST /login`, `POST /register`, `GET /user` | - | `user` ganha `professional_id` | 200, 401 | quem tem token |

## Landing

| One-way door | Literal shape | Alternative rejected |
| --- | --- | --- |
| vínculo usuário-profissional | `professionals.user_id`: `foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete()` | coluna `professional_id` em `users`: põe a chave na tabela de login e permite dois usuários no mesmo profissional sem índice extra; tabela pivô: pede muitos-para-muitos que o roadmap não quer |
| campo do usuário que a SPA lê | `user.professional_id` (inteiro ou `null`) em login, registro e `GET /user` | `is_professional` booleano: perde o id que a rota precisa e vira uma segunda fonte da verdade |

- Nothing else in this change is hard to reverse

## Criteria

### S1: O admin liga um usuário a um profissional (P1)

O vínculo existe, é único, não vaza para o público e o usuário ligado fica sabendo disso ao entrar.

**Acceptance Criteria**

1. WHEN an admin sends `PUT /admin/professionals/{id}` with `user_email` of an existing user THEN the system SHALL respond 200 with `user` equal to that user's `id`, `name` and `email`, and persist `professionals.user_id`.
   - `user_email` nulo ou vazio → 200 com `user` nulo e vínculo removido
2. IF the user is already linked to another professional, or `user_email` matches no user THEN the system SHALL respond 422 and keep the previous link.
   - dois profissionais com o mesmo e-mail → o segundo recebe 422
3. WHEN `GET /professionals` (public) lists professionals THEN the system SHALL return no `user_id`, `user` or e-mail.
4. WHEN a linked user logs in, registers or calls `GET /user` THEN `user.professional_id` SHALL be the id of the professional, and `null` for anyone else.
5. IF a professional is deleted THEN the user SHALL remain; IF a linked user is deleted THEN `professionals.user_id` SHALL become `null` and the professional SHALL remain.
6. WHEN the admin edits a professional in `AdminDashboard` THEN the form SHALL offer a field "E-mail do usuário" that saves the link, shows the saved e-mail when reopened, clears it when emptied and shows the 422 message in the modal.

17. WHEN an admin sends `GET /admin/professionals` THEN the system SHALL respond 200 with every professional and its `user` (`id`, `name`, `email`) or null; WHEN a `PUT /admin/professionals/{id}` carries no `user_email` key THEN the system SHALL keep the existing link; IF unauthenticated THEN 401 and IF `is_admin` is false THEN 403.
    - editar só `specialties` de um profissional ligado → 200 e o vínculo continua

### S2: O profissional vê o próprio dia (P1)

`/agenda` mostra só os agendamentos do profissional logado.

**Acceptance Criteria**

7. WHEN a linked user sends `GET /professional/agenda?date=2026-10-05` THEN the system SHALL respond 200 with `professional` of that user's professional and `bookings` of that professional that day, ordered by `time`, only with status `pendente`, `confirmado` or `concluído`, each with `id`, `time` in `H:i`, `status`, `client_name`, `client_email` and `service_name` and no price or payment method; `blocks` SHALL list that professional's blocks of the day.
   - agendamento `cancelado` e agendamento de outro profissional não aparecem
8. IF `date` is absent or not a `Y-m-d` calendar date THEN the system SHALL respond 422 with `message` `Data inválida.`
9. IF the caller is unauthenticated THEN the system SHALL respond 401; IF authenticated with no linked professional (an ordinary user or an admin without link) THEN the system SHALL respond 403.
10. WHEN a linked user opens `/agenda` THEN the system SHALL show the date picker defaulting to today, that professional's name and the day's bookings, with an empty-day text, a loading text and the API error visible; the site header SHALL offer "Minha agenda" for a linked user only.
11. IF a user without link opens `/agenda` THEN the system SHALL redirect to `/`; IF unauthenticated THEN to `/login`.

18. WHEN the SPA loads with a stored token THEN the system SHALL call `GET /user` and replace the stored user with the answer, so a link added or removed after login shows or hides "Minha agenda" and `/agenda` on the next load; IF `GET /user` answers 401 THEN the system SHALL clear the stored login.

### S3: O profissional conclui e cancela o próprio horário (P1)

O `PATCH` só faz o que o roadmap permite.

**Acceptance Criteria**

12. WHEN a linked user sends `PATCH /professional/bookings/{id}` with `status` `concluído` on its own booking that is `confirmado` when read under the lock THEN the system SHALL respond 200 with `status` `concluído`.
    - `confirmado` que começa daqui a 1 h → 200; `confirmado` de ontem → 200
13. IF the booking is `pendente` and `status` is `concluído`, or it is `concluído` or `cancelado` and any status is sent, or `status` is `confirmado` or anything else THEN the system SHALL respond 422 and keep the status.
14. WHEN a linked user sends `status` `cancelado` on its own `pendente` or `confirmado` booking THEN the system SHALL respond 200, cancel it with no advance-notice limit and no start-time limit and create the single `estorno` of an existing `entrada` (the same rule as the admin cancel).
15. IF the booking belongs to another professional THEN the system SHALL respond 403 and change nothing; IF the booking does not exist THEN 404; IF unauthenticated THEN 401; IF the caller has no linked professional THEN 403; IF the body carries any field besides `status` THEN that field SHALL be ignored and not saved.
16. WHEN a linked user uses "Concluir" or "Cancelar" on a booking in `/agenda` THEN the system SHALL ask to confirm for cancelling, show the new status on that row, and show the API's 422 message on the page without changing the row; "Concluir" SHALL appear only on `confirmado` and "Cancelar" only on `pendente` or `confirmado`.

19. WHEN the linked user's `PATCH` with `status` `concluído` and the admin's cancel of the same booking arrive at the same time THEN the system SHALL end with the booking `cancelado` and exactly one `estorno`, or `concluído` and no `estorno`, never `concluído` with an `estorno`.
    - conclusão primeiro, depois cancelamento da recepção → `cancelado` com um `estorno` (a recepção pode cancelar `concluído`); cancelamento primeiro, depois conclusão → a conclusão recebe 422
## Out of scope

| Excluded | Why |
| --- | --- |
| O profissional editar a própria grade ou bloqueios | o roadmap deixa a grade com o admin no MVP |
| O profissional confirmar um `pendente` | `confirmado` é ação da recepção até existir pagamento |
| O profissional marcar encaixe | a marcação é da recepção e do cliente |
| Convidar o profissional por e-mail ou criar a conta dele | o admin liga um usuário que já existe; convite é e-mail, pós-MVP |
| Login separado ou token de escopo reduzido para o profissional | o mesmo usuário e o mesmo token; o escopo vem do vínculo |
| Ver agenda de outros dias em lista ou semana | o roadmap pede a visão do dia |

## Assumptions

| Assumption | Chosen default | Rationale | Confirmed? |
| --- | --- | --- | --- |
| O admin liga o usuário por e-mail no formulário do profissional | `user_email` em `POST|PUT /admin/professionals` | o admin já conhece o e-mail; evita telas novas | y |
| O profissional conclui e cancela em qualquer horário | sem restrição de horário; só as transições do status valem | resposta do dono do repo | y |
| O cancelamento do profissional não tem limite de antecedência e estorna | sem limite, com estorno | é a agenda dele; igual ao cancelamento do admin | y |
| O profissional vê o nome e o e-mail do cliente e o nome do serviço | `client_name`, `client_email` e `service_name` | resposta do dono do repo; sem preço nem pagamento | y |
| Um admin sem vínculo não usa `/professional/*` | 403 | o admin já tem `/admin/agenda`; mantém uma regra só | y |
| A agenda traz os bloqueios do dia, só para leitura | `blocks[]` | explica horários vazios; sem rota de escrita | y |

**Open questions:** none - all resolved or logged above.

## Answers

- Q1 como o admin liga o usuário: "E-mail no formulário (Recomendado)" - criteria 1, 2, 6, 17, Assumptions row 1
- Q2 quando o profissional conclui e cancela: "Sem restrição de horário" - criteria 12, 13, 14, Assumptions rows 2 and 3
- Q3 o que o profissional vê: "Incluir contato do cliente" - criterion 7, Assumptions row 4
- Q4 o que nunca pode acontecer: "Essa lista basta (Recomendado)" - `## Must never` rows 1 to 8, criteria 1, 2, 3, 6, 7, 11, 12, 13, 14, 15, 17, 19
- Q7 admin sem vínculo recebe 403 e bloqueios só em leitura, perguntados junto com a apresentação do plano: "Aprovo o plano" - Assumptions rows 5 and 6, criteria 7, 9
- Q5 conflito entre Q4 e Q2 sobre horário: "Sem restrição vale" - o item "concluir o que não começou" sai de `## Must never`; criteria 12, 14
- Q6 conflito entre Q4 e Q3 sobre contato: "Contato vale: nome e e-mail" - o contato do cliente sai de `## Must never`; criterion 7

## Differences from the source

None - the product matches the source

## Sources

- `.specs/implementation-roadmap.md` — MVP-5 — binding - settles the link column, the two routes, the status limits and the `/agenda` screen.
