# Sistema de cobrança escolar

## Processos e fluxogramas para o programador

**Ordem operacional:** Cobrança → Serasa → Extrajudicial → Judicial. Negociação e pagamento podem ocorrer em qualquer etapa. A passagem por Serasa depende de conferência e autorização; se não se aplicar, registrar a justificativa.

## Visão geral

```mermaid

flowchart TD

 A["Configurações e usuários"] --> B["Escolas, alunos e contratos"] --> C["Parcelas e conferência"] --> D["Cobrança"]

 D --> E{"Resultado"}

 E -- "Acordo" --> F["Acompanhar pagamento"]

 E -- "Contestação" --> G["Conferir com a escola"] --> C

 E -- "Sem solução" --> H["Analisar Serasa"] --> I["Extrajudicial"] --> J["Análise judicial"]

 F --> K{"Pagamento confirmado?"}

 K -- "Sim" --> L["Baixa, financeiro e relatórios"]

 K -- "Não" --> H

```

## 1. Painel inicial

```mermaid

flowchart TD

    N0["Entrar no sistema e verificar permissões"]

    N1["Exibir tarefas, alertas, valores e recebimentos"]

    N2["Filtrar por escola, período ou responsável"]

    N3["Abrir pendência e registrar ação"]

    N0 --> N1 --> N2 --> N3

```

O painel mostra contatos do dia, promessas, acordos vencidos, pendências Serasa, notificações e prazos judiciais. Cada usuário vê somente as informações autorizadas.



## 2. Escolas

```mermaid

flowchart TD

    N0["Cadastrar escola, mantenedora e contatos"]

    N1["Anexar contrato e cadastrar regras comerciais"]

    N2["Conferir dados e salvar"]

    N3["Liberar cadastro de alunos e dívidas"]

    N0 --> N1 --> N2 --> N3

```

Registrar CNPJ, endereço, contato, descontos e parcelamentos autorizados, honorários, recebimento e repasse. Manter regras por escola e histórico das alterações.



## 3. Alunos e responsáveis

```mermaid

flowchart TD

    N0["Selecionar escola e cadastrar ou importar alunos"]

    N1["Cadastrar responsável financeiro e contatos"]

    N2["Vincular aluno, responsável e contrato"]

    N3["Conferir duplicidades e salvar"]

    N0 --> N1 --> N2 --> N3

```

Pesquisar por código ou matrícula, nome do aluno, nome ou CPF do responsável, escola e situação. Um responsável pode ter vários alunos; preservar contratos e parcelas separados.



## 4. Cobranças

```mermaid

flowchart TD

    N0["Cadastrar ou importar parcelas e conferir valores"]

    N1["Pesquisar aluno ou responsável e consultar histórico"]

    N2["Realizar contato e registrar resultado"]

    N3["Agendar retorno ou encaminhar negociação"]

    N0 --> N1 --> N2 --> N3

```

Registrar vencimento, valor original, encargos, descontos, saldo e situação. Contatos por telefone, WhatsApp, e-mail ou telegrama devem ter data, atendente, canal, resultado, observações e próxima ação. Se a dívida for contestada ou informada como paga, suspender a cobrança da parcela para conferência com a escola.



## 5. Negociações e acordos

```mermaid

flowchart TD

    N0["Selecionar parcelas e preparar proposta"]

    N1["Verificar limites e solicitar aprovação, se necessário"]

    N2["Registrar aceite ou recusa e condições"]

    N3["Acompanhar parcelas e vencimentos"]

    N0 --> N1 --> N2 --> N3

```

Registrar valor original, acréscimos, desconto autorizado, entrada, parcelas, vencimentos, forma de pagamento, aceite e documento. Distinguir promessa de pagamento, acordo firmado e pagamento confirmado; manter histórico de renegociações.



## 6. Pagamentos

```mermaid

flowchart TD

    N0["Receber informação de pagamento"]

    N1["Registrar manualmente ou importar arquivo"]

    N2["Conferir correspondência, valor e duplicidades"]

    N3["Confirmar baixa e atualizar saldo"]

    N0 --> N1 --> N2 --> N3

```

Registrar data, valor, forma, parcela, comprovante, recebedor e usuário. Permitir pagamentos parciais e estorno autorizado com motivo. Comprovante aguarda confirmação até conferência. Caso haja registro no Serasa, alertar a equipe para analisar a atualização ou exclusão cabível.



## 7. Serasa

```mermaid

flowchart TD

    N0["Analisar caso sem solução na cobrança"]

    N1["Conferir devedor, dívida, documentos e autorização"]

    N2["Enviar solicitação aprovada e registrar retorno"]

    N3["Acompanhar pagamento, atualização ou exclusão"]

    N0 --> N1 --> N2 --> N3

```

Registrar análise, pendências, solicitação enviada, retorno, inclusão confirmada, recusa, exclusão solicitada e confirmada. A etapa depende de análise e autorização; registrar justificativa caso não se aplique. Sem solução, avaliar etapa extrajudicial.



