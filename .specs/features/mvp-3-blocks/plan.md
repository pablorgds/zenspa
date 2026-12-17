# MVP-3 — Bloqueios pontuais

**Approved**: 2026-12-17 - user: "Aprovo o plano"
**Settled mid-build:** none
**Review:** sent at 44fcef5
**Fix pass:** done - no changes needed (review.md: no findings; notes only)
**Break the plan:** round 1 - critical: 1 - reativar um agendamento `cancelado` por `PUT` só de status furava o bloqueio e a sobreposição; criterion 19 e a nota em Shape 4 fecham o caminho; high 2 (`concluído` impede bloquear o dia de hoje) virou a pergunta Q1 e as linhas de Assumptions; high 3 (lista de horários vs. duração do serviço) virou criterion 3 reescrito e 3a; high 4 (formato de data) virou criterion 1 e 9

## Problem

A grade do profissional é só semanal (`Availability`). Quando alguém sai de férias, tem consulta ou o spa fecha num feriado, a recepção não tem como tirar aquele dia ou intervalo da agenda: `SlotOccupancy::freeSlots` continua oferecendo os horários, o cliente marca e a recepção descobre depois. A única saída hoje é apagar a grade semanal inteira, o que some com todas as semanas seguintes.

A evidência é o roadmap (revisão 2026-09-30), MVP-3: "A grade semanal permanece o padrão. O que falta é a exceção." Não há número de ocorrências nem prazo.

Quando isto entrar, a recepção bloqueia um dia inteiro ou um intervalo de um profissional, a lista de horários e todas as formas de marcar deixam de oferecer o que o bloqueio atinge, e um bloqueio nunca mexe num agendamento que já existe.

## Must never

| Must never | Mechanism | Criterion |
| --- | --- | --- |
| Um agendamento ativo é cancelado, movido ou apagado por causa de um bloqueio | `ProfessionalBlockController` só grava depois de checar os agendamentos ativos e recusa com 422; nenhum código de bloqueio escreve em `bookings` | 15, 16 |
| Um horário dentro de um bloqueio é gravado, por cliente, recepção ou reagendamento, inclusive com duas requisições ao mesmo tempo | `SlotOccupancy::blocked` roda dentro de `SlotOccupancy::run` (AD-001) em `BookingController::store`, `AdminBookingController::store` e `update`; a criação do bloqueio roda no mesmo `run` | 6, 10, 11, 14, 19 |
| Quem não é admin cria, altera, lista ou apaga bloqueio | rotas sob `auth:sanctum` + `admin` | 17 |

## External behavior

None - nenhum terceiro é tocado: tudo roda no Laravel e no MySQL do projeto.

## Shape

Reusa `SlotOccupancy` (trava do profissional, janela, sobreposição, lista de horários livres) em vez de criar uma segunda regra de ocupação. As regras que mudam o resultado rodam em `SlotOccupancy` e nos controllers, camada que os feature tests de `back/tests/Feature/` alcançam.

1. Admin `POST /admin/professionals/{id}/blocks` -> `ProfessionalBlockController` (door 1) - valida, e dentro de `SlotOccupancy::run` (exists) procura agendamentos ativos que cruzam o intervalo; se houver, recusa com os ids; senão grava `ProfessionalBlock`.
2. Cliente `GET /professionals/{id}/slots` -> `ProfessionalController::availableSlots` (exists) -> `SlotOccupancy::freeSlots` (exists) - passa a omitir o ponto da grade cujo intervalo cruza um bloqueio.
3. Cliente `POST /bookings` -> `BookingController::store` (exists) - dentro do `run` existente, recusa com 422 se o intervalo cruza um bloqueio.
4. Recepção `POST /admin/bookings` e `PUT /admin/bookings/{id}` -> `AdminBookingController` (exists) - mesma recusa; um `PUT` só de status que sai de `cancelado` para um status ocupante também passa pelo `run` e checa bloqueio e sobreposição (criterion 19); os demais `PUT` só de status continuam sem checar.
5. Recepção `GET /admin/agenda` -> `AdminBookingController::agenda` (exists) - devolve `blocks[]` do dia por profissional, e `free_slots` já sem o que o bloqueio atinge.
6. Tela de disponibilidades em `AdminDashboard` (exists) lê e grava via `api.js` (exists).

