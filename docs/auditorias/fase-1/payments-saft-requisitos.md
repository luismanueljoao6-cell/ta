# SAF-T AO — Requisitos de Payments (XSD 1.01_01)

## Fontes normativas e técnicas

- XSD SAF-T AO 1.01_01, estrutura `SourceDocuments/Payments`, tipo `Payment` e tipos auxiliares `PaymentMethod` e `PaymentTax`.
- Decreto Executivo n.º 683/25, de 22 de Agosto de 2025, Anexo I, modelo de facturação electrónica e objecto `paymentReceipt`.
- Decreto Presidencial n.º 71/25, de 20 de Março de 2025, em especial o artigo 6.º (emissão de recibos por pagamentos totais ou parciais).

O XML SAF-T e o JSON de comunicação da facturação electrónica são formatos distintos. O Anexo I do Decreto 683/25 esclarece a semântica fiscal dos pagamentos; a sequência e os nomes dos elementos XML são determinados pelo XSD SAF-T.

## Sequência obrigatória do elemento Payment

1. `PaymentRefNo`, `TransactionDate` e `PaymentType`.
2. `DocumentStatus`: `PaymentStatus`, `PaymentStatusDate`, `SourceID` e `SourcePayment`.
3. Zero ou mais `PaymentMethod`, cada um com `PaymentAmount` e `PaymentDate`; `PaymentMechanism` é opcional no XSD.
4. `SourceID`, `SystemEntryDate` e `CustomerID`.
5. Uma ou mais linhas. Cada linha tem `LineNumber`, pelo menos um `SourceDocumentID` com `OriginatingON` e `InvoiceDate`, um `DebitAmount` ou `CreditAmount`, e pode ter `Tax` e informação de isenção.
6. `DocumentTotals`: `TaxPayable`, `NetTotal`, `GrossTotal` e, quando aplicável, `Settlement`/moeda.

O XSD admite `PaymentType` RC, RG e AR. `PaymentStatus` admite N (normal) e A (anulado). `SourcePayment` admite P (produzido nesta aplicação), I (integrado de outra aplicação) e M (recuperado ou emitido manualmente).

## Códigos de meio de pagamento

| Código interno | Código XSD | Decisão |
|---|---|---|
| `dinheiro` | `NU` | Numerário |
| `transferencia` | `TB` | Transferência bancária |
| `outro` | `OU` | Outros meios |
| `multicaixa` | Sem mapeamento automático | O rótulo actual não distingue referência Multicaixa (`MB`) de cartão de débito (`CD`) ou crédito (`CC`). |

Os códigos concretos são congelados no próprio recibo e no snapshot fiscal; a configuração histórica também é preservada. Para dinheiro, transferência e outros, o serviço central resolve `NU`, `TB` e `OU` no momento da emissão. Para Multicaixa, o código é recolhido explicitamente. Não alterar a interpretação de recibos históricos a partir da configuração actual. O enum completo do XSD é `CC`, `CD`, `CH`, `CI`, `CO`, `CS`, `DE`, `MB`, `NU`, `OU`, `PR` e `TB`; os códigos não associados a um meio interno inequívoco permanecem sem mapeamento.

## Regras de segurança de dados

- Nunca gerar `CustomerID`, `OriginatingON`, `InvoiceDate`, `PaymentDate`, meio de pagamento ou código fiscal por aproximação.
- Um recibo sem documento de origem não pode ser associado ficticiamente a uma factura. O fluxo de adiantamento tem de identificar a factura de adiantamento correspondente.
- Um recibo anulado exige a data/hora efectiva da anulação; a data de emissão não substitui esse instante. A tabela admite o estado `anulado`, mas a auditoria do fluxo actual não encontrou uma operação central de anulação de recibos nem um instante persistido para esse estado; não se deve activar a exportação de recibos anulados até implementar e validar esse percurso.
- As alocações devem reconciliar, em cêntimos, o valor líquido, imposto e bruto do recibo, respeitando as linhas e taxas do documento de origem.
- Notas de crédito/débito e abatimentos exigem referências e sinais correctos; não podem ser tratados como simples pagamentos positivos.
- Não assumir que a data de emissão coincide com a data de pagamento se o fluxo permitir retrodatação.
- Não remover o bloqueio de exportação enquanto o snapshot não permitir reconstruir e reconciliar os dados acima sem consultar dados mutáveis.

