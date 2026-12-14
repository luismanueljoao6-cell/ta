# Homologação com a AGT — checklist e evidências

Os testes automáticos usam respostas simuladas da AGT (`Http::fake`): provam a lógica
local, **não** a integração real. A conformidade só se pode afirmar depois de
executados, no ambiente de **homologação** (`sifphml.minfin.gov.ao`), os cenários abaixo,
com evidência guardada. Nada nesta lista está dado como feito.

Pré-requisitos: `faturacao:verificar-chaves` a passar; credenciais de produtor;
software registado na AGT; empresa de teste aderente; séries pedidas
(`php artisan faturacao:agt-solicitar-serie <empresa> FT|NC|ND|RG`) e reconciliadas
com a listagem oficial (`php artisan faturacao:agt-listar-series <empresa>`).
A emissão via software exige uma única série local correspondente, estado remoto
A ou U e método FESF. RC continua bloqueado até ter linhas próprias.
Com a tabela de motivos de isenção por confirmar, as isenções ficam bloqueadas com a
AGT ativa (ver README, "Fase 2 da auditoria"); as notas de débito seguem sem bloco `taxes`
(ou como NS, se definires `FATURACAO_AGT_ND_CODIGO_NS`).

## Cenários

Para cada linha guarda: data/hora, `documentNo`, `requestID`, estado final e a resposta
da AGT (captura ou JSON). Corre `php artisan faturacao:agt-sincronizar` para enviar/consultar.

| # | Cenário | Esperado | Evidência |
|---|---|---|---|
| 0 | Listar séries (`listarSeries`) após pedir série | série local reconciliada apenas quando código, tipo, ano e contingência correspondem; estado e método registados | resposta oficial, request, hash e histórico local |
| 1 | Pedir série de cada tipo suportado nesta fase (FT, NC, ND, RG) | série criada; numeração `{tipo} {código}/{n}` | |
| 2 | Estender uma série existente | mesma série, limite maior | |
| 3 | FT com IVA 14% | `valido` | |
| 4 | FT com linha isenta (ISE + `taxExemptionCode`) | `valido` — confirma o código na tabela | |
| 5 | FT com linha não sujeita (NS) | `valido` | |
| 6 | NC total e NC parcial sobre a FT 3 | `valido`; soma dentro do remanescente (E41/E42) | |
| 7 | ND sem imposto: (a) sem bloco `taxes` (por omissão); (b) como NS com `FATURACAO_AGT_ND_CODIGO_NS` | `valido` — confirma qual das duas a AGT aceita e fica só com essa | |
| 8 | RG parcial sobre FT de uma linha e taxa única | `valido`; confirma sourceDocuments e totais | |
| 9 | Documento inválido de propósito (ex.: total incoerente, E21–E24) | `invalido`; erros guardados | |
| 10 | Correção do 9: `faturacao:agt-corrigir <submissão>`, rever, emitir | novo número, `documentStatus` C + `rejectedDocumentNo`; `valido` | |
| 11 | Reenviar o mesmo `documentNo` rejeitado | recusado (E46) — confirma que o sistema não o tenta | |
| 12 | Pedido repetido (mesmo `submissionUUID`) | devolve o `requestID` original, sem duplicar | |
| 13 | AGT indisponível / timeout a meio de um lote | submissões ficam `pendente`/`erro`, sem duplicados ao retomar | |
| 14 | `faturacao:verificar-cadeia --agt` | sem problemas; avisos só para o que não estiver `valido` | |

## Antes de produção

- [ ] Todos os cenários acima feitos em homologação, com evidência.
- [ ] Tabela de motivos de isenção comparada com o Anexo 6.4 oficial e `FATURACAO_MOTIVOS_ISENCAO_CONFIRMADOS=true`.
- [ ] Decidido, e confirmado em homologação, se a ND segue sem `taxes` ou como NS (`FATURACAO_AGT_ND_CODIGO_NS`).
- [ ] Número de validação do software real em `FATURACAO_SAFT_SOFTWARE_VALIDATION_NUMBER`.
- [ ] XSD oficial do SAF-T em `FATURACAO_SAFT_XSD_PATH` e exportações a passar na validação.
- [ ] Migrações e testes corridos na base de dados de produção (MySQL), incluindo concorrência de emissões.
- [ ] Monitorização do `faturacao:agt-sincronizar`, cópias de segurança testadas, `faturacao:verificar-chaves` limpo.


## Recibos Schema 2 — alocação por linha

No Schema 2 actualmente publicado no Portal do Parceiro, paymentReceipt é obrigatório
para AR e RG; RC segue a estrutura lines. Não reutilizar a tabela de tipos da
documentação antiga do Schema 1 para decidir a estrutura do Schema 2.

O RG implementado nesta fase só pode ser submetido quando:

- refere uma factura emitida da mesma empresa;
- cada linha da factura tem uma alocação líquida congelada no recibo;
- a soma das alocações coincide exactamente com o netTotal assinado;
- as linhas usam uma única taxa de IVA;
- não existem notas de crédito/débito nem abatimentos associados à factura;
- todos os recibos anteriores da factura têm snapshots completos e consistentes.

A base tributável e o IVA são distribuídos separadamente pelos saldos remanescentes
de cada linha. Os cêntimos residuais são distribuídos pelo método dos maiores restos,
com desempate pela ordem fiscal original. O IVA de cada recibo respeita o arredondamento
por excesso aplicado ao próprio recibo na assinatura fiscal. O snapshot é guardado no próprio recibo antes
da emissão e fica protegido pela imutabilidade do documento.

