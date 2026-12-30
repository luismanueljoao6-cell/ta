# Matriz de origem dos campos SAF-T AO — FATURAÇÃO-12

## Objectivo

Consolidar a origem de dados observada no código para os campos obrigatórios do XSD SAF-T AO 1.01_01 e separar:
- dados actualmente disponíveis;
- dados congelados nos snapshots;
- dados que não têm origem explícita;
- decisões de negócio/contabilísticas que têm de ser aprovadas antes da implementação.

Esta fase é exclusivamente documental. Não altera modelos, migrations, snapshots, emissão, pré-validação ou XML.

## Regras de leitura

1. A existência de um campo com nome semelhante não prova equivalência semântica com o elemento XSD.
2. Não inferir campos fiscais a partir de campos operacionais (por exemplo, `controla_stock` não determina `ProductType`).
3. Não usar dados actuais do cadastro para reconstruir documentos históricos.
4. Quando a origem não está demonstrada, o estado é **sem origem aprovada** e a implementação deve manter o bloqueio.
5. A referência técnica é o XSD 1.01_01 adoptado pelo projecto. Esta matriz não declara conformidade, homologação ou aceitação AGT.

## Matriz de proveniência

| Campo XSD | Origem actualmente observada | Situação histórica | Decisão/critério antes de implementar |
|---|---|---|---|
| Header.CompanyID / TaxRegistrationNumber | `Empresa.nif` | Empresa é consultada no momento da exportação; não foi demonstrado snapshot histórico do emitente para todos os documentos/periodos | Definir fonte legal e garantir consistência com snapshot do emitente |
| Header.CompanyName | `Empresa.nome_legal` ou `nome_comercial` | Snapshot fiscal guarda ambos no emitente | Fixar qual nome o XSD deve receber e usar snapshot |
| Header.CompanyAddress | `Empresa.morada` em texto | Snapshot guarda morada, município e província, mas não uma estrutura completa de endereço SAF-T | Definir componentes, obrigatoriedade e captura estruturada na emissão |
| Header.TaxEntity | Sem campo/mapeamento confirmado | Não congelado como campo SAF-T | Identificar valor aplicável com base na entidade fiscal; não derivar do regime IVA |
| Header.ProductCompanyTaxID | Sem origem confirmada | Não congelado | Identificar NIF legal do produtor do software e gerir configuração auditável |
| Header.SoftwareValidationNumber | Configuração actual `faturacao.saft_numero_certificado` é emitida como `SoftwareCertificateNumber` | Não existe prova de equivalência entre certificado interno e número de validação XSD | Mapear o campo correcto; usar valor permitido pelo XSD apenas quando a regra aplicável estiver confirmada |
| Header.ProductID / ProductVersion | Configuração `faturacao.agt.software.product_id` e `product_version` | Configuração actual, não snapshot por documento | Confirmar identidade formal da aplicação e empresa produtora; versionar a informação usada em cada exportação |
| Customer.CustomerID | Snapshot v3 novo: `identificadores_saft.customer_id` (sha256-v2); não consultar `cliente.id` durante exportação | Snapshots anteriores a FATURAÇÃO-17 não têm o ID e continuam legados | Consumir o ID congelado; bloquear snapshots sem ID válido |
| Customer.AccountID | Sem campo contabilístico confirmado no modelo/snapshot consultado | Não congelado | Integrar plano de contas/mapeamento contabilístico ou bloquear se não existir conta válida |
| Customer.CustomerTaxID / CompanyName | Cadastro actual no MasterFiles; snapshot v3 guarda NIF e nome | Dados históricos disponíveis no snapshot de factura/nota e recibo | Construir Customer a partir dos snapshots e aplicar regra explícita para NIF ausente |
| Customer.BillingAddress | Cadastro/snapshot guarda morada em texto, país e alguns dados do emitente; não há estrutura BillingAddress confirmada | Morada histórica em texto, sem todos os componentes estruturados | Definir estrutura e capturar componentes no momento da emissão; não decompor texto antigo por heurística |
| Customer.SelfBillingIndicator | Sem campo de autofacturação confirmado | Não congelado | Definir origem no processo/documento e capturar explicitamente; não assumir sempre falso |
| Product.ProductType | Modelo Produto não tem classificação SAF-T explícita; existe `controla_stock` | Não congelado | Criar classificação explícita com valores aceites pelo XSD e regra de atribuição; nunca inferir de stock |
| Product.ProductCode | Snapshot v3 novo: `linhas[].produto.identificadores_saft.product_code` (sha256-v2), quando há produto persistido | Snapshots anteriores a FATURAÇÃO-17 não têm o ID; linhas livres mantêm ProductCode nulo | Consumir o ID congelado; bloquear produtos sem ID válido e não inventar produto para linhas livres |
| Product.ProductDescription | Cadastro actual; snapshot v3 guarda descrição congelada | Informação histórica disponível para linhas com produto | Gerar MasterFiles a partir dos snapshots efectivamente referenciados |
| Product.ProductNumberCode | Sem campo de origem confirmado no modelo/snapshot consultado | Não congelado | Identificar a semântica operacional e fonte verificável; não copiar automaticamente código interno ou código de barras |
| Invoice.DocumentStatus | Exportador coloca `InvoiceStatus` directamente em Invoice; não constrói o grupo completo | Modelo guarda estado actual e datas do documento; snapshot não demonstra todos os componentes | Mapear estado, data de estado, origem e origem de facturação; definir legado sem data histórica |
| Invoice.SpecialRegimes | Configuração fiscal congela regime IVA e motivos de isenção; mapeamento completo XSD não demonstrado | Parte da configuração está no snapshot | Mapear cada regime especial a partir de regra legal/configuração explícita; não confundir regime IVA interno com código XSD |
| Invoice.CustomerID | Actualmente `cliente_id` | Snapshot guarda `cliente_id` e atributos do adquirente | Referenciar exactamente o CustomerID histórico da mesma emissão |
| Invoice.Line.ProductCode | Código/ID actual ou dados do produto no snapshot; linha pode não ter produto | Snapshot v3 guarda produto id/código/descrição/unidade quando associado | Referenciar ProductCode histórico; definir representação aprovada para linhas sem produto |
| Invoice.Line.ProductDescription / UnitOfMeasure | Snapshot v3 guarda descrição e unidade quando há produto; unidade pode faltar em linha livre | Parcialmente histórico | Validar obrigatoriedade e bloquear quando faltar; definir regra de linhas livres sem inventar produto |
| Invoice.Line.TaxPointDate | Não existe data fiscal própria da linha confirmada no snapshot | Não congelado | Determinar fonte legal/operacional e capturar na emissão; não substituir automaticamente pela data de emissão sem aprovação |
| Invoice.Line.Tax | Snapshot guarda taxa, valor IVA e motivo de isenção; exportador classifica códigos através da configuração | Dados fiscais parciais congelados | Verificar códigos XSD e a versão da tabela fiscal aplicada na emissão; rejeitar códigos sem mapeamento |
| Payments | Recibo tem snapshot próprio v1 com emitente, adquirente, documento, valor, moeda, meio de pagamento e origem | Snapshot disponível desde FATURAÇÃO-07 | Mapear todos os elementos obrigatórios do grupo Payment e consumir exclusivamente o snapshot do recibo |
| Payments.PaymentMethod / PaymentMechanism | Snapshot guarda meio de pagamento interno | Não está demonstrada equivalência completa com enumeração XSD | Criar tabela de correspondência explícita e rejeitar valores sem mapeamento |
| Payments.DocumentStatus / SourceID / SourceBilling | Snapshot guarda estado, número e datas, mas a correspondência XSD completa não está demonstrada | Parcial | Definir estado fiscal e origem do recibo; não derivar apenas do estado interno |

