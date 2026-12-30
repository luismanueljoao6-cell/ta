# Matriz de mapeamento SAF-T (AO) — XSD 1.01_01

## Âmbito e fonte

Esta matriz compara a implementação actual de `SafTExportService` com o esquema `XSD/SAFTAO1.01_01.xsd`, publicação `1.01_01.0.008`, do repositório público `assoft-portugal/SAF-T-AO`.

- Namespace-alvo: `urn:OECD:StandardAuditFile-Tax:AO_1.01_01`.
- A matriz é uma análise técnica do código e do XSD, não uma declaração de conformidade.
- A referência técnica adoptada não prova homologação do software nem aceitação de ficheiros pela AGT.
- Não alterar o XML de produção com base em valores presumidos. Cada campo obrigatório tem de ter origem de dados e regra de transformação demonstradas.

## Estado actual confirmado no código

O exportador actual continua explicitamente identificado como provisório em `SafTExportService`. Esta matriz não remove esse aviso.

| Área | XSD 1.01_01 | Implementação observada | Situação |
|---|---|---|---|
| Raiz | `AuditFile` com namespace do esquema | Raiz criada; namespace depende de configuração/XSD | Rever e testar |
| Header | Sequência obrigatória com identificação fiscal, morada estruturada, datas, base contabilística, entidade fiscal, validação e produto | Implementado a partir do snapshot do emitente; ainda por validar integralmente pelo XSD | Por validar |
| Customer | `CustomerID`, `AccountID`, `CustomerTaxID`, `CompanyName`, `BillingAddress`, `SelfBillingIndicator` | Reconstruído do snapshot com morada estruturada e indicadores explícitos | Por validar |
| Product | `ProductType`, `ProductCode`, `ProductDescription`, `ProductNumberCode` | Reconstruído do snapshot; classificação e número de produto exigidos | Por validar |
| SalesInvoices/Invoice | `DocumentStatus`, hash, datas, tipo, `SpecialRegimes`, origem, cliente e linhas pela ordem do XSD | Serializador actualizado; FA e regimes especiais activos bloqueados | Por validar |
| Invoice/Line | Inclui número, código e descrição do produto, quantidade, unidade, preço, data fiscal, descrição, valor e imposto | Serializador actualizado; linhas sem produto ou TaxPointDate são bloqueadas | Por validar |
| Payments | Estrutura própria de pagamentos/recibos | Não é emitido; períodos com recibos são bloqueados até fechar o mapeamento completo | Bloqueado intencionalmente |

## Mapeamento e decisões por área

### 1. Header

O XSD exige, entre outros, `AuditFileVersion`, `CompanyID`, `TaxRegistrationNumber`, `TaxAccountingBasis`, `CompanyName`, `CompanyAddress`, `FiscalYear`, `StartDate`, `EndDate`, `CurrencyCode`, `DateCreated`, `TaxEntity`, `ProductCompanyTaxID`, `SoftwareValidationNumber`, `ProductID` e `ProductVersion`.

Lacunas confirmadas:
- O exportador emite `SoftwareCertificateNumber`; o elemento do XSD é `SoftwareValidationNumber`.
- `CompanyAddress` deve seguir a estrutura de morada angolana, não texto livre.
- `TaxEntity` e `ProductCompanyTaxID` não estão no cabeçalho actual.
- `ProductID` deve identificar aplicação e empresa produtora no formato definido pelo tipo do XSD; o valor actual por omissão não demonstra essa identificação completa.
- `SoftwareValidationNumber` tem padrão próprio; o XSD admite `0` quando não aplicável. Não confundir número de validação com um número interno de certificado.

Decisão pendente: mapear os dados legais da empresa produtora, identificação fiscal da entidade, morada estruturada e número de validação aplicável antes de implementar o cabeçalho.

### 2. Customer e identidade histórica do adquirente

O XSD exige a sequência `CustomerID`, `AccountID`, `CustomerTaxID`, `CompanyName`, `BillingAddress` e `SelfBillingIndicator`, com elementos opcionais intermédios.

O `CustomerID` tem limite de 30 caracteres e deve ser único no conjunto de clientes. O documento de venda referencia este identificador, não uma chave estrangeira arbitrária sem correspondência no `MasterFiles`.

O snapshot fiscal v3 congela `cliente_id`, nome, NIF, país e morada, mas ainda não congela:
- identificador SAF-T do cliente;
- `AccountID` contabilístico;
- morada dividida nos componentes exigidos pelo XSD;
- indicador de autofacturação.

