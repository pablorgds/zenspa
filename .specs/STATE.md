# Project state

## Decisions

| ID | Decision | Rationale | Status | Date |
| --- | --- | --- | --- | --- |
| AD-001 | Ocupação de intervalo do profissional é decidida dentro de uma transação que faz `lockForUpdate` na linha do profissional antes de inserir ou reagendar | MySQL 8 não tem exclusion constraint; índice único em `(professional_id, date, time)` não reabre horário `cancelado` nem expressa cruzamento por `duration_minutes`. MVP-2 reutiliza a mesma trava. | active | 2026-09-30 |
| AD-002 | Bloqueio de profissional é uma janela `starts_at`/`ends_at` em hora de parede, comparada com a mesma precisão `Y-m-d H:i` que o model guarda, em `SlotOccupancy::blocked` dentro de `SlotOccupancy::run` | datetimes ISO/UTC quebrariam o contrato do roadmap; texto de tamanhos diferentes quebra a comparação no SQLite (L-005); MVP-5 reutiliza a mesma regra | active | 2026-12-17 |

## Handoff

**Feature**: mvp-5-professional-agenda
**Where**: S1-S3 commitados, review sem achados, fix pass done, roadmap marcado. MVP-1 a MVP-5 concluídos. Branch feat/mvp-5-professional-agenda sobre feat/mvp-4-cancel-refund (PR #7); sem push.
**In progress**: none
**Next step**: abrir o PR do MVP-5 depois do merge do #7; depois, o bloco pós-MVP do roadmap (e-mail, perfil, procedimento x profissional, observação) só com o critério de MVP pronto confirmado pelo dono
**Blockers**: none. Rodar testes no container só com `-e DB_CONNECTION=sqlite -e DB_DATABASE=:memory:` (L-003)
**Uncommitted**: none
**Branch**: feat/mvp-5-professional-agenda
