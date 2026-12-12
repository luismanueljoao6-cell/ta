# Matriz de mapeamento SAF-T AO — Payments (FATURAÇÃO-13)

## Objectivo

Analisar a estrutura `SourceDocuments/Payments` do XSD SAF-T AO 1.01_01 e confrontá-la com o exportador e o snapshot fiscal de recibos actualmente existentes. A análise começou por ser documental, mas a implementação já alterou o serviço central de recibos, os snapshots, a persistência da data de pagamento e dos mecanismos SAF-T e a pré-validação. A serialização XML continua bloqueada.

A referência técnica adoptada pelo projecto é `XSD/SAFTAO1.01_01.xsd`, publicação identificada como `1.01_01.0.008`. A identidade do esquema deve continuar a ser verificada pelo SHA-256 fixado em `SAFT_VALIDACAO.md`.

## Estrutura exacta do XSD

Dentro de `Payments`, a sequência é:

1. `NumberOfEntries`
2. `TotalDebit`
3. `TotalCredit`
4. zero ou mais elementos `Payment`

Cada `Payment` segue esta sequência:

1. `PaymentRefNo` (obrigatório)
2. `Period` (opcional)
3. `TransactionID` (opcional)
4. `TransactionDate` (obrigatório)
5. `PaymentType` (obrigatório: RC, RG ou AR)
6. `Description` (opcional)
7. `SystemID` (opcional)
8. `DocumentStatus` (obrigatório), contendo:
   - `PaymentStatus` (N normal, A anulado)
   - `PaymentStatusDate` (obrigatório)
   - `Reason` (opcional)
   - `SourceID` (obrigatório)
   - `SourcePayment` (P produzido na aplicação, I integrado de outra aplicação, M recuperado/emissão manual)
9. zero ou mais `PaymentMethod`, cada um com:
   - `PaymentMechanism` (opcional)
   - `PaymentAmount` (obrigatório)
   - `PaymentDate` (obrigatório)
10. `SourceID` (obrigatório)
11. `SystemEntryDate` (obrigatório)
12. `CustomerID` (obrigatório)
13. uma ou mais `Line`, cada uma com:
   - `LineNumber`
   - uma ou mais `SourceDocumentID`, cada uma com `OriginatingON`, `InvoiceDate` e `Description` opcional
   - `SettlementAmount` opcional
   - exactamente um de `DebitAmount` ou `CreditAmount`
   - `Tax` opcional, do tipo `PaymentTax`
   - grupo de isenções opcional
14. `DocumentTotals`, contendo obrigatoriamente `TaxPayable`, `NetTotal`, `GrossTotal`; `Settlement` e `Currency` são opcionais
15. zero ou mais `WithholdingTax`

A sequência é vinculativa: a presença dos elementos com nomes correctos fora da ordem ou fora do grupo esperado não satisfaz o XSD.

## Restrições e semântica relevantes

- `PaymentRefNo` é único em todos os pagamentos do ficheiro, tem máximo de 60 caracteres e padrão `[^ ]+ [^/^ ]+/[0-9]+`. A documentação do XSD descreve a composição com o tipo de documento, espaço, código interno/tipo e série, barra e número sequencial. O número actual do recibo isolado não demonstra cumprir esta regra.
- `PaymentType`: RC (recibo emitido), RG (outros recibos emitidos), AR (aviso de cobrança/recibo). O XSD associa RC ao regime de caixa; não classificar todos os recibos como RC sem confirmar enquadramento e tipo documental.
- `PaymentStatus`: N ou A. O estado interno tem de ser traduzido com regra explícita e a data de estado deve ter origem histórica.
- `PaymentMechanism`: CC, CD, CH, CI, CO, CS, DE, MB, NU, OU, PR ou TB (enumeração confirmada no XSD integrado). A aplicação mapeia explicitamente dinheiro→NU, transferência→TB e outro→OU; Multicaixa exige distinção MB/CD/CC. Os restantes códigos não são atribuídos automaticamente.
- `PaymentMethod` pode repetir-se. Cada ocorrência exige montante e data; um recibo com pagamentos repartidos por meios exige preservar cada parcela, não apenas o meio principal.
- Cada pagamento referencia um `CustomerID` existente no MasterFiles, sujeito à restrição de chave estrangeira do XSD.
- Cada linha exige pelo menos um documento de origem. O XSD exige número e data da factura de origem; a relação opcional actual com uma factura não cobre automaticamente adiantamentos ou recibos sem factura.
- Os totais do documento exigem imposto a pagar, líquido e bruto. Não se deve copiar o valor bruto para todos os campos nem assumir imposto zero sem decomposição fiscal aprovada.
- `SourcePayment` e `SourceID` representam proveniência do documento e não devem ser preenchidos com constantes sem confirmar a origem real.

## Comparação com o exportador actual

Ficheiro analisado: `Modules/Faturacao/app/Services/SafTExportService.php`, método `pagamentos()`.

