# Validação do SAF-T (AO) — estado da implementação

## O que está provado e o que não está

| Camada | Quem faz | Estado |
|---|---|---|
| Coerência interna dos documentos (totais, IVA, hash, numeração, códigos fiscais) | `SafTPreValidacao` | Automática; bloqueia a geração quando encontra erros |
| XML bem formado | `DOMDocument` | Verificável na geração e nos testes |
| Conformidade estrutural com o XSD oficial | `SafTValidadorXsd` | **Por validar** contra o XSD de referência 1.01_01 |
| Aceitação pela AGT | homologação/submissão oficial | **Por provar** |

Passar na pré-validação interna ou produzir XML bem formado **não** significa conformidade SAF-T (AO), certificação do software ou aceitação pela AGT.

## O que o exportador inclui atualmente

O exportador gera os blocos `Header`, `MasterFiles` e `SourceDocuments`, incluindo:

- `SalesInvoices`: facturas e notas de crédito/débito emitidas no período;
- `Payments`: recibos RC/RG incluídos no período;
- `TaxTable` e `DocumentTotals`;
- informação de hash e versão da chave, quando existente.

Os recibos **já são exportados** em `Payments`. A estrutura concreta desse bloco continua provisória e depende de validação contra o XSD oficial; não se deve confundir a presença do bloco com conformidade.

## Snapshots fiscais

Desde a versão 3 do snapshot, novas emissões de facturas e notas de crédito/débito congelam:

- identificação e morada do adquirente no momento da emissão;
- identificação do produto associado à linha (código, descrição e unidade), quando existe;
- descrição, quantidade, preço, taxa, valores e fundamento fiscal da linha;
- dados do emitente e configuração fiscal usada.

Os snapshots históricos anteriores à alteração não são preenchidos retroactivamente com dados actuais do cadastro. Isso evitará apresentar como histórico um dado que pode ter sido alterado depois da emissão. As linhas sem produto associado continuam válidas como linhas de serviço/descrição livre, sujeitas aos requisitos do XSD que vier a ser confirmado.

## Como validar contra o XSD de referência

O projecto adopta o XSD `SAFTAO1.01_01.xsd`, versão **1.01_01** (namespace `urn:OECD:StandardAuditFile-Tax:AO_1.01_01`), como referência técnica para implementação e testes. Esta é a versão de referência definida para o projecto. A adopção técnica não equivale, por si só, a homologação do software nem a aceitação de ficheiros pela AGT.

1. Obtém o ficheiro `SAFTAO1.01_01.xsd` do repositório público `assoft-portugal/SAF-T-AO` e guarda-o em `storage/app/faturacao/saft/SAF-T-AO.xsd` ou define `FATURACAO_SAFT_XSD_PATH`.
2. Corre:

   ```bash
   php artisan faturacao:saft-validar <empresa_id> 2026-01-01 2026-12-31 --guardar=/tmp/saft.xml
   # ou, com outro XSD: --xsd=/caminho/SAF-T-AO.xsd
   ```

3. Analisa todos os erros e valida também um conjunto representativo de documentos reais, incluindo facturas, notas de crédito/débito, recibos, isenções e documentos anulados.

O comando devolve erro se faltar o XSD, se falharem as regras fiscais internas ou se o XML não for conforme ao XSD configurado.

## Identificação exacta do XSD adoptado

Para tornar a referência reproduzível, o artefacto de referência é o ficheiro `XSD/SAFTAO1.01_01.xsd` do repositório público `assoft-portugal/SAF-T-AO`, na revisão registada nesta documentação. A publicação de referência identifica o artefacto como `1.01_01.0.008` e publica o seguinte SHA-256:

```text
8b48b5a834ac91ad49e1d0e73fb843ce938db0b26182a3c020813a7b033389e2  XSD/SAFTAO1.01_01.xsd
```

O nome configurável `SAF-T-AO.xsd` no servidor é apenas um caminho operacional; não identifica, por si só, a versão do esquema. O validador calcula o SHA-256 do ficheiro efectivamente carregado. Em produção, a geração e a validação SAF-T ficam bloqueadas se o ficheiro não corresponder exactamente ao SHA-256 acima; a mera existência de um ficheiro XSD não é suficiente. Em desenvolvimento e testes podem ser usados esquemas auxiliares, mas o resultado fica limitado ao XSD indicado e não é identificado como validação da referência 1.01_01. A execução regista no metadata o nome, o SHA-256 e se a referência adoptada foi efectivamente verificada.

## Namespace

O `xmlns` do ficheiro é, por ordem: `faturacao.saft_namespace` (`FATURACAO_SAFT_NAMESPACE`) ou o `targetNamespace` do XSD configurado, se existir. Sem nenhum dos dois, o ficheiro não leva namespace. A compatibilidade de `elementFormDefault` só fica demonstrada pela validação contra o XSD correcto.

