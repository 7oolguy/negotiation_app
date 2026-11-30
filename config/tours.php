<?php

/*
 * Guided tour of each web-app page, keyed by route name (one tour per page).
 *
 * Each step points at an element marked with data-tour="<el>" in the views;
 * 'el' => null is a centered step with no highlight. Steps whose element is
 * not on the page are dropped by the browser (resources/js/tour.js), so the
 * role checks stay in the Blade @if/gates: a role never sees a step for
 * something it cannot see. The closing step (the "?" button that reopens the
 * tour) is added to every page by App\Support\Tour.
 */

return [

    // ---- Staff area (/app) ----

    'app.dashboard' => [
        ['el' => null, 'title' => 'Bem-vindo ao Avenca', 'text' => 'Este tour mostra para que serve cada parte da tela. Use as setas ou os botões para avançar e voltar; Esc fecha.'],
        ['el' => 'layout.nav', 'title' => 'Menu', 'text' => 'Mostra só as telas liberadas para o seu perfil. A tela atual fica destacada.'],
        ['el' => 'home.desks', 'title' => 'Suas áreas de trabalho', 'text' => 'Cada cartão é uma mesa liberada para o seu perfil. Clique em "Abrir" para ir direto a ela.'],
        ['el' => 'layout.user-menu', 'title' => 'Sua conta', 'text' => 'Clique no seu nome para trocar a senha. "Sair" encerra a sessão.'],
    ],

    'app.desk' => [
        ['el' => null, 'title' => 'Mesa do Cobrador', 'text' => 'Seu ponto de partida do dia: o que fazer hoje e a carteira de casos atribuídos.'],
        ['el' => 'desk.tasks', 'title' => 'Tarefas de hoje', 'text' => 'Retornos com prazo até hoje. Os atrasados aparecem em vermelho. Clique no nome do responsável para abrir o caso.'],
        ['el' => 'desk.task-complete', 'title' => 'Concluir tarefa', 'text' => 'Depois de fazer o retorno, marque a tarefa como concluída para ela sair da lista.'],
        ['el' => 'desk.filters', 'title' => 'Filtros da carteira', 'text' => 'Filtre os casos por status e por retenção (casos pausados por contestação, acordo etc.).'],
        ['el' => 'desk.collector-filter', 'title' => 'Filtrar por cobrador', 'text' => 'Como gestor, você vê a carteira de toda a equipe e pode filtrar por cobrador.'],
        ['el' => 'desk.portfolio', 'title' => 'Carteira atribuída', 'text' => 'Casos com atribuição ativa: status, valor total e tarefas pendentes. Clique no responsável para abrir o caso.'],
    ],

    'app.debts.index' => [
        ['el' => null, 'title' => 'Dívidas', 'text' => 'Lista de todas as dívidas que o seu perfil pode ver.'],
        ['el' => 'debts.search', 'title' => 'Buscar', 'text' => 'Procure por aluno, responsável, CPF ou referência da escola. A lista atualiza enquanto você digita.'],
        ['el' => 'debts.filters', 'title' => 'Filtros', 'text' => 'Restrinja por status da cobrança ou por atribuição (com ou sem cobrador).'],
        ['el' => 'debts.table', 'title' => 'Resultado', 'text' => 'Cada linha é uma dívida. Clique no responsável para abrir o caso completo.'],
    ],

    'app.debts.show' => [
        ['el' => null, 'title' => 'Caso da dívida', 'text' => 'Tudo sobre uma dívida: valores, ações de cobrança, acordos, pagamentos e histórico.'],
        ['el' => 'debt.summary', 'title' => 'Resumo', 'text' => 'Aluno, escola, cobrador, status e valores. "Saldo em aberto" já desconta o que foi recebido.'],
        ['el' => 'debt.action.log', 'title' => 'Registrar ação', 'text' => 'Registre cada contato (ligação, WhatsApp, e-mail...) com resultado e evidência. É a base para atribuir a comissão.'],
        ['el' => 'debt.action.status', 'title' => 'Avançar status', 'text' => 'Mova a dívida para a próxima etapa da cobrança. Só aparecem as etapas permitidas a partir da atual.'],
        ['el' => 'debt.action.hold', 'title' => 'Retenções', 'text' => 'Pause a cobrança quando houver contestação, acordo em andamento ou outro motivo.'],
        ['el' => 'debt.action.assign', 'title' => 'Atribuir cobrador', 'text' => 'Defina ou troque o cobrador responsável por este caso.'],
        ['el' => 'debt.action.task', 'title' => 'Nova tarefa', 'text' => 'Agende um retorno. Ele aparece em "Tarefas de hoje" na Mesa do Cobrador na data marcada.'],
        ['el' => 'debt.action.report', 'title' => 'Pagamento externo', 'text' => 'Use quando o responsável pagou direto à escola. O financeiro confere antes de dar baixa.'],
        ['el' => 'debt.tabs', 'title' => 'Seções do caso', 'text' => 'Navegue entre histórico, tarefas, acordos, cobranças, pagamentos e atribuições.'],
        ['el' => 'debt.tab.acordos', 'title' => 'Acordos', 'text' => 'Proponha promessas e acordos. Fora dos limites do contrato, vão para aprovação de um gestor.'],
        ['el' => 'debt.tab.cobrancas', 'title' => 'Cobranças', 'text' => 'Gere Pix ou boleto na conta recebedora da escola e acompanhe o pagamento.'],
        ['el' => 'debt.tab.serasa', 'title' => 'Serasa', 'text' => 'Solicite e acompanhe a negativação. Exige aprovação de um gestor diferente de quem pede.'],
        ['el' => 'debt.tab.notificacoes', 'title' => 'Notificações', 'text' => 'Notificações extrajudiciais: rascunho, envio, comprovante e prazo de resposta.'],
        ['el' => 'debt.tab.judicial', 'title' => 'Judicial', 'text' => 'Solicite análise judicial e acompanhe os casos ajuizados desta dívida.'],
        ['el' => 'debt.tab-content', 'title' => 'Conteúdo da seção', 'text' => 'Aqui aparece a seção escolhida acima.'],
    ],

    'app.legal.desk' => [
        ['el' => null, 'title' => 'Mesa do Jurídico', 'text' => 'O que o jurídico precisa acompanhar: prazos, decisões pendentes e execuções aprovadas.'],
        ['el' => 'legal.deadlines', 'title' => 'Prazos a vencer', 'text' => 'Prazos, audiências e respostas a notificações dos próximos dias. Vencidos aparecem em vermelho.'],
        ['el' => 'legal.reviews', 'title' => 'Aguardando decisão', 'text' => 'Negativações e análises judiciais esperando aprovação de um gestor (diferente de quem solicitou).'],
        ['el' => 'legal.approved', 'title' => 'Aprovados, aguardando execução', 'text' => 'Já aprovados: falta registrar a inclusão no Serasa ou o ajuizamento. Clique no caso para executar.'],
    ],

    'app.legal.cases.index' => [
        ['el' => null, 'title' => 'Casos judiciais', 'text' => 'Todos os casos judiciais, da análise ao encerramento.'],
        ['el' => 'cases.search', 'title' => 'Buscar', 'text' => 'Procure pelo nome do responsável ou pelo número do processo.'],
        ['el' => 'cases.stage', 'title' => 'Etapa', 'text' => 'Filtre pela etapa: em análise, aprovado, ajuizado, encerrado...'],
        ['el' => 'cases.table', 'title' => 'Lista de casos', 'text' => 'Clique no responsável para abrir o caso, lançar eventos e avançar a etapa.'],
    ],

    'app.legal.cases.show' => [
        ['el' => null, 'title' => 'Caso judicial', 'text' => 'Dados do processo, decisões e eventos (prazos, audiências e despesas).'],
        ['el' => 'case.summary', 'title' => 'Dados do caso', 'text' => 'Etapa, despesas, fundamentos da análise, decisão, processo, vara e advogado. O nome do responsável leva à dívida.'],
        ['el' => 'case.stage-actions', 'title' => 'Próximo passo', 'text' => 'Botões da etapa atual: aprovar ou não o ajuizamento, registrar o ajuizamento ou encerrar o caso.'],
        ['el' => 'case.events-filter', 'title' => 'Filtrar eventos', 'text' => 'Mostre só prazos, audiências, despesas ou movimentações.'],
        ['el' => 'case.add-event', 'title' => 'Lançar evento', 'text' => 'Registre um prazo, audiência, despesa ou movimentação do processo.'],
        ['el' => 'case.events', 'title' => 'Eventos', 'text' => 'Prazos e audiências ficam pendentes até você clicar em "Concluir". Vencidos aparecem em vermelho.'],
    ],

    'app.finance.attributions' => [
        ['el' => null, 'title' => 'Fila de atribuição', 'text' => 'Cada pagamento recebido passa por aqui: o financeiro decide se a recuperação gera comissão.'],
        ['el' => 'attr.status-filter', 'title' => 'Status', 'text' => 'Veja só as pendentes ou as já decididas (atribuídas ou não).'],
        ['el' => 'attr.table', 'title' => 'Pagamentos a decidir', 'text' => 'Data, escola, dívida, origem e valor líquido. "Pago direto à escola" pede análise mais criteriosa.'],
        ['el' => 'attr.decide', 'title' => 'Decidir', 'text' => '"Atribuir" vincula o pagamento às ações de cobrança que o embasam e define a base da comissão. "Não atribuir" exige justificativa.'],
    ],

    'app.finance.external-payments' => [
        ['el' => null, 'title' => 'Pagamentos diretos', 'text' => 'Pagamentos que o responsável fez direto à escola, informados pela escola ou pela equipe.'],
        ['el' => 'ext.status-filter', 'title' => 'Status', 'text' => 'Filtre por pendentes de conferência, verificados ou reprovados.'],
        ['el' => 'ext.table', 'title' => 'Pagamentos informados', 'text' => 'Valor informado, data e forma de pagamento, e o valor verificado após a conferência.'],
        ['el' => 'ext.evidence', 'title' => 'Comprovante', 'text' => 'Abra o comprovante enviado antes de decidir.'],
        ['el' => 'ext.verify', 'title' => 'Verificar ou reprovar', 'text' => 'Verifique só depois de conferir o crédito no extrato da escola. O valor conferido dá baixa na dívida.'],
    ],

    'app.finance.commissions' => [
        ['el' => null, 'title' => 'Livro de comissões', 'text' => 'Todos os lançamentos de comissão e estorno, por escola.'],
        ['el' => 'comm.filters', 'title' => 'Filtros', 'text' => 'Filtre por escola ou veja só as comissões contestadas.'],
        ['el' => 'comm.table', 'title' => 'Lançamentos', 'text' => 'Base, taxa e valor de cada lançamento. A situação mostra se está a faturar, faturada ou retida por contestação.'],
        ['el' => 'comm.actions', 'title' => 'Contestações', 'text' => '"Contestar" retira a comissão das faturas até resolver. Numa contestação aberta, mantenha ou cancele a comissão (cancelar gera estorno).'],
    ],

    'app.finance.invoices.index' => [
        ['el' => null, 'title' => 'Faturas de comissão', 'text' => 'Fechamento mensal das comissões de cada escola.'],
        ['el' => 'inv.school-filter', 'title' => 'Escola', 'text' => 'Filtre as faturas de uma escola.'],
        ['el' => 'inv.close-month', 'title' => 'Fechar mês', 'text' => 'Gera a fatura com os lançamentos ainda não faturados. Comissões contestadas ficam retidas; repetir o fechamento devolve a mesma fatura.'],
        ['el' => 'inv.table', 'title' => 'Faturas emitidas', 'text' => 'Competência, escola, quantidade de lançamentos e total.'],
        ['el' => 'inv.exports', 'title' => 'Ver e exportar', 'text' => 'Abra a fatura ou baixe em CSV ou PDF para enviar à escola.'],
    ],

    'app.finance.invoices.show' => [
        ['el' => null, 'title' => 'Fatura de comissão', 'text' => 'Detalhe de uma fatura mensal.'],
        ['el' => 'invoice.summary', 'title' => 'Resumo', 'text' => 'Escola, competência, total e data do fechamento.'],
        ['el' => 'invoice.exports', 'title' => 'Exportar', 'text' => 'Baixe a fatura em CSV (planilha) ou PDF.'],
        ['el' => 'invoice.lines', 'title' => 'Lançamentos', 'text' => 'Comissões e estornos que compõem o total. Clique na dívida para ver o caso.'],
    ],

    'app.reports' => [
        ['el' => null, 'title' => 'Relatórios gerenciais', 'text' => 'Indicadores da operação de cobrança no período escolhido.'],
        ['el' => 'reports.filters', 'title' => 'Período e escola', 'text' => 'Escolha o intervalo de datas e, se quiser, uma escola. Todos os quadros abaixo seguem esse filtro.'],
        ['el' => 'reports.channels', 'title' => 'Ações por canal', 'text' => 'Quantas ações cada canal gerou, quantos contatos efetivos e quantas promessas de pagamento.'],
        ['el' => 'reports.schools', 'title' => 'Recuperação por escola', 'text' => 'Carteira, valor recuperado no período e no total, e a taxa de recuperação.'],
        ['el' => 'reports.collectors', 'title' => 'Produtividade por cobrador', 'text' => 'Casos ativos, ações, promessas e valor recuperado por cobrador (visão operacional, não comissão).'],
        ['el' => 'reports.aging', 'title' => 'Aging', 'text' => 'Saldo em aberto por faixa de dias de atraso, na data de hoje.'],
    ],

    // ---- School portal (/portal) ----

    'portal.dashboard' => [
        ['el' => null, 'title' => 'Bem-vindo ao portal da escola', 'text' => 'Aqui a escola acompanha a cobrança das suas dívidas. Este tour mostra cada parte da tela.'],
        ['el' => 'layout.nav', 'title' => 'Menu', 'text' => 'Início, dívidas, prestação de contas e faturas da sua escola.'],
        ['el' => 'portal-home.schools', 'title' => 'Suas escolas', 'text' => 'Escolas vinculadas ao seu usuário. Você só vê dados delas.'],
        ['el' => 'portal-home.metrics', 'title' => 'Números principais', 'text' => 'Em aberto, em acordo (ainda a receber) e recebido. Só o recebido é dinheiro confirmado.'],
        ['el' => 'portal-home.shortcuts', 'title' => 'Atalhos', 'text' => 'Vá direto às dívidas, à prestação de contas do mês ou às faturas de comissão.'],
        ['el' => 'layout.user-menu', 'title' => 'Sua conta', 'text' => 'Clique no seu nome para trocar a senha. "Sair" encerra a sessão.'],
    ],

    'portal.debts.index' => [
        ['el' => null, 'title' => 'Dívidas', 'text' => 'Todas as dívidas da sua escola em cobrança.'],
        ['el' => 'pdebts.search', 'title' => 'Buscar', 'text' => 'Procure por aluno, responsável ou referência.'],
        ['el' => 'pdebts.status', 'title' => 'Situação', 'text' => 'Filtre pela situação da cobrança.'],
        ['el' => 'pdebts.table', 'title' => 'Lista', 'text' => 'Valor original e quanto já foi recebido. Clique no aluno para ver os detalhes.'],
    ],

    'portal.debts.show' => [
        ['el' => null, 'title' => 'Detalhe da dívida', 'text' => 'Situação, acordos, pagamentos e histórico de cobrança desta dívida.'],
        ['el' => 'pdebt.summary', 'title' => 'Resumo', 'text' => 'Responsável, situação e valores: original, recebido e saldo em aberto.'],
        ['el' => 'pdebt.report', 'title' => 'Pagamento recebido pela escola', 'text' => 'Se o responsável pagou direto à escola, informe aqui com o comprovante. O escritório confere antes de dar baixa.'],
        ['el' => 'pdebt.agreements', 'title' => 'Acordos', 'text' => 'Negociações feitas com o responsável e quanto já foi pago de cada uma.'],
        ['el' => 'pdebt.payments', 'title' => 'Pagamentos confirmados', 'text' => 'Pagamentos já confirmados, pela plataforma ou direto à escola.'],
        ['el' => 'pdebt.history', 'title' => 'Histórico de cobrança', 'text' => 'Contatos feitos pela equipe de cobrança e compartilhados com a escola.'],
    ],

    'portal.invoices.index' => [
        ['el' => null, 'title' => 'Faturas de comissão', 'text' => 'Faturas mensais de comissão emitidas para a sua escola.'],
        ['el' => 'pinv.table', 'title' => 'Faturas', 'text' => 'Competência, quantidade de lançamentos e total. Clique na competência para ver o detalhe e contestar.'],
        ['el' => 'pinv.exports', 'title' => 'Baixar', 'text' => 'Baixe a fatura em CSV ou PDF.'],
    ],

    'portal.invoices.show' => [
        ['el' => null, 'title' => 'Fatura de comissão', 'text' => 'Lançamentos que compõem a fatura do mês.'],
        ['el' => 'pinvoice.summary', 'title' => 'Resumo', 'text' => 'Escola, competência e total da fatura.'],
        ['el' => 'pinvoice.exports', 'title' => 'Baixar', 'text' => 'Baixe a fatura em CSV ou PDF.'],
        ['el' => 'pinvoice.lines', 'title' => 'Lançamentos', 'text' => 'Base, taxa e valor de cada comissão, e a situação de eventuais contestações.'],
        ['el' => 'pinvoice.contest', 'title' => 'Contestar', 'text' => 'Discorda de uma comissão? Conteste com o motivo. Se procedente, o valor volta como crédito na próxima fatura.'],
    ],

    'portal.statement' => [
        ['el' => null, 'title' => 'Prestação de contas', 'text' => 'Resumo mensal do que foi cobrado, negociado e recebido.'],
        ['el' => 'stmt.filters', 'title' => 'Competência', 'text' => 'Escolha o mês (e a escola, se tiver mais de uma).'],
        ['el' => 'stmt.exports', 'title' => 'Exportar', 'text' => 'Baixe a prestação de contas em CSV ou PDF.'],
        ['el' => 'stmt.summary', 'title' => 'Resumo do mês', 'text' => 'Cobrado e negociado não são dinheiro recebido; só o "Total recebido" é confirmado.'],
        ['el' => 'stmt.receipts', 'title' => 'Recebimentos confirmados', 'text' => 'Cada pagamento do mês, por aluno, e por onde foi recebido.'],
    ],

];