## 8. Extrajudicial

```mermaid

flowchart TD

    N0["Reunir contrato, demonstrativo e histórico"]

    N1["Conferir documentos e autorização da escola"]

    N2["Preparar, revisar e registrar envio de notificação"]

    N3["Acompanhar resposta e registrar resultado"]

    N0 --> N1 --> N2 --> N3

```

Se faltar documentação, solicitá-la à escola. Se houver acordo ou pagamento, acompanhar e baixar. Se não houver solução, encaminhar para análise jurídica. Registrar notificações, comprovantes, prazos e responsáveis.



## 9. Judicial

```mermaid

flowchart TD

    N0["Encaminhar caso e documentos ao advogado"]

    N1["Registrar análise e decisão sobre a ação"]

    N2["Se aprovada e protocolada, cadastrar processo"]

    N3["Acompanhar prazos, decisões, acordo e pagamento"]

    N0 --> N1 --> N2 --> N3

```

Distinguir caso em análise de ação efetivamente protocolada. Registrar advogado, número do processo, tribunal, vara, custas, honorários, audiências, movimentações e encerramento. Se a ação não for aprovada, registrar orientação e próxima providência.



## 10. Financeiro dos clientes

```mermaid

flowchart TD

    N0["Selecionar escola e período"]

    N1["Conferir pagamentos e identificar quem recebeu"]

    N2["Calcular honorários e despesas autorizadas"]

    N3["Gerar prestação de contas e registrar repasses"]

    N0 --> N1 --> N2 --> N3

```

Demonstrar valores encaminhados, negociados, recebidos e saldo em aberto; acordos, honorários, despesas, repasses realizados e pendentes. Quando a escola recebe diretamente, tratar os honorários conforme contrato; quando o escritório recebe, controlar o repasse.



## 11. Financeiro do escritório

```mermaid

flowchart TD

    N0["Registrar receitas e despesas por categoria"]

    N1["Informar vencimento, situação e comprovante"]

    N2["Confirmar recebimento ou pagamento"]

    N3["Calcular e consultar resultado do período"]

    N0 --> N1 --> N2 --> N3

```

Controlar honorários, comissões, salários, aluguel, sistemas, impostos e demais contas. Mostrar receitas recebidas, despesas pagas, contas a pagar e receber e resultado. Valores pertencentes às escolas devem ser separados das receitas próprias.



## 12. Relatórios

```mermaid

flowchart TD

    N0["Selecionar relatório e definir filtros"]

    N1["Gerar resultados por escola, período ou atendente"]

    N2["Consultar detalhes que compõem os totais"]

    N3["Exportar no formato disponível"]

    N0 --> N1 --> N2 --> N3

```

Relatórios de cobranças por canal, parcelas em aberto, acordos, recebimentos, pagamentos pendentes, Serasa, extrajudicial, judicial, prestação de contas, financeiro e produtividade. Separar valores cobrados, negociados e recebidos.



## 13. Importar e exportar

```mermaid

flowchart TD

    N0["Escolher operação, escola e tipo de arquivo"]

    N1["Importar: apresentar prévia, erros e duplicidades"]

    N2["Confirmar registros corretos ou corrigir pendências"]

    N3["Exportar: escolher dados, filtros e formato"]

    N0 --> N1 --> N2 --> N3

```

Importar alunos, responsáveis, contratos, parcelas e pagamentos. Exportar cadastros autorizados, cobranças, acordos, relatórios e prestação de contas em Excel, CSV ou PDF, conforme a finalidade. Registrar usuário, data e resultado de cada operação.



## 14. Configurações

```mermaid

flowchart TD

    N0["Cadastrar usuários e definir permissões"]

    N1["Configurar escolas, regras e categorias"]

    N2["Definir situações, modelos e importações"]

    N3["Salvar configurações e registrar alterações"]

    N0 --> N1 --> N2 --> N3

```

Perfis: administrador, gestor, atendente, financeiro, jurídico e escola. Limitar dados por função e escola; manter registro de acessos, alterações, backups e recuperação. Esta configuração deve ocorrer antes da operação, embora seja o último item do menu.



## Ordem sugerida de desenvolvimento

1. Configurações, usuários e permissões.

2. Escolas, alunos e responsáveis.

3. Contratos, parcelas e importação.

4. Cobrança, histórico e agenda.

5. Negociações e acordos.

6. Pagamentos, baixa manual e por arquivo.

7. Serasa.

8. Extrajudicial.

9. Judicial.

10. Financeiro dos clientes e repasses.

11. Financeiro do escritório.

12. Relatórios, exportação e painel gerencial.



Integrações com bancos, WhatsApp, Serasa e tribunais dependem de avaliação e contratação. A primeira versão pode registrar as ações manualmente. Dados e histórico devem acompanhar o caso entre os módulos; pagamentos confirmados devem atualizar os saldos e relatórios relacionados.