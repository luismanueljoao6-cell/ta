# Matriz de requisitos fiscais (rascunho a validar)

Cada requisito aponta para o campo/regra no modelo, a validação, o que é assinado, o
SAF-T e o teste. **Estados:** ✅ implementado · 🟡 parcial · ⛔ em falta · ❔ por confirmar na lei.
Fonte dos campos AGT: documentação oficial "Registar Factura" (quiosque AGT, Facturação
Electrónica). Esta matriz tem de ser revista contra o texto legal em vigor (Decreto
Presidencial 71/25, Decreto Executivo 683/25) antes de se afirmar conformidade.

## Campos do documento enviado à AGT

| Requisito | Campo / regra | Validação | Assinado | SAF-T | Teste | Estado |
|---|---|---|---|---|---|---|
| Identificação única do documento (`documentNo`) | `numero_documento` (`NumeracaoService`) | série AGT por estabelecimento, sem lacunas | ✅ | `InvoiceNo` | AgtSerieTest, SerieEstabelecimentoTest | ✅ |
| Estado N/C e `rejectedDocumentNo` | `faturas.rejeitado_documento_no` | só correção de inválidas/rejeitadas | — | ⛔ | CorrecaoDocumentoRejeitadoTest | 🟡 só faturas |
| Assinatura do documento | `hash` (JWS RS256) | chave da empresa, RSA ≥ 2048 | — | `Hash` (>172 car.) | AssinaturaJwsTest, ChavesVerificacaoTest | 🟡 |
| Data, tipo, NIF/país/nome do cliente | campos congelados na emissão | cliente da própria empresa | ✅ | sim | ClienteCongeladoTest | ✅ |
| `systemEntryDate` | `data_hora_sistema` | — | — | `SystemEntryDate` | CadeiaFiscalTest | ✅ |
| Linhas: número, produto, descrição, quantidade, unidade, preço | `*_linhas` | `ValidacaoLinhas` | — | `Line` | ValidacaoLinhasTest | ✅ |
| Descontos (`unitPrice` ≠ `unitPriceBase`, `settlementAmount`) | — (preço = base; desconto 0) | — | — | — | — | ⛔ |
| `operationType` por linha | `SG` por omissão; produto associado exige tipo explícito com AGT activa | `ValidacaoLinhas` | — | — | AgtSubmissaoTest, ValidacaoLinhasTest | 🟡 |
| `operationDate` (obrigatório em FG/GF) | — | — | — | — | — | ⛔ (tipos não suportados) |
| IVA por linha (`taxes`) | taxa → código (`agt.codigos_taxa`) | taxa permitida + código AGT | — | `Tax` / `TaxTable` | NotaDebitoEIsencaoAgtTest, SafTEstruturaEVersoesTest | 🟡 só 14% mapeado |
| Isenção / não sujeição (`taxExemptionCode`) | `motivo_isencao` (Anexo 6.4 oficial da AGT) | códigos ISE/NS validados; M00 reservado a enquadramento de regime | — | `TaxExemptionCode` | IsencaoIvaTest | 🟡 falta homologar o mapeamento e ativar explicitamente a confirmação |
| Nota de débito sem imposto | taxa 0; sem `taxes` (ou NS com `nd_codigo_nao_sujeicao`) | recusa IVA | — | NS | NotaDebitoSemIvaTest, NotaDebitoEIsencaoAgtTest | 🟡 formato por confirmar na AGT |
| Referência da NC à fatura (`referenceInfo`) | `fatura_id` obrigatório | origem da empresa; limite por taxa | — | — | RegrasDeNegocioTest, LimiteCreditoPorTaxaTest | ✅ |
| Totais (`documentTotals`) | `valor_*` | IVA por excesso por linha | ✅ | `DocumentTotals` | DinheiroValidacaoTest | ✅ |
| Divisa / exportação (`currency`) | — | recusa não-AOA | — | — | — | ⛔ |
| Retenções na fonte (`withholdingTaxList`) | — | — | — | — | — | ⛔ |
| Recibos (`paymentReceipt`) | `Recibo` + fatura | saldo = total − recibos − NC | — | ⛔ (não exportados) | EmissaoSegurancaTest, LimiteCreditoPorTaxaTest | 🟡 só com fatura |
| Recibos de adiantamento / `FA` | — | recusa com AGT ativa | — | — | AgtSubmissaoTest | ⛔ |
| Tipos FR, FA, FG, GF, AC, AR, TV, RG, RE, AF, RP, RA, CS, LD | — | — | — | — | — | ⛔ |
| QR Code | `QrCodeAgt` | — | — | — | QrCodeAgtTest | ✅ |