## Pontos ainda por fechar

- Manter a versão 1.01_01 como referência do projecto e confirmar com a AGT eventuais actualizações ou instruções de produção antes de submissões oficiais.
- Alinhar cabeçalho, moradas estruturadas, tabelas mestras, estados, linhas, impostos e totais com esse XSD.
- Confirmar o mapeamento oficial dos tipos de documento e dos pagamentos, incluindo anulações.
- Definir a origem fiscal dos dados de produto para documentos históricos sem snapshot.
- Confirmar o âmbito e as regras aplicáveis ao ficheiro de facturação (SAF-T F); não o confundir com SAF-T C (contabilidade) nem com ficheiro de inventário.

## Matriz técnica de referência — XSD público 1.01_01

Foi feita uma leitura estrutural do ficheiro `XSD/SAFTAO1.01_01.xsd` no repositório público `assoft-portugal/SAF-T-AO`, branch `master`, commit `ed86c7d5a5ab21cf5ebb410507a5de04a86663f3`. O esquema identifica a AGT como autora e a ASSOFT e outros participantes como contribuidores.

Esta é a referência técnica adoptada para o desenvolvimento e os testes do projecto. A matriz abaixo regista incompatibilidades observáveis entre esse ficheiro e o exportador actual; não é uma declaração de homologação ou aceitação pela AGT.

| Área | Estrutura indicada pelo XSD 1.01_01 | Estado observado no exportador |
|---|---|---|
| Namespace | `urn:OECD:StandardAuditFile-Tax:AO_1.01_01` | Opcional/configurável; sem XSD configurado pode não existir namespace |
| Header | Inclui, pela ordem definida, `TaxEntity`, `ProductCompanyTaxID`, `SoftwareValidationNumber` e `CompanyAddress` estruturada | Faltam campos obrigatórios; morada é texto simples; `SoftwareCertificateNumber` não substitui automaticamente `SoftwareValidationNumber` |
| Customer | `CustomerID`, `AccountID`, `CustomerTaxID`, `CompanyName`, `BillingAddress` estruturada e `SelfBillingIndicator` | Exporta apenas ID, NIF, nome e endereço textual |
| Identidade Customer | O XSD declara unicidade de `CustomerID` em `MasterFiles` | Não é possível exportar duas versões históricas do mesmo cliente com o mesmo ID; usar o ID actual também perde o retrato histórico |
| Product | Exige `ProductType`, `ProductCode`, `ProductDescription` e `ProductNumberCode` | Exporta apenas código e descrição; o cadastro Produto não possui campo explícito para ProductType |
| Identidade Product | O XSD declara unicidade de `ProductCode` em `MasterFiles` | A exportação actual percorre o catálogo actual, sem reconstruir versões a partir dos snapshots |
| Invoice | Exige bloco `DocumentStatus`, datas/estado, `SourceID`, `SourceBilling`, hash, tipo, regimes especiais e CustomerID, entre outros | O exportador coloca `InvoiceStatus` directamente no documento e não gera o bloco completo |
| Invoice Line | Exige número da linha, ProductCode, ProductDescription, Quantity, UnitOfMeasure, UnitPrice, TaxPointDate, Description, valor a débito/crédito e Tax | O exportador não gera vários destes campos, incluindo ProductCode, UnitOfMeasure e TaxPointDate |
| Payments | Exige bloco `DocumentStatus`, SourceID, SystemEntryDate, CustomerID, linhas com origem/data e totais completos | A estrutura actual é provisória e não segue a sequência completa indicada no XSD |

### Consequências para os snapshots

- O snapshot v3 congela nome/NIF/país/morada do adquirente e código/descrição/unidade do produto, mas não congela `AccountID`, `SelfBillingIndicator` nem `ProductType`.
- O modelo `Produto` actual não possui um atributo inequívoco para distinguir produto, serviço ou outro tipo SAF-T. Não inferir esse tipo apenas de `controla_stock`.
- Os recibos emitidos passam a guardar `snapshot_fiscal` próprio; o exportador SAF-T ainda não consome esse snapshot e continua a depender do mapeamento actual do cliente e da factura de origem.
- Como o XSD impõe unicidade de `CustomerID` e `ProductCode`, duplicar entradas com o mesmo identificador para representar versões históricas torna o XML inválido. Um identificador derivado por versão pode ser tecnicamente possível, mas exige uma regra determinística, estável, dentro dos limites do XSD e aplicada consistentemente a MasterFiles e documentos.
- Documentos anteriores ao snapshot v3 não devem receber dados históricos inventados a partir do cadastro actual. A exportação deverá distinguir explicitamente dados congelados, dados recuperáveis e dados históricos indisponíveis.


### Snapshot fiscal dos recibos — FATURAÇÃO-07