| Área | Implementação observada | Lacuna face ao XSD |
|---|---|---|
| Cabeçalho Payments | A secção inteira é interrompida quando existe qualquer recibo no período | A regra de débito/crédito e os totais de controlo ainda não estão implementados |
| PaymentRefNo | Não é serializado; a exportação está bloqueada | Falta definir composição XSD e provar unicidade global |
| TransactionDate | Não é serializado; `data_pagamento` passou a ser persistida e congelada no snapshot | Falta definir a semântica exacta de TransactionDate e distingui-la de PaymentDate |
| PaymentType | Usa `tipoDocumentoFiscal()`; o XSD enumera RC/RG/AR | RC exige IVA de caixa; a divergência API JSON (Anexo I vs schema vivo 2.0) não altera o XSD, mas o serializador XML continua bloqueado até fechar os restantes campos |
| DocumentStatus | Não é serializado; `SourceID` e `SourcePayment=P` são congelados e verificados | Falta o fluxo central de anulação, data/hora de estado e motivo; o contentor XML ainda não existe |
| PaymentMethod | O código SAF-T é persistido e congelado (`NU`, `TB`, `OU`, `MB`, `CD`, `CC`) | Falta serializar montantes/datas por parcela e suportar vários meios no mesmo recibo |
| SourceID / SystemEntryDate | `source_id` e `source_payment` são congelados na configuração fiscal do snapshot; `data_hora_sistema` é persistida no recibo. A pré-validação exige SourceID não vazio e data/hora de sistema. | Ambos ainda não são serializados no XML; o exportador tem de consumir os valores congelados e pré-validados, sem constantes nem reconstrução. |
| CustomerID | Usa `cliente_id` | Deve referenciar CustomerID SAF-T histórico, não chave interna sem mapeamento |
| Line | O serviço RC/RG congela base, IVA, total e classificação fiscal (TaxType, TaxCode, código de isenção e percentagem) por linha da factura de origem; reutiliza `SafTExportService::classificarImposto()` | Falta serializar os dados e fechar a representação das facturas FA como documento de origem; recibos AGT sem factura de origem são bloqueados |
| SourceDocumentID | O snapshot de alocação conserva número e data da factura de origem | Falta serializar e validar as referências dentro de cada linha XML |
| Valores da linha | A alocação congela `valor_sem_iva_centimos`, `valor_iva_centimos`, `valor_total_centimos` e os campos `tax_type`, `tax_code`, `tax_exemption_code`, `tax_percentage`; a pré-validação reconstrói a classificação a partir da factura e detecta divergências | Falta LineNumber XML, sinal, serialização das isenções e reconciliação no XML |
| DocumentTotals | Não é serializado | TaxPayable, NetTotal e GrossTotal têm de ser calculados a partir das linhas e reconciliados |
| Snapshot | Guarda data de pagamento, proveniência, mecanismo, documento de origem e alocações com base/IVA/bruto e classificação fiscal por linha; auditoria compara alocações com o registo | A versão 2 ainda não contém parcelas por meio nem os campos finais de PaymentTax específicos do XSD |

## Dados congelados e limitações do snapshot de recibo v1

O snapshot próprio do recibo foi introduzido em FATURAÇÃO-07 e contém dados do emitente, adquirente, documento, valor, moeda, meio de pagamento e factura de origem quando aplicável.

A versão 2 do snapshot do recibo conserva proveniência, identificadores e alocações fiscais por linha. As alocações RG mais recentes também congelam a classificação de imposto reutilizando o classificador central da facturação. Ainda não demonstra a captura completa de:
- PaymentRefNo SAF-T como campo autónomo do snapshot: actualmente é derivado de `numero_documento`, que é imutável, e a pré-validação verifica formato, tipo, série/sequência e unicidade; o serializador deve reutilizar exactamente esse valor;
- PaymentStatusDate e motivo de alteração de estado: não existe ainda fluxo autorizado de anulação nem data de estado autónoma congelada; não inferir estes campos silenciosamente;
- SourceID e SourcePayment (`P`): já são congelados em `configuracao_fiscal` e verificados pela pré-validação; falta apenas serializá-los na posição XSD correcta;
- código SAF-T do mecanismo para dinheiro (`NU`), transferência (`TB`) e outros (`OU`), ou a escolha específica Multicaixa (`MB`/`CD`/`CC`);
- lista de parcelas por meio, com montante e data individual;
- CustomerID histórico SAF-T;
- número e data de cada documento de origem por linha;
- serialização XML e reconciliação de `PaymentTax` com a classificação agora congelada por linha;
- decomposição por taxa/imposto e isenções no formato próprio de Payments;
- retenções, descontos/Settlement e moeda com câmbio, quando aplicáveis.

A implementação futura deve introduzir uma nova versão de snapshot sem reinterpretar silenciosamente recibos antigos. Os recibos legados sem evidência histórica suficiente devem ser classificados como incompletos e bloqueados ou tratados por procedimento de recuperação aprovado.

## Decisões e trabalho ainda necessários para concluir a implementação