## Estado observado no código

- O recibo passou a persistir `data_pagamento` numa coluna própria, preenchida no mesmo instante usado para a emissão/assinatura; o snapshot lê esse campo e não infere a data a partir de `data_emissao`.
- Recibos históricos sem `data_pagamento`, ou cujo snapshot diverge do valor persistido, são assinalados pela pré-validação. Não se faz backfill automático porque não há prova de que a data de emissão tenha sido sempre a data efectiva do pagamento.
- O snapshot conserva `SourcePayment=P`, `SourceID` e a configuração histórica dos meios. O serviço central resolve e persiste o código concreto (`NU`, `TB`, `OU` ou `MB`/`CD`/`CC`) no próprio recibo e no snapshot.
- O mapeamento genérico `multicaixa` continua deliberadamente ausente. Os formulários centrais, Atelier e Estúdio de Música recolhem separadamente referência (`MB`), cartão de débito (`CD`) ou cartão de crédito (`CC`). O contrato `FaturacaoGateway` propaga o detalhe até ao serviço fiscal central, que o persiste no recibo e congela no snapshot. Recibos antigos e integrações que não forneçam esse detalhe continuam sem mecanismo SAF-T e não podem ser inferidos.
- A pré-validação confirma `SourcePayment=P`, presença de `SourceID`, igualdade entre o mecanismo persistido e o snapshot, e correspondência entre o código persistido e o mapeamento histórico para os meios não Multicaixa. Exige `MB`/`CD`/`CC` para Multicaixa. Divergências ou ausência do detalhe bloqueiam o período. Para recibos RG com factura de origem, também verifica a estrutura, as somas e os saldos acumulados de base/IVA/bruto por linha de todos os recibos emitidos dessa factura, incluindo os anteriores ao período. A enumeração XSD e os códigos específicos Multicaixa estão centralizados em `SafTPaymentMechanism`, reutilizada pelo serviço de emissão e pela pré-validação.
- As alocações por linha são construídas no fluxo RG com AGT activa. Base, IVA e bruto ficam congelados em cêntimos por linha, com distribuição proporcional separada pelos saldos remanescentes, inclusive em pagamentos parciais e facturas com várias taxas. Rectificativos e abatimentos continuam bloqueados até existir mapeamento fiscal por linha comprovado.
- O exportador SAF-T ainda bloqueia globalmente a secção Payments. A próxima implementação deve substituir esse bloqueio por validação específica por recibo, alargando a serialização apenas aos casos cuja informação histórica esteja completa e reconciliada.

## Critérios para concluir a implementação

1. Completar e validar alocações fiscais por linha para todos os tipos de recibo suportados, incluindo classificação SAF-T do imposto, rectificativos e abatimentos, no momento da emissão.
2. Propagar a recolha do mecanismo específico (`MB`/`CD`/`CC`) a todos os módulos que emitem recibos, sem converter o rótulo genérico `multicaixa`.
3. Capturar a data efectiva de pagamento e os dados de anulação, sem inferências posteriores.
4. Modelar a origem fiscal dos recibos de adiantamento e a regularização por nota de crédito.
5. Implementar linhas e impostos no XML conforme a sequência do XSD, com totais reconciliados.
6. Cobrir recibos parciais, totais, múltiplas facturas, taxas diferentes, notas de crédito/débito, anulados e adiantamentos.
7. Validar o XML integralmente contra o XSD 1.01_01 e confirmar os cenários fiscais em homologação AGT antes de declarar conformidade.
