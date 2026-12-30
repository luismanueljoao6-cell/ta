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
- `Payments`: existe um serializador provisório, mas a pré-validação bloqueia períodos que contenham recibos até estar concluído e validado o mapeamento fiscal de linhas, origens, impostos, estados e totais;
- `TaxTable` e `DocumentTotals`;
- informação de hash e versão da chave, quando existente.

Embora exista código para `Payments`, a pré-validação impede a publicação de períodos com recibos. O bloco continua provisório e não está aprovado para uso fiscal; não se deve confundir a existência do serializador com conformidade.

## Snapshots fiscais

Desde a versão 4 do snapshot, novas emissões de facturas e notas de crédito/débito congelam:

- identificação e morada estruturada do adquirente, conta SAF-T, país e indicador de autofacturação;
- identificação histórica CustomerID e ProductCode;
- classificação ProductType e ProductNumberCode do produto;
- TaxPointDate por linha, descrição, quantidade, preço, taxa, valores e fundamento fiscal;
- número de registo comercial, TaxEntity, dados do emitente, SourceID e regimes especiais declarados.

Os snapshots históricos anteriores à alteração não são preenchidos retroactivamente com dados actuais do cadastro. Isso evitará apresentar como histórico um dado que pode ter sido alterado depois da emissão. As linhas sem produto associado são bloqueadas na pré-validação SAF-T: o XSD exige ProductCode, ProductDescription e UnitOfMeasure; não é criado produto fictício.

## Como validar contra o XSD de referência

O projecto adopta o XSD `SAFTAO1.01_01.xsd`, versão **1.01_01** (namespace `urn:OECD:StandardAuditFile-Tax:AO_1.01_01`), como referência técnica para implementação e testes. Esta é a versão de referência definida para o projecto. A adopção técnica não equivale, por si só, a homologação do software nem a aceitação de ficheiros pela AGT.

1. O XSD de referência `SAFTAO1.01_01.xsd` já está incluído em `Modules/Faturacao/resources/xsd/`. A configuração aponta para esse ficheiro por omissão. Só define `FATURACAO_SAFT_XSD_PATH` se estiveres a substituir o ficheiro por uma cópia cuja identidade e SHA-256 tenham sido verificados.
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
- Validar integralmente a nova serialização de Header, MasterFiles, DocumentStatus, SpecialRegimes, linhas, impostos e totais contra o XSD exacto 1.01_01.
- Fechar o serializador Payments; períodos com recibos permanecem bloqueados.
- Confirmar o tratamento de FA e regimes especiais; FA e regimes especiais não suportados são bloqueados.
- Definir migração operacional para documentos legados sem os campos agora obrigatórios, sem reconstrução retroactiva.
- Confirmar o âmbito e as regras aplicáveis ao ficheiro de facturação (SAF-T F); não o confundir com SAF-T C (contabilidade) nem com ficheiro de inventário.

## Matriz técnica de referência — XSD público 1.01_01

Foi feita uma leitura estrutural do ficheiro `XSD/SAFTAO1.01_01.xsd` no repositório público `assoft-portugal/SAF-T-AO`, branch `master`, commit `ed86c7d5a5ab21cf5ebb410507a5de04a86663f3`. O esquema identifica a AGT como autora e a ASSOFT e outros participantes como contribuidores.

Esta é a referência técnica adoptada para o desenvolvimento e os testes do projecto. A matriz abaixo regista incompatibilidades observáveis entre esse ficheiro e o exportador actual; não é uma declaração de homologação ou aceitação pela AGT.

