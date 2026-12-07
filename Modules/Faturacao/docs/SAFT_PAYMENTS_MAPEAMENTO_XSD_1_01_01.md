# Matriz de mapeamento SAF-T AO — Payments (FATURAÇÃO-13)

## Objectivo

Analisar a estrutura `SourceDocuments/Payments` do XSD SAF-T AO 1.01_01 e confrontá-la com o exportador e o snapshot fiscal de recibos actualmente existentes. Esta fase é documental: não altera XML, emissão, snapshots, modelos ou regras contabilísticas.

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
| Cabeçalho Payments | Emite contagem, TotalDebit e TotalCredit | Totais são calculados apenas com recibos não anulados no crédito; sem regra contabilística documentada para débito/crédito e anulamentos |
| PaymentRefNo | Emite `numero_documento` | Não demonstra padrão XSD, inclusão do tipo/código/série, nem unicidade global |
| TransactionDate | Usa `data_emissao` | Confirmar se é a data efectiva da transacção/pagamento e não apenas a data de emissão |
| PaymentType | Usa `tipoDocumentoFiscal()` | Confirmar enumeração RC/RG/AR e restrição do regime de caixa |
| DocumentStatus | Emite `PaymentStatus` directamente no Payment | Falta o contentor `DocumentStatus`, `PaymentStatusDate`, `SourceID` e `SourcePayment` na posição exigida |
| PaymentMethod | Emite mecanismo interno e montante | Falta `PaymentDate`; não há suporte demonstrado para múltiplos meios/parcelas e mapeamento de enumeração |
| SourceID / SystemEntryDate | Não demonstrados no Payment actual | Ambos obrigatórios; origem e timestamp têm de ser comprovados |
| CustomerID | Usa `cliente_id` | Deve referenciar CustomerID SAF-T histórico, não chave interna sem mapeamento |
| Line | Só cria linha quando existe `fatura_id` | O XSD exige pelo menos uma linha e pelo menos um SourceDocumentID; adiantamentos sem factura não têm regra definida |
| SourceDocumentID | Emite apenas OriginatingON | Falta InvoiceDate e a referência tem de ser validada por documento de origem |
| Valores da linha | Emite CreditAmount com valor integral | Falta LineNumber; não decide débito/crédito, SettlementAmount, imposto e isenções |
| DocumentTotals | Emite apenas GrossTotal | Faltam TaxPayable e NetTotal; Settlement/Currency precisam de regra quando aplicáveis |
| Snapshot | Consulta campos correntes do recibo e da factura | O método não consome integralmente `snapshot_fiscal` do recibo; reconstrução histórica pode divergir do estado original |

## Dados congelados e limitações do snapshot de recibo v1

O snapshot próprio do recibo foi introduzido em FATURAÇÃO-07 e contém dados do emitente, adquirente, documento, valor, moeda, meio de pagamento e factura de origem quando aplicável.

A versão actual do snapshot conserva proveniência, identificadores e os dados abaixo, mas ainda não demonstra a captura completa de:
- PaymentRefNo SAF-T final e versão da regra de composição;
- data/hora e motivo da alteração de estado;
- SourceID e SourcePayment (`P` para recibos produzidos pelo motor central);
- código SAF-T do mecanismo para dinheiro (`NU`), transferência (`TB`) e outros (`OU`), ou a escolha específica Multicaixa (`MB`/`CD`/`CC`);
- lista de parcelas por meio, com montante e data individual;
- CustomerID histórico SAF-T;
- número e data de cada documento de origem por linha;
- valores de linha separados em base tributável, imposto e total;
- decomposição por taxa/imposto e isenções;
- retenções, descontos/Settlement e moeda com câmbio, quando aplicáveis.

A implementação futura deve introduzir uma nova versão de snapshot sem reinterpretar silenciosamente recibos antigos. Os recibos legados sem evidência histórica suficiente devem ser classificados como incompletos e bloqueados ou tratados por procedimento de recuperação aprovado.

## Decisões e trabalho ainda necessários para concluir a implementação

1. Definir os tipos de recibo e a correspondência legal para RC, RG e AR, incluindo a restrição de regime de caixa.
2. Definir composição e unicidade de PaymentRefNo, incluindo código interno do tipo, série e sequência.
3. Definir a fonte de PaymentStatusDate e Reason para recibos anulados e históricos.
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

A implementação já começou de forma fail-closed: data de pagamento, proveniência e mecanismo são persistidos/congelados; a pré-validação verifica os mecanismos e o exportador continua a bloquear toda a secção Payments. A estrutura XML, estado/anulação, múltiplas parcelas, linhas de origem, impostos e totais continuam por implementar e validar. Este documento não declara conformidade SAF-T, homologação ou aceitação AGT.
