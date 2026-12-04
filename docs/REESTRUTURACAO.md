# Reestruturação: voltar ao fluxograma

> Status: aprovada em 2026-12-04. Fases 1 a 5 concluídas (ver §9).
> Spec de referência: [`docs/fluxo.md`](fluxo.md) (fluxograma original). Onde este arquivo e
> `BOMTRATO_AGENT_CONTEXT.md` divergirem, vale o fluxograma.

## 1. Decisão

O app cresceu além do fluxograma (cobrança Pix/boleto via PSP, motor de atribuição de comissão,
livro de comissões, faturas) e não modelou o núcleo do fluxograma: **um caso que anda numa linha**.
Decisão (2026-12-04): cortar o que o fluxograma não descreve e reorganizar o app em torno do caso.

## 2. O que sai

| Bloco | Tabelas | Código |
|---|---|---|
| Cobrança via PSP | `school_payment_accounts`, `payment_charges`, `payment_charge_items`, `provider_webhook_events` | `app/Payments/*`, `ChargeService`, `PaymentWebhookController`, `PayerPaymentController`, `/pagar/{token}`, `/webhooks/payments`, `payments/pay.blade.php`, `RetryWebhooksCommand`, `SchoolPaymentAccountResource` |
| Pagamentos complexos | `payment_transactions`, `payment_allocations`, `external_payment_reports` | `PaymentAllocator`, `PaymentReconciliationService`, `ExternalPaymentEvidenceController`, tela "Pagamentos diretos" |
| Atribuição e comissão | `attribution_decisions`, `attribution_evidence`, `commission_entries`, `commission_disputes`, `commission_invoices`, `commission_invoice_lines` | `AttributionService`, `MonthlyClosingService`, telas Financeiro (fila, livro, faturas), `CommissionInvoice*Controller`, portal "Faturas" |
| Campos de contrato sem uso | `contract_versions`: `attribution_window_days`, `psp_fee_treatment` (`eligible_components` fica: é a base dos honorários) | — |
| Testes | `Phase7*`, `Phase8*`, `RetryWebhooksTest`, partes de `WebFinanceTest` | — |

## 3. O que fica (já existe e bate com o fluxograma)

Usuários/perfis/escopo por escola, auditoria, entidades/escolas, contrato comercial com histórico de
versões (regras: honorários, desconto e parcelamento autorizados), alunos/responsáveis, dívidas e
parcelas, importação de dívidas, cobrador responsável, ações de cobrança, tarefas, acordos/promessas,
Serasa, notificações extrajudiciais, casos judiciais, relatórios, backup.

## 4. Modelo do caso

O caso continua sendo a `debt`. Dois campos com papéis que não se sobrepõem (implementado: `stage`, `situation`):

- **`etapa`** — onde o caso está na linha do fluxograma. Só avança (ou volta para `conferencia` em contestação):
  `conferencia` → `cobranca` → `serasa` → `extrajudicial` → `judicial`
- **`situacao`** — se o caso está andando:
  `aberto` · `suspenso` (contestado ou pago informado, aguardando escola) · `quitado` · `encerrado` (baixa sem pagamento)

"Em acordo" não é etapa: é um selo derivado de acordo vigente, porque negociação acontece em qualquer etapa.
Serasa pode ser pulada com justificativa (já existe em `serasa_records.skip_justification`).
Os registros `serasa_records`, `extrajudicial_notices` e `judicial_cases` continuam como detalhe de cada etapa;
concluir uma etapa é o que move `etapa`.

Substitui: `debts.status` (8 valores) e as flags `is_disputed`, `is_suspended`, `under_payment_verification`.

## 5. Pagamentos (módulo 6 do fluxograma)

Uma tabela `payments`, registrada à mão ou por arquivo (`PaymentService`):

`debt_id`, `agreement_installment_id?`, `amount_cents`, `paid_on`, `method`, `received_by` (`escola` | `escritorio`),
comprovante, `status` (`informado` → `confirmado` | `recusado`), `reverses_payment_id?` + motivo (estorno),
`registered_by`, `confirmed_by`.

Comprovante sozinho não baixa: só `confirmado` conta. Confirmar atualiza saldo; se houver Serasa incluído, cria tarefa
para o jurídico avaliar exclusão.

## 6. Financeiro dos clientes (módulo 10)

**Prestação de contas** por escola e mês, numa tela só:
pagamentos confirmados (e quem recebeu) → honorários pela regra do contrato → despesas autorizadas → repasses.

Novas tabelas: `expenses` (despesas autorizadas por caso/escola), `transfers` (repasses quando o escritório recebeu),
`statements` (fechamento do mês: totais congelados + PDF/CSV). Honorários = cálculo simples pela versão do contrato vigente;
sem fila de atribuição.

## 7. Financeiro do escritório (módulo 11)

`office_entries`: receita/despesa, categoria, valor, vencimento, situação, comprovante. Fase posterior.

## 8. Navegação

**Equipe (`/app`)**