1. Definir os tipos de recibo e a correspondência legal para RC, RG e AR, incluindo a restrição de regime de caixa.
2. Definir composição e unicidade de PaymentRefNo, incluindo código interno do tipo, série e sequência.
3. Implementar a operação central de anulação, persistir data/hora e motivo, e definir a fonte de PaymentStatusDate para recibos históricos.
4. Definir SourceID e SourcePayment com base no processo real de criação/importação/recuperação.
5. Definir o mapeamento de cada meio interno para PaymentMechanism e preservar pagamentos repartidos.
6. Definir a data efectiva de cada parcela de pagamento.
7. Definir CustomerID histórico e a regra de consumidores finais, coerente com FATURAÇÃO-11 e FATURAÇÃO-12.
8. Definir como representar adiantamentos e recibos sem factura, pois cada linha XSD exige SourceDocumentID.
9. Definir a associação de um recibo a várias facturas e de várias linhas/documentos de origem, sem perder montantes.
10. Definir débito/crédito, base tributável, imposto, descontos e totais com validação contabilística.
11. Definir tratamento de moeda, câmbio e retenções quando existirem.
12. Definir política para recibos legados cujo snapshot v1 não contenha todos os dados exigidos.

## Testes necessários na fase de implementação

- Recibo normal, anulado e histórico com data de estado conhecida/desconhecida.
- Cada tipo documental permitido e rejeição de tipos incompatíveis com o regime fiscal.
- Cada mecanismo de pagamento e combinação de vários meios.
- Recibo associado a uma factura, várias facturas e adiantamento sem factura.
- Cliente normal e consumidor final, com CustomerID histórico consistente.
- Snapshot imutável após alteração de cliente, empresa, factura ou meio de pagamento.
- Recibos legados incompletos bloqueados sem reconstrução a partir do cadastro actual.
- Isolamento multiempresa e ausência de referências cruzadas.
- Unicidade de PaymentRefNo e referências válidas a CustomerID.
- Totais de controlo reconciliados com linhas e recibos, incluindo anulamentos.
- Validação do XML integral com o XSD exacto 1.01_01 e testes de regressão do exportador.

## Limites e critério de saída

A implementação já começou de forma fail-closed: data de pagamento, proveniência e mecanismo são persistidos/congelados; o serviço RC/RG distribui e congela base, IVA e bruto por linha para facturas cuja classificação fiscal é uniforme. RC só é aplicável a facturas com o regime de IVA de caixa congelado no snapshot e permanece dependente da homologação específica da alocação RC. Facturas com taxas, isenções ou classes fiscais diferentes são alocadas por linha: base e IVA são distribuídos separadamente pelos saldos de cada linha e a classificação original permanece associada à linha. O teste `test_emissao_rg_preserva_classes_fiscais_diferentes_por_linha` comprova essa preservação; não testa um bloqueio por classes fiscais diferentes. O teste de regressão `test_emissao_rg_preserva_classes_fiscais_diferentes_por_linha` está em `SafTRecibosTest.php` e foi incluído na suite validada pela CI da PR consolidada. Rectificativos, abatimentos e recibos anteriores sem decomposição completa continuam bloqueados. A auditoria de snapshots compara as alocações com os dados persistidos e a pré-validação verifica PaymentRefNo, incluindo formato, tipo, sequência e unicidade no período. A classificação fiscal específica de Payments (em particular PaymentTaxCode) e a serialização XML continuam pendentes; o exportador mantém o bloqueio global de Payments. A estrutura XML, estado/anulação, múltiplas parcelas, linhas de origem, impostos e totais continuam por implementar e validar. Este documento não declara conformidade SAF-T, homologação ou aceitação AGT.

## Distinção crítica: PaymentTaxCode não é o TaxCode da factura

O XSD define um tipo próprio `PaymentTaxCode` para o elemento `Payment/Line/Tax/TaxCode`, com padrão `NOR|ISE|OUT|([0-9.])*|NA|NS`. Este domínio é diferente do `TaxCode` usado nas linhas de facturas e na `TaxTable` (por exemplo, os códigos de taxa configurados para documentos de venda).

Consequência: o serializador de Payments não pode copiar automaticamente `TaxCode` da factura de origem para `PaymentTax/TaxCode`. Para taxas positivas, a representação exacta do código numérico e a relação com `TaxPercentage`/`TaxAmount` têm de ser confirmadas na especificação operacional da AGT ou em homologação. Até existir essa decisão, a serialização XML de Payments mantém-se bloqueada, mesmo com base, IVA e bruto já alocados por linha.
### Cruzamento com a documentação da API AGT

A documentação operacional de `registarFactura` descreve `taxCode` das linhas JSON de facturação com códigos como `NOR`, `INT`, `RED`, `ISE` e `OUT`. Isso não resolve o tipo XML `PaymentTaxCode`: o XSD SAF-T AO 1.01_01 declara para esse campo o padrão próprio `NOR|ISE|OUT|([0-9.])*|NA|NS`. Os domínios não são intercambiáveis por suposição.