```mermaid
flowchart LR
    UI["6. AdminDashboard + api.js (exists)"] --> PBC["1. ProfessionalBlockController (door 1)"]
    PBC --> RUN["SlotOccupancy::run (exists)"]
    CL["2. ProfessionalController::availableSlots (exists)"] --> FS["SlotOccupancy::freeSlots (exists)"]
    BS["3. BookingController::store (exists)"] --> RUN
    AS["4. AdminBookingController (exists)"] --> RUN
    AG["5. AdminBookingController::agenda (exists)"] --> FS
```

**Changes underneath**

| Front | What changes |
| --- | --- |
| domain | novo termo: bloqueio — exceção datada na grade de um profissional. Não é status de booking nem linha de `Availability`. |
| stored data | nada a migrar; tabela nova vazia |
| readers | `GET /professionals/{id}/slots`, `GET /admin/agenda`, `POST /bookings`, `POST /admin/bookings`, `PUT /admin/bookings/{id}`, e a aba de disponibilidades do `AdminDashboard` |
| shared code | `SlotOccupancy::freeSlots` passa a descontar bloqueios - callers (`grep -rn "freeSlots"`): `ProfessionalController::availableSlots`, `AdminBookingController::agenda` |

```mermaid
erDiagram
    Professional ||--o{ ProfessionalBlock : "tem"
    Professional ||--o{ Booking : "atende"
    Professional ||--o{ Availability : "tem grade"
```

New: `ProfessionalBlock` e a relação com `Professional`. One-way constraints: `professional_id` com exclusão em cascata (door 1).

States: none - um bloqueio existe ou foi apagado; não tem estados.

## Surface

| Route | In | Out | Status | Who |
| --- | --- | --- | --- | --- |
| `GET /admin/professionals/{professional}/blocks` | - | lista de `id`, `starts_at`, `ends_at`, `reason` ordenada por `starts_at` | 200, 401, 403, 404 | admin; sem token 401, não-admin 403 |
| `POST /admin/professionals/{professional}/blocks` | `starts_at`, `ends_at` em `Y-m-d H:i`; `reason` opcional | o bloqueio criado | 201, 401, 403, 404, 422 (`booking_ids` quando há agendamento ativo) | admin; sem token 401, não-admin 403 |
| `PUT /admin/professionals/{professional}/blocks/{block}` | os mesmos campos, todos opcionais | o bloqueio | 200, 401, 403, 404, 422 | admin; sem token 401, não-admin 403 |
| `DELETE /admin/professionals/{professional}/blocks/{block}` | - | vazio | 204, 401, 403, 404 | admin; sem token 401, não-admin 403 |
| `GET /admin/agenda` | `date` | acrescenta `blocks[]` por profissional | 200, 401, 403 | admin; sem token 401, não-admin 403 |

## Landing

| One-way door | Literal shape | Alternative rejected |
| --- | --- | --- |
| tabela de bloqueios | `professional_blocks`: `id`, `professional_id` (FK, `cascadeOnDelete`), `starts_at` datetime, `ends_at` datetime, `reason` string(255) nullable, timestamps | colunas `date` + `start_time` + `end_time`: não expressam férias que cruzam dias; reaproveitar `availabilities` com um flag: a grade é por dia da semana, sem data |
| meia-abertura do intervalo | um horário é atingido quando `slot_start < ends_at` e `starts_at < slot_end` | `<=` nos dois lados: um bloqueio até 12:00 esconderia o horário das 12:00 |

- Nada mais nesta mudança é difícil de reverter. A trava continua a de AD-001.

## Criteria

### S1: A recepção bloqueia e o horário some (P1)

O admin cria um bloqueio de dia inteiro ou de intervalo, e a lista de horários e a marcação do cliente deixam de oferecer o que ele atinge.

**Acceptance Criteria**

1. WHEN an admin sends `POST /admin/professionals/{id}/blocks` with `starts_at` `2026-10-05 00:00`, `ends_at` `2026-10-05 23:59` and no `reason` THEN the system SHALL respond 201 with `starts_at` `2026-10-05 00:00`, `ends_at` `2026-10-05 23:59` and `reason` null, both datetimes serialised as `Y-m-d H:i` in the application timezone with no conversion (not ISO-8601 UTC).
2. WHEN that day is blocked THEN `GET /professionals/{id}/slots?date=2026-10-05` SHALL return `[]`, and `date=2026-10-06` SHALL still return its grid.
   - bloqueio `2026-10-05 00:00` a `2026-10-05 23:59` → `[]` em 05, grade completa em 06