A emissão de cada recibo guarda, na mesma transacção e antes de concluir a gravação do estado emitido, um snapshot próprio com emitente, adquirente, tipo/número/data do recibo, valor, moeda e meio de pagamento. Quando existe factura associada, o snapshot conserva também a referência e uma cópia do snapshot fiscal da factura de origem disponível naquele momento. Recibos de adiantamento sem factura guardam os seus próprios dados e deixam `documento_origem` a nulo.

O snapshot não altera o payload JWS, não substitui a assinatura fiscal e não é ainda consumido pelo exportador SAF-T. A sua existência **não significa validação contra XSD, conformidade SAF-T nem homologação/aceitação pela AGT**. A transformação XML permanece fora desta fase até confirmação da versão de esquema aplicável e definição das regras para identificadores históricos únicos.

### Decisões técnicas antes de alterar o XML

1. Obter/confirmar junto da AGT a versão vigente do XSD e os requisitos específicos de SAF-T F, incluindo namespace e regras de preenchimento.
2. Definir como representar versões históricas de clientes/produtos respeitando as chaves únicas do esquema, sem alterar os identificadores fiscais originais dos documentos.
3. Definir campos de origem para `AccountID`, `SelfBillingIndicator`, `ProductType`, `TaxPointDate` e dados estruturados de morada; não usar valores fictícios para satisfazer o XSD.
4. Definir tratamento de recibos e documentos legados sem snapshot.
5. Só então implementar o mapeamento e acrescentar fixtures XML validadas contra o XSD confirmado, mantendo a indicação explícita de que validação XSD não equivale a homologação/aceitação AGT.

## Auditoria de integridade dos snapshots — FATURAÇÃO-08

Foi acrescentado o comando de leitura `php artisan faturacao:saft-auditar-snapshots <empresa_id> <inicio> <fim>`. A auditoria percorre facturas, notas de crédito/débito e recibos emitidos no período e classifica cada documento como `completo`, `ausente` ou `inconsistente`. Verifica versão, identidade da empresa/cliente e campos históricos essenciais, incluindo linhas de factura ou dados próprios do recibo.

Documentos antigos sem snapshot são reportados como **ausentes/legados**; não são preenchidos com dados actuais do cadastro e não são alterados. A auditoria não muda o exportador XML, não bloqueia a emissão, não valida o XSD e não constitui prova de conformidade ou aceitação AGT. Inconsistências estruturais devolvem código de saída de erro para facilitar automação.

A auditoria também verifica a presença das chaves previstas nas linhas do snapshot v3 e compara, nos recibos, tipo, número, data de emissão, valor, moeda e meio de pagamento com os campos persistidos do próprio recibo. Estas comparações detectam divergências posteriores; não usam o cadastro actual para reconstituir ou corrigir o snapshot.

Desde FATURAÇÃO-16, a pré-validação executada antes da geração também consome esta auditoria. Qualquer factura, nota ou recibo do período classificado como `ausente` ou `inconsistente` bloqueia a geração SAF-T, tanto no job como no comando de validação. O diagnóstico identifica o documento e os problemas encontrados. A regra é somente de leitura: não altera snapshots, não tenta recuperar dados e não consulta o cadastro actual para preencher lacunas. Documentos legados sem snapshot exigem uma fonte histórica verificável e um procedimento aprovado antes de poderem ser exportados.

Exemplo:

```bash
php artisan faturacao:saft-auditar-snapshots 12 2026-01-01 2026-12-31
```

## Fora do âmbito desta validação técnica

Regimes de IVA, diferenciação por região, retenções na fonte e tabelas fiscais oficiais exigem legislação em vigor e confirmação contabilística/AGT. Não se devem inventar códigos, estados, campos ou regras para fazer o XML parecer válido.


### Identificadores históricos — FATURAÇÃO-17

As novas emissões congelam no snapshot um CustomerID determinístico (30 caracteres) e, para cada linha associada a produto persistido, um ProductCode determinístico (60 caracteres). O algoritmo actual é identificado como sha256-v1 e incorpora a empresa e os atributos fiscais/operacionais já congelados no próprio snapshot. Os recibos também congelam o CustomerID.

A auditoria de snapshots exige a versão do algoritmo e valida o formato dos identificadores. Snapshots antigos sem estes campos passam a ser classificados como inconsistentes e a pré-validação SAF-T bloqueia a exportação do período; não são enriquecidos retroactivamente. Linhas sem produto mantêm ProductCode nulo e não recebem produto fictício.

Esta fase não altera o XML. O exportador ainda terá de consumir os IDs exclusivamente dos snapshots, construir MasterFiles apenas a partir dos registos históricos referenciados e detectar colisões comparando a identidade de origem. ProductType, ProductNumberCode, AccountID, SelfBillingIndicator, morada estruturada e outros campos sem origem aprovada continuam a bloquear a conclusão do mapeamento XSD.