Fontes consultadas:
- XSD oficial SAF-T AO 1.01_01, tipo `PaymentTaxCode`: https://github.com/assoft-portugal/SAF-T-AO/blob/master/XSD/SAFTAO1.01_01.xsd
- Documentação AGT `Registar Factura` (taxCode da API JSON): https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html

A API JSON e o XML SAF-T são contratos diferentes. Não converter `RED`/`INT` em código numérico, nem copiar `taxCode` da API para Payments XML, até confirmação da semântica aplicável.

## Nota de enquadramento RC

O XSD admite `RC` em `Payments/PaymentType`. No canal JSON da facturação electrónica, o Anexo I do Decreto Executivo n.º 683/25 prevê `paymentReceipt` para RC, RG e AR, sem `lines` nesses tipos. A documentação técnica do Portal do Parceiro da AGT restringe RC ao regime de IVA de caixa. O schema vivo 2.0 diverge do Anexo I do DP 683/25 quanto ao uso de `lines`/`paymentReceipt` em RC; o módulo mantém a comunicação RC bloqueada até esclarecimento. Isto não significa que o serializador XML de `Payments` esteja concluído: a exportação SAF-T continua bloqueada.


## Auditoria estrutural dos pagamentos repartidos — 2026-12-11

### Estrutura confirmada no XSD

O XSD distingue duas camadas que não devem ser confundidas:

- **Payment**: documento/recebimento identificado por `PaymentRefNo`, com `TransactionDate`, `PaymentType`, `DocumentStatus`, `SourceID`, `SystemEntryDate`, `CustomerID` e uma ou mais linhas de origem.
- **PaymentMethod**: elemento repetível dentro de um Payment (`minOccurs="0"`, `maxOccurs="unbounded"`), com `PaymentMechanism` opcional, `PaymentAmount` obrigatório e `PaymentDate` obrigatória.

O tipo XSD `PaymentMethod` não representa um novo recibo. Representa uma parcela/meio de pagamento dentro do mesmo Payment. A soma dos montantes das parcelas tem de reconciliar com o valor do recebimento representado, sem arredondamentos ou diferenças ocultas.

### Estado real do SaaS1 confirmado no código

- A tabela `recibos` guarda um único `valor`, `data_pagamento`, `meio_pagamento` e `saft_payment_mechanism`.
- `ReciboService::emitirTipo()` recebe um único meio e um único mecanismo; valida-os, persiste-os e congela-os no snapshot.
- `SnapshotFiscalDocumento::capturarRecibo()` congela os campos singulares, a proveniência e as alocações fiscais.
- `SafTPreValidacao` valida a data única, o meio/mecanismo contra o snapshot e os campos de proveniência. Não existe ainda uma relação de parcelas para validar.
- `GuardarReciboRequest` e o formulário central aceitam um único meio de pagamento.
- O Atelier e o Estúdio chamam o contrato público `FaturacaoGateway`; o Estúdio pode emitir vários recibos separados contra uma factura, mas cada chamada continua a conter apenas um meio.
- Os recibos emitidos estão protegidos por triggers de imutabilidade na tabela `recibos`. Essa protecção não cria automaticamente protecção para uma futura tabela filha.

### Decisão de arquitectura para a implementação futura

A representação adequada é uma relação filha de parcelas (proposta: `recibo_pagamentos`), com uma linha por cada elemento `PaymentMethod`, e não transformar cada parcela num recibo fiscal independente.

Cada parcela deverá preservar, no mínimo:

- empresa e recibo de origem;
- montante decimal exacto em AOA;
- data efectiva do pagamento;
- meio interno seleccionado;
- mecanismo SAF-T explícito e validado, quando aplicável;
- posição/ordem estável para serialização determinística.

A emissão deverá receber uma lista validada de parcelas, exigir montantes positivos e exigir que a soma em cêntimos seja exactamente igual ao valor do recibo. A operação deverá bloquear a factura/saldo relevante, validar o total dentro da mesma transacção, criar o recibo e as parcelas, construir o snapshot a partir dos dados persistidos e só então assinar e emitir. O contrato público `FaturacaoGateway` deve transportar a lista tipada; Atelier, Estúdio e restantes consumidores não devem escrever directamente na tabela filha.

A futura migração terá de preservar recibos históricos: para os recibos existentes, uma parcela legada só poderá ser criada quando valor, data e mecanismo estiverem comprovados pelos campos persistidos e pelo snapshot original. Registos incompletos ou divergentes devem ficar identificados como não exportáveis; não reconstruir parcelas a partir da configuração actual da empresa. A migração não pode actualizar recibos já emitidos, porque os triggers de imutabilidade os protegem.

A nova tabela deverá ter integridade referencial e isolamento por empresa, índices adequados e protecção de UPDATE/DELETE após emissão. A imutabilidade da relação filha deve ser aplicada por triggers na base de dados (SQLite e MySQL, como na tabela principal) e também na camada de domínio. Não basta confiar apenas em eventos Eloquent.

### Bloqueios que impedem ainda a migração funcional

