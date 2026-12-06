# Desenho dos identificadores históricos SAF-T (AO) — FATURAÇÃO-11

## Objectivo

Definir a identidade dos registos Customer e Product exportados em SAF-T AO 1.01_01, preservando a correspondência entre documentos, snapshots fiscais e MasterFiles ao longo do tempo.

Esta fase é exclusivamente de desenho. Não altera modelos, migrations, snapshots existentes, emissão fiscal nem XML.

## Princípios obrigatórios

1. O identificador exportado não pode depender do cadastro actual no momento da exportação.
2. O mesmo snapshot deve produzir sempre o mesmo identificador.
3. Alterações posteriores de nome, NIF, morada, código, descrição, unidade ou classificação não podem reescrever a identidade histórica de documentos já emitidos.
4. O identificador tem de ser único dentro do ficheiro SAF-T e respeitar os limites do XSD: CustomerID até 30 caracteres; ProductCode até 60 caracteres.
5. A identidade inclui o contexto da empresa. Nunca pode haver associação cruzada entre empresas.
6. Colisões têm de ser detectadas e causar erro explícito; não se pode escolher silenciosamente outro registo.
7. Não preencher snapshots antigos a partir dos cadastros actuais. Documentos legados incompletos ficam identificados e a exportação deve bloquear quando faltar um dado obrigatório.

## Proposta para CustomerID

### Identidade

A identidade histórica do adquirente deve representar a versão fiscal efectivamente congelada no documento, e não apenas a chave primária do cliente.

A chave de entrada proposta para o cálculo determinístico é composta por identificador da empresa, identificador interno do cliente quando exista, nome congelado, NIF congelado, país congelado e morada congelada após existir representação estruturada.

Para consumidor final sem cliente persistente, a origem deve ser um identificador explícito do registo genérico da empresa ou uma identidade de operação definida na emissão. Não agregar automaticamente pessoas diferentes apenas por terem NIF vazio.

### Formato proposto

Gerar um identificador opaco com prefixo reservado e resumo criptográfico truncado, por exemplo C seguido de caracteres hexadecimais. O comprimento final será fixado abaixo ou igual a 30 caracteres e coberto por testes.

A serialização de entrada deve ser canónica: chaves em ordem fixa, codificação UTF-8, normalização Unicode definida e representação inequívoca de valores nulos/vazios. Não usar concatenação ambígua de campos.

### Persistência

O CustomerID calculado deve ser gravado no snapshot fiscal no momento da emissão, juntamente com a versão do algoritmo. O exportador deve ler esse valor do snapshot; não o recalcular a partir do cadastro.

Documentos antigos sem o identificador não recebem um ID retroactivo baseado no cadastro actual. Devem ser classificados como legado sem identidade SAF-T e bloqueados na exportação, salvo procedimento de migração aprovado com fonte histórica verificável.

## Proposta para ProductCode

### Identidade

A identidade histórica do produto deve representar os atributos do produto congelados na linha do documento: empresa, produto interno quando exista, código congelado, descrição congelada, unidade congelada, classificação SAF-T explícita e ProductNumberCode depois de definida a sua origem.

A identidade não pode usar controla_stock como substituto de ProductType. O modelo actual não contém classificação SAF-T explícita.

Linhas sem produto associado precisam de regra própria e aprovada. Não criar produtos fictícios nem assumir automaticamente que são serviços.

### Formato proposto

Gerar um identificador opaco com prefixo reservado e resumo criptográfico truncado, por exemplo P seguido de caracteres hexadecimais. O comprimento final deve ser inferior ou igual a 60 caracteres.

A serialização, normalização, detecção de colisões e versionamento do algoritmo devem seguir as mesmas garantias definidas para CustomerID.

### Persistência

O ProductCode SAF-T e a versão do algoritmo devem ser congelados no snapshot da linha no momento da emissão. O exportador deve construir MasterFiles a partir dos produtos históricos efectivamente referenciados nos documentos do período.

Não reutilizar directamente o código interno como identificador SAF-T sem garantir unicidade, estabilidade e limites do XSD.

## Consumidor final

O XSD prevê o registo genérico Consumidor final com NIF 999999999. A implementação deve separar cliente cadastrado sem NIF, consumidor final genérico previsto no esquema e cliente com NIF válido.

A regra exacta de consolidação deve evitar apagar a identidade necessária à auditoria. Se a emissão não guardar dados suficientes para identificar a operação segundo a regra aprovada, o exportador deve bloquear e reportar a lacuna.

## Campos obrigatórios ainda sem origem aprovada

Os identificadores, por si só, não resolvem os campos obrigatórios seguintes:
- Customer: AccountID, morada estruturada, SelfBillingIndicator.
- Product: ProductType e ProductNumberCode.
- Invoice Line: ProductCode referenciado, ProductDescription, UnitOfMeasure e TaxPointDate.
- Header e DocumentStatus: campos de entidade fiscal, validação e origem já assinalados na matriz XSD.

Não usar valores vazios, constantes arbitrárias, controla_stock, códigos internos ou dados actuais como substitutos silenciosos.

## Contrato proposto para o futuro serviço

