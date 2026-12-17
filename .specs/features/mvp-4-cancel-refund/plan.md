# MVP-4 — Antecedência no cancelamento e estorno interno

**Approved**: 2026-12-17 - user: "Aprovo o plano"
**Settled mid-build:** none
**Review:** sent at c303a2e
**Fix pass:** done - BookingDetailsPage now normalizes the API shape (service/professional objects, decimal price, payment_method) so criterion 7 works there; notes not fixed
**Break the plan:** not owed - nenhum terceiro é tocado (o estorno é uma linha na tabela `transactions` do próprio caixa) e nenhuma decisão de armazenamento é de sentido único: o tipo `estorno` já existe e o limite de horas é uma chave de configuração

## Problem

O cliente cancela a qualquer momento: `BookingController::cancel` só recusa agendamento já cancelado ou concluído. Um horário marcado para daqui a uma hora pode ser liberado depois de a recepção já ter reservado o profissional. E o caixa não acompanha: ao criar o agendamento nasce uma `Transaction` do tipo `entrada`, mas cancelar não gera `estorno`, então `GET /admin/financial/summary` continua somando como receita um agendamento que não vai acontecer.

A evidência é o roadmap (revisão 2026-09-30), MVP-4: "BookingController::cancel recusa com 422 se faltar menos de BOOKING_CANCEL_HOURS_AHEAD horas" e "O resumo financeiro soma entradas e subtrai estornos". Não há número de ocorrências nem prazo.

Quando isto entrar, o cliente só cancela com a antecedência combinada, a recepção cancela a qualquer hora, e todo cancelamento tira a receita do caixa uma única vez.

## Must never

| Must never | Mechanism | Criterion |
| --- | --- | --- |
| O cliente cancela dentro do prazo mínimo | `BookingController::cancel` compara o início do agendamento com agora antes de gravar | 1, 2 |
| O mesmo agendamento é estornado duas vezes, inclusive com dois cancelamentos ao mesmo tempo | o estorno é criado dentro de uma transação que trava a linha do agendamento e só cria se ainda não houver `estorno` | 9, 10 |
| Sai um estorno sem entrada, ou de valor diferente da entrada | o valor é copiado da `entrada` do mesmo agendamento e, sem `entrada`, nada é criado | 7, 8 |
| Um cliente cancela o agendamento de outro | a checagem de `user_id` que já existe continua antes de qualquer regra nova | 5 |

## External behavior

None - nenhum terceiro é tocado: tudo roda no Laravel e no banco do projeto.

## Shape

Reusa a tabela `transactions` e o tipo `estorno` que já existem, e centraliza o cancelamento num lugar só, em vez de repetir o estorno em três controllers. As regras que mudam o resultado (prazo, estorno, soma do caixa) rodam nos controllers e no serviço novo, camada que os feature tests de `back/tests/Feature/` alcançam.

1. Cliente `POST /bookings/{id}/cancel` -> `BookingController::cancel` (exists) - checa dono, status, e o prazo; chama `BookingCancellation` para cancelar.
2. Recepção `POST /admin/bookings/{id}/cancel` e `PUT /admin/bookings/{id}` com `status` `cancelado` -> `AdminBookingController` (exists) - sem prazo; chamam `BookingCancellation`.
3. `BookingCancellation` (new) - dentro de uma transação trava a linha do agendamento, grava `cancelado` e, se houver `entrada` sem `estorno`, cria o `estorno`.
4. Recepção `GET /admin/financial/summary` -> `AdminFinancialController::summary` (exists) - soma `entrada` e subtrai `estorno`.
5. A tela do cliente chama `api.cancelBooking` (exists) em `MyBookingsPage` e `BookingDetailsPage` (exists) e mostra a mensagem 422 que a API devolve.

```mermaid
flowchart LR
    CB["1. BookingController::cancel (exists)"] --> BC["3. BookingCancellation (new)"]
    AB["2. AdminBookingController (exists)"] --> BC
    BC --> TX["Transaction (exists)"]
    FS["4. AdminFinancialController::summary (exists)"] --> TX
    UI["5. MyBookingsPage + BookingDetailsPage + api.cancelBooking (exists)"] --> CB
```

**Changes underneath**