1. `TransactionDate` e `PaymentMethod/PaymentDate` são campos distintos no XSD. O modelo actual só possui uma data de pagamento; não há base para inventar datas de parcelas ou assumir equivalência sem decisão documentada.
2. `PaymentStatusDate` é obrigatório dentro de `DocumentStatus`; o snapshot actual não contém um campo autónomo com essa semântica. O estado de anulação também não tem fluxo autorizado.
3. `PaymentTaxCode`, `PaymentTax`, origem por linha, débitos/créditos e totais continuam sem mapeamento XML aprovado.
4. A relação entre um recebimento e múltiplas facturas/documentos de origem ainda precisa de um contrato explícito; não presumir que `fatura_id` singular cobre todos os casos.
5. O comportamento para recibos legados sem dados suficientes tem de ser fail-closed, sem reescrita de snapshots nem alteração de documentos assinados.

### Critérios de aceitação antes de activar Payments

- Um recibo com uma parcela e outro com várias parcelas, incluindo mecanismos diferentes e datas diferentes.
- Soma exacta das parcelas igual ao valor do recibo; rejeição de soma inferior, superior, zero, negativa e valores com precisão superior a cêntimos.
- Rejeição de mecanismo ausente/inválido quando a classificação o exige; sem inferência de Multicaixa genérico.
- Isolamento multiempresa e impossibilidade de associar uma parcela a recibo de outra empresa.
- Imutabilidade comprovada por Eloquent e por SQL directo em MySQL e SQLite.
- Snapshot reproduzível, incluindo ordem das parcelas e todos os valores necessários à serialização.
- Compatibilidade de leitura dos recibos antigos sem alteração do seu conteúdo fiscal assinado.
- Pré-validação que bloqueia recibos legados incompletos e detecta divergência entre parcelas, snapshot e valor total.
- Serialização integral e validação do XML contra o XSD 1.01_01, incluindo reconciliação de `NumberOfEntries`, `TotalDebit`, `TotalCredit`, linhas e impostos.

**Decisão nesta etapa:** não criar ainda a tabela nem alterar o contrato de emissão. A auditoria confirmou a necessidade da relação filha, mas os campos de estado, datas e origem fiscal continuam por definir. Implementar já apenas a tabela de parcelas permitiria guardar dados que ainda não podem ser serializados ou auditados correctamente. O bloqueio de exportação SAF-T Payments mantém-se.


## Auditoria de cobertura histórica e estado do recibo — 2026-12-11

### O que o código prova sobre recibos legados

A auditoria de snapshots (AuditarSnapshotsFiscais) percorre recibos nos estados emitido e anulado. Para cada recibo:

- Snapshot ausente é classificado como **ausente** e recebe o problema explícito «Documento legado sem snapshot fiscal; não é possível reconstruir o histórico com segurança».
- Snapshot presente tem de ser versão 2 e conter os campos do documento, incluindo data_pagamento, meio_pagamento, saft_payment_mechanism e alocacoes_fiscais.
- Quando o registo existe, a auditoria compara os valores congelados com os campos persistidos. Divergências são classificadas como inconsistentes.
- A auditoria não reconstrói snapshots nem consulta a configuração actual para preencher campos históricos em falta.

A pré-validação SAF-T também percorre recibos emitidos/anulados do período. Exige data_pagamento persistida e igual à data congelada no snapshot; exige proveniência SourcePayment=P e SourceID; valida o mecanismo contra o snapshot; e bloqueia recibos sem os dados necessários. Além disso, o bloqueio global de Payments continua activo sempre que exista pelo menos um recibo no período.

**Conclusão:** não existe uma via segura de backfill automático para recibos legados sem snapshot ou com snapshot incompleto. Não actualizar recibos assinados nem preencher dados a partir do cadastro/configuração actual. Qualquer recuperação futura exige evidência histórica independente, procedimento aprovado e trilho de auditoria; até lá, o recibo permanece não exportável.

### Estado e PaymentStatusDate

O modelo Recibo declara os estados rascunho, emitido e anulado, mas a camada de domínio impede criar um recibo já anulado e impede transitar um recibo para anulado sem processo fiscal autorizado. A tabela também tem trigger que impede UPDATE/DELETE quando o estado anterior é emitido. A auditoria e a pré-validação continuam a considerar anulado para não ignorar registos históricos ou introduzidos por vias fora do fluxo normal.

O XSD exige DocumentStatus/PaymentStatusDate tanto para o estado normal como para o anulado. O modelo actual não possui uma data autónoma de alteração/estado; data_emissao, data_hora_sistema e data_pagamento têm semânticas próprias e não podem ser rebatizadas silenciosamente como PaymentStatusDate. Para recibos anulados também faltam o motivo e a evidência do processo autorizado. Não criar um fluxo de anulação nem inferir a data nesta fase.

### Datas: distinção ainda por fechar

O serviço central define um único instante no momento de emissão, guarda data_emissao e data_hora_sistema, e persiste data_pagamento como data (sem hora). O snapshot congela esta última. A pré-validação prova a presença e a igualdade entre o campo persistido e o snapshot.