## Fontes históricas actualmente disponíveis

### Snapshot de factura/nota (versão 3)

O código de captura congela, entre outros:
- Emitente: empresa, nomes legal/comercial, NIF, regime fiscal, morada, município e província.
- Adquirente: ID interno, nome, NIF, país e morada.
- Linhas: ID/código/descrição/unidade do produto quando existe, ProductCode SAF-T sha256-v2 quando existe produto persistido, descrição da linha, quantidade, preço, taxa, valores e motivo de isenção. O CustomerID SAF-T também é congelado no bloco identificadores_saft.

Não congela actualmente todos os elementos XSD. Desde FATURAÇÃO-17, CustomerID e ProductCode são congelados para novas emissões; continuam sem origem aprovada AccountID, morada estruturada, SelfBillingIndicator, ProductType, ProductNumberCode e TaxPointDate. Snapshots anteriores à implementação não são enriquecidos retroactivamente.

### Snapshot de recibo (versão 1)

O código de captura congela:
- emitente e adquirente;
- tipo, número, número sequencial, datas, estado, valor, moeda e meio de pagamento;
- referência e snapshot da factura de origem, quando aplicável.

O snapshot de recibo não deve ser substituído pelos dados actuais do cliente/empresa durante a exportação.

## Decisões que bloqueiam implementação

Antes de alterar snapshots ou XML, têm de estar aprovadas e testáveis:
1. Plano de contas e origem de `AccountID`.
2. Processo que determina `SelfBillingIndicator`.
3. Classificação explícita de produto/serviço para `ProductType`.
4. Semântica e fonte de `ProductNumberCode`.
5. Origem e regra para `TaxPointDate`.
6. Estrutura de morada angolana e tratamento de registos históricos sem componentes.
7. Identificação de `TaxEntity`, `ProductCompanyTaxID` e `SoftwareValidationNumber`.
8. Enumerações e origem de estado/origem para documentos e recibos.
9. Regra de consumidor final e linhas sem produto, alinhada com FATURAÇÃO-11.

## Critérios de aceitação desta matriz