Lacunas confirmadas:
- O exportador usa clientes actuais do cadastro para gerar `MasterFiles`.
- O documento usa `cliente_id` directamente em `CustomerID`.
- A morada é emitida como elemento simples `Address`, em vez de `BillingAddress` estruturada.
- O XSD exige `SelfBillingIndicator` e `AccountID`.

Decisões pendentes:
1. Definir identificador histórico determinístico, único por registo fiscal relevante e limitado a 30 caracteres.
2. Garantir que cada documento referencia exactamente o identificador criado a partir do seu snapshot.
3. Definir a conta contabilística de cliente ou bloquear exportação quando não exista mapeamento válido; não inventar uma conta.
4. Capturar morada estruturada na emissão, incluindo cidade/província e país, sem reconstruir documentos antigos a partir do cadastro actual.
5. Definir o tratamento de autofacturação com origem explícita.
6. Definir o tratamento de consumidores finais. O XSD documenta o registo genérico “Consumidor final” com NIF `999999999`; não se deve transformar automaticamente clientes distintos sem NIF num único registo se isso apagar informação necessária ou criar referências inconsistentes. A regra de consolidação tem de ser explícita e testada.

### 3. Product e linhas de documento

O XSD exige em `Product` os elementos `ProductType`, `ProductCode`, `ProductDescription` e `ProductNumberCode` (além de `ProductGroup` opcional).

O `ProductType` aceita:
- `P`: produtos;
- `S`: serviços;
- `O`: outros;
- `E`: impostos especiais de consumo;
- `I`: outros impostos, taxas e encargos parafiscais.

O tipo não pode ser inferido de `controla_stock`. O modelo `Produto` actual não tem classificação SAF-T explícita. `ProductNumberCode` também é obrigatório e não existe no modelo/snapshot actual; o seu significado e origem operacional precisam de decisão documentada, sem copiar automaticamente o código interno.

O snapshot v3 congela código, descrição, unidade e ID do produto quando existe, mas não congela `ProductType` nem `ProductNumberCode`.

Lacunas confirmadas:
- `MasterFiles` é actualmente criado a partir do catálogo actual da empresa, não dos produtos efectivamente referenciados nos documentos do período.
- Não existe tipo SAF-T explícito no modelo.
- Linhas de serviço/descrição livre podem não ter produto associado, mas o XSD exige `ProductCode`, `ProductDescription` e `UnitOfMeasure` na linha.
- O exportador não produz actualmente todos os elementos obrigatórios da linha.

Decisões pendentes:
1. Introduzir classificação explícita de produto/serviço e congelá-la no snapshot.
2. Definir origem de `ProductNumberCode`, validação e comportamento para registos antigos.
3. Definir identificador histórico de produto com limite de 60 caracteres para `ProductCode`, sem colisões entre produtos ou snapshots distintos.
4. Definir representação de linhas sem produto associado. Não criar produto fictício silenciosamente nem inferir que toda a linha livre é serviço sem regra de negócio aprovada.
5. Gerar `MasterFiles` a partir dos registos históricos efectivamente referenciados no período, mantendo unicidade e correspondência com as linhas.

### 4. SalesInvoices e DocumentStatus

A estrutura de cada `Invoice` tem sequência definida pelo XSD. O estado está dentro de `DocumentStatus`, que inclui `InvoiceStatus`, `InvoiceStatusDate`, `SourceID` e `SourceBilling` (e `Reason` opcional). Depois surgem, pela ordem do esquema, hash, data, tipo, `SpecialRegimes`, origem, data de entrada no sistema, cliente e linhas.

O exportador actual coloca `InvoiceStatus` directamente em `Invoice` e não constrói `DocumentStatus` nem `SpecialRegimes`.

Decisões pendentes:
- Mapear estados emitidos/anulados e respectivas datas, incluindo documentos históricos em que a data exacta do estado não exista.
- Definir `SourceID` e `SourceBilling` a partir da origem real do documento.
- Mapear os regimes especiais com base na configuração fiscal congelada, sem assumir valores por omissão.
- Confirmar a estrutura de notas de crédito/débito e a referência ao documento de origem segundo o XSD.

### 5. Invoice/Line

A sequência obrigatória inclui `LineNumber`, `ProductCode`, `ProductDescription`, `Quantity`, `UnitOfMeasure`, `UnitPrice`, `TaxPointDate`, `Description`, um dos valores `DebitAmount`/`CreditAmount` e `Tax`, além de elementos opcionais.