**Limites deliberados:** RC continua bloqueado com AGT activa até serem construídas as
suas lines próprias. RG com rectificativos, abatimentos ou recibos anteriores sem
snapshot completo também fica bloqueado. A alocação interna suporta taxas mistas,
mas a submissão continua dependente da confirmação operacional em HML. Não se deve
remover estes bloqueios apenas para aumentar a cobertura funcional.

Cenários adicionais obrigatórios em homologação:

| # | Cenário | Resultado a confirmar |
|---|---|---|
| 15 | RG sobre factura com duas ou mais linhas e taxa única | cada linha surge uma vez em sourceDocuments, com lineNo correcto; soma de creditAmount igual ao netTotal |
| 16 | Dois ou mais RG parciais para a mesma factura | as alocações acumuladas de base, IVA e bruto nunca excedem os saldos de cada linha |
| 17 | RG sobre factura com taxas de IVA diferentes | base, IVA e bruto são repartidos por linha e reconciliados; confirmar em HML a aceitação do `paymentReceipt` com essas taxas |
| 18 | RG sobre factura com NC, ND ou abatimento | emissão/submissão bloqueada até existir mapeamento por linha homologado |
| 19 | RG legado sem snapshot ou snapshot adulterado/incompleto | submissão bloqueada localmente, sem chamada à AGT |
| 20 | RC com AGT activa | emissão bloqueada enquanto não existirem lines próprias para RC |

A distribuição proporcional é uma regra técnica explícita do produto, não uma afirmação
de que a AGT já a homologou. Guardar a resposta real de homologação para pagamentos
parciais, arredondamentos por linha e documentos com várias taxas antes de habilitar
estes cenários em produção.

## Regimes de IVA — cenários bloqueados até implementação específica

O módulo só emite documentos no Regime Geral. A configuração de Regime Simplificado,
Regime de Exclusão ou um valor desconhecido é recusada na fronteira central de assinatura.
Esta protecção não substitui a implementação dos regimes nem constitui homologação.

A legislação e orientação consultadas exigem tratamento distinto:

- No Regime Simplificado, não se liquida IVA nas linhas da factura; o apuramento incide
  sobre o volume de negócios efectivamente recebido e a factura contém a menção
  «IVA - Regime Simplificado».
- No Regime de Exclusão, a factura contém a menção «IVA - Regime de Exclusão»; não se
  deve converter o regime numa isenção comum por linha.
- M00 é enquadramento do Regime Simplificado, não motivo individual de isenção.

| # | Cenário | Resultado esperado |
|---|---|---|
| 21 | Empresa configurada no Regime Simplificado | emissão local bloqueada antes de assinar/numerar; nunca aplicar 7% como IVA por linha |
| 22 | Empresa configurada no Regime de Exclusão | emissão local bloqueada até existir menção e mapeamento fiscal próprios |
| 23 | Empresa com regime desconhecido ou mal configurado | falha fechada; sem assinatura nem consumo de número |
| 24 | Alteração de regime de Geral para Simplificado/Exclusão com rascunhos existentes | rascunhos não podem ser emitidos sob o novo regime; rever/recriar apenas após enquadramento correcto |

Não activar estes regimes em produção com base apenas na configuração do tenant. A sua
implementação exige confirmar a estrutura Schema 2, a menção obrigatória, a regra de
apuramento/recebimentos e a aceitação real da AGT em HML.

## Pendências FA, RC e Hash — cenários adicionais

Executar apenas depois de resposta escrita da AGT que defina os payloads e os mapeamentos. O pedido está em [AGT_PEDIDO_ESCLARECIMENTO.md](AGT_PEDIDO_ESCLARECIMENTO.md); a análise e as decisões provisórias estão em [AGT_PENDENCIAS_FA_RC_HASH.md](AGT_PENDENCIAS_FA_RC_HASH.md).

| # | Cenário | Resultado a confirmar | Evidência |
|---|---|---|---|
| 25 | FA em `registarFactura` | estrutura exacta aceite, estado final e ligação ao recebimento | |
| 26 | NC sobre FA, total e parcial | referência à FA e limite do valor regularizável | |
| 27 | RC Schema 2 com `lines` e sem `paymentReceipt` | estrutura aceite, cálculo de totais no Regime de Caixa e estado final | |
| 28 | RC com referências a documentos origem e recebimentos parciais, se aplicável | regras de imputação e totais confirmados pela AGT | |
| 29 | SAF-T de documento electrónico assinado | `Hash` e `HashControl` aceites, XSD válido e aceitação HML | |


| 30 | NC parcial com várias linhas, incluindo linhas com taxas diferentes | cada linha contém `referenceInfo` da factura original, usa apenas `debitAmount`, e os totais/impostos são aceites pela AGT | |
| 31 | NC total de anulação da factura | referência, motivo, quantidades/valores e totais são aceites; confirmar que não há excesso de valor já regularizado | |
| 32 | NC com motivo de referência superior a 60 caracteres | o software bloqueia sem truncar nem submeter payload alterado | |
| 33 | ND associada e não associada a factura | confirmar `creditAmount`, referência opcional e regra de imposto para cada cenário | |
| 34 | NC cuja factura original tem motivo de isenção histórico alterado/desactivado na configuração actual | a NC conserva exactamente o fundamento fiscal congelado na factura original | |
| 35 | Assinatura Schema 2 com chave RSA de cada tamanho suportado | confirmar formato exacto de `jwsDocumentSignature` e regra de comprimento, comparando pedido, assinatura e resposta | |

Não preencher a coluna de evidência com respostas simuladas. Guardar a resposta real da AGT, requestID/documentNo e o resultado HML sem incluir chaves, credenciais ou dados pessoais.