- Cada campo obrigatório tem origem actual identificada ou lacuna explicitamente registada.
- Nenhum campo sem origem aprovada recebe valor presumido.
- Os dados históricos são distinguidos dos dados actuais do cadastro.
- A matriz é coerente com os snapshots de factura/nota v3 e recibo v1.
- A futura implementação deve incluir testes de legado, multiempresa, alteração posterior de cadastro e validação integral contra o XSD 1.01_01.

## Limites

Documento de análise técnica. Não altera o comportamento da aplicação, não valida XML e não declara conformidade SAF-T, homologação ou aceitação AGT.


## Actualização de origens e captura — 2026-12-07

A implementação agora dispõe das seguintes origens para novas emissões:

| Campo SAF-T | Origem congelada / configuração | Regra de segurança |
|---|---|---|
| Header.CompanyID | `Empresa.numero_registo_comercial` | Obrigatório; não reutilizar NIF |
| Header.TaxEntity | `Empresa.configuracoes.faturacao.saft_tax_entity` | Obrigatório por empresa; sem valor presumido |
| Header.ProductCompanyTaxID | `FATURACAO_SAFT_PRODUCT_COMPANY_TAX_ID` | NIF do produtor do software; obrigatório |
| Header.SoftwareValidationNumber | `FATURACAO_SAFT_SOFTWARE_VALIDATION_NUMBER` (fallback legado `FATURACAO_SAFT_NUMERO_CERTIFICADO`) | Fonte única partilhada com a API AGT; `0` bloqueia produção |
| Header.ProductID | `FATURACAO_SAFT_PRODUCT_ID` | Formato exigido pelo XSD: Nome da aplicação/Nome da empresa produtora |
| Customer.AccountID | Campo opcional `clientes.saft_account_id` | Se não houver plano de contas, usar o literal XSD `Desconhecido` |
| Customer.BillingAddress | `morada_detalhe`, `morada_cidade`, código postal, província e país | Capturado na emissão; país em ISO alfa-2 |
| Customer.SelfBillingIndicator | `clientes.saft_self_billing_indicator` | Capturado explicitamente; autofaturação activa permanece bloqueada |
| Product.ProductType / ProductNumberCode | `produtos.saft_product_type` e `produtos.saft_product_number_code` | Capturados no snapshot; não inferir de `controla_stock` |
| Invoice.Line.TaxPointDate | `fatura_linhas.tax_point_date` / `notas_credito_debito_linhas.tax_point_date` | Data exigida na emissão; notas de crédito herdam a data da linha original |
| Invoice.SourceID / SourceBilling | `FATURACAO_SAFT_SOURCE_ID` e origem `P` | Congelados no snapshot; origem integrada/manual exige mapeamento próprio |
| Invoice.SpecialRegimes | Configuração fiscal por empresa | Todos os indicadores são declarados; regimes activos sem tratamento fiscal completo bloqueiam exportação |

Facturas/notas usam snapshot v4 e recibos snapshot v2. O auditor integrado na pré-validação bloqueia snapshots antigos/incompletos, sem os completar com dados actuais. O serializador Payments permanece bloqueado para períodos com recibos. A implementação ainda aguarda execução dos testes e validação integral pelo XSD 1.01_01.


### Versão dos identificadores

O algoritmo activo passou a `sha256-v2`. CustomerID inclui morada estruturada, conta SAF-T, contactos e indicador de autofaturação; ProductCode inclui ProductType e ProductNumberCode. Facturas/notas usam snapshot v4 e recibos v2. Os snapshots anteriores não são reescritos.

### Origens nos módulos Atelier e Estúdio

| Documento | Produto mestre | TaxPointDate | Bloqueio |
|---|---|---|---|
| Factura de pedido Atelier | `atelier_pedidos.produto_faturacao_id` (S) e `atelier_pedido_materiais.produto_faturacao_id` (P) | `atelier_pedidos.servico_concluido_em` | Não factura antes de Pronto para Retirada; cada material tem de estar mapeado |
| Factura de sessão Estúdio | `salas_estudio.produto_faturacao_id` (S) | `sessoes_estudio.fim_real` | Exige check-out real e produto fiscal activo |
| Factura de pacote Estúdio | `projetos_musicais.produto_faturacao_id` (S) | `projetos_musicais.concluido_em` | Exige projecto concluído; sinal/FA permanece bloqueado |

A fachada `FaturacaoGateway::obterProdutoFiscal` valida empresa, estado activo, tipo, ProductNumberCode e taxa IVA permitida. Produtos isentos não podem ser usados nestas integrações sem fundamento fiscal explícito por linha.

## Limite de evidência (2026-12-30)

Esta matriz descreve a origem dos dados observada no código e os requisitos necessários ao snapshot. Não deve ser interpretada como aprovação do XML SAF-T. A existência de snapshots fiscais v4 para facturas/notas e v2 para recibos não significa que o serializador `Payments` os consuma correctamente nem que os documentos sejam aceites pela AGT.

A alteração de snapshots históricos não é permitida por inferência a partir do cadastro actual. Qualquer evolução deve preservar compatibilidade dos snapshots antigos, provar determinismo/reprodutibilidade e manter bloqueios quando faltar um campo obrigatório ou uma origem fiscal verificável.