| Área | Estrutura indicada pelo XSD 1.01_01 | Estado observado no exportador |
|---|---|---|
| Namespace | `urn:OECD:StandardAuditFile-Tax:AO_1.01_01` | Opcional/configurável; sem XSD configurado pode não existir namespace |
| Header | Inclui, pela ordem definida, `TaxEntity`, `ProductCompanyTaxID`, `SoftwareValidationNumber` e `CompanyAddress` estruturada | Mapeamento implementado; validação integral contra o XSD ainda não executada nesta fase |
| Customer | `CustomerID`, `AccountID`, `CustomerTaxID`, `CompanyName`, `BillingAddress` estruturada e `SelfBillingIndicator` | Mapeamento a partir dos snapshots implementado; validação XSD integral pendente |
| Identidade Customer | O XSD declara unicidade de `CustomerID` em `MasterFiles` | Não é possível exportar duas versões históricas do mesmo cliente com o mesmo ID; usar o ID actual também perde o retrato histórico |
| Product | Exige `ProductType`, `ProductCode`, `ProductDescription` e `ProductNumberCode` | Campos fiscais explícitos e mapeamento a partir dos snapshots implementados; validação XSD integral pendente |
| Identidade Product | O XSD declara unicidade de `ProductCode` em `MasterFiles` | A exportação actual percorre o catálogo actual, sem reconstruir versões a partir dos snapshots |
| Invoice | Exige bloco `DocumentStatus`, datas/estado, `SourceID`, `SourceBilling`, hash, tipo, regimes especiais e CustomerID, entre outros | Serialização dos campos principais implementada; validação XSD integral pendente e tipos/regimes não suportados continuam bloqueados |
| Invoice Line | Exige número da linha, ProductCode, ProductDescription, Quantity, UnitOfMeasure, UnitPrice, TaxPointDate, Description, valor a débito/crédito e Tax | Mapeamento implementado a partir dos snapshots; a emissão agora bloqueia linhas sem `TaxPointDate` persistida; validação XSD integral pendente |
| Payments | Exige bloco `DocumentStatus`, SourceID, SystemEntryDate, CustomerID, linhas com origem/data e totais completos | A estrutura actual é provisória e não segue a sequência completa indicada no XSD |

### Consequências para os snapshots

- Facturas/notas usam snapshot v4; recibos usam snapshot v2. A auditoria é integrada na pré-validação do job SAF-T.
- MasterFiles.Customer e MasterFiles.Product são reconstruídos apenas dos snapshots referenciados no período; colisões de IDs com conteúdo divergente bloqueiam a exportação.
- `AccountID` usa `Desconhecido` quando não existe conta contabilística, valor explicitamente permitido pelo XSD. Consumidor final sem NIF usa `999999999`, conforme a regra documentada no próprio XSD.
- ProductType, ProductNumberCode, morada estruturada, SelfBillingIndicator e TaxPointDate são capturados nas novas emissões; snapshots antigos não são enriquecidos.
- Linhas sem produto, documentos FA, regimes especiais activos e períodos com recibos são bloqueados até existir mapeamento fiscal completo.


### Snapshot fiscal dos recibos — FATURAÇÃO-07 (versão 2)

A emissão de cada recibo guarda, na mesma transacção e antes de concluir a gravação do estado emitido, um snapshot próprio com emitente, adquirente, tipo/número/data do recibo, valor, moeda e meio de pagamento. Quando existe factura associada, o snapshot conserva também a referência e uma cópia do snapshot fiscal da factura de origem disponível naquele momento. Recibos de adiantamento sem factura guardam os seus próprios dados e deixam `documento_origem` a nulo.

O snapshot não altera o payload JWS nem substitui a assinatura fiscal. O auditor valida a sua estrutura; o serializador Payments continua bloqueado e não consome recibos para gerar XML. A sua existência **não significa validação contra XSD, conformidade SAF-T nem homologação/aceitação pela AGT**. A transformação XML permanece fora desta fase até confirmação da versão de esquema aplicável e definição das regras para identificadores históricos únicos.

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

As novas emissões congelam no snapshot um CustomerID determinístico (30 caracteres) com identidade completa do adquirente e, para cada linha associada a produto persistido, um ProductCode determinístico (60 caracteres) com classificação e ProductNumberCode. O algoritmo actual é identificado como sha256-v2 e incorpora a empresa e os atributos fiscais/operacionais já congelados no próprio snapshot. Os recibos também congelam o CustomerID.