O snapshot v3 já preserva quantidade, unidade quando existe produto, preço, descrição, taxa, valores e motivo de isenção. Não preserva uma data fiscal própria da linha. A ausência de produto não elimina a obrigatoriedade dos campos de produto na linha SAF-T.

Decisões pendentes:
- Definir numeração estável das linhas.
- Capturar `TaxPointDate` no momento da emissão ou estabelecer regra legal e operacional aprovada para o seu preenchimento.
- Garantir que código, descrição e unidade da linha correspondem ao registo em `MasterFiles`.
- Mapear impostos e isenções com os códigos aceites pelo XSD, sem traduzir códigos internos por aproximação.
- Preservar a semântica de débito/crédito das facturas e notas de crédito/débito.

### 6. Recibos em Payments

Os recibos possuem snapshot fiscal próprio desde FATURAÇÃO-07. A exportação em `Payments` não deve voltar a consultar o cadastro actual para reconstruir adquirente, documento, valores ou meio de pagamento. O mapeamento do tipo `Payment`, estado, origem, linhas, impostos e referências será tratado numa matriz específica antes de alterar o XML.

## Regras de integridade a implementar depois da aprovação do desenho

1. Cada referência `CustomerID` de documento tem de existir uma única vez em `MasterFiles/Customer`.
2. Cada referência `ProductCode` de linha tem de existir uma única vez em `MasterFiles/Product`.
3. Identificadores têm de respeitar os limites e tipos do XSD e ser estáveis para o mesmo snapshot.
4. Não usar dados actuais do cadastro para completar silenciosamente snapshots históricos incompletos.
5. Bloquear a exportação de documentos sem dados obrigatórios e reportar a causa, em vez de gerar XML aparentemente válido com dados fabricados.
6. Validar a ordem dos elementos e o documento completo com o XSD exacto 1.01_01.
7. Testar isolamento por empresa, unicidade, colisões, consumidores finais, serviços sem produto, documentos antigos, notas de crédito/débito e recibos.

## Fora do âmbito desta fase

- Não altera o exportador XML nem a emissão fiscal.
- Não migra dados nem preenche snapshots antigos.
- Não declara conformidade SAF-T, homologação ou aceitação AGT.
- Não decide por suposição os dados contabilísticos, os regimes especiais, a classificação de produtos ou o número de validação.

## Critério para avançar à implementação

A implementação só começa depois de cada campo obrigatório ter origem de dados definida, regra de transformação aprovada, comportamento de legado documentado e testes de regressão especificados. A validação XSD completa será requisito de aceitação da fase de implementação.


## Actualização de implementação — 2026-12-07

A matriz acima descreve a análise inicial. O estado actual do código foi alterado na branch de implementação:

- Facturas/notas congelam snapshot v4; recibos congelam v2. A auditoria de snapshots passou a integrar a pré-validação do job.
- Header usa CompanyID (registo comercial), TaxRegistrationNumber (NIF), CompanyAddress estruturada, TaxEntity por empresa, ProductCompanyTaxID, SoftwareValidationNumber, ProductID e ProductVersion.
- MasterFiles.Customer e Product são reconstruídos exclusivamente dos snapshots do período. AccountID usa `Desconhecido` quando não existe conta e consumidor final usa `999999999`, ambos valores documentados pelo XSD.
- ProductType/ProductNumberCode, morada estruturada, SelfBillingIndicator e TaxPointDate são capturados para novas emissões. Linhas sem produto são bloqueadas.
- DocumentStatus, SpecialRegimes, SourceID/SourceBilling, referências e totais foram implementados. FA, regimes especiais activos e períodos com recibos permanecem bloqueados.
- A implementação ainda não foi testada nem validada integralmente pelo XSD nesta etapa. Não declarar conformidade ou homologação antes dessa evidência.


## Actualização normativa — factura de adiantamento (FA), 2026-12-07

A leitura directa da enumeração `InvoiceType` no XSD adoptado `SAFTAO1.01_01.xsd` confirma os valores `FT`, `FR`, `VD`, `GF`, `FG`, `AC`, `AR`, `ND`, `NC`, `AF`, `TV` e os tipos específicos do sector segurador (`RP`, `RE`, `CS`, `LD`, `RA`). **O valor `FA` não existe nesta enumeração.**

O Decreto Presidencial n.º 71/25, artigo 4.º, n.º 1, determina a emissão de factura para adiantamentos e pagamentos antecipados; o artigo 8.º, n.º 10, determina que a regularização de facturas de adiantamento seja feita por notas de crédito. Portanto:

- A obrigação legal de documentar o adiantamento não autoriza a inventar um `InvoiceType` SAF-T.
- Não mapear `FA` automaticamente para `FT`, `FR`, `AR` ou outro tipo sem especificação técnica oficial que demonstre a equivalência.
- Manter o bloqueio explícito de `FA` no exportador SAF-T enquanto a AGT não publicar/confirmar a representação correspondente.
- Manter igualmente bloqueados os períodos cuja regularização de FA dependa de abatimentos internos ainda sem representação fiscal homologada.
- Registar a resposta formal da AGT e o teste HML antes de alterar esta decisão.

Esta decisão é deliberadamente conservadora: preserva a obrigação de emitir o documento fiscal comercial e impede apenas a produção de um SAF-T com um tipo de documento que o XSD não admite. A ausência de `FA` no XSD é uma constatação estrutural; a representação alternativa eventualmente aceite pela AGT continua a exigir confirmação externa.


## Actualização complementar — canais de comunicação distintos

A enumeração `InvoiceType` do XSD SAF-T 1.01_01 não é a enumeração `documentType` da API JSON de facturação electrónica. O Anexo I do Decreto Executivo n.º 683/25 inclui `FA` e `RC` na API JSON; o XSD SAF-T não inclui `FA` em `InvoiceType`, mas inclui `RC`, `RG` e `AR` em `Payments/PaymentType`.

Consequências:
- A factura de adiantamento FA continua a ser um tipo válido na comunicação JSON à AGT. O bloqueio descrito nesta matriz aplica-se exclusivamente à exportação SAF-T XML.
- Não transportar o valor `FA` para `InvoiceType` do XML nem convertê-lo automaticamente em `FT` sem confirmação técnica oficial da AGT.
- RC é reservado ao regime de IVA de caixa, mas o payload está em divergência: o Anexo I do Decreto 683/25 indica `paymentReceipt`, enquanto o schema vivo 2.0 da AGT indica `lines` para RC. O módulo mantém o envio RC bloqueado até esclarecimento escrito ou homologação reproduzível.
- A serialização SAF-T de recibos continua bloqueada globalmente até completar `Payments`; o facto de RC existir no enum do XSD não significa que o serializador esteja concluído.

**Fontes normativas/técnicas:** Decreto Executivo n.º 683/25, Anexo I (API de facturação electrónica); XSD SAF-T AO 1.01_01 adoptado no módulo; documentação técnica do Portal do Parceiro da AGT para o uso do tipo RC.


## Nota de segurança — divergência operacional do tipo RC

A enumeração do Anexo I do Decreto Executivo n.º 683/25 e a documentação operacional viva da AGT não coincidem no payload do tipo RC. O Anexo I inclui RC na lista de documentos sem `lines` e com `paymentReceipt`; o schema vivo 2.0 enumera RC como tipo, mas só exclui AR/RG de `lines` e só exige `paymentReceipt` para AR/RG. Não assumir qual das duas estruturas será aceite em produção. A emissão/submissão RC mantém-se bloqueada com AGT activa até clarificação oficial ou homologação documentada.

A restrição de RC ao regime de IVA de caixa mantém-se, independentemente da estrutura final do payload. Esta divergência é específica da API JSON e não altera a enumeração RC em `Payments/PaymentType` do XSD SAF-T.

## Reconciliação do estado (2026-12-30)

As notas de implementação intermédias neste documento não devem ser lidas como prova de conformidade. A adopção do XSD 1.01_01 como referência do projecto é uma decisão técnica; não prova que seja o esquema oficialmente aceite para cada fluxo nem que o ficheiro integral passe na validação.

Estado a preservar:
- `Payments` permanece bloqueado/incompleto e períodos com recibos não são publicados.
- FA e regimes especiais sem mapeamento completo permanecem bloqueados.
- RC permanece bloqueado na API AGT até clarificação da divergência de payload; isto é distinto do enum do XSD SAF-T.
- O limite de 172 caracteres do campo `Hash` não pode ser contornado truncando ou transformando o JWS.
- A validação XSD integral deve executar sobre o XML final produzido, usando XSD versionado e checksum registado.
- Mesmo um XML válido no XSD não prova homologação, aceitação ou certificação AGT.

A execução CI aprovada da PR #281 não altera estes estados fiscais: os seus jobs de MySQL, concorrência, E2E CSP e auditoria de dependências não são evidência de homologação SAF-T.