3. WHEN the block is `2026-10-05 13:00` to `2026-10-05 15:00` and the grid is `09:00`…`17:00` in 60-minute slots THEN `GET .../slots?date=2026-10-05` SHALL omit `13:00` and `14:00` and SHALL include `12:00` and `15:00`; a slot is omitted when its own interval (`slot_duration`) crosses a block, and the per-service duration is checked only on `POST` (criterion 6).
   - bloqueio `12:30`–`13:00` e grade de 60 minutos → `12:00` omitido; bloqueio `13:00`–`14:00` → `12:00` mantido
4. WHEN a block spans `2026-12-24 00:00` to `2026-12-26 23:59` THEN slots for `2026-12-24`, `2026-12-25` and `2026-12-26` SHALL be `[]`.
5. WHEN an admin sends `GET /admin/professionals/{id}/blocks` THEN the system SHALL respond 200 with the blocks of that professional ordered by `starts_at`, and none of another professional.
6. IF a client sends `POST /bookings` with a `time` inside a block THEN the system SHALL respond 422 with `message` `Horário bloqueado pelo profissional.` and insert no booking.
   - serviço de 120 minutos às `12:00` com bloqueio das `13:00` às `14:00` → 422; mesmo serviço às `11:00` terminando às `13:00` → 201
7. WHEN an admin sends `DELETE .../blocks/{block}` THEN the system SHALL respond 204 and the hidden slots SHALL return in the next `GET .../slots`.
8. IF `starts_at` is not before `ends_at`, a datetime is not `Y-m-d H:i`, or `reason` has more than 255 characters THEN the system SHALL respond 422.
9. WHEN the admin opens the availability area for a professional THEN the system SHALL list that professional's blocks, and the admin SHALL be able to create one with start, end and reason and delete one, with the list showing the result and an error message on 422; the form sends `starts_at` and `ends_at` as `Y-m-d H:i` (converted from the `datetime-local` input) and shows them back in the same format.

**Independent test:** criar o bloqueio de 05/10, ler `slots` de 05/10 e 06/10, tentar `POST /bookings` dentro.

### S2: O bloqueio vale em todo caminho de marcação (P1)

A recepção e o reagendamento obedecem o bloqueio, e a agenda do dia mostra por que o horário sumiu.

**Acceptance Criteria**

10. IF an admin sends `POST /admin/bookings` inside a block THEN the system SHALL respond 422 with `Horário bloqueado pelo profissional.` and insert nothing.
11. IF an admin sends `PUT /admin/bookings/{id}` moving a booking into a block THEN the system SHALL respond 422 with `Horário bloqueado pelo profissional.` and keep the previous `date` and `time`.
    - `PUT` só de `status` entre status ocupantes num booking que já está dentro do bloqueio → 200
12. WHEN `GET /admin/agenda?date=2026-10-05` is called for a professional with a block that day THEN the system SHALL include `blocks` with `id`, `starts_at`, `ends_at` and `reason` and omit the blocked points from `free_slots`; a professional with no block gets `blocks` `[]`.
13. WHEN the admin day agenda screen loads a day with a block THEN the system SHALL show the block with its reason beside that professional's bookings.
14. WHEN two requests for the same professional arrive at once, one `POST /bookings` inside a free interval and one `POST .../blocks` over it THEN the system SHALL end with either the booking and a 422 on the block, or the block and a 422 on the booking, never both persisted.

### S3: Bloqueio sem atropelar o que já existe (P1)

A API recusa bloquear em cima de agendamento ativo e deixa corrigir um bloqueio.

**Acceptance Criteria**

15. IF an admin sends `POST .../blocks` and a booking with status `pendente`, `confirmado` or `concluído` crosses the interval THEN the system SHALL respond 422 with `message` `Existem agendamentos ativos nesse intervalo.` and `booking_ids` listing those ids, and persist no block; a booking whose end (`date` + `time` + service duration) is not after the current time does not count.
    - um `cancelado` no intervalo → 201; um ativo às `12:00` de 60 minutos com bloqueio a partir das `13:00` → 201 (a borda não cruza)