Isto prova que existe uma data de pagamento de nível do recibo, mas **não prova** que ela represente simultaneamente a TransactionDate do Payment e a PaymentDate de cada parcela. O XSD coloca estes campos em níveis diferentes. Sem um registo de parcelas, o sistema não consegue provar datas individuais para pagamentos repartidos. A futura modelação deve definir a fonte e a semântica de cada data antes de criar migrações ou serializadores.

### Decisão

Não alterar o modelo, a tabela, o estado, os snapshots nem os contratos de emissão nesta etapa. Os recibos legados incompletos permanecem bloqueados; a anulação continua indisponível; e as datas de transacção, estado e parcelas continuam por definir. A próxima implementação só deve começar depois de fechar estas decisões e documentar a fonte de evidência para cada campo obrigatório do XSD.


### Ajuste de auditoria de consistência do estado — 2026-12-11

A revisão dos testes unitários encontrou uma lacuna: o snapshot do recibo já exigia e congelava `documento.estado`, mas `AuditarSnapshotsFiscais::validarSnapshot()` não comparava esse valor com o estado persistido. A auditoria agora compara também o estado, e o teste de divergências foi actualizado para exigir a detecção dessa inconsistência. Esta alteração é apenas de leitura/auditoria: não cria anulação, não altera recibos emitidos, não muda os triggers e não define `PaymentStatusDate`.


## Auditoria da ligação do recibo ao documento de origem — 2026-12-11

### Modelo actual confirmado

- A tabela `recibos` tem uma única coluna nullable `fatura_id`. Não existe uma relação de detalhe que permita associar o mesmo recibo a várias facturas.
- `GuardarReciboRequest` exige uma única `fatura_id` para o fluxo normal da interface; o serviço central também aceita `null` para recibos sem factura associada.
- O serviço exige factura emitida, mesma empresa e mesmo cliente quando `fatura_id` é fornecido. Para RG, a factura é obrigatória. Para RC, o serviço ainda admite ausência de factura, representando o caso histórico de adiantamento/recibo sem factura.
- `SnapshotFiscalDocumento::capturarRecibo()` congela no máximo um objecto `documento_origem`, com um `fatura_id`, tipo, número, data e snapshot da factura. Quando não há factura, congela `documento_origem = null`.
- A pré-validação confirma a existência e o cliente da factura ligada quando `fatura_id` está preenchido. Não há actualmente uma colecção de documentos de origem nem uma validação equivalente para múltiplas origens.
- O código do Atelier bloqueia actualmente o registo de sinal até existir um fluxo FA/recebimento/abatimento validado. O Estúdio também bloqueia a emissão de factura de sinal até haver suporte explícito de FA. Isto evita tratar o antigo RC sem factura como solução fiscal activa nesses fluxos.

### Risco para Payments

O XSD não pode ser alimentado com uma lista de documentos de origem reconstruída a partir de relações actuais: o snapshot só prova zero ou uma factura. Também não se pode transformar um recibo sem factura num pagamento de uma factura escolhida posteriormente, nem inferir que um recibo ligado a uma factura cobre todas as linhas/documentos possíveis. A associação singular actual é uma limitação real do domínio, não apenas do serializador.

### Decisão e critérios antes de implementar

1. Manter o bloqueio de SAF-T Payments enquanto a semântica de origem exigida pelo XSD e pelos cenários RC/RG/AR não estiver confirmada.
2. Não tornar `fatura_id` obrigatório globalmente: isso apagaria a distinção histórica dos adiantamentos e não resolveria FA→FT.
3. Antes de uma futura tabela de ligações, fechar os tipos de documento permitidos como origem, cardinalidade, valor alocado por origem, regras de saldo, abatimentos e relação com as linhas fiscais.
4. Se houver múltiplas origens, congelar cada referência documental e a respectiva alocação no snapshot imutável; não depender de relações Eloquent ou dados vivos na exportação.
5. Acrescentar testes para recibo sem factura, recibo ligado a uma factura, tentativa de origem de outra empresa/cliente, e múltiplas origens apenas depois de existir contrato aprovado.

**Conclusão:** o sistema actual suporta zero ou uma factura de origem por recibo. Não suporta múltiplas facturas no mesmo recibo, nem uma ligação fiscal FA→FT concluída. O modelo de origem não deve ser ampliado por suposição; manter o bloqueio e preservar os fluxos de adiantamento actualmente desactivados.


## Auditoria da reconciliação de recibos, notas e abatimentos — 2026-12-11

### Fórmula actual confirmada

O serviço central relê a factura dentro da empresa proprietária e calcula o saldo em cêntimos a partir de documentos emitidos:

`saldo = total da FT + notas de débito - recibos emitidos - notas de crédito - abatimentos recebidos`.

As notas de crédito e débito consideradas são apenas as associadas à factura e no estado `emitida`. Os recibos são filtrados por empresa, factura e estado `emitido`. Os abatimentos são filtrados por empresa e factura final. O serviço também expõe separadamente recebido, creditado, debitado e abatido.