| Front | What changes |
| --- | --- |
| domain | `estorno` já existia no enum e na tela do caixa, mas nenhum código o criava; passa a ser criado ao cancelar. Quem lê hoje: `AdminFinancialController::transactions` (lista) e a aba Financeiro. |
| stored data | nada a migrar. Agendamentos já cancelados antes desta mudança ficam sem `estorno` (não há backfill). |
| readers | `GET /admin/financial/summary`, `GET /admin/financial/transactions`, `MyBookingsPage`, `BookingDetailsPage` |
| shared code | `AdminBookingController::update` e `::cancel` passam a chamar `BookingCancellation` quando o status vira `cancelado` - callers (`grep -rn "adminUpdateBooking\|adminCancelBooking" front/src`): `AdminDashboard.jsx`, `DayAgenda.jsx`. `api.cancelBooking` passa a lançar o corpo do erro em vez de uma mensagem fixa - callers: `MyBookingsPage.jsx`, `BookingDetailsPage.jsx`. |

```mermaid
erDiagram
    Booking ||--o{ Transaction : "gera"
    User ||--o{ Booking : "marca"
```

New: nothing - só passa a gravar linhas `estorno` na tabela que já existe. One-way constraints: none.

States: o agendamento já tem os quatro status e o estorno não cria estado novo.

```mermaid
stateDiagram-v2
    [*] --> pendente
    pendente --> confirmado : recepção confirma
    confirmado --> concluido : recepção conclui
    pendente --> cancelado : cancela (estorno)
    confirmado --> cancelado : cancela (estorno)
    cancelado --> pendente : recepção reativa
```

## Surface

| Route | In | Out | Status | Who |
| --- | --- | --- | --- | --- |
| `POST /bookings/{booking}/cancel` | - | o agendamento | 200, 401, 403, 422 (`message`) | o dono do agendamento; sem token 401, outro usuário 403 |
| `POST /admin/bookings/{booking}/cancel` | - | o agendamento | 200, 401, 403 | admin; sem token 401, não-admin 403 |
| `PUT /admin/bookings/{booking}` | `status` | o agendamento | 200, 401, 403, 422 | admin; sem token 401, não-admin 403 |
| `GET /admin/financial/summary` | `period` | `revenue`, `total_revenue` já líquidos de estorno | 200, 401, 403 | admin; sem token 401, não-admin 403 |

## Landing

None - nada aqui é difícil de reverter: o tipo `estorno` já existe, o limite de horas é a chave `BOOKING_CANCEL_HOURS_AHEAD` lida de uma config, e nenhuma coluna ou índice novo é criado.

- Nothing else in this change is hard to reverse

## Criteria

### S1: O cliente só cancela com antecedência (P1)

O cancelamento do cliente passa a recusar o que está perto demais, e as duas telas mostram o motivo.

**Acceptance Criteria**

1. IF a client sends `POST /bookings/{id}/cancel` and the booking starts in less than `BOOKING_CANCEL_HOURS_AHEAD` hours from now (default 24) THEN the system SHALL respond 422 with `message` `Cancelamento só é permitido com pelo menos 24 horas de antecedência.` and keep the status.
   - começa daqui a 23 h 59 → 422; exatamente daqui a 24 h → 200; já começou → 422
2. WHERE `BOOKING_CANCEL_HOURS_AHEAD` is `48` THE system SHALL apply 48 hours and write `48` in the message.
   - começa daqui a 36 h → 422 com `48`; daqui a 49 h → 200
3. WHEN a client cancels a booking that starts in 25 hours THEN the system SHALL respond 200 with `status` `cancelado`.
4. IF the booking is already `cancelado` or `concluído` THEN the system SHALL keep the messages `Agendamento já está cancelado.` and `Não é possível cancelar um agendamento concluído.` with 422, checked before the deadline.
5. IF the caller is not the owner THEN the system SHALL respond 403 before any other rule; IF unauthenticated THEN 401.
6. WHEN an admin cancels a booking that starts in 1 hour with `POST /admin/bookings/{id}/cancel` or `PUT /admin/bookings/{id}` with `status` `cancelado` THEN the system SHALL respond 200 and cancel it.
7. WHEN a client uses "Cancelar" in `MyBookingsPage` or `BookingDetailsPage` and the API answers 422 THEN the system SHALL show the API's `message` on that page, keep the booking listed with its status, and not show the generic text.

### S2: Cancelar tira a receita do caixa, uma vez só (P1)

Todo cancelamento cria o `estorno` da `entrada` do agendamento, em qualquer caminho, sem duplicar.

**Acceptance Criteria**

8. WHEN a booking that has an `entrada` and no `estorno` becomes `cancelado` by client cancel, `POST /admin/bookings/{id}/cancel` or `PUT /admin/bookings/{id}` with `status` `cancelado` THEN the system SHALL create exactly one `Transaction` with `type` `estorno`, the same `booking_id`, `amount` equal to the `entrada`'s amount and `description` `Estorno do agendamento #<id>`.
   - `entrada` de 190.00 → `estorno` de 190.00