Um serviço dedicado deverá receber o snapshot e o contexto da empresa, sem consultar o cadastro actual para reconstruir dados históricos; validar versão e campos; canonicalizar atributos; gerar IDs dentro dos limites; devolver versão do algoritmo e atributos de origem; detectar colisões; recusar snapshots legados incompletos; e ser testado com isolamento multiempresa, alterações cadastrais posteriores, normalização Unicode, valores nulos, colisões simuladas e repetição da exportação.

## Plano de implementação proposto

1. Aprovar a semântica dos consumidores finais e a identidade das linhas sem produto.
2. Definir as fontes para AccountID, SelfBillingIndicator, ProductType, ProductNumberCode e TaxPointDate.
3. Definir a estrutura de morada fiscal estruturada e o tratamento de snapshots legados.
4. Implementar o gerador determinístico e testes unitários de limites, estabilidade e colisão.
5. Acrescentar os campos aos snapshots apenas para novas emissões, sem alterar documentos emitidos.
6. Adaptar MasterFiles e documentos para usar exclusivamente os identificadores congelados.
7. Validar o XML completo contra o XSD exacto 1.01_01 e executar regressão MySQL/SQLite, multiempresa e concorrência.

## Critérios de aceitação

- Mesmo snapshot e mesma versão do algoritmo produzem sempre o mesmo ID.
- Alterar o cadastro depois da emissão não altera o ID nem os dados exportados.
- IDs não colidem entre empresas nem entre versões fiscais distintas do mesmo registo.
- CustomerID respeita 30 caracteres; ProductCode respeita 60.
- Cada referência documental corresponde a exactamente um registo MasterFiles.
- Snapshots antigos não são enriquecidos com dados actuais.
- Dados obrigatórios sem origem aprovada provocam bloqueio explícito.
- Nenhuma alteração é apresentada como homologação ou aceitação pela AGT.

## Limites

Este desenho é uma proposta técnica para orientar a implementação. Não altera o comportamento do sistema e não declara conformidade SAF-T, homologação ou aceitação AGT.

## Implementação de captura — FATURAÇÃO-17

Foi implementada a primeira versão do gerador IdentificadorHistoricoSafT, sem alterar o XML SAF-T nem o payload JWS.

### Algoritmo sha256-v1

- CustomerID: prefixo C + 29 caracteres hexadecimais do SHA-256, total de 30 caracteres. A entrada canónica em JSON inclui versão do algoritmo, empresa, ID interno do cliente e os atributos congelados nome, NIF, país e morada.
- ProductCode: prefixo P + 59 caracteres hexadecimais do SHA-256, total de 60 caracteres. A entrada inclui versão do algoritmo, empresa, ID interno do produto e código, descrição e unidade congelados.
- Os campos são serializados como lista JSON de ordem fixa, preservando a distinção entre null e texto vazio; a codificação usa UTF-8 e não escapa Unicode nem barras.
- Os IDs são gravados no snapshot no momento da emissão. O snapshot do recibo recebe identificadores_saft.customer_id; facturas/notas recebem o mesmo campo; cada produto de linha recebe produto.identificadores_saft.product_code.
- Uma linha sem produto associado mantém product_code = null. Não é criado um produto fictício nem atribuído um código ao texto livre.

- Notas de crédito reutilizam os dados do adquirente e do produto congelados na factura de origem. Se a factura legada tiver atributos históricos suficientes mas ainda não tiver os IDs sha256-v1, a nova nota calcula os IDs a partir desses atributos congelados; nunca consulta o cadastro actual para os substituir. Se a fonte histórica não existir, o ID fica ausente e a auditoria bloqueia a exportação.

### Limites e decisões ainda pendentes

1. O algoritmo não consulta o cadastro durante a exportação: o ID deve ser consumido directamente do snapshot.
2. A classificação ProductType e ProductNumberCode continuam sem origem aprovada e não são inferidos nem incluídos no cálculo. A geração do ID não torna o registo Product completo para o XSD.
3. BillingAddress continua congelada como texto; esta implementação não afirma que a morada esteja estruturada segundo o XSD.
4. Consumidor final, AccountID, SelfBillingIndicator, linhas sem produto e restantes campos sem origem aprovada continuam sujeitos às decisões da matriz de proveniência.
5. Os snapshots anteriores a esta versão não são migrados nem enriquecidos. A ausência de identificador histórico deve continuar a bloquear a exportação.
6. A truncagem criptográfica tem risco residual teórico de colisão. Antes de montar MasterFiles, o exportador terá de comparar a impressão digital da identidade de origem para cada ID repetido e bloquear se o mesmo ID representar entradas diferentes.
7. A captura de IDs não altera o XML, o payload assinado, a numeração nem os documentos já emitidos. Também não constitui validação XSD, homologação ou aceitação pela AGT.

### Testes introduzidos

Os testes cobrem determinismo, isolamento entre empresas, alteração dos atributos históricos, limites de 30/60 caracteres e ausência de código fictício para linhas sem produto. O teste de emissão verifica que o CustomerID permanece congelado mesmo após alteração posterior do cadastro.