Para uma FA, o montante disponível para novo abatimento é calculado como:

`recebido na FA - notas de crédito emitidas sobre a FA - abatimentos anteriores da FA`.

O abatimento exige FA e FT emitidas, mesma empresa, mesmo cliente, valor positivo, chave de idempotência e saldo suficiente na FA e na FT. As duas facturas são bloqueadas por ordem de ID na mesma transacção. A tabela é append-only e a pré-validação verifica a coerência entre empresa, tipo de documento, cliente e limites agregados.

### Salvaguardas e testes encontrados

- A emissão de recibos bloqueia valores que excedam o saldo da factura depois de notas de débito, notas de crédito e abatimentos.
- A emissão de notas de crédito revalida a factura e as linhas originais, limita o total creditado e verifica limites por taxa e por linha.
- Para FA com abatimentos, a nota de crédito não pode consumir a parte já abatida; a anulação total da FA com qualquer abatimento é recusada.
- A disponibilidade da FA é reduzida por notas de crédito e abatimentos anteriores.
- Existem testes para abatimentos acima do recebido/total da FT, clientes diferentes, empresas diferentes, tipo de documento incorrecto, idempotência e bloqueio em produção enquanto a representação fiscal não estiver confirmada.
- A pré-validação mantém o bloqueio SAF-T em produção quando a representação fiscal dos abatimentos não está confirmada.

### Limite funcional ainda não fechado

A reconciliação actual calcula saldos, mas não define por si só o tratamento financeiro de uma nota de crédito emitida depois de a factura já ter sido integralmente recebida. Nesse cenário, a fórmula pode produzir saldo negativo; o serviço de resumo não cria, por esse facto, um movimento autónomo de reembolso nem prova que o valor foi devolvido ao cliente.

Não alterar a fórmula nem bloquear genericamente notas de crédito com base apenas neste resultado: primeiro é necessário confirmar o procedimento fiscal e operacional aplicável (incluindo se há documento/movimento próprio, evidência, data, meio de devolução e ligação ao documento original). Até essa decisão, não tratar saldo negativo como reembolso efectuado nem como prova de liquidação. O mesmo cuidado aplica-se a notas de débito emitidas depois de pagamentos anteriores.

### Decisão desta auditoria

A aritmética de saldos e os controlos principais de FA→FT estão centralizados e cobertos por testes específicos. Não foi encontrada base suficiente para alterar regras fiscais ou criar um fluxo de reembolso nesta etapa. Manter o bloqueio de SAF-T Payments e de abatimentos em produção até confirmação normativa/homologação; a próxima correcção deve começar por fechar a semântica dos créditos sobre facturas já pagas e dos movimentos de devolução, sem reescrever documentos emitidos.


## Auditoria do ciclo de vida das notas de crédito/débito após recebimento — 2026-12-11

### Comportamento confirmado no código

- A emissão da nota relê e bloqueia a nota em transacção; para NC, relê e bloqueia também a factura de origem antes de reconstruir as linhas, recalcular totais e verificar limites.
- A NC só pode referenciar factura emitida da mesma empresa e cliente. As linhas são reconstruídas a partir das linhas originais, preservando taxa, tipo de operação, fundamento de isenção e TaxPointDate.
- O total das NC emitidas é limitado ao total original, com tolerância técnica documentada para arredondamento do IVA; há ainda limites por base líquida/taxa e por linha/quantidade.
- O cálculo do saldo inclui todas as NC e ND emitidas, independentemente de a factura já ter recibos. Os recibos contam apenas no estado emitido.
- A imutabilidade Eloquent protege a nota emitida/anulada. A migração 2026_03_01_000009_criar_triggers_imutabilidade também cria triggers de UPDATE e DELETE no cabeçalho de notas_credito_debito, em MySQL e SQLite, bloqueando operações quando OLD.estado = emitida. A migração 2026_12_03_000001_endurecer_linhas_notas_credito protege por triggers INSERT/UPDATE/DELETE nas linhas de notas emitidas. Não foi localizado neste percurso um teste específico de SQL directo para os triggers do cabeçalho; a cobertura desse caminho deve ser acrescentada. Não foi identificado um fluxo de reembolso associado à emissão de NC.
- Para FA, a anulação total é recusada quando já houve abatimentos; uma NC parcial só pode consumir a parte ainda não abatida. Os testes existentes cobrem estes cenários e a redução do disponível da FA.

### Cenário de factura totalmente recebida e posteriormente creditada

A emissão de uma NC sobre uma factura já totalmente recebida não é recusada apenas por existir recibo. O limite da NC é comparado com o valor original e com créditos anteriores, não com o total recebido. Consequentemente, o resumo da factura pode passar a apresentar saldo negativo depois da NC.

Esse saldo negativo não prova que houve devolução ao cliente. O modelo actual não regista, no mesmo fluxo, o movimento de reembolso, a data efectiva, o meio utilizado, a evidência, nem a reconciliação do reembolso com a NC e os recibos anteriores. Não converter automaticamente esse saldo em recibo negativo, anulação de recibo ou pagamento de saída.

