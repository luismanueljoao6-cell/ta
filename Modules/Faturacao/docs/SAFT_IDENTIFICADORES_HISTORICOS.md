# Identificadores históricos SAF-T (AO) — implementação

## Objectivo

Gerar CustomerID e ProductCode determinísticos a partir dos dados fiscais congelados na emissão, para que documentos e MasterFiles mantenham a mesma identidade sem consultar o cadastro actual durante a exportação.

## Algoritmo sha256-v2

O serviço `IdentificadorHistoricoSafT` usa serialização JSON de lista ordenada, UTF-8, Unicode NFC e SHA-256. O identificador inclui o contexto da empresa e os atributos que definem a versão histórica do registo.

- **CustomerID:** `C` + 29 caracteres hexadecimais (30 no total). A entrada inclui empresa, ID interno do cliente, nome, NIF, país normalizado, morada original e estruturada, conta SAF-T, telefone, email e indicador de autofaturação.
- **ProductCode:** `P` + 59 caracteres hexadecimais (60 no total). A entrada inclui empresa, ID interno do produto, código, descrição, unidade, ProductType e ProductNumberCode.
- Mesmo retrato e mesma versão do algoritmo produzem o mesmo ID.
- Alterações posteriores aos dados mestre criam outro ID histórico; colisões de um ID com conteúdo diferente bloqueiam a exportação.
- A extensão `intl` é obrigatória para normalização Unicode canónica.

## Persistência e versões de snapshot

- Facturas e notas de crédito/débito usam snapshot v4.
- Recibos usam snapshot v2.
- CustomerID e ProductCode são congelados no momento da emissão.
- Notas de crédito reutilizam os dados congelados da factura de origem.
- O exportador monta MasterFiles apenas com os snapshots efectivamente referenciados no período.
- Snapshots anteriores às versões actuais não são enriquecidos com o cadastro actual; a auditoria integrada na pré-validação bloqueia os documentos incompletos.

## Campos fiscais relacionados

- Customer: AccountID usa `Desconhecido` quando não existe conta contabilística, literal permitido pelo XSD; consumidor final sem NIF usa `999999999`, previsto no esquema. BillingAddress estruturada e SelfBillingIndicator são congelados.
- Product: ProductType e ProductNumberCode são campos explícitos no cadastro e congelados no snapshot. Nunca inferir ProductType a partir de `controla_stock`.
- Invoice Line: ProductCode tem de apontar para produto persistido; ProductDescription, UnitOfMeasure e TaxPointDate são obrigatórios.
- Linhas livres sem produto não recebem ProductCode fictício e bloqueiam a exportação.
- TaxPointDate é introduzida na linha da factura; nas notas de crédito é herdada da linha original.

## Limitações e bloqueios deliberados

- FA não está representada no enum InvoiceType do XSD adoptado e é bloqueada.
- Autofaturação, IVA de caixa e faturação por terceiros com indicadores activos ainda não têm tratamento fiscal integral e bloqueiam.
- O serializador Payments não está concluído. Qualquer período com recibos é bloqueado.
- A implementação ainda carece de execução da suite, validação XML integral pelo XSD e prova de homologação/aceitação AGT.

## Critérios de aceitação

- IDs com comprimento exacto e formato XSD.
- Repetição do mesmo snapshot produz o mesmo ID.
- Alterações cadastrais posteriores não alteram snapshots emitidos.
- Mudanças em qualquer campo que integra a identidade geram IDs diferentes.
- Cada referência documental corresponde a exactamente um registo MasterFiles.
- Colisões e snapshots incompletos causam bloqueio explícito.
- Nenhum dado obrigatório é reconstruído silenciosamente a partir do cadastro actual.

## Reconciliação de testes e validação (2026-12-30)

A CI aprovada na PR #281 cobre os jobs indicados na execução dessa PR, incluindo MySQL/concorrência e E2E CSP. Não constitui prova de que o exportador SAF-T completo foi executado contra o XSD 1.01_01 nem de que a AGT aceitou um ficheiro.

Mantêm-se os bloqueios deste documento: FA e regimes especiais não suportados, serialização completa de `Payments`, validação XML integral e homologação/aceitação AGT. Só alterar estes estados após anexar execução reproduzível do validador com o XSD versionado e evidência HML correspondente.