## Regimes de IVA por empresa

A configuração do regime é distinta da taxa aplicada a uma operação. O módulo só permite
a emissão fiscal no Regime Geral. Regimes Simplificado, de Exclusão, Transitório ou valores
de regime desconhecidos ficam bloqueados na fronteira central de assinatura, mesmo quando
a AGT não está activa, até existir mapeamento legal, documental e de apuramento completo.

- **Regime Geral:** emissão actualmente suportada, limitada às taxas/códigos configurados
  e aos restantes bloqueios desta matriz.
- **Regime Simplificado:** não aplicar 7% como IVA em cada linha. A AGT esclarece que
  não se liquida IVA nas facturas destas operações; o imposto do regime é apurado sobre
  o volume de negócios efectivamente recebido. As facturas devem conter a menção
  «IVA - Regime Simplificado». O apuramento de recebimentos, retenções, declarações e
  menção própria ainda não está implementado.
- **Regime de Exclusão:** não usar a taxa geral como fallback nem representar o regime
  como uma isenção individual comum. A factura deve conter a menção
  «IVA - Regime de Exclusão»; o modelo próprio e os limites/obrigações aplicáveis ainda
  não estão implementados.
- **M00** é um código de enquadramento do Regime Simplificado, não um motivo de isenção
  por linha. **M04** não deve ser usado automaticamente como substituto da menção de
  regime sem validação da estrutura exacta exigida pela AGT.

A configuração da empresa pode guardar o regime para referência, mas isso não significa
que o módulo já o suporte para emissão. A interface de emissão de facturas apresenta o
bloqueio e o serviço de assinatura volta a validar o regime para impedir bypass por API,
job ou chamada directa de outro módulo.

## Motivos de isenção de IVA — Anexo 6.4

A tabela de códigos e menções foi atualizada a partir do portal oficial de Facturação Electrónica da AGT: https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/anexos.html. M02 e M04 são tratados como não sujeição (NS); os códigos de isenção são tratados como IVA/ISE. M00 consta do anexo como enquadramento do Regime Simplificado, mas não é oferecido como motivo individual de linha a 0%. M94 foi removido por não constar da tabela oficial consultada. A flag `FATURACAO_MOTIVOS_ISENCAO_CONFIRMADOS` permanece falsa por omissão: a transcrição da tabela não substitui os testes de homologação da classificação `taxType`/`taxCode` na AGT.

Os formulários de faturas, notas de crédito, orçamentos/proformas e as respetivas vistas de consulta apresentam ou preservam o código e a menção. O SAF-T e o payload AGT usam a mesma classificação central e recusam códigos que não sejam aplicáveis a uma linha.

## Requisitos do Regime Jurídico das Facturas ainda por mapear

A auditoria apontou como não demonstrados (não como infrações): data da operação quando
diferente da emissão; local de disponibilização dos bens ou da prestação dos serviços;
motivo e fundamento legal da isenção na própria fatura impressa; descontos e a sua
distribuição fiscal; menções específicas por tipo de documento. ❔ Para cada um: ler o
artigo aplicável, acrescentar uma linha a esta matriz com campo, validação, elemento
assinado, elemento SAF-T e teste, e só então marcar ✅.

## Interface

| Capacidade | Estado | Teste |
|---|---|---|
| Faturas: criar, editar e eliminar rascunhos, emitir, anular | ✅ | RascunhoFaturaTest, FormularioFaturaIsencaoTest |
| Notas de crédito/débito: rascunho, emissão, eliminação de rascunho, listas | ✅ | NotasInterfaceTest |
| Recibos de faturas emitidas, com saldo | ✅ | RecibosInterfaceTest |
| Estado AGT visível e correção de faturas rejeitadas | ✅ | EstadoAgtInterfaceTest |
| Versão para impressão com o layout fiscal | ⛔ por validar contra a lei | — |
| Recibos de adiantamento | ⛔ a AGT ainda não os suporta aqui | — |

## Reconciliação de estado (2026-12-30)

A matriz é um inventário de requisitos e evidência local, não um certificado de conformidade. A implementação de campos, snapshots e testes não altera os estados que dependem de confirmação legal ou HML. Em particular, manter como parciais/pendentes os mapeamentos de isenção e menções, data/local da operação, descontos e distribuição fiscal, regimes especiais, layout fiscal de impressão e recibos de adiantamento. O bloco `Payments` e os períodos com recibos permanecem bloqueados até validação XSD integral e homologação.

Os workflows da PR #281 passaram nos testes indicados no respectivo CI, mas não são evidência de execução integral desta matriz nem de aceitação AGT.