### Lacuna de cobertura de testes

Os testes encontrados cobrem limites de crédito por linha/taxa, herança da classificação fiscal, adiantamentos abatidos e limites de saldo para emissão de recibos. Não foi encontrado um teste de integração que cubra conjuntamente:
1. factura emitida e integralmente recebida;
2. emissão posterior de NC parcial ou total;
3. saldo resultante e estado dos recibos originais;
4. ausência de reembolso automático ou de alteração dos documentos assinados;
5. eventual fluxo de devolução apenas quando existir contrato próprio aprovado.

Também falta o cenário simétrico de ND posterior a pagamentos anteriores, confirmando que o novo saldo em dívida é calculado sem alterar os recibos existentes.

### Decisão

Não bloquear NC só por a factura estar paga: uma rectificação fiscal pode exigir crédito mesmo quando o dinheiro já foi recebido, e o procedimento de regularização financeira tem de ser definido com base normativa. Não criar agora um movimento de reembolso, nem alterar recibos assinados. Manter a reconciliação actual e registar como bloqueio funcional a ausência de fluxo comprovável de devolução/regularização de saldo credor.

Antes de implementar esse fluxo, fechar: documento ou movimento permitido, relação com a NC e os recibos de origem, valor máximo devolvível, data e meio de pagamento de saída, evidência obrigatória, tratamento de devoluções parciais, multiempresa, idempotência, imutabilidade e representação SAF-T/API. Acrescentar os testes de integração acima quando o contrato estiver aprovado.


## Auditoria de correspondência do snapshot das notas com o documento persistido — 2026-12-11

### O que o snapshot congela na emissão

A captura de notas (SnapshotFiscalDocumento::capturar) guarda a intenção fiscal (tipo_correcao), o tipo documental fiscal, emitente, adquirente, configuração fiscal, linhas e o snapshot da factura de origem. Nas linhas são congelados, entre outros campos, a referência à linha original, tipo de ajuste, descrição, quantidades, preços, taxa, base, IVA, total, operação, TaxPointDate e motivo de isenção.

A emissão da nota relê e bloqueia o documento, reconstrói as linhas de NC a partir da factura original, recalcula os totais, valida limites e captura o snapshot antes da assinatura/emissão. Esta sequência reduz o risco de um rascunho adulterado ser emitido.

### Lacuna encontrada na auditoria posterior

AuditarSnapshotsFiscais::validarSnapshot() valida a estrutura e os campos fiscais do snapshot de factura/nota. Porém, ao contrário do ramo dos recibos, não recebe/compara os valores persistidos da nota e das suas linhas. A rotina de auditoria chama a validação com o modelo do documento, mas o ramo de factura/nota não reconcilia de forma explícita:

- tipo documental, tipo de nota e tipo_correcao;
- número, data de emissão, estado, moeda, totais e referência à factura de origem;
- número e ordem das linhas;
- IDs das linhas originais, tipo de ajuste e valores persistidos;
- correspondência entre cada linha congelada e a linha actual da nota.

O teste unitário actual que passa o tipo nota apenas verifica incoerência de empresa/cliente num array; não comprova reconciliação entre snapshot e registo/linhas persistidos. Portanto, um snapshot estruturalmente válido mas divergente do cabeçalho ou das linhas da nota pode não ser denunciado por esta auditoria.

### Decisão e correcção necessária

Esta é uma lacuna de auditoria de integridade histórica, não uma autorização para reconstruir ou corrigir documentos emitidos. A correcção deve ser somente de leitura e comparar o snapshot com o documento e as linhas persistidas, usando valores decimais normalizados em cêntimos, ordenação determinística e identidade da linha original. Deve também distinguir campos históricos que não são comparáveis com dados vivos (por exemplo, descrição/cadastro actual do produto) e nunca usar o cadastro actual para reescrever o snapshot.

Antes de alterar o auditor, acrescentar testes de integração com nota emitida e snapshot válido, e mutações simuladas em memória do cabeçalho e das linhas para confirmar que cada divergência é detectada sem tocar na base de dados. Cobrir NC e ND, associação à factura, tipo_correcao (apenas NC), totais e conjunto/ordem das linhas. Manter a imutabilidade e os triggers existentes.

**Estado actualizado:** o auditor passou a comparar, para NC e ND, o tipo documental, a intenção fiscal e a correspondência ordenada das linhas congeladas com as linhas persistidas. A comparação inclui IDs de origem quando aplicáveis, produto, tipo de ajuste, descrição, quantidade, preços, taxa, base, IVA, total, operação, TaxPointDate e motivo de isenção. Os valores monetários, quantidades e taxas são comparados por conversões inteiras exactas, sem float. Foram acrescentados testes para uma NC consistente e para divergências de linha em NC/ND. O snapshot histórico não contém número, data de emissão, estado nem totais de cabeçalho como campos autónomos; esses campos não são inventados nem declarados auditados por esta correcção. A alteração é somente de leitura e não modifica documentos emitidos.
