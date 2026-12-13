# Homologação fiscal AGT — estado e evidências em falta

Este documento separa a implementação e a cobertura de testes internos daquilo que **só a AGT, o XSD oficial ou uma certificação podem provar**. A existência de testes não significa que tenham sido executados nesta etapa; a execução completa da suite e da CI continua pendente. Testes internos verdes (CI, PR #33) **não são homologação fiscal** e não devem ser apresentados como tal.

## 1. Garantias implementadas e cobertura de testes prevista (coerência interna; execução pendente nesta etapa)

| Garantia | Onde |
|---|---|
| Valores monetários sem `float` (`Dinheiro`) | `Support/Dinheiro` e testes de linhas |
| Numeração sem lacunas e cadeia de hash por série (FT, NC/ND, recibos) | `SafTPreValidacao`, `CadeiaFiscalTest`, `SafTPreValidacaoTest`, `SafTRecibosTest` |
| Totais do documento = soma das linhas; IVA recalculado | `SafTPreValidacao::verificarDocumento` |
| Exportação de `Payments` bloqueada quando existem recibos, até o serializador ficar completo | `SafTRecibosTest` |
| Abatimento de adiantamento idempotente, concorrente e isolado por empresa | `AbatimentoAdiantamentoService`, `AdiantamentoNotaCreditoTest`, `FluxoFiscalIntegradoTest` |
| NC sobre FA nunca invade a parte já abatida; anulação total recusada se houver abatimentos | `AdiantamentoNotaCreditoTest` |
| Ciclo FA → recibo → abatimento → FT → recibo → NC reconcilia saldos e totais internos; não prova geração SAF-T conforme | `FluxoFiscalIntegradoTest` |
| SAF-T e abatimentos isolados por empresa | `FluxoFiscalIntegradoTest` |
| Exportação SAF-T bloqueada em produção sem número de certificação | `SafTExportService::exportacaoBloqueada` |
| Imutabilidade (triggers) e FK `RESTRICT` nos abatimentos | migration `2026_11_10_000024` |

## 2. Em aberto — exige evidência externa

| # | Ponto | O que falta | Configuração / código afetado |
|---|---|---|---|
| H1 | Estrutura do SAF-T (AO) | Validar um ficheiro real contra o **XSD oficial** da AGT (inclui `Payments`, hoje provisório) | `faturacao.saft_xsd_path`, `SafTValidadorXsd`, `GerarSafTJob` |
| H2 | Namespace do ficheiro | Confirmar o `targetNamespace` oficial | `faturacao.saft_namespace` |
| H3 | Adiantamentos (FA) e abatimentos | Definir como o abatimento aparece na FT, na comunicação AGT e no SAF-T | `AbatimentoAdiantamentoService` (teste `…aguarda_a_especificacao_da_agt`) |
| H4 | Motivos de isenção | Confirmar a tabela contra o anexo oficial | `faturacao.motivos_isencao`, `FATURACAO_MOTIVOS_ISENCAO_CONFIRMADOS` |
| H5 | Códigos de taxa SAF-T | Confirmar os códigos por taxa | `faturacao.agt.codigos_taxa` |
| H6 | Certificação do software | Obter e configurar o número de validação do software (`SoftwareValidationNumber`) | `faturacao.saft_software_validation_number` |
| H7 | Comunicação com a AGT | Ensaio completo no ambiente de **homologação** da AGT (séries, submissão, correção de rejeitados) | `faturacao.agt.*`, `AgtSubmissaoService`, `AgtSerieService` |
| H8 | Base de dados real | Correr a suite e as migrations (instalação limpa, upgrade, rollback) em **MySQL** com dados de teste | CI MySQL; `adiantamento_abatimentos` (triggers) |
| H9 | Integridade entre empresas na BD | Hoje garantida pelo serviço; avaliar chave composta (empresa, fatura) nas FKs dos abatimentos | `adiantamento_abatimentos` |
| H10 | Operação e rotação das chaves de assinatura | O âmbito normativo está esclarecido pela documentação oficial: chaves do contribuinte para `jwsDocumentSignature`/`jwsSignature` são emitidas pela AGT; a chave de `jwsSoftwareSignature` é gerada pelo produtor e a pública registada no portal do parceiro. Falta ensaiar em HML a disponibilização/instalação da chave do contribuinte, versões históricas e rotação/revogação da chave do software | `AssinaturaFiscalService`, `AgtAssinaturaService`, `faturacao_chaves_publicas`, `FATURACAO_CHAVE_VERSAO` |
| H11 | Serialização SAF-T `Payments` | Implementar `Payment`, linhas, métodos, estados, impostos e totais; validar contra o XSD adoptado e em HML. O bloqueio actual não pode ser removido antes disso | `SafTExportService::pagamentos`, `SafTPreValidacao`, `SAFT_PAYMENTS_MAPEAMENTO_XSD_1_01_01.md` |
| H12 | Separação API JSON / SAF-T XML | Não reutilizar enumerações entre os canais. API aceita FA e RC como tipos, mas o payload RC diverge: Anexo I do DP 683/25 indica `paymentReceipt`, schema vivo 2.0 indica `lines`. RC permanece bloqueado até clarificação/HML. XSD SAF-T não aceita FA em InvoiceType, embora aceite RC em Payments | Decreto Executivo 683/25, Anexo I; Portal do Parceiro schema 2.0; XSD 1.01_01 |

## 3. Regra de comunicação

- Nunca afirmar «homologado» ou «conforme à AGT» enquanto H1, H3, H6 e H7 estiverem abertos.
- Cada ponto fechado regista aqui a evidência (data, ficheiro XSD/versão, resposta da AGT) e o commit.

## 4. H3 — salvaguarda ativa (adiantamentos e abatimentos)

- Os abatimentos continuam a ser **contabilidade interna**: não geram documento fiscal nem entram na comunicação AGT/SAF-T.
- Com `faturacao.agt.ativo=true`, `AbatimentoAdiantamentoService::abater()` também fica bloqueado, salvo se `FATURACAO_AGT_ABATIMENTOS_HOMOLOGADOS=true`; a flag deve permanecer `false` até existir representação fiscal documentada e ensaio HML aceite.
- A pré-validação do SAF-T reconcilia cada abatimento (mesma empresa, FA→FT, mesmo cliente, totais) e, **em produção**,
  recusa períodos com abatimentos enquanto `FATURACAO_ABATIMENTOS_ADIANTAMENTO_CONFIRMADOS` for `false` (por omissão).
- `true` afirma que a representação fiscal está definida **e implementada**. Só se muda depois de fechar o ponto H3
  com a especificação da AGT; nunca para desbloquear a exportação.
- Testes: `AbatimentoReconciliacaoSafTTest`, `AbatimentoIdempotenciaConcorrenteTest`.

## 5. H10 — separação, arquivo e rotação das chaves

A documentação oficial da AGT, em [Gestão de Certificados e Chaves](https://portaldoparceiro.minfin.gov.ao/doc-agt/faturacao-electronica/1/gestao.html) e [Estrutura das Assinaturas Digitais](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/estrutura.html), distingue expressamente os titulares e a origem das chaves:

- `jwsDocumentSignature` e `jwsSignature` usam a chave privada do contribuinte. A AGT emite o par de chaves do contribuinte e disponibiliza-o na conta do portal do contribuinte.
- `jwsSoftwareSignature` usa a chave privada própria do produtor do software. O produtor gera localmente o par RSA e submete a chave pública durante o registo do software no portal do parceiro; a chave privada permanece no ambiente do produtor.
- Em caso de comprometimento da chave do software, a documentação determina revogar a chave comprometida, gerar um novo par, registar a nova chave pública e marcar a antiga como revogada no portal. A documentação consultada também esclarece que documentos já processados e aceites permanecem válidos se a assinatura for tecnicamente válida; novas submissões com a chave revogada deixam de ser aceites.

A implementação actual acompanha esta separação: `AssinaturaFiscalService` resolve a chave do contribuinte por NIF e arquiva a chave pública/fingerprint por `empresa_id + versao`; `AgtAssinaturaService` usa uma chave separada do produtor para `jwsSoftwareSignature`. O arquivo por empresa/versão é imutável: reutilizar a mesma versão com outra chave interrompe a emissão.

Antes da submissão à AGT e da publicação do SAF-T, o JWS é verificado com a chave pública arquivada para a empresa e a versão exacta do documento. O payload assinado também é comparado com os dados fiscais persistidos. Não se usa a chave actualmente instalada para validar automaticamente documentos antigos. Documentos emitidos antes desta migração podem não ter chave pública arquivada; ficam bloqueados até a chave original ser recuperada e associada à versão correcta.

**Pendente de validação operacional em HML:** confirmar o procedimento de obtenção e instalação da chave do contribuinte, testar a assinatura de pedidos/documentos com a chave correspondente, testar a rotação da chave do software e verificar a continuidade de documentos históricos. A definição dos titulares já não é uma pendência normativa. Esta documentação não constitui prova de homologação nem de aceitação pela AGT.

## 6. H11 — SAF-T AO / Payments (XSD 1.01_01)

A sequência do elemento `Payments/Payment` no XSD adoptado exige, pela ordem definida no schema:

1. `PaymentRefNo`, período/transacção quando aplicável, `TransactionDate` e `PaymentType` (RC, RG ou AR);
2. `DocumentStatus`, com estado, data/hora, `SourceID` e `SourcePayment`;
3. métodos de pagamento com `PaymentAmount` e `PaymentDate`;
4. `SourceID`, `SystemEntryDate` e `CustomerID`;
5. pelo menos uma linha, com `SourceDocumentID/OriginatingON/InvoiceDate`, valor e imposto quando aplicável;
6. `DocumentTotals` com imposto, líquido e bruto.

O modelo actual guarda o meio de pagamento e, nos casos RG suportados, a alocação fiscal por linha. A alocação é agora também copiada para o snapshot imutável do recibo, para que uma futura exportação não dependa do estado mutável da coluna operacional. Isto **não** significa que a estrutura `Payments` esteja implementada.

Permanecem por fechar: correspondência validada dos meios internos (`dinheiro`, `transferencia`, `multicaixa`, `outro`) com os códigos XSD; data efectiva de cada pagamento; estados e motivos de anulação; origem e data de cada documento liquidado; reconciliação de imposto por linha; e os totais de pagamentos parciais/adiantamentos. Não inferir que “multicaixa” significa automaticamente cartão de débito ou referência MB, nem derivar a data do pagamento de outra data sem regra confirmada.

**Salvaguarda:** `SafTExportService::pagamentos()` continua a interromper a exportação do período quando encontra recibos emitidos ou anulados. Não remover esse bloqueio até existir serializador completo, pré-validação, testes XSD com recibos reais anonimizados e confirmação HML/AGT. Os testes desta etapa foram apenas preparados; não foram executados.


## 7. Enquadramento legal — Decreto Presidencial n.º 71/25

A revisão funcional deve respeitar, pelo menos, os seguintes pontos do Regime Jurídico das Facturas:

| Disposição | Obrigação legal | Consequência para a implementação |
|---|---|---|
| Artigo 4.º, n.º 1 | Emissão de factura nas transmissões, prestações de serviços, adiantamentos e pagamentos antecipados localizados em Angola | O adiantamento não pode ser tratado apenas como movimento financeiro interno; exige o documento fiscal aplicável. |
| Artigo 6.º, n.º 1 | Emissão de recibo sempre que exista pagamento total ou parcial de bem ou serviço facturado | O registo do pagamento e o recibo fiscal têm de permanecer ligados, sem confundir comprovativo bancário com recibo. |
| Artigo 6.º, n.º 3 | O recibo indica impostos retidos, repercutidos ou cativos, quando aplicável | A modelação de recibos deve preservar esses valores quando existirem; não assumir zero por omissão. |
| Artigo 8.º, n.os 4 a 7 | Anulação/rectificação por nota de crédito, com motivo, identificação do documento e evidência de conhecimento do adquirente, nos termos previstos | O fluxo de rectificação precisa de evidência auditável e não pode ser substituído por edição directa do documento emitido. |
| Artigo 8.º, n.º 10 | A regularização de facturas de adiantamento é efectuada por notas de crédito | O ciclo FA → regularização deve ter representação fiscal própria; o abatimento interno não pode ser apresentado como substituto da nota de crédito. |
| Artigo 25.º | Contribuintes dos regimes simplificado e geral do IVA comunicam electronicamente facturas, recibos e outros documentos em formato SAF-T | A conformidade não se limita à factura: inclui recibos e os restantes documentos fiscalmente relevantes abrangidos. |
| Artigo 26.º | Conservação de facturas, documentos fiscalmente relevantes e registos dos tratamentos informáticos nos prazos legais | O arquivo deve preservar documentos, versões, evidências e registos necessários à reconstituição do tratamento informático. |

**Distinção:** a comunicação SAF-T de facturas e recibos prevista no artigo 25.º não deve ser confundida com o SAF-T de contabilidade referido no artigo 24.º, n.º 1, alínea e). O comunicado da AGT relativo ao exercício de 2025 trata especificamente do SAF-T de contabilidade e não elimina, por si só, as obrigações de comunicação documental do artigo 25.º.

**Fonte legal:** Decreto Presidencial n.º 71/25, de 20 de Março, publicado no Diário da República, I Série, n.º 52. A interpretação e a aplicação concreta de cada cenário fiscal devem ser confirmadas com a documentação técnica vigente e, quando necessário, com a AGT.


## 8. Distinção entre API JSON da AGT e SAF-T AO XML

O Decreto Executivo n.º 683/25, Anexo I, define a comunicação de facturação electrónica em JSON e possui enumeração própria de `documentType`. Essa enumeração inclui **FA — Factura de Adiantamento** e **RC — Recibo Emitido**. O tipo RC é reservado a contribuintes enquadrados no regime de IVA de caixa.

**Existe uma divergência documental concreta no payload RC:**
- O Anexo I publicado no Diário da República determina que `lines` não seja preenchido para AR, RC e RG e que `paymentReceipt` seja preenchido para esses tipos.
- O schema vivo 2.0 do Portal do Parceiro da AGT enumera RC como tipo de documento, mas a tabela `lines` exclui apenas AR e RG e a tabela `paymentReceipt` exige apenas AR e RG. Na versão operacional consultada, RC segue portanto com `lines`, não com `paymentReceipt`.
- Enquanto a AGT não esclarecer esta diferença por escrito ou por homologação reproduzível, o módulo mantém RC bloqueado quando a comunicação AGT está activa. Não activar um payload presumido nem converter RC em RG.

O XSD SAF-T AO 1.01_01 é outro contrato:
- `InvoiceType` não contém `FA`.
- `Payments/PaymentType` contém `RC`, `RG` e `AR`.
- A enumeração do XML não pode ser usada para rejeitar um tipo que a API JSON oficial admite, nem a enumeração da API pode ser copiada para o XML.

**FA:** a API JSON pode comunicar FA como FA. Para SAF-T XML, o exportador mantém o bloqueio porque o XSD adoptado não admite esse valor. Não converter FA em FT/FR/AR sem instrução técnica oficial da AGT que confirme a regra para o ficheiro SAF-T. A ausência no XSD não impede a emissão/submissão FA pela API JSON.

**Estado da alteração:** o código não habilita RC com AGT activa; o serviço central bloqueia o envio e o construtor não presume a estrutura de RC. Foi acrescentado teste de regressão para confirmar o bloqueio. O teste não foi executado nesta etapa. A aceitação operacional continua dependente de esclarecimento oficial e ensaios HML.