9. IF a booking that already has an `estorno` is cancelled again (admin cancel twice, or cancelled, reactivated by `PUT` and cancelled again) THEN the system SHALL create no second `estorno`.
   - cancelar, reativar para `pendente`, cancelar → 1 `estorno`
10. WHEN two cancel requests for the same booking arrive at the same time THEN the system SHALL end with exactly one `estorno`.
11. IF a booking has no `entrada` THEN the system SHALL cancel it, respond 200 and create no `estorno`.
12. IF the cancel is refused by 1, 4 or 5 THEN the system SHALL create no `estorno`.

### S3: O resumo do caixa é líquido (P1)

O resumo soma `entrada` e subtrai `estorno`.

**Acceptance Criteria**

13. WHEN an admin sends `GET /admin/financial/summary?period=daily` THEN the system SHALL return `revenue` equal to the sum of today's `entrada` minus the sum of today's `estorno`, by each transaction's own `created_at`.
    - entrada 100 e estorno 100 hoje → `revenue` 0; entrada 100 hoje sem estorno → 100
14. WHEN `period` is `monthly` THEN `revenue` SHALL be this month's `entrada` minus this month's `estorno`, and `total_revenue` SHALL be all `entrada` minus all `estorno`.
15. WHEN an `estorno` exists THEN `GET /admin/financial/transactions` SHALL list it with `type` `estorno` and the Financeiro tab SHALL show it with the red label it already has for that type.
16. IF the caller of `GET /admin/financial/summary` is unauthenticated THEN the system SHALL respond 401; IF `is_admin` is false THEN the system SHALL respond 403.

## Out of scope

| Excluded | Why |
| --- | --- |
| Estorno real no provedor de pagamento | o roadmap deixa pagamento e estorno de gateway para depois do MVP |
| Backfill de `estorno` para agendamentos já cancelados | o roadmap manda só criar daqui para frente; backfill mexe em histórico |
| Multa ou estorno parcial por cancelamento tardio da recepção | o roadmap define estorno igual à entrada e a recepção sem limite |
| Contar `bookings_count` do resumo sem os cancelados | o roadmap não pede; a contagem hoje é de agendamentos criados |
| Nova `entrada` ao reativar um agendamento estornado | o roadmap proíbe criar entrada em outro ponto do fluxo |
| E-mail de cancelamento | e-mail é pós-MVP |

## Assumptions

| Assumption | Chosen default | Rationale | Confirmed? |
| --- | --- | --- | --- |
| O prazo é de 24 horas e exatamente 24 h ainda permite cancelar | 24 h, limite incluído, configurável por `BOOKING_CANCEL_HOURS_AHEAD` | o roadmap diz "menos de" 24 | y |
| O estorno é sempre integral | integral, igual à `entrada` | o roadmap diz "do mesmo valor" | y |
| O estorno entra no dia em que foi criado | pelo `created_at` do próprio estorno | caixa por data do movimento; um dia pode ficar negativo | y |
| Cancelar um `concluído` pela recepção também estorna | estorna | o dinheiro volta ao cliente; o roadmap diz "cliente ou admin" | y |
| Reativar um agendamento estornado não cria nova entrada | nenhuma `entrada` nova, o estorno fica | é o que o roadmap manda; a receita do agendamento reativado fica zerada | y |
| O relógio do prazo é a hora do servidor (UTC) sobre `date` + `time` | hora de parede do servidor | o booking já guarda `date` e `time` assim | y |

**Open questions:** none - all resolved or logged above.

## Answers

- Q1 prazo de cancelamento: "Confirmo 24 h (Recomendado)" - criteria 1, 2, 3, Assumptions row 1
- Q2 reativação de agendamento estornado: "Estorno fica (Recomendado)" - criterion 9, Out of scope row 5, Assumptions row 5
- Q3 dia do estorno no caixa e cancelar concluído pela recepção: "Dia do estorno; concluído estorna (Recomendado)" - criteria 8, 13, 14, Assumptions rows 3 and 4
- Q5 estorno integral e relógio do servidor, perguntados junto com a apresentação do plano: "Aprovo o plano" - Assumptions rows 2 and 6, criteria 1, 8
- Q4 o que nunca pode acontecer: "Essa lista basta (Recomendado)" - `## Must never` rows 1 to 4, criteria 1, 2, 5, 7, 8, 9, 10

## Differences from the source

None - the product matches the source

## Sources

- `.specs/implementation-roadmap.md` — MVP-4 — binding - settles the deadline, the estorno and the summary rules.