| Menu | Conteúdo | Fluxograma |
|---|---|---|
| Painel | Lista única de pendências do usuário: retornos do dia, promessas, acordos vencidos, Serasa, notificações, prazos judiciais, pagamentos a confirmar. Filtro por escola, período, responsável. Cada item abre o caso na ação certa. | 1 |
| Casos | Uma lista, visões salvas: Minha carteira · Sem responsável · Suspensos · Por etapa. Substitui Mesa do Cobrador, Dívidas, Casos judiciais, Mesa do Jurídico. | 4, 7–9 |
| Pagamentos | Registrar, importar, confirmar. | 6 |
| Financeiro | Prestação de contas · Escritório | 10, 11 |
| Relatórios | Ajustados para cobrado / negociado / recebido. | 12 |
| Cadastros | Escolas, alunos e responsáveis, importar/exportar. | 2, 3, 13 |
| Configurações | Usuários, permissões, modelos. | 14 |

**Página do caso:** barra de etapas no topo · um botão principal "Próximo passo" conforme etapa e situação ·
demais ações em menu · uma linha do tempo única (contatos, tarefas, acordos, pagamentos, Serasa, notificações, judicial) ·
painel lateral de valores (original, recebido, em acordo, saldo).

**Portal da escola (`/portal`):** Resumo · Casos (selos simples: Em cobrança, Em acordo, Jurídico, Pago, Encerrado) ·
Prestação de contas (com honorários do mês). Continua somente leitura, exceto "informar pagamento recebido".

## 9. Fases

1. ✅ **Corte:** removida a seção 2 (código, rotas, nav, testes, tabelas).
2. ✅ **Pagamentos simples:** tabela `payments`, `PaymentService`, fila `/app/pagamentos`, registro no caso e no portal.
   Feitas juntas: sem `payments` o corte deixaria saldo, portal e relatórios sem recebimentos. Importação de pagamentos fica para a fase 6.
3. ✅ **Caso:** `stage` + `situation` (+ `suspension_reason`), `DebtLifecycleService` reescrito, página do caso com
   barra de etapas, "próximo passo", menu "Mais ações" e linha do tempo única (`CaseTimeline`).
   Decisões tomadas na implementação:
   - Suspender **mantém a etapa** (não volta para conferência); retomar devolve o caso ao mesmo ponto.
   - Etapas jurídicas avançam sozinhas quando o jurídico inicia o passo (pedir/dispensar Serasa, notificação, análise judicial).
   - "Em acordo" = acordo formal assinado; promessa aprovada conta como "em negociação".
   - Portal ganhou o selo "Em conferência" (dívida em conferência ou suspensa), além dos cinco previstos.
   - Encerrar caso (baixa sem pagamento) é só para gestores; quitar só por pagamento confirmado.
4. ✅ **Painel e Casos:** `/app` é o Painel (`PendingWork`: retornos, parcelas de acordo, aprovações, conferência,
   suspensos, jurídico, pagamentos; filtros por tipo, prazo, escola e responsável). `/app/casos` é a lista única com
   visões (minha carteira, sem responsável, suspensos, todos). Saíram Mesa do Cobrador, Mesa do Jurídico, Casos judiciais
   e a tela inicial de cartões; os endereços antigos redirecionam. O detalhe do processo judicial
   (`/app/juridico/casos/{id}`) continua, aberto pela aba Judicial do caso.
5. ✅ **Prestação de contas:** decisões de 2026-12-04:
   - **O escritório nunca guarda dinheiro.** Todo pagamento é da escola; `payments.paid_via` diz só como foi pago
     (pela cobrança | direto na escola). Não há repasses.
   - A escola deve ao escritório: honorários + despesas autorizadas (`expenses`).
   - Honorários = taxa × valor recebido no mês (líquido de estornos). Duas taxas por versão de contrato:
     `rate_bps` (cobrança) e `judicial_rate_bps` (caso na etapa judicial quando o pagamento foi confirmado,
     guardado em `payments.case_stage`).
   - Pagamento direto na escola gera honorários conforme `fee_on_direct_payments` (padrão: sim; termo em aberto).
   - Só honorários percentuais. Contrato ausente, tipo fixo/escalonado, taxa faltando ou base limitada
     (`eligible_components` parcial) deixam o recebimento sem honorários e o mês não fecha.
   - Fechar o mês (`statements`) congela totais, linhas e despesas; só meses passados, só o financeiro.
   - Telas: `/app/prestacao-de-contas` (financeiro e jurídico registram despesas; financeiro fecha) e portal com honorários.
     Portal: menus Resumo · Casos · Prestação de contas.
6. **Escritório, relatórios, import/export de pagamentos.**

Cada fase é um commit (ou mais) em `develop`, com testes.

## 10. Em aberto

- ~~Migrações~~: decidido reescrever as migrations originais + `migrate:fresh --seed`.
- **Cadastros:** manter no Filament (`/admin`) ou refazer no visual do `/app`.
- Regras de honorários ainda não definidas pelo negócio (taxa, base, despesas): continuam configuráveis no contrato, nunca chutadas.