A auditoria de snapshots exige a versão do algoritmo e valida o formato dos identificadores. Snapshots antigos sem estes campos passam a ser classificados como inconsistentes e a pré-validação SAF-T bloqueia a exportação do período; não são enriquecidos retroactivamente. Linhas sem produto mantêm ProductCode nulo e não recebem produto fictício.

Esta fase não altera o XML. O exportador ainda terá de consumir os IDs exclusivamente dos snapshots, construir MasterFiles apenas a partir dos registos históricos referenciados e detectar colisões comparando a identidade de origem. ProductType, ProductNumberCode, AccountID, SelfBillingIndicator, morada estruturada e outros campos sem origem aprovada continuam a bloquear a conclusão do mapeamento XSD.


## Estado técnico da implementação — actualização de 2026-12-07

A implementação foi avançada na branch de trabalho, sem execução de testes/CI e sem validação integral do XML nesta etapa:

- Header: usa dados congelados do emitente, CompanyID separado do NIF, CompanyAddress estruturada, TaxEntity por empresa, ProductCompanyTaxID, SoftwareValidationNumber, ProductID e ProductVersion.
- MasterFiles: clientes e produtos são reconstruídos dos snapshots históricos; não se consulta o cadastro actual para completar documentos antigos.
- Invoice: gera DocumentStatus, SpecialRegimes, SourceID/SourceBilling, CustomerID, linhas com ProductCode/UnitOfMeasure/TaxPointDate, referências de notas e totais.
- Configuração: AccountID e NIF de consumidor final usam os valores expressamente documentados no XSD; classificação de produto, moradas, indicadores e origem são capturados no momento da emissão.
- Bloqueios: FA, regimes especiais activos, linhas sem produto, snapshots incompletos e períodos com recibos não geram ficheiros publicáveis.
- A emissão de FT/FA/NC/ND agora valida que cada linha tem `TaxPointDate` persistida e tipada; não usa a data de emissão como substituto. Em NC, a data é reconstruída da linha original.
- A correcção automática de documentos rejeitados pela AGT preserva `TaxPointDate`, tipo de operação, preço base e produto fiscal. Se o produto original foi removido, perdeu a classificação SAF-T ou a linha não tem produto/data históricos, a correcção automática é bloqueada em vez de criar um novo documento incompleto.
- Ainda não existe prova de conformidade até a suite ser executada e o XML integral passar pelo XSD adoptado. A aceitação/homologação AGT continua por provar.

### Integrações de módulos operacionais

- Atelier: o pedido liga a um produto de serviço (S), cada material a um produto de artigo (P), e a TaxPointDate vem de `servico_concluido_em`, registada ao passar para Pronto para Retirada. Pedidos antigos podem completar o mapeamento no detalhe; sem produto/data, não há factura final.
- Estúdio: cada sala liga a um produto de serviço para sessões por hora; cada projecto por pacote liga a um produto de serviço. Sessões usam o check-out real (`fim_real`) como TaxPointDate; pacotes só podem facturar após conclusão (`concluido_em`).
- A resolução e validação do produto (empresa, activo, ProductType, ProductNumberCode e taxa permitida) é centralizada no `FaturacaoGateway`.
- Sinais do Estúdio continuam bloqueados em qualquer ambiente até o fluxo FA/regularização ser suportado; nunca são substituídos por FT.

## Reconciliação de evidência (2026-12-30)

A CI da PR #281 executou com sucesso os jobs de qualidade, testes MySQL (incluindo concorrência real), E2E CSP e auditorias de dependências. Esta evidência actualiza a afirmação histórica de que a execução da CI dessa PR estava pendente, mas **não** prova que o XML SAF-T integral passou no XSD oficial, nem conclui o serializador `Payments`, o mapeamento fiscal de recibos ou a homologação. Mantém-se o bloqueio de períodos com recibos até concluir o mapeamento e validar o ficheiro completo contra o XSD aplicável.