16. WHEN an admin sends `PUT .../blocks/{block}` with new `starts_at` or `ends_at` THEN the system SHALL apply the same rule as 15 against the new interval (ignoring nothing but the block itself), respond 200 on success, and 422 with `booking_ids` otherwise.
17. IF the caller of any route under `/admin/professionals/{id}/blocks` is unauthenticated THEN the system SHALL respond 401; IF authenticated with `is_admin` false THEN 403; IF `{block}` belongs to another professional THEN 404.
18. IF `{professional}` does not exist THEN the system SHALL respond 404.

### S4: Reativar um cancelado não fura o bloqueio (P1)

O `PUT` de status também respeita bloqueio e sobreposição quando devolve um horário à agenda.

**Acceptance Criteria**

19. IF an admin sends `PUT /admin/bookings/{id}` with only `status` `pendente`, `confirmado` or `concluído` on a booking that is `cancelado` AND its interval crosses a block THEN the system SHALL respond 422 with `Horário bloqueado pelo profissional.` and keep `cancelado`; IF it crosses another active booking THEN 422 with `Horário já reservado.` and keep `cancelado`.
    - `cancelado` fora de qualquer bloqueio e sem conflito → 200 com o novo status; `pendente` → `confirmado` com bloqueio posterior ao agendamento → 200

## Out of scope

| Excluded | Why |
| --- | --- |
| Bloqueio recorrente (toda segunda, todo feriado) | o roadmap pede exceção pontual; a grade semanal já cobre o recorrente |
| O profissional gerir os próprios bloqueios | MVP-5 trata o login do profissional; no MVP a grade fica com o admin |
| Cancelar ou realocar em lote os agendamentos que conflitam | o roadmap manda recusar e devolver os ids; a decisão é da recepção |
| Aviso por e-mail ao cliente afetado | e-mail é pós-MVP |
| Mostrar o motivo do bloqueio ao cliente | o cliente só vê horários sumirem; o motivo é interno |

## Assumptions

| Assumption | Chosen default | Rationale | Confirmed? |
| --- | --- | --- | --- |
| Um bloqueio pode cruzar dias | sim, um único `starts_at`/`ends_at` | férias e feriados prolongados; é o shape do roadmap | y |
| Bloqueio com `ends_at` no passado é aceito | aceito, sem checar | histórico; não afeta horário nenhum | y |
| O motivo é opcional | opcional, até 255 caracteres | o roadmap diz "com motivo" mas a recepção pode ter pressa | y |
| Bloqueios iguais ou sobrepostos entre si | aceitos | o efeito é a união; recusar adiciona regra sem ganho | y |
| `PUT` de bloqueio entra no escopo | entra | o roadmap pede CRUD | y |
| Admin pode forçar um encaixe dentro de um bloqueio | não | recepção apaga o bloqueio primeiro; mantém uma só regra | y |
| Agendamento já encerrado conta como conflito ao bloquear | não conta: só entra em `booking_ids` quem termina depois de agora | evita travar o bloqueio de hoje por atendimentos de manhã e não obriga cancelar `concluído` | y |
| Reativar `cancelado` por `PUT` de status checa bloqueio e sobreposição | checa | senão o bloqueio é furado e a regra de dupla marcação do MVP-1 também | y |
| Horário do bloqueio | hora de parede no fuso da aplicação, sem conversão | o booking já guarda `date` e `time` assim | y |

**Open questions:** none - all resolved or logged above.

## Answers

- Q1 agendamentos já encerrados ao bloquear: "Não contam (Recomendado)" - criteria 15, Assumptions row 7
- Q2 reativar `cancelado` por `PUT` de status: "Sim, checa (Recomendado)" - criterion 19, Assumptions row 8
- Q3 o que nunca pode acontecer: "Essa lista basta (Recomendado)" - `## Must never` rows 1 to 3, criteria 6, 10, 11, 14, 15, 16, 17, 19
- Q4 padrões (cruzar dias, motivo opcional até 255, sobrepostos aceitos, PUT incluso, sem forçar encaixe, passado aceito, hora de parede sem fuso): "Aceito todos (Recomendado)" - criteria 1, 4, 8, 16, Assumptions rows 1 to 6 and 9

## Differences from the source

None - the product matches the source

## Sources

- `.specs/implementation-roadmap.md` — MVP-3 — binding - settles the backend rules, the 422 on active bookings and the screen area.
