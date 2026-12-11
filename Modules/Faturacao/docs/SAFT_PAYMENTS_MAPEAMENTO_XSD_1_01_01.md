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
