# Investigação consolidada da AGT — Schema 2 e pendências por esclarecer

**Data da investigação:** 14 de Dezembro de 2026  
**Âmbito:** Portal oficial do Parceiro AGT, especificação Schema 2, legislação relacionada e XSD SAF-T AO adoptado no módulo.  
**Finalidade:** servir de base factual para a auditoria do código e para as futuras correcções da Fase 1.  
**Decisão de âmbito:** a integração do SaaS adopta exclusivamente o **Schema 2**. Esta decisão refere-se ao schema do contrato fiscal; não deve ser confundida com uma decisão independente sobre a versão de transporte/API. Documentação de Schema 1 só pode ser consultada para compreender histórico, nunca como regra de implementação.

> Este documento regista evidências, inconsistências e perguntas em aberto. Não declara homologação. Não define uma ordem de implementação nem autoriza a remoção de bloqueios fiscais sem evidência suficiente.

## 1. Como interpretar este documento

Cada afirmação está classificada como:

- **Confirmado na documentação AGT:** consta expressamente no Portal do Parceiro/artefacto oficial consultado.
- **Confirmado na legislação/XSD:** consta do diploma ou do XSD identificado.
- **Inferência técnica:** consequência lógica da especificação, ainda sem confirmação operacional da AGT.
- **Em aberto:** a documentação é omissa, contraditória ou insuficiente; requer resposta escrita ou teste de homologação.

A existência de um campo no JSON não prova que todos os cenários fiscais que o usam estejam homologados. Uma resposta HTTP de recepção também não prova que o documento foi validado.

## 2. Fontes oficiais e artefactos de referência

1. [Portal do Parceiro AGT — avisos de actualização](https://portaldoparceiro.minfin.gov.ao/) — anuncia implementação do Schema 2, descontinuação do Schema 1, arredondamento até 10 casas decimais e factura de exportação.
2. [Introdução à Facturação Electrónica — Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/index.html) — arquitectura, processamento assíncrono e polling.
3. [Registar Factura — Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html) — payload, tipos, assinatura, linhas, recibos, totais, moeda e regras de cálculo.
4. [Estrutura das Assinaturas Digitais (JWS)](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/estrutura.html) — tipos de assinatura e serialização.
5. [Consultar Factura — Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_consultar.html) — consulta de documentos.
6. [Serviços Especificados — Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/especificados.html) — catálogo de serviços e requisitos transversais.
7. [Decreto Presidencial n.º 71/25](https://lex.ao/docs/presidente-da-republica/2025/decreto-presidencial-n-o-71-25-de-20-de-marco/) — obrigações de facturação, adiantamentos, comunicação e prazos. O texto deve ser confrontado com a publicação oficial aplicável antes de qualquer parecer jurídico.
8. [Decreto Presidencial n.º 74/19](https://lex.ao/docs/presidente-da-republica/2019/decreto-presidencial-n-o-74-19-de-06-de-marco/) — enquadramento SAF-T e regras históricas de assinatura.
9. XSD SAF-T AO 1.01_01 mantido no repositório: `Modules/Faturacao/resources/xsd/SAFTAO1.01_01.xsd`. O ficheiro exacto do repositório é a fonte normativa de validação XML adoptada pelo módulo; a sua versão e origem devem ser preservadas no processo de exportação.

**Nota sobre versões:** as páginas relevantes do Portal do Parceiro consultadas nesta investigação estão no caminho documental `/doc-agt/doc-agt/2/`. Não usar páginas legadas em `/faturacao-electronica/1/` para inferir regras do Schema 2.

## 3. Schema 2 — regras confirmadas

### 3.1 Aviso oficial de migração

O portal informa que:
- o Schema 2 foi implementado;
- o Schema 1 deixou de ser suportado;
- houve actualização das regras de arredondamento até 10 casas decimais;
- foi introduzida a factura de exportação.

**Conclusão:** o SaaS deve construir e validar os contratos fiscais exclusivamente contra o Schema 2. Não manter fallback silencioso para Schema 1.

### 3.2 Identificação e submissão

A página `registarFactura` do Schema 2 documenta:
- `schemaVersion`, com exemplo `2.0`;
- `submissionUUID` em formato UUID e único por submissão do contribuinte;
- `submissionTimeStamp` em ISO 8601;
- máximo de 30 documentos por pedido;
- `requestID` devolvido para acompanhar o processamento;
- `documentNo` entre 8 e 60 caracteres e sequência sem zeros à esquerda;
- `documentStatus=N` para documento normal e `C` para documento de correcção;
- `rejectedDocumentNo` obrigatório quando `documentStatus=C`.

O registo é assíncrono: a recepção do pedido não equivale à validação fiscal. A validação deve ser consultada através de `obterEstado`.

**Consequência técnica:** persistir UUID, requestID, timestamps, payload assinado, estado de transporte e estado de validação como conceitos distintos. Proteger a submissão contra duplicação e garantir idempotência perante timeouts/repetições.

### 3.3 Documentos rejeitados e correcções

O Schema 2 distingue documento normal e documento de correcção. A correcção tem de indicar o número do documento anteriormente rejeitado. A especificação também documenta a rejeição de reutilização de número já rejeitado (regra E46, conforme tabela de erros).

**Conclusão:** nunca apagar o documento rejeitado nem reutilizar o seu número. A correcção é um novo documento, com novo número e ligação explícita ao rejeitado. Rejeição técnica não deve ser confundida com nota de crédito, anulação fiscal ou estorno.

**Em aberto:** confirmar por homologação todos os cenários de correcção, incluindo rejeição parcial de lote, múltiplos documentos, erro de assinatura e repetição do mesmo UUID.

## 4. Tipos de documento, RC, AR e RG

### 4.1 Tipos enumerados

A especificação Schema 2 enumera, entre outros: FA, FT, FR, FG, GF, AC, AR, TV, RC, RG, RE, ND, NC, AF, RP, RA, CS e LD.

A presença de um tipo na enumeração confirma que o contrato o reconhece; não resolve por si só a sua semântica fiscal, regime aplicável ou mapeamento SAF-T.

### 4.2 Regra estrutural do Schema 2 para RC

Na página Schema 2 de `registarFactura`:
- `lines` é obrigatório para os documentos normais, com excepção de AR e RG;
- `paymentReceipt` é obrigatório para AR e RG;
- RC não consta das excepções.

**Conclusão para o Schema 2:** RC deve seguir a estrutura normal com `lines`, sem `paymentReceipt`. Não importar para o Schema 2 a regra observada em documentação legada Schema 1.

**Em aberto:** semântica fiscal exacta de RC, distinção operacional entre RC, RG e AR, e regimes/contribuintes autorizados a usar cada tipo. A documentação consultada usa designações que não bastam para determinar todos os cenários legais. Obter confirmação da AGT e testar séries/documentos em HML.

### 4.3 AR e RG

O Schema 2 documenta AR e RG como tipos com `paymentReceipt`, sem `lines`. O objecto contém `sourceDocuments`, com alocação a documento e linha de origem.

**Em aberto:** confirmar todos os casos de regularização parcial, documentos rectificativos, notas de crédito/débito, retenções e pagamentos em divisas, incluindo a semântica de cada direcção de valor.

## 5. Adiantamentos — FA

### Evidência

- A API Schema 2 enumera `FA` como Factura de Adiantamento.
- O DP 71/25, art. 4.º, prevê a emissão de factura nos adiantamentos/pagamentos antecipados.
- O art. 8.º, n.º 10, determina a regularização da factura de adiantamento por nota de crédito.
- O XSD SAF-T AO 1.01_01 adoptado no módulo não contém FA na enumeração InvoiceType.

### Conclusões

- Manter FA como tipo próprio no domínio e no payload Schema 2.
- A regularização legal por nota de crédito não deve ser substituída por abatimento meramente interno.
- A ausência de FA no XSD cria uma lacuna real de exportação SAF-T; não autoriza converter silenciosamente FA em FT.

### Perguntas em aberto

1. Qual é o payload completo aceite para FA no Schema 2, incluindo totais, impostos, recebimento e referências?
2. Como se liga o recebimento do adiantamento à FA e como se comunica o recibo?
3. Como se representam no SAF-T AO 1.01_01 a FA e a NC de regularização? Existe XSD actualizado ou mapeamento oficial?
4. Como são representadas regularizações parciais e múltiplas NC associadas à mesma FA?
5. A factura final deve referenciar a FA? Em que campo e com que efeito nos totais?

Até obter resposta e validação, manter bloqueio da exportação SAF-T de FA quando o XSD não a consegue representar sem perda semântica.

## 6. Assinaturas JWS — inconsistências a resolver

### 6.1 Três assinaturas distintas

A página oficial de estrutura JWS identifica:
- `jwsSoftwareSignature`: dados do software;
- `jwsDocumentSignature`: elementos principais do documento fiscal;
- `jwsSignature`: assinatura de determinadas requisições ao serviço.

A documentação indica RS256 (RSA + SHA-256), chave RSA de pelo menos 2048 bits e serialização compacta `header.payload.signature`. Recomenda JSON canónico, mas a especificação de cada endpoint deve prevalecer quanto aos campos exactos a assinar.

### 6.2 Contradição do comprimento de jwsDocumentSignature

A página Schema 2 de registo declara `jwsDocumentSignature` com comprimento mínimo e máximo de 256 caracteres. Na mesma descrição, afirma que o resultado é Base64URL e que o tamanho varia com chaves RSA de 2048, 3072 ou 4096 bits.

A página de estrutura JWS descreve a serialização compacta completa `header.payload.signature`. Uma assinatura RSA de 2048 bits, isoladamente codificada em Base64URL sem padding, tem 342 caracteres; a serialização compacta completa é ainda maior.

**Inferência técnica:** as descrições de comprimento e formato não podem ser simultaneamente verdadeiras se ambas se referirem ao JWS Compact completo. Não truncar nem remover segmentos para cumprir o limite.

### Perguntas em aberto

1. O campo espera JWS Compact completo ou apenas a assinatura RSA codificada?
2. O limite de 256 é real no validador, erro de documentação ou limite de outro elemento?
3. Qual é o tamanho de chave efectivamente emitido/aceite pela AGT?
4. Qual é a canonicalização exacta exigida (ordem, tipos numéricos, datas, nulls e codificação)?
5. O conjunto de campos assinado é idêntico em todos os tipos de documento?

Até resposta, preservar assinatura e payload originais para diagnóstico, não truncar, não enfraquecer chaves e não afirmar homologação.

## 7. SAF-T AO — Hash e HashControl

### Evidência

- O XSD adoptado limita `Hash` a 172 caracteres e `HashControl` a 70.
- O enquadramento histórico do SAF-T descreve Hash como assinatura/encadeamento do documento e HashControl como informação de controlo da chave.
- A API Schema 2 utiliza JWS RS256, mecanismo diferente do modelo histórico de assinatura SAF-T.

### Problema observado no projecto

A auditoria anterior identificou que o JWS electrónico está guardado/reutilizado como `hash` e exportado para o campo SAF-T `Hash`. O JWS Compact não cabe no limite de 172 caracteres do XSD.

### Conclusão técnica

`jwsDocumentSignature` e `saft_hash` devem ser conceitos/campos independentes. Não exportar JWS para `Hash`; não truncar; não guardar fragmento; não inventar digest alternativo; não escrever `0` para contornar validação; não trocar silenciosamente para RSA-1024/SHA-1.

### Perguntas em aberto

1. Qual algoritmo e formato SAF-T são actualmente exigidos para documentos emitidos por software integrado no Schema 2?
2. O mecanismo histórico do DP 74/19 continua aplicável a documentos electrónicos actuais? Foi substituído ou complementado?
3. Qual o conteúdo exacto de `Hash` e `HashControl` para documentos gerados pelo próprio sistema?
4. Como se relaciona a chave JWS com a chave/cadeia de assinatura SAF-T?
5. Como se trata a exportação de documentos importados de outro sistema?

Não concluir a exportação como válida enquanto a semântica de Hash/HashControl não estiver resolvida e o XML não validar no XSD aplicável.

## 8. Pagamentos, recibos e alocação por linha

### Evidência Schema 2

O objecto `paymentReceipt` contém `sourceDocuments`. Cada alocação documenta:
- `lineNo`;
- `sourceDocumentID` com número e data do documento de origem;
- `debitAmount` ou `creditAmount`, um e apenas um;
- valores sem impostos e descontos, conforme a descrição do campo.

Para AR/RG, os totais agregam os documentos de origem; notas de crédito são consideradas com sinal negativo em determinados totais e retenções.

A estrutura XSD SAF-T Payments também admite múltiplos métodos de pagamento e linhas/alocações, pelo que o formato não justifica limitar o domínio a um único método por recibo.

### Consequências

- Persistir várias parcelas/métodos de pagamento por recibo.
- Persistir alocações por documento e por linha.
- Congelar no recibo os dados necessários para reprodução histórica.
- Impedir regularização acima do saldo ainda disponível.
- Não inventar alocações proporcionais para recibos antigos sem detalhe por linha.
- Manter bloqueados os registos históricos que não podem ser exportados sem perda de informação.

### Regras de saldo

A documentação de erros inclui E41 para regularização acima do saldo remanescente e E42 para anulação/devolução acima do valor ainda disponível.

**Em aberto:** validar em HML o sentido de débito/crédito em cada combinação de FT, NC, ND, AR e RG. Os montantes são não negativos no schema; não inferir sinal através de valores negativos.

## 9. Precisão, impostos e arredondamentos

O aviso do portal fala em arredondamento até 10 casas decimais. A página Schema 2 detalha cálculos intermédios e regras por imposto.

### Elementos documentados

- `unitPrice × quantity` é calculado com o produto intermédio truncado à 10.ª casa decimal.
- Para IEC e vários cenários de IVA/IS/CEOC/CET, a página descreve arredondamento por excesso ao cêntimo.
- Totais de documento como `grossTotal` e `taxPayable` têm limite de duas casas decimais.
- `debitAmount`/`creditAmount` têm descrição de truncagem à segunda casa em exemplos específicos.
- `currencyAmount` usa regras de arredondamento cambial à segunda casa.

### Contradições encontradas na mesma página

A secção inicial de `taxContribution` apresenta arredondamento por excesso (ex.: 23,144 → 23,15). Mais abaixo, a tabela de regras gerais inclui exemplos de truncagem (23,144 → 23,14). A descrição de `debitAmount` também contém texto de truncagem e, na mesma secção, texto de arredondamento por excesso, acompanhado de exemplos que não demonstram claramente a diferença.

**Conclusão:** não implementar uma função genérica de arredondamento para todos os campos. A especificação publicada não é internamente consistente em todos os exemplos.

### Trabalho necessário

- Motor decimal central com operações explícitas: truncagem, arredondamento matemático, arredondamento por excesso.
- Regras por campo, imposto e cenário.
- Testes com os exemplos oficiais e valores-limite.
- Testes de acumulação de linhas, descontos, impostos, retenções e totais.
- Comparação dos resultados com respostas efectivas de HML.

**Em aberto:** pedir à AGT uma tabela corrigida e inequívoca para `taxContribution`, `debitAmount`, `creditAmount`, `taxPayable` e totais.

## 10. Factura de exportação e moeda

### Evidência Schema 2

O portal anuncia a factura de exportação. A especificação descreve `currencyCode`, `currencyAmount` e `exchangeRate`.

A documentação indica:
- moeda diferente de AOA: `currencyAmount` representa contravalor em Kwanzas, calculado a partir de `grossTotal × exchangeRate);
- `currencyCode=AOA`: o portal assume factura de exportação e `currencyAmount` representa contravalor em divisas, calculado por `grossTotal ÷ exchangeRate);
- para transacções gerais nacionais integralmente em Kwanzas, sem conversão nem exportação, o objecto `currency` não deve ser enviado.

### Em aberto

1. Confirmar por HML se `currencyCode=AOA` é efectivamente o marcador técnico obrigatório de exportação e como se identifica a moeda estrangeira de contrapartida.
2. Confirmar o sentido da taxa de câmbio e a sua data de referência.
3. Confirmar cenários de exportação de bens versus serviços.
4. Confirmar tratamento de descontos, impostos, pagamentos parciais e liquidação em moeda diferente da factura.
5. Confirmar se a regra se aplica igualmente ao objecto `currency` de `paymentReceipt`.

Não inferir exportação apenas pelo país do cliente. Guardar moeda, taxa e contravalor imutavelmente no documento.

## 11. Processamento, estados e auditoria

### Evidência

A introdução do Schema 2 descreve processamento assíncrono:
1. software envia JSON;
2. AGT devolve `requestID`;
3. pedido entra em fila;
4. software consulta posteriormente por polling.

A mesma página refere callback como funcionalidade disponível em versões futuras. Portanto, não assumir callback activo no ambiente actual sem confirmação.

O catálogo de serviços inclui registo, consulta de estado, listagem/consulta de facturas, séries, validação pelo adquirente, anulação, extensão de série, inventário e comunicação de serviços adquiridos no estrangeiro.

A página de serviços especificados exige registo de eventos, erros e alterações para auditoria.

### Consequências

- Separar recepção, processamento e validação final.
- Persistir requestID e histórico de consultas.
- Respeitar limites e respostas de consulta; não criar submissões novas para resolver timeouts sem reconciliação.
- Separar validação AGT da aceitação/rejeição do documento pelo adquirente.
- Guardar eventos e respostas sem expor segredos ou dados pessoais desnecessários.

### Em aberto

- Confirmar intervalos e limites exactos de polling por serviço.
- Confirmar política de retenção e reconciliação de pedidos pendentes.
- Confirmar se callbacks já estão activos em algum ambiente e sob que contrato.
- Confirmar semântica e transições permitidas de todos os estados de documento.

## 12. Relatório periódico e regra dos 60 dias

O DP 71/25 contém obrigação de comunicação periódica da actividade/vendas e previsão de bloqueio de emissão após mais de 60 dias de incumprimento, conforme artigo aplicável.

Na lista pública Schema 2 consultada não foi identificado um serviço específico para esse relatório periódico de actividade/vendas globais.

**Conclusão:** ausência de endpoint na lista pública não prova que o mecanismo não exista; prova que a documentação pública consultada não é suficiente para implementar o envio.

Perguntas à AGT:
1. Qual serviço/portal recebe a comunicação periódica?
2. Quem a submete: produtor do software ou contribuinte?
3. Qual payload, período, totais, prazo e comprovativo de aceitação?
4. Qual evento reinicia a contagem dos 60 dias?
5. Como se trata indisponibilidade do serviço AGT?

A regra de bloqueio não deve usar como substituto a simples aceitação de uma factura individual. O sistema deve registar apenas comunicação periódica efectivamente aceite.

## 13. SAF-T de facturação versus SAF-T de contabilidade

Manter obrigações separadas:
- SAF-T relativo a documentos de facturação/recibos;
- SAF-T de contabilidade;
- SAF-T de inventário.

A dispensa ou calendário de uma modalidade não deve ser interpretado como suspensão das restantes. Cada exportador deve ter regras, prazos, evidências e validações próprios.

## 14. Perguntas consolidadas a submeter à AGT

### Schema e documentos
1. Confirmar que o Schema 2 é o único contrato actualmente suportado em produção e homologação.
2. Confirmar semântica e utilização de RC, RG e AR e regimes fiscais aplicáveis.
3. Confirmar fluxo completo de FA, recebimento e regularização por NC.
4. Confirmar procedimento de correcção após rejeição, incluindo numeração e histórico.

### Assinaturas e SAF-T
5. Confirmar formato exacto de `jwsDocumentSignature` e limite de 256 caracteres.
6. Confirmar canonicalização e campos assinados por tipo documental.
7. Confirmar algoritmo/estrutura actual de SAF-T `Hash` e `HashControl` para documentos Schema 2.
8. Confirmar se existe XSD SAF-T AO posterior ao 1.01_01 ou mapeamento oficial para FA.

### Cálculo e pagamentos
9. Fornecer tabela inequívoca de truncagem/arredondamento por campo e imposto.
10. Confirmar sentido de `debitAmount`/`creditAmount` para FT, NC, ND, AR e RG.
11. Confirmar regras de saldo e alocação por linha em pagamentos parciais/múltiplos.
12. Confirmar múltiplos métodos de pagamento e correspondência com SAF-T Payments.

### Exportação e operação
13. Confirmar semântica completa de moeda/taxa/contravalor para exportação.
14. Confirmar endpoint, payload e comprovativo da comunicação periódica dos 60 dias.
15. Confirmar polling, limites de consulta, estados finais, callbacks e reconciliação de timeouts.

## 15. Evidências exigidas para fechar cada ponto

Um ponto só deve ser marcado como resolvido quando houver:
- fonte oficial identificada e versão/data registadas;
- resposta escrita da AGT quando a documentação for contraditória ou omissa;
- payload anonimizado e resposta real de homologação, incluindo requestID quando aplicável;
- teste automatizado reproduzível;
- validação com o XSD exacto para SAF-T;
- evidência de que a alteração não quebra documentos históricos nem isolamento multiempresa.

Não guardar neste documento chaves privadas, tokens, credenciais, NIF reais de clientes, dados pessoais ou payloads não anonimizados.

## 16. Registo de estado

| Tema | Estado factual |
|---|---|
| Adopção do Schema 2 | Confirmada como decisão do projecto e anunciada no portal AGT |
| RC no Schema 2 | Estrutura documental identificada: `lines`, sem `paymentReceipt`; semântica/regime ainda requerem confirmação |
| AR/RG | Estrutura `paymentReceipt` identificada; cenários fiscais completos requerem HML |
| FA | Tipo consta na API; SAF-T 1.01_01 não o enumera; mapeamento não confirmado |
| JWS | RS256 e três assinaturas documentadas; limite/formato de 256 caracteres contraditório |
| Hash/HashControl SAF-T | Separação conceptual necessária; algoritmo/mapeamento actual por confirmar |
| Arredondamentos | Regras parciais publicadas, com contradições internas; matriz final por confirmar |
| Pagamentos por linha | Estrutura documentada; domínio e legado do SaaS precisam de cobertura |
| Exportação/moeda | Estrutura e fórmula publicadas; cenários completos precisam de HML |
| Estados/polling | Modelo assíncrono documentado; limites operacionais precisam de confirmação |
| Comunicação dos 60 dias | Obrigação legal identificada; serviço/payload público não localizado |
| SAF-T facturação/contabilidade/inventário | Obrigações distintas; manter fluxos separados |

**Estado final desta investigação:** pesquisa documental consolidada. Não foram executados testes reais no ambiente AGT HML nesta actividade. Não houve alteração de lógica fiscal, remoção de bloqueios, criação de PR ou alteração de `main`.


---

# Segunda ronda — investigação normativa, serviços Schema 2 e confronto com o código

**Data:** 14 de Dezembro de 2026  
**Branch analisada:** `fase1/agt-f16-h16-consolidacao`  
**Objectivo:** aprofundar pontos omissos e confrontar o contrato oficial com a implementação efectivamente existente.  
**Limite:** análise estática de ficheiros GitHub e documentação pública; não foram feitas chamadas reais à AGT HML.

## 17. Esclarecimento essencial: Schema 2 não significa endpoint /v2

A documentação oficial Schema 2 apresenta exemplos com `schemaVersion: "2.0"`, mas os endereços dos serviços continuam a terminar em caminhos como `/sigt/fe/v1/registarFactura`, `/v1/obterEstado` e `/v1/listarSeries`.

No código, a configuração base também termina em `/sigt/fe/v1`, enquanto os payloads usam `schemaVersion = 2.0`.

**Conclusão:** são duas coisas diferentes:
- `schemaVersion = 2.0`: versão do contrato/estrutura de dados;
- `/v1/` no URL: segmento do caminho do serviço HTTP publicado.

Não se deve alterar os URLs para `/v2` apenas porque o projecto adoptou Schema 2. O contrato deve ser identificado pelo campo `schemaVersion` e pela página Schema 2 de cada serviço. Fontes: [Portal AGT — Registar Factura Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html), [Consultar Estado Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_obter_estado.html), [Listar Séries Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_listar_series.html).

## 18. Anulação de factura — regra legal e operação AGT são diferentes de nota de crédito

### 18.1 Regra legal

O artigo 8.º do DP 71/25 estabelece a regra geral:
- n.º 4: facturas anuladas ou rectificadas por nota de crédito, com motivo;
- n.º 5: a nota de crédito deve incluir a expressão «anulação» ou «rectificação», identificar o documento e provar que o adquirente tomou conhecimento;
- n.º 6: o adquirente pode manifestar esse conhecimento por carta, correio electrónico, assinatura/NIF na nota ou carimbo;
- n.º 7: existe presunção de conhecimento quando o adquirente regulariza o imposto a favor do Estado.

O mesmo artigo prevê duas situações específicas em que a factura pode ser anulada pelas funcionalidades do software validado sem nota de crédito:
- n.º 8: rectificação dos requisitos de identificação do adquirente previstos no artigo 10.º, n.º 1, alínea a);
- n.º 9: factura emitida que não tenha sido enviada ao adquirente.

O Anexo I do DP 683/25 descreve `documentStatus = "A"` como anulado e exige `documentCancelReason`:
- `I`: identificação incorrecta do adquirente;
- `N`: documento não enviado ao adquirente.

O catálogo oficial Schema 2 também enumera `anularFactura`, serviço destinado a anular uma factura/documento previamente aceite pela AGT.

Fontes: [DP 71/25, artigo 8.º](https://files.lex.ao/presidente-da-republica/2025/decreto-presidencial-n-o-71-25-de-20-de-marco/download/decreto-presidencial-n-o-71-25-de-20-de-marco_presidente-da-republica_lex-ao.pdf), [DP 683/25, Anexo I](https://www.ucm.minfin.gov.ao/cs/groups/public/documents/document/aw40/otuy/~edisp/minfin4952361.pdf), [catálogo de serviços Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/especificados.html).

### 18.2 Confronto com o código

- `AgtDocumentoBuilder` gera `documentStatus = N` para documentos normais e `C` para correcções de rejeitados; não gera `A` nem `documentCancelReason`.
- `FaturaController::anular` cria e emite uma nota de crédito total.
- `AgtClient` e `config/config.php` não têm caminho para `anularFactura`.
- Não foi encontrado um fluxo AGT para a anulação excepcional por motivos I/N.

### 18.3 Conclusão e questões abertas

O fluxo actual de anulação por nota de crédito corresponde à regra geral. Porém, não cobre as duas excepções legais nem o serviço AGT de anulação de documento previamente aceite.

Não transformar toda anulação em `documentStatus=A`; nem transformar toda anulação em NC sem avaliar a situação legal. Antes de implementar, obter o contrato completo Schema 2 de `anularFactura` e confirmar:
1. se `documentStatus=A` é enviado por `registarFactura`, pelo serviço `anularFactura`, ou se existem ambos os fluxos para momentos diferentes;
2. quais os estados prévios que permitem anulação;
3. como se comunica e prova a razão I/N;
4. como a consulta posterior apresenta o documento original e o registo de anulação;
5. se a anulação excepcional exige confirmação electrónica do adquirente.

## 19. Conhecimento do adquirente e validação de documentos

### 19.1 Regra legal

O artigo 21.º do DP 71/25 determina que o adquirente manifeste electronicamente que tomou conhecimento da anulação/rectificação quando é emitida nota de crédito electrónica. Esta obrigação não deve ser confundida com a validação fiscal inicial do documento.

### 19.2 Serviço Schema 2

O catálogo oficial inclui `validarDocumento`. A página do serviço descreve:
- `action = C`: confirmação;
- `action = R`: rejeição;
- `deductibleVATPercentage`: percentagem de IVA dedutível;
- `nonDeductibleAmount`: montante não dedutível;
- E47: os dois últimos campos não podem ser enviados simultaneamente;
- estados como anulado, confirmado, inválido, registado, rejeitado e válido.

A página explica que a funcionalidade permite ao adquirente identificar compras que podem ser consideradas para apuramento do IVA dedutível.

Fonte: [AGT — Validar Documento, Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_validar_fatura.html).

### 19.3 Confronto com o código

Não foram encontrados no `AgtClient` nem na configuração do módulo os caminhos/métodos para `validarDocumento`. Também não foi encontrado um fluxo de adquirente para confirmar/rejeitar facturas recebidas ou registar percentagem de IVA dedutível.

**Conclusão:** a integração actual está centrada no emissor. A funcionalidade de adquirente e a manifestação electrónica de conhecimento da nota de crédito são capacidades distintas ainda não demonstradas no código inspeccionado. Confirmar se pertencem ao âmbito funcional da Faturação nesta fase ou a um módulo de compras/contas a pagar.

## 20. RC no Schema 2 — correcção da decisão anterior e discrepância no código

A página Schema 2 de `registarFactura` estabelece que `lines` é obrigatório para documentos normais, com excepção de AR e RG; `paymentReceipt` é exigido para AR e RG. RC não consta das excepções.

**Regra de estrutura Schema 2:** RC usa `lines`, sem `paymentReceipt`.

Confronto com o código:
- `ReciboService` ainda bloqueia RC com AGT activa e apresenta como fundamento uma divergência entre o Anexo I e o schema vivo.
- `AgtDocumentoBuilder` trata qualquer `Recibo` apenas como `paymentReceipt` e rejeita tipos diferentes de RG.
- O método `linhas()` recebe apenas `Fatura|NotaCreditoDebito`, não `Recibo`.

**Conclusão:** a estrutura RC do Schema 2 já está identificada documentalmente; não deve continuar classificada como dúvida entre dois formatos para a integração Schema 2. O bloqueio no código é uma limitação de implementação. A semântica fiscal, elegibilidade do regime de caixa, origem das linhas do recibo e aceitação efectiva em HML continuam por confirmar. Não remover o bloqueio antes de construir o payload de linhas e testar o documento real em homologação.

Fontes: [AGT — Registar Factura Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html), [AGT — Listar Séries Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_listar_series.html).

## 21. Série de numeração — criação, listagem, extensão e estabelecimento

### 21.1 Regras publicadas

O DP 683/25, artigo 4.º, determina que as séries utilizadas na facturação electrónica são geradas pela AGT. O catálogo Schema 2 inclui:
- `solicitarSerie`;
- `listarSeries`;
- `estenderSerie`.

A documentação Schema 2 de listagem de séries expõe, entre outros:
- `seriesCode`, `seriesYear`, `documentType`;
- `seriesStatus`: A (aberta), U (em utilização), F (fechada);
- `establishmentNumber`;
- `firstDocumentApproved` e `lastDocumentApproved`;
- `firstDocumentCreated` e `lastDocumentCreated`;
- `invoicingMethod`: FEPC, FESF ou SF;
- `seriesContingencyIndicator`: N ou C.

O serviço de criação exige estabelecimento. O catálogo de serviços confirma que a extensão de série é uma operação distinta.

### 21.2 Confronto com o código

- `AgtSerieService` implementa solicitação e listagem.
- A configuração contém caminhos para `solicitarSerie` e `listarSeries`, mas não para `estenderSerie`.
- O comentário de classe diz «criação (ou extensão)», mas o método observado chama `solicitarSerie`; não foi encontrado fluxo dedicado para `estenderSerie`.
- O código usa `SEDE` como estabelecimento padrão configurável. A AGT exige estabelecimento registado; o valor não deve ser assumido como correcto para todas as empresas ou estabelecimentos.

### 21.3 Conclusão

A reconciliação local de séries com a lista oficial é uma boa barreira, mas a extensão ainda não está demonstrada. Deve existir correspondência inequívoca entre empresa, estabelecimento, tipo documental, ano, contingência e série. A série não pode ser partilhada entre estabelecimentos nem entre tipos de documento sem autorização expressa.

## 22. Contingência — obrigação legal maior do que a existência de uma série C

O artigo 18.º do DP 71/25 prevê:
- emissão offline por software electrónico quando falta comunicação com a plataforma;
- entrega ao destinatário com a menção «emitido em contingência, pendente de autorização»;
- submissão posterior dos documentos à AGT para validação;
- comunicação imediata à AGT de que o contribuinte está a operar em contingência.

A API Schema 2 suporta o indicador `seriesContingencyIndicator = C` na criação de série. Porém, criar uma série de contingência não prova que todo o ciclo legal esteja implementado.

No código inspeccionado, `AgtSerieService` aceita o indicador N/C; não foi demonstrado um fluxo completo que:
1. detecte a indisponibilidade e active modo offline;
2. registe início/fim da contingência e motivo;
3. apresente a menção obrigatória ao adquirente;
4. informe imediatamente a AGT;
5. coloque os documentos em fila de submissão posterior;
6. reconcilie a validação posterior sem duplicar números ou documentos.

**Em aberto:** obter o contrato Schema 2 completo para comunicação de início de contingência e confirmar prazos, forma de aviso e condições de submissão posterior.

Fonte: [DP 71/25, artigo 18.º](https://files.lex.ao/presidente-da-republica/2025/decreto-presidencial-n-o-71-25-de-20-de-marco/download/decreto-presidencial-n-o-71-25-de-20-de-marco_presidente-da-republica_lex-ao.pdf).

## 23. Processamento e estados — penalização P, consulta e polling

### 23.1 Contrato documentado

A página Schema 2 de `obterEstado` define:
- `resultCode=0`: lote concluído sem documentos inválidos;
- `1`: lote com documentos válidos e inválidos;
- `2`: lote sem documentos válidos;
- `7`: consulta prematura ou repetitiva;
- `8`: processamento em curso;
- `9`: processamento cancelado.

A mesma página documenta erros E95 (NIF diferente), E96 (estrutura), E97 (consulta prematura) e E98 (consultas repetidas), incluindo HTTP 429 para excesso de consultas.

A página Schema 2 de `consultarFactura` define `validationStatus=V` para válida e `P` para válida com penalização por envio com mais de 24 horas sem contingência aprovada. Também separa `customerAcceptance`: V, N ou R. `referenceList` e `paymentList` devolvem referências a notas de crédito/débito e recibos válidos.

Fontes: [AGT — Obter Estado](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_obter_estado.html), [AGT — Consultar Factura](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_consultar.html).

### 23.2 Confronto com o código

- `AgtSubmissaoService` já guarda UUID, requestID, payload hash e estados, evita reenvio cego com requestID e usa locks partilhados durante polling.
- O código trata 7/8 como pendentes, 9 como cancelado, e aplica estados V/I.
- A configuração define intervalo local de consulta de 60 segundos; a documentação consultada não estabelece esse valor como intervalo universal obrigatório.
- O código não tem serviço `consultarFactura` e, portanto, não reconcilia pelo endpoint os estados `validationStatus`, `customerAcceptance`, `referenceList` e `paymentList`.
- O código do estado de lote aceita V/I; não foi demonstrado tratamento específico de P nessa resposta. A documentação apresenta P na consulta individual, pelo que não se deve presumir que P seja equivalente a V sem registar a penalização.

### 23.3 Questões abertas

1. Confirmar intervalo mínimo e política de backoff por HML, respeitando E97/E98.
2. Confirmar se P pode aparecer em `obterEstado` no Schema 2 ou apenas em `consultarFactura`.
3. Confirmar o efeito de P no estado interno e na impressão do documento.
4. Implementar reconciliação periódica por `consultarFactura` e `listarFacturas`, se o contrato e o âmbito o exigirem.
5. Não considerar `customerAcceptance` como estado de validação fiscal.

## 24. Serviços do catálogo Schema 2 ainda não cobertos pelo cliente actual

O catálogo oficial inclui doze serviços: `registarFactura`, `obterEstado`, `listarFacturas`, `consultarFactura`, `solicitarSerie`, `listarSeries`, `validarDocumento`, `anularFactura`, `estenderSerie`, `comunicarInventario`, `submeterInventario` e `comunicarServicosEstrangeiro`.

No código inspeccionado:
- `AgtClient` tem configuração de caminhos para `solicitarSerie`, `listarSeries`, `registarFactura` e `obterEstado`;
- não foram encontrados caminhos/métodos específicos para os outros oito serviços;
- o método genérico de transporte não basta para considerar os contratos implementados: faltam payloads, assinatura, validação de respostas, persistência, estados e testes próprios.

**Conclusão:** a integração existente cobre apenas parte do catálogo oficial. A ausência de um endpoint no código não significa que o SaaS tenha de implementar todos os serviços nesta fase; significa que a matriz de cobertura deve declarar explicitamente o que está fora do âmbito, o que é obrigatório para o fluxo actual e o que é necessário para módulos como Compras/Inventário.

Fonte: [AGT — Serviços Especificados Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/especificados.html).

## 25. Comunicação bimestral e bloqueio de 60 dias — o código usa um indicador indirecto

O artigo 17.º, n.os 4 e 5, do DP 71/25 exige que o produtor assegure comunicação da actividade e do valor global das vendas a cada dois meses; se houver falha superior a 60 dias, o sistema bloqueia novas facturas.

No código actual, `GuardaEmissao::garantirComunicacaoAgtEmDia()` considera:
- submissões em estado pendente com `updated_at` anterior ao limite;
- submissões em erro classificadas como `REDE` com `updated_at` anterior ao limite.

Este mecanismo detecta pedidos individuais antigos ou falhas de transporte, mas não regista uma comunicação bimestral autónoma com período, total de vendas, identificador e aceitação AGT.

**Conclusão:** a implementação actual é uma aproximação operacional, não prova que a obrigação específica do artigo 17.º, n.º 4, foi cumprida. O bloqueio de 60 dias deve ser ligado ao estado de uma comunicação periódica aceite, quando a AGT publicar/confirmar o serviço e o comprovativo. Não desligar o bloqueio nem substituir a comunicação por uma factura individual.

Fonte: [DP 71/25, artigo 17.º](https://files.lex.ao/presidente-da-republica/2025/decreto-presidencial-n-o-71-25-de-20-de-marco/download/decreto-presidencial-n-o-71-25-de-20-de-marco_presidente-da-republica_lex-ao.pdf).

## 26. Assinatura JWS — ampliar a questão dos 256 caracteres

O problema de comprimento não se limita a `jwsDocumentSignature`. O Anexo I do DP 683/25 também declara `jwsSoftwareSignature` com comprimento mínimo e máximo de 256 caracteres. A página Schema 2 de registo repete a restrição fixa para `jwsDocumentSignature`. Já a página de estrutura JWS descreve serialização compacta `header.payload.signature` e o uso de RS256.

No código:
- `AgtAssinaturaService` cria JWS compacto para `jwsSoftwareSignature`;
- `AgtDocumentoBuilder` envia o JWS compacto guardado no documento em `jwsDocumentSignature`;
- as chaves RSA são verificadas com tamanho mínimo configurado (2048 bits).

**Conclusão:** a contradição documental afecta pelo menos as duas assinaturas JWS principais. Não ajustar os tokens para cumprir 256 caracteres por truncagem ou remoção de segmentos. A pergunta formal à AGT deve abranger separadamente:
1. `jwsSoftwareSignature`;
2. `jwsDocumentSignature`;
3. `jwsSignature`;
4. formato completo esperado, tamanho máximo real, chave e algoritmo.

Fonte: [AGT — Estrutura JWS Schema 2](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/estrutura.html), [DP 683/25, Anexo I](https://www.ucm.minfin.gov.ao/cs/groups/public/documents/document/aw40/otuy/~edisp/minfin4952361.pdf).

## 27. Exportação em moeda estrangeira — bloqueio explícito no builder

O Portal AGT Schema 2 anuncia factura de exportação e descreve o objecto `currency` com `currencyCode`, `currencyAmount` e `exchangeRate`.

No código inspeccionado, `AgtDocumentoBuilder::construir()` rejeita todos os documentos cuja moeda não seja AOA, com mensagem de que facturas em divisa ainda não são suportadas.

**Conclusão:** o suporte de exportação/moeda estrangeira não está implementado no construtor AGT, apesar da regra estar anunciada no Schema 2. Antes de activar, é necessário conferir a fórmula cambial, o sentido da taxa, a moeda original e a contrapartida, a data/taxa de referência e os testes por tipo de operação. A moeda não pode ser inferida apenas pelo país do cliente.

## 28. SAF-T — confronto adicional com o código

Na branch inspeccionada:
- `SafTExportService` escreve `$m->hash` no elemento SAF-T `Hash`;
- escreve `$m->chave_versao` em `HashControl`;
- `Fatura` e `Recibo` guardam em `hash` o JWS fiscal usado pela integração;
- o exportador bloqueia FA por ausência de tipo no XSD adoptado;
- a secção Payments interrompe a exportação quando o período contém recibos;
- a pré-validação verifica assinatura e cadeia interna JWS, mas isso não converte o JWS no Hash SAF-T do XSD.

**Conclusão:** separar o campo de assinatura JWS do mecanismo SAF-T é uma correcção estrutural necessária. Até existir definição oficial do algoritmo e persistência próprios para SAF-T, manter a exportação bloqueada quando não se consegue produzir um XML semanticamente correcto. A validação XSD é necessária, mas não prova por si só conformidade fiscal de todos os dados.

## 29. Obrigações legais adicionais relevantes para a arquitectura

A leitura integral dos artigos 6.º, 8.º, 10.º, 17.º a 27.º e 37.º do DP 71/25 acrescenta requisitos que devem ser considerados no desenho:

- **Recibos:** o artigo 6.º exige recibo sempre que haja pagamento total ou parcial de bem/serviço facturado, com excepções para documentos que já agregam recibo; recibos devem indicar impostos retidos/repercutidos e impostos cativos, quando aplicável.
- **Elementos da factura:** o artigo 10.º exige identificação das partes, numeração sequencial/cronológica por tipo e ano, discriminação, preços, impostos ou motivo de não liquidação, data/hora/local da disponibilização/prestação e data de pagamento antecipado quando aplicável, idioma português, data de emissão e identificação do software/hash/certificação.
- **Contingência:** artigo 18.º, ciclo offline e submissão posterior, além da comunicação imediata.
- **Integridade e auditoria:** artigos 19.º e 22.º exigem autenticidade, integridade, legibilidade, detecção de alterações não autorizadas, preservação de evidências, cópias de segurança, documentação técnica e possibilidade de reconstituir operações.
- **Acesso da AGT:** artigo 23.º permite verificação com acesso directo controlado ou entrega de dados em suporte digital normalizado.
- **Estabelecimentos e séries:** artigo 24.º exige comunicar estabelecimentos, software utilizado em cada um e séries usadas/não usadas; alterações devem ser actualizadas antes da emissão.
- **Conservação:** artigos 26.º e 27.º exigem arquivo, cópias de segurança, integridade e recuperação legível.
- **Fases de obrigatoriedade:** artigo 37.º prevê fase inicial para Grandes Contribuintes e fornecedores do Estado e extensão posterior aos demais sujeitos; o Ministério das Finanças anunciou a entrada em vigor para Grandes Contribuintes em 1 de Janeiro de 2026 e extensão aos regimes Geral e Simplificado em 1 de Janeiro de 2027.

Fontes: [DP 71/25 — texto integral](https://files.lex.ao/presidente-da-republica/2025/decreto-presidencial-n-o-71-25-de-20-de-marco/download/decreto-presidencial-n-o-71-25-de-20-de-marco_presidente-da-republica_lex-ao.pdf), [Ministério das Finanças — calendário de facturação electrónica](https://www.minfin.gov.ao/sala-de-imprensa/noticias/noticia/facturacao-electronica-entra-em-vigor-a-partir-de-1-de-janeiro-de-2026).

## 30. Matriz de cobertura do código após a segunda ronda

| Capacidade | Estado observado na branch | Observação |
|---|---|---|
| Payload Schema 2 em registarFactura | Implementado | `schemaVersion=2.0`; endpoint de serviço continua em `/v1` |
| Envio em lote até 30 | Implementado | UUID, hash do payload e requestID persistidos |
| Polling obterEstado | Implementado | E95/E96/E97/E98 e resultCode tratados; intervalo de 60s é configuração local |
| Solicitar série | Implementado | Estabelecimento, tipo, ano e contingência |
| Listar séries | Implementado | Reconcilia apenas séries locais conhecidas |
| Estender série | Não demonstrado | Catálogo oficial contém serviço próprio |
| RC com lines | Bloqueado/incompleto | Código continua a bloquear RC e builder não constrói linhas de Recibo |
| RG paymentReceipt | Parcial e condicionado | Alocação por linha, sem homologação; NC/ND/abatimentos bloqueados |
| AR | Não demonstrado | Sem fluxo de emissão |
| FA | Parcial | Tipo no domínio/API; SAF-T não mapeado |
| Correcção de rejeitado | Parcial | Builder verifica origem como Fatura; confirmar âmbito para outros tipos |
| Anulação excepcional I/N | Não demonstrado | Builder não envia A/documentCancelReason |
| Serviço anularFactura | Não implementado no cliente observado | Catálogo oficial contém o serviço |
| Validação pelo adquirente | Não implementado no cliente observado | Sem validarDocumento |
| Consulta individual | Não implementado no cliente observado | Sem consultarFactura |
| Listagem de facturas | Não implementado no cliente observado | Sem listarFacturas |
| Exportação em divisa | Bloqueada | Builder rejeita moeda diferente de AOA |
| Série/fluxo contingência completo | Parcial | Criação de série C existe; ciclo legal integral não demonstrado |
| Comunicação bimestral | Não comprovada | Guarda actual usa idade de submissões pendentes/falhas REDE |
| SAF-T Hash/HashControl | Incompatibilidade conhecida | JWS exportado como Hash; mapeamento SAF-T por confirmar |
| SAF-T Payments | Bloqueado | Períodos com recibos não exportam |
| Inventário anual AGT | Não implementado no cliente observado | Catálogo contém comunicar/submeterInventario |
| Serviços estrangeiro | Não implementado no cliente observado | Catálogo contém comunicarServicosEstrangeiro |

## 31. Perguntas adicionais para resposta formal da AGT

1. Fornecer contrato Schema 2 completo de `anularFactura` e esclarecer a relação com `documentStatus=A` e `documentCancelReason=I/N`.
2. Confirmar o fluxo electrónico para o adquirente manifestar conhecimento de uma NC e a relação com `validarDocumento`.
3. Confirmar se RC em Schema 2 aceita `lines` em todos os cenários do Regime de Caixa e como deve ser construído o documento.
4. Fornecer contrato e regras de `estenderSerie`, incluindo estabelecimento, intervalo, contingência e limites.
5. Fornecer procedimento técnico de início de contingência, comunicação imediata e reconciliação dos documentos offline.
6. Confirmar quando `validationStatus=P` é devolvido, se pode surgir em `obterEstado` e como o produtor deve tratar a penalização.
7. Definir o intervalo mínimo de polling e a política recomendada após E97/E98.
8. Confirmar formato e comprimento real de cada uma das três assinaturas JWS.
9. Fornecer contrato de `consultarFactura` e `listarFacturas` para reconciliação completa.
10. Fornecer os contratos de inventário e serviços adquiridos no estrangeiro, incluindo validação e comprovativo.
11. Identificar serviço/payload e comprovativo da comunicação bimestral de actividade e vendas.
12. Confirmar como a AGT fiscaliza o acesso, exportação de cópias, documentação técnica, cópias de segurança e versões históricas.

## 32. Estado consolidado após esta ronda

- A decisão de projecto continua a ser **Schema 2 exclusivo**.
- O segmento `/v1` dos URLs não significa que se deva usar Schema 1.
- A estrutura de RC no Schema 2 está documentalmente definida; a implementação actual é que continua incompleta.
- A anulação por NC é a regra geral; a anulação directa I/N é uma excepção legal específica e não está implementada no código inspeccionado.
- A confirmação/rejeição pelo adquirente é um fluxo autónomo, com impacto no conhecimento de notas de crédito e no IVA dedutível.
- A integração AGT actual cobre apenas parte do catálogo de serviços.
- O mecanismo de 60 dias no código não comprova a comunicação bimestral prevista na lei.
- O ciclo de contingência e a exportação em divisa não estão completos.
- A separação JWS/SAF-T continua necessária; o mapeamento exacto SAF-T permanece por esclarecer.

**Estado desta segunda ronda:** documentação oficial e legislação cruzadas com leitura estática de ficheiros da branch. Não foram executados testes em HML, não foram feitas chamadas à AGT, não foi alterada a lógica fiscal, não foram removidos bloqueios, não foi criada PR e a branch `main` não foi modificada.


---

# Terceira ronda — confirmação directa das páginas operacionais Schema 2

**Data:** 14 de Dezembro de 2026  
**Âmbito:** revalidação de RC, validação pelo adquirente, consulta individual e catálogo de serviços, com consulta directa das páginas oficiais do Portal do Parceiro AGT.  
**Esta secção prevalece sobre qualquer descrição anterior deste documento que use campos ou regras da documentação Schema 1 para descrever Schema 2.**

## 33. RC — a diferença é entre Schema 1 e Schema 2, não uma ambiguidade interna do Schema 2

A página operacional actual **Registar Factura — Schema 2**, no caminho `/doc-agt/doc-agt/2/`, declara:
- `lines` obrigatório para os tipos normais, excepto AR e RG;
- `paymentReceipt` obrigatório apenas para AR e RG;
- RC é identificado como **Recibo de Caixa** e tem tratamento similar a factura/recibo, sendo utilizado apenas por contribuintes enquadrados no Regime de Caixa do IVA.

A página legada **Registar Factura — Schema 1**, no caminho `/doc-agt/faturacao-electronica/1/`, incluía RC entre as excepções a `lines` e entre os tipos que exigiam `paymentReceipt`. Também usava a designação “Recibo Emitido”.

**Conclusão corrigida:** a diferença observada entre RC com `paymentReceipt` e RC com `lines` é uma diferença entre a documentação legada Schema 1 e a página operacional Schema 2. Para a implementação escolhida pelo projecto (Schema 2 exclusivo), a estrutura documental publicada é `lines`, sem `paymentReceipt`. A restrição de RC ao Regime de Caixa do IVA está expressa na própria página Schema 2.

**Ainda por confirmar:** o mapeamento de linhas de RC para os dados de origem, o tratamento exacto dos impostos/totais em todos os casos do Regime de Caixa e a aceitação em HML. A definição estrutural do Schema 2 não é prova de homologação. Manter o bloqueio de emissão/comunicação AGT de RC até o payload estar implementado e validado em HML; não reutilizar o payload de RG.

Fontes oficiais:
- Schema 2: https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html
- Schema 1 (apenas para explicar a origem histórica da diferença): https://portaldoparceiro.minfin.gov.ao/doc-agt/faturacao-electronica/1/servicos/registar.html

## 34. Validação pelo adquirente — corrigir o mapa de campos

A página oficial **Validar Documento — Schema 2** não descreve `deductibleVATPercentage` nem `nonDeductibleAmount` como campos de entrada. O contrato operacional publicado descreve:
- `action`: `C` (confirmação) ou `R` (rejeição);
- `deductAllVAT`: obrigatório quando `action=C`, com valores `AD`, `ND` ou `LD`;
- `deductibleVATLines`: obrigatório quando `deductAllVAT=LD`;
- cada linha inclui `lineNo`, `deductLineVAT` (`S`/`N`) e `applyProRata` opcional;
- a resposta distingue `actionResultCode` (`C_OK`, `R_OK`, `C_NOK`, `R_NOK`) e `documentStatusCode` (`S_A`, `S_C`, `S_I`, `S_RG`, `S_RJ`, `S_V`).

A página também documenta E47 para a incompatibilidade entre `deductibleVATPercentage` e `nonDeductibleAmount`, mas esses nomes não aparecem no contrato de entrada Schema 2 apresentado na mesma página. Não os implementar com base nessa linha de erro isolada nem os confundir com os campos efectivos `deductAllVAT` e `deductibleVATLines`.

**Correção do inventário anterior:** a descrição da secção 19 que apresenta `deductibleVATPercentage` e `nonDeductibleAmount` como campos de entrada do serviço Schema 2 fica substituída por esta secção. O contrato Schema 2 deve ser modelado a partir da tabela de parâmetros de entrada e dos exemplos de payload, mantendo a anomalia da linha E47 registada como inconsistência documental a esclarecer.

**Implicação para o produto:** trata-se de um fluxo do contribuinte enquanto adquirente, com efeito sobre a confirmação/rejeição do documento e a dedutibilidade do IVA. Não é equivalente ao estado de validação fiscal do emissor. Antes de o implementar, definir o âmbito funcional de Compras/contas a pagar, o NIF adquirente autorizado, o registo auditável da decisão e a relação com a manifestação de conhecimento de notas de crédito.

Fonte oficial:
- https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_validar_fatura.html

## 35. Consulta individual — campos de reconciliação confirmados

A página oficial **Consultar Factura — Schema 2** confirma:
- pedido assinado com `taxRegistrationNumber` e `documentNo`;
- `validationStatus`: `V` (válida) ou `P` (válida com penalização por envio com mais de 24 horas sem contingência aprovada);
- `customerAcceptance`: `V` (confirmada), `N` (ainda não confirmada) ou `R` (rejeitada);
- `documents`: pode devolver mais de um resultado quando a factura foi anulada depois de emitida;
- `referenceList`: notas de crédito/débito válidas que corrigem a factura;
- `paymentList`: recibos válidos que incorporam a factura.

A documentação também apresenta E98/HTTP 429 para solicitações repetidas. O cliente actual não deve tratar a aceitação do pedido de submissão como validação fiscal nem confundir `customerAcceptance` com `validationStatus`.

**Lacuna de implementação confirmada:** o cliente observado tem envio para registo, consulta de estado do lote e operações de séries, mas não expõe ainda um método próprio para `consultarFactura`. A reconciliação individual por `validationStatus`, `customerAcceptance`, `referenceList` e `paymentList` continua por implementar. Antes disso, especificar assinatura, política de backoff para E98, persistência do histórico e idempotência da reconciliação.

Fonte oficial:
- https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_consultar.html

## 36. Catálogo oficial — serviços e limite da evidência disponível

A página oficial **Serviços Especificados — Schema 2** enumera doze operações POST:
`registarFactura`, `obterEstado`, `listarFacturas`, `consultarFactura`, `solicitarSerie`, `listarSeries`, `validarDocumento`, `anularFactura`, `estenderSerie`, `comunicarInventario`, `submeterInventario` e `comunicarServicosEstrangeiro`.

A mesma página exige registo de eventos, erros e alterações para auditoria.

**Limite importante:** a lista de serviços confirma a existência e a finalidade geral das operações; não substitui a leitura da página de contrato de cada serviço. Nesta ronda foram confirmados os contratos de `consultarFactura` e `validarDocumento`; não foi obtido nesta ronda o payload integral de `anularFactura`, `estenderSerie`, inventário ou serviços estrangeiros. Esses payloads permanecem fora de qualquer implementação presumida.

Fonte oficial:
- https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/especificados.html

## 37. Consequências imediatas para a auditoria do código

1. Manter RC bloqueado na AGT até existir um builder de linhas próprio para Schema 2, com semântica de Regime de Caixa validada; a questão estrutural já não deve ser descrita como “Schema 2 permite paymentReceipt para RC”.
2. Corrigir a matriz de requisitos de `validarDocumento`: usar `deductAllVAT` e `deductibleVATLines`; registar E47 como inconsistência entre tabela de entrada e tabela de erros.
3. Planear `consultarFactura` como capacidade de reconciliação distinta de `obterEstado`; manter separados estado de lote, validade fiscal e aceitação do adquirente.
4. Não iniciar payloads de `anularFactura`, `estenderSerie`, inventário ou serviços estrangeiros apenas com base no nome no catálogo.
5. Não remover bloqueios, alterar assinaturas ou activar serviços fiscais sem teste HML documentado e sem preservar as evidências históricas.

**Estado desta terceira ronda:** consulta das páginas oficiais Schema 2 confirmada através do Portal do Parceiro AGT; leitura estática do código GitHub; sem chamadas reais a HML, sem alterações de lógica fiscal e sem alterações à `main`.


---

# 38. Quarta ronda — revisão crítica da inconsistência em Validar Documento e confronto com o código

**Data:** 14 de Dezembro de 2026  
**Âmbito:** reabertura da conclusão sobre `validarDocumento`, conferência do contrato de registo RC e leitura directa dos serviços AGT na branch de consolidação.

## 38.1. Correcção obrigatória à conclusão da secção 34/37 — Validar Documento

A leitura da página oficial Schema 2 mostra uma inconsistência interna que não permite escolher um único contrato sem confirmação adicional:

- O exemplo de pedido de `validarDocumento` apresenta `deductibleVATPercentage` e `nonDeductibleAmount`.
- O exemplo de payload para assinatura também usa `deductibleVATPercentage` e `nonDeductibleAmount`.
- A tabela de parâmetros de entrada descreve `deductAllVAT` (AD/ND/LD) e `deductibleVATLines`, com `lineNo`, `deductLineVAT` e `applyProRata`.
- A tabela de erros inclui E47, que menciona expressamente a combinação de `deductibleVATPercentage` com `nonDeductibleAmount`.

Estas peças não são coerentes entre si. A existência de campos na tabela de parâmetros não prova, por si só, que os exemplos e a regra E47 tenham sido retirados/actualizados; inversamente, os exemplos não provam que a tabela mais recente seja obsoleta.

**Substituição da conclusão anterior:** não declarar `deductibleVATPercentage`/`nonDeductibleAmount` como campos legados, nem declarar `deductAllVAT`/`deductibleVATLines` como contrato definitivamente confirmado. Registar ambos os conjuntos como **contrato documental contraditório — bloqueado para implementação**. A pergunta à AGT deve pedir confirmação expressa de:
1. campos aceites no JSON de entrada actual Schema 2;
2. campos que entram exactamente no payload JWS assinado;
3. precedência e compatibilidade entre os dois conjuntos;
4. se a tabela `deductAllVAT`/`deductibleVATLines` substitui os campos dos exemplos ou se ambos coexistem;
5. regra E47 e exemplos válidos de confirmação integral, parcial e rejeição.

Até resposta escrita ou evidência controlada de HML, não construir DTO, assinatura ou endpoint de produção para este serviço.

Fonte oficial (página consultada em 14/12/2026):
- https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_validar_fatura.html

## 38.2. RC no Schema 2 — confirmação estrutural reforçada

A página oficial Schema 2 de `registarFactura` lista RC como “Recibo de Caixa” e afirma que tem tratamento similar a factura/recibo, sendo utilizado apenas por contribuintes enquadrados no Regime de Caixa do IVA. Na regra de `lines`, as únicas excepções enumeradas são AR e RG; na regra de `paymentReceipt`, os únicos tipos obrigatórios são AR e RG. RC não está em nenhuma das duas excepções.

**Conclusão estrutural:** para Schema 2, RC pertence ao grupo com `lines`; não deve herdar a estrutura `paymentReceipt` do RC descrito na página legada Schema 1. A semântica fiscal exacta das linhas e dos totais de RC continua a exigir confirmação operacional/HML.

Fonte oficial:
- https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html

## 38.3. Confronto directo com o código actual

Na branch `fase1/agt-f16-h16-consolidacao`, foram lidos directamente:

- `Modules/Faturacao/app/Services/AgtClient.php`
- `Modules/Faturacao/app/Services/AgtSubmissaoService.php`
- `Modules/Faturacao/app/Services/AgtDocumentoBuilder.php`
- `Modules/Faturacao/config/config.php`
- testes `AgtSubmissaoTest` e `BloqueioComunicacaoAgtTest`.

Constatações:
1. `AgtClient` expõe actualmente `solicitarSerie`, `listarSeries` e o método genérico de envio. A configuração de caminhos contém `solicitarSerie`, `listarSeries`, `registarFactura` e `obterEstado`; não há caminho nem método dedicado para `consultarFactura` ou `validarDocumento`.
2. `AgtSubmissaoService` implementa envio `registarFactura` e consulta diferida `obterEstado`. A consulta de estado de lote não equivale à consulta individual `consultarFactura`.
3. `AgtDocumentoBuilder` trata actualmente qualquer instância `Recibo` pelo ramo `paymentReceipt`, mas só permite o tipo fiscal RG; RC é interrompido com erro de configuração antes de qualquer pedido. Os restantes documentos seguem o ramo `lines`.
4. O comentário no builder ainda descreve RC como bloqueado por “divergência de schema”. Essa descrição está desactualizada: a página Schema 2 consultada indica `lines` para RC. O bloqueio continua prudente, mas a razão correcta é ausência de mapeamento fiscal/linhas RC e falta de validação HML, não ambiguidade estrutural entre RC e `paymentReceipt).
5. Os testes de submissão exercitam FT e RG; não demonstram payload RC Schema 2 nem os serviços `consultarFactura`/`validarDocumento`.

## 38.4. Plano de correcção seguro — ainda sem alterar lógica

- RC: separar o tipo fiscal antes do ramo genérico `Recibo`; só RG deve seguir o serializador `paymentReceipt`. RC deve permanecer bloqueado até existir builder de `lines` específico, cálculo fiscal validado para Regime de Caixa, testes de assinatura/payload e evidência HML.
- `consultarFactura`: tratar como operação separada de `obterEstado`; especificar request/JWS, resposta multi-documento após anulação, `validationStatus`, `customerAcceptance`, `referenceList`, `paymentList`, persistência e reconciliação idempotente antes de codificar.
- `validarDocumento`: não implementar até a AGT resolver por escrito a contradição dos campos. Guardar a página e exemplos usados como evidência datada.
- Não alterar assinaturas existentes, não substituir os bloqueios actuais e não fazer chamadas a HML/produção com credenciais ou dados reais nesta fase de auditoria.

**Estado da quarta ronda:** leitura estática do código e conferência documental; nenhuma alteração à lógica fiscal, nenhum pedido remoto à AGT, nenhuma alteração à `main`.


---

# 39. Quinta ronda — FA/NC/ND, referência de origem e assinatura Schema 2

**Data:** 14 de Dezembro de 2026  
**Âmbito:** confronto entre o contrato oficial Schema 2, o XSD SAF-T AO 1.01_01 e os serializadores de notas de crédito/débito.

## 39.1. Contrato Schema 2 para NC e ND — confirmado documentalmente

A página oficial Schema 2 de `registarFactura` estabelece:

- `NC` e `ND` são tipos de documento aceites.
- `lines` é obrigatório para todos os tipos, excepto `AR` e `RG`.
- `paymentReceipt` é obrigatório para `AR` e `RG`, e não deve ser preenchido nos restantes tipos.
- `referenceInfo` é obrigatório nas linhas de uma `NC`, para identificar a factura base a que a devolução respeita.
- `referenceInfo.reference` tem comprimento máximo de 60; `reason` é opcional e tem máximo de 60.
- Só um dos campos `debitAmount` e `creditAmount` pode estar preenchido por linha.

Fonte oficial consultada:
- https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html

## 39.2. Confronto com AgtDocumentoBuilder

O código actual já:
1. exige fatura de origem para NC;
2. cria `referenceInfo` por linha quando existe documento de origem;
3. usa `debitAmount` para NC e `creditAmount` para os restantes documentos;
4. encaminha NC/ND pelo ramo `lines`.

**Risco concreto a corrigir:** o motivo da referência é actualmente construído com `mb_substr(motivo, 0, 60)`. Isto pode truncar silenciosamente o texto fiscal fornecido no documento. A regra do Schema 2 limita o campo a 60 caracteres, mas não autoriza o software a alterar silenciosamente o motivo. Correcção segura: validar antes da emissão/submissão e bloquear com mensagem clara quando exceder o limite; nunca truncar.

A referência da fatura deve também ser validada quanto ao limite de 60 antes de construir o payload, mesmo que a numeração interna já tenha validações próprias.

## 39.3. SAF-T AO 1.01_01 — estrutura de NC/ND

A leitura directa do XSD local confirma:
- `InvoiceType` enumera `NC` e `ND`;
- cada linha admite uma escolha entre `DebitAmount` e `CreditAmount`;
- `References` é permitido dentro de cada linha;
- o exportador actual mapeia NC para `DebitAmount`, ND para `CreditAmount` e coloca a referência da factura original nas linhas da nota.

Esta correspondência estrutural é coerente com o XSD consultado. Não prova, isoladamente, aceitação do ficheiro pela AGT nem resolve o bloqueio de `Hash`/JWS.

## 39.4. Dependência de dados da fatura de origem no SAF-T

O exportador resolve `fatura_id` e consulta a factura original na base de dados para obter o número que coloca em `References/Reference`. O snapshot fiscal da nota conserva dados do adquirente e das linhas originais, mas a referência textual do documento de origem não está demonstrada como valor congelado próprio da nota.

Risco: a reprodutibilidade histórica do SAF-T fica dependente de a factura original continuar acessível e inalterada no armazenamento. Antes de qualquer alteração, verificar restrições de eliminação/imutabilidade e os documentos históricos. A solução preferível é guardar no snapshot da NC a identidade fiscal da origem (tipo, número e data), sem reconstruir a referência a partir do cadastro corrente.

## 39.5. Motivos de isenção herdados pela NC

Na captura do snapshot, o código da isenção da linha é resolvido através do catálogo de motivos actualmente configurado. Para NC, os dados do produto e do adquirente são recuperados do snapshot da factura original, mas a descrição/mencão do motivo de isenção deve ser confrontada com o snapshot histórico original, e não presumida a partir do catálogo actual.

Classificação: **risco de integridade histórica a investigar**, não declarar ainda como defeito confirmado sem verificar a imutabilidade do catálogo e os testes de regressão. A NC deve reproduzir a classificação e o fundamento fiscal da linha original, mesmo que a configuração da empresa tenha mudado entretanto.

## 39.6. Comprimento da assinatura Schema 2 — contradição documental

A página Schema 2 descreve `jwsDocumentSignature` com comprimento mínimo e máximo de 256 caracteres, mas também diz que o tamanho final varia consoante a chave RSA (2048, 3072 ou 4096 bits). O código local constrói um JWS compacto com três segmentos (`header.payload.signature`), não apenas a assinatura Base64URL isolada.

A descrição publicada não permite concluir, sem risco, se a API espera o JWS compacto completo ou apenas a assinatura codificada, nem como conciliar o comprimento fixo de 256 com a variação descrita. Manter a questão no pedido à AGT e não alterar o formato de assinatura sem resposta escrita ou teste HML controlado.

Fonte oficial:
- https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html

## 39.7. Plano de testes e correcções

1. Adicionar teste unitário para rejeitar `reference` acima de 60 caracteres e `reason` acima de 60 sem truncamento.
2. Adicionar teste de payload Schema 2 de NC parcial e total: todas as linhas devem ter `referenceInfo`, apenas `debitAmount`, e totais reconciliados com a assinatura.
3. Adicionar teste de ND com `creditAmount` e sem `referenceInfo` quando não existe factura de origem; quando existe origem, validar a referência opcional.
4. Adicionar teste SAF-T integral para NC e ND, validando XSD, referência de origem, sinal das linhas e totais.
5. Congelar no snapshot da NC a referência fiscal da factura original e o fundamento histórico de isenção, depois de confirmar compatibilidade com documentos já emitidos.
6. Manter bloqueada a exportação SAF-T de documentos cujo JWS não caiba no campo `Hash`; não truncar nem substituir por hash inventado.

**Estado da quinta ronda:** leitura estática e comparação documental; nenhuma lógica fiscal alterada, nenhuma chamada HML/produção efectuada.


---

# 40. Sexta ronda — reconciliação entre NC/ND, recibos e SAF-T

**Data:** 14 de Dezembro de 2026  
**Âmbito:** leitura dos serviços de saldo, emissão de NC/ND, alocação fiscal de RG, snapshots e exportador SAF-T.

## 40.1. Regras de saldo implementadas — coerência interna

A leitura de `ReciboService::resumoDaFatura` confirma a fórmula em cêntimos:

`saldo = total_original + notas_de_debito - recibos - notas_de_credito - abatimentos`.

O serviço calcula separadamente valores recebidos, creditados, debitados e abatidos. Para FA, o serviço de notas impede que créditos e abatimentos acumulados ultrapassem o valor do adiantamento. A emissão de NC também é limitada pelo total bruto, base líquida por linha e base líquida por taxa de IVA.

**Conclusão:** a regra interna de saldo está coerente com a intenção de impedir saldo negativo por dupla regularização. Ainda falta uma matriz de testes que atravesse, na mesma factura, ND + vários RG + NC parcial + abatimento, com reconciliação de cada cêntimo e de cada taxa. Não inferir aceitação AGT apenas desta coerência interna.

## 40.2. RG após documentos rectificativos — bloqueio correcto, cobertura limitada

`ReciboService::construirAlocacoesFiscais` interrompe a emissão AGT de RG quando encontra qualquer NC/ND emitida ou abatimento associado. Também bloqueia novos RG se os recibos anteriores não tiverem alocação fiscal completa por linha, se a classificação fiscal histórica divergir, ou se os saldos de base/IVA/bruto forem excedidos.

O bloqueio é prudente. Evita construir `sourceDocuments` com valores que não representem correctamente a cadeia de documentos. Não remover até existir regra AGT e homologação para imputar pagamentos a linhas após NC, ND e abatimentos.

A distribuição proporcional de base e imposto em RG parciais é uma regra interna do produto. A aceitação para facturas com várias taxas, arredondamentos e vários recibos continua dependente de HML. A própria documentação de homologação já mantém estes cenários bloqueados.

## 40.3. NC/ND — sinal no payload e limites

O builder Schema 2 usa `debitAmount` nas linhas de NC e `creditAmount` nas restantes notas/documentos. A regra publicada E16/E17 descreve precisamente a relação entre as somas de débito e crédito para NC e documentos diferentes de NC. A escolha de sinal é, portanto, **documentalmente coerente**.

O builder inclui `referenceInfo` em cada linha quando existe factura de origem. Para NC, a ausência de origem bloqueia a submissão, em linha com E13. Para ND, a referência é incluída quando existe associação, mas não é exigida pelo código quando não há origem.

**Defeito técnico confirmado:** `reason` é criado com `mb_substr(..., 0, 60)`. Isto altera silenciosamente o motivo introduzido. O limite Schema 2 deve ser tratado como validação, não como autorização para truncar. A referência também deve ser validada antes da construção do payload. Correcção prevista: validar comprimento 1–60 para `reference`, máximo 60 para `reason`, e rejeitar a emissão/submissão com mensagem explícita; nunca cortar.

## 40.4. Snapshot da NC — origem guardada, mas ainda existe reconsulta ao vivo

O snapshot fiscal da nota guarda `documento_origem` com o snapshot da factura original. Porém, `SafTExportService` volta a consultar a tabela `faturas` através de `fatura_id` para obter `numero_documento` e construir `References/Reference`.

Isto cria duas fontes para o mesmo dado fiscal: snapshot histórico e registo relacional actual. Não foi demonstrado que a referência seja alterada hoje, porque a factura emitida tem protecções de imutabilidade; contudo, a exportação não está inteiramente autónoma do estado relacional. A correcção preferida é ler a referência congelada em `snapshot_fiscal.documento_origem`, validar a sua presença e só recorrer a uma rotina de reconciliação explícita para snapshots legados — nunca usar silenciosamente um valor actual diferente.

## 40.5. Motivo de isenção histórico — risco confirmado no caminho de captura

Na captura do snapshot da NC, o código procura o motivo de isenção no catálogo actual (`config('faturacao.motivos_isencao')`) usando o código da linha. O snapshot da factura original já contém a descrição, tipo e menção do motivo na secção `documento_origem.linhas[].motivo_isencao`, mas essa informação não é a fonte usada para preencher o motivo da linha da NC.

Se o catálogo for alterado entre a emissão da factura e a emissão da NC, o snapshot da NC pode guardar uma menção/descrição diferente da origem. Isto é um risco de integridade histórica demonstrável pelo caminho do código. A correcção deve herdar, para NC, o bloco de motivo de isenção do snapshot original correspondente à `fatura_linha_id`; se o snapshot legado não tiver esses dados, bloquear e pedir reconciliação explícita, em vez de consultar o catálogo corrente.

## 40.6. SAF-T Payments — bloqueio global deliberado

`SafTExportService::pagamentos` interrompe a exportação do período quando existe pelo menos um recibo emitido/anulado, porque o mapeamento completo de Payments ainda não está fechado. Portanto, a exportação actual não produz um SAF-T parcial que omita silenciosamente os recibos. Este bloqueio deve manter-se até serem implementados e validados `Payments`, `DocumentStatus`, origem, imposto e totais, incluindo anulações.

## 40.7. Cobertura de testes encontrada e lacunas

Existem testes para:
- limite de crédito por linha/taxa e associação das linhas NC à factura original;
- crédito parcial de FA, crédito sobre parte não abatida e bloqueio sobre parte já abatida;
- idempotência/concor­rência na emissão de recibos;
- bloqueio SAF-T quando há recibos e validação de alocações fiscais por linha;
- snapshots de adquirente/produto e documentos de origem.

Não foi encontrada, nesta ronda, prova de teste que cubra em conjunto:
1. NC/ND Schema 2 com validação de comprimentos e sem truncamento de `referenceInfo`;
2. NC após alteração do catálogo de isenções, preservando exactamente o motivo histórico;
3. SAF-T NC/ND completo validado pelo XSD, com `References` retiradas apenas do snapshot;
4. sequência combinada ND + vários RG + NC parcial + abatimento, reconciliando saldo e impostos;
5. RG parcial de factura com múltiplas taxas e vários recibos, com resultado aprovado pela AGT HML.

## 40.8. Plano de correcção técnica proposto

1. Substituir truncamento de `referenceInfo` por validação de comprimento e bloqueio.
2. Na captura de NC, herdar a classificação de isenção do snapshot original por `fatura_linha_id`.
3. No SAF-T, ler a referência de origem do snapshot da NC; criar tratamento explícito e auditável para documentos antigos sem essa informação.
4. Criar testes de regressão NC/ND Schema 2, XSD e cenários combinados de saldo.
5. Não abrir RG depois de NC/ND/abatimento enquanto a alocação por linha não estiver homologada.
6. Não desbloquear SAF-T Payments enquanto a exportação completa de recibos e estados não estiver implementada.

**Estado da sexta ronda:** auditoria estática concluída nesta área; nenhuma alteração de lógica fiscal, nenhuma submissão HML/produção, nenhuma alteração à `main`.


# 41. Sétima ronda — reconstrução fiscal das linhas de NC a partir da origem

**Data:** 14 de Dezembro de 2026  
**Âmbito:** reconstrução das linhas NC, ligação `fatura_linha_id`, snapshots da factura original, catálogo de isenções e dados usados pelo SAF-T.

## 41.1. O que é efectivamente herdado da factura original

A leitura conjunta de `NotaCreditoDebitoService::reconstruirLinhasCreditoDaOrigem` e `SnapshotFiscalDocumento::capturar` confirma que cada linha de NC é ligada a uma linha original por `fatura_linha_id`. O serviço rejeita IDs nulos, repetidos ou que não pertençam à factura indicada. A reconstrução copia da linha original:
- produto e descrição;
- taxa de IVA e tipo de operação;
- data do facto tributário;
- motivo de isenção;
- preço original, salvo ajuste por valor.

Para ajuste por quantidade, a quantidade indicada é combinada com o preço unitário original. Para ajuste por valor, a linha usa quantidade 1 e o valor indicado como preço. A linha de NC conserva a referência à linha original, permitindo ao snapshot localizar a linha correspondente.

**Conclusão:** não há evidência de que a taxa de IVA seja recalculada a partir da tabela de taxas actual no caminho normal de criação da NC. O valor é copiado da linha original persistida. Isto é diferente da classificação/descrição do motivo de isenção, que tem a falha descrita abaixo.

## 41.2. Dados do produto: origem histórica com bloqueio quando incompletos

Na captura da NC, o produto é obtido do snapshot original através do ID da linha original. O código não procura o cadastro actual do produto para preencher o snapshot da NC. Se o snapshot do produto original estiver ausente, é criado um fallback sem código/unidade histórica suficiente; o identificador SAF-T fica nulo e o exportador bloqueia quando exige ProductCode, descrição ou unidade.

Este comportamento é preferível a substituir silenciosamente os dados históricos pelo cadastro actual. A lacuna é a ausência de uma via explícita de reconciliação para snapshots antigos sem dados completos; não se deve preencher automaticamente com o produto actual.

## 41.3. Motivo de isenção: defeito confirmado no mapeamento histórico

Embora a reconstrução da linha copie `motivo_isencao` da factura original, a captura do snapshot da NC volta a resolver o código usando `config('faturacao.motivos_isencao')` no momento da emissão da nota. A linha de origem do snapshot já contém `motivo_isencao.codigo`, `tipo`, `mencao` e `descricao`, mas a captura não reutiliza esse bloco histórico.

Consequência: se o catálogo mudar entre a emissão da factura e a emissão da NC, o snapshot da NC pode guardar metadados vazios ou diferentes dos que foram congelados na factura original. O exportador SAF-T também classifica o imposto a partir da configuração fiscal guardada no snapshot da própria NC, pelo que a simples cópia do código não garante a preservação da classificação histórica.

**Correcção proposta:** para NC, localizar a linha original por `fatura_linha_id` e copiar integralmente o bloco histórico `motivo_isencao` do snapshot da factura. A configuração fiscal usada para serializar a classificação histórica deve ser reconciliada com o snapshot original. Se os dados necessários não existirem em documentos legados, bloquear a exportação e exigir reconciliação documentada. Não consultar o catálogo actual como substituto silencioso.

## 41.4. Produto e imposto não devem ser tratados da mesma forma

O produto é recuperado do snapshot histórico original; taxa e valores são copiados/recalculados a partir da linha persistida original conforme o tipo de ajuste; mas o motivo de isenção e os seus metadados são reconsultados no catálogo corrente. Portanto, a afirmação genérica de que “a NC herda toda a classificação fiscal histórica” seria incorrecta.

Manter separados nos testes:
1. identidade e descrição histórica do produto;
2. taxa, base, IVA e total da linha de NC;
3. código, tipo, menção e descrição do motivo de isenção;
4. configuração fiscal histórica necessária para converter a classificação para SAF-T.

## 41.5. Referência original no SAF-T continua dependente da tabela viva

O snapshot da NC inclui o snapshot completo da factura original em `documento_origem`. Apesar disso, o exportador SAF-T volta a consultar a tabela `faturas` para obter o número da factura e compor `References/Reference`. A referência não está, portanto, a ser lida exclusivamente do snapshot, contrariando o objectivo de serialização histórica autónoma indicado no comentário do próprio exportador.

**Correcção proposta:** obter tipo, número e data da origem a partir de `documento_origem` e validar a integridade desses campos. Para snapshots legados incompletos, produzir erro explícito e fluxo de reconciliação; não usar um número actual sem o registar como reconciliação.

## 41.6. Casos de regressão obrigatórios

1. Emitir factura com linha isenta, alterar o catálogo (incluindo menção/descrição) e emitir NC parcial: o snapshot NC deve preservar exactamente o bloco de isenção original.
2. Alterar ou eliminar o produto do catálogo depois da factura: a NC e o SAF-T devem usar a identidade histórica do produto congelada na factura.
3. Criar NC por quantidade e por valor: conferir taxa, base, IVA, total, descrição e data do facto tributário contra a linha original e o ajuste.
4. Emitir duas NC parciais sucessivas para a mesma linha original: verificar limites acumulados e ausência de duplicação de crédito.
5. Alterar o cadastro relacional da factura original em ambiente de teste controlado: o SAF-T da NC deve continuar a usar a referência congelada; se o snapshot não tiver referência válida, deve bloquear.
6. Exportar NC com snapshot original legado incompleto: deve bloquear com diagnóstico específico, sem recorrer silenciosamente a catálogos actuais.

## 41.7. Estado e impacto

**Defeitos/riscos confirmados nesta ronda:** metadados de isenção da NC dependem do catálogo actual; a referência SAF-T da factura original é novamente obtida da tabela relacional em vez de ser lida do snapshot.

**Comportamentos confirmados como protectores:** validação de pertença e unicidade de `fatura_linha_id`; herança da taxa e da data do facto tributário da linha original; falha fechada quando os dados históricos do produto não permitem construir os campos SAF-T obrigatórios.

Nenhuma lógica fiscal foi alterada nesta ronda. Nenhuma submissão HML/produção foi efectuada. `main` permanece intocada.


## 41.8. Créditos parciais sucessivos — protecções encontradas

A leitura adicional de `garantirLimiteDeCredito`, `garantirLimitePorLinha` e `garantirLimitePorTaxa` confirma que o serviço não se limita a validar cada NC isoladamente:
- bloqueia a factura original com `lockForUpdate`, serializando emissões concorrentes de NC sobre a mesma factura;
- soma as NC anteriores emitidas e a nota actual;
- impede que a base líquida creditada por linha exceda a base da linha original;
- impede que a quantidade acumulada em ajustes por quantidade exceda a quantidade original;
- impede que a base líquida creditada por taxa exceda a base facturada nessa taxa;
- bloqueia novos créditos quando existem notas antigas sem associação segura a `fatura_linha_id`.

Existe uma tolerância de até um cêntimo por linha na comparação global bruta para acomodar arredondamento do IVA por excesso; a base líquida por linha e por taxa continua limitada. Esta tolerância deve continuar coberta por testes para impedir que seja usada como margem comercial de crédito.

**Conclusão:** a protecção contra créditos parciais sucessivos e concorrentes está implementada no serviço. A lacuna é sobretudo de cobertura integrada e regressão, não ausência da regra no código. Os testes devem cobrir NC concorrentes, NC sucessivas por quantidade, ajustes por valor, várias taxas e arredondamento no limite.


# 42. Oitava ronda — arredondamento e reconciliação de RG parciais

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `Dinheiro::multiplicarDividirPorExcesso`, `Dinheiro::distribuirProporcionalmente`, `ReciboService::construirAlocacoesFiscais` e testes de Payments.

## 42.1. Aritmética usada pelo algoritmo

A implementação trabalha em cêntimos inteiros. `multiplicarDividirPorExcesso` calcula o tecto da proporção sem construir produtos que possam causar overflow. `distribuirProporcionalmente` preserva a soma exacta e atribui os cêntimos residuais pelas maiores fracções, com desempate estável pela ordem original das linhas.

Na alocação de RG:
1. valida que os totais líquidos, IVA e brutos das linhas coincidem exactamente com os totais assinados da factura;
2. calcula o IVA do recibo por excesso a partir da proporção IVA total / bruto total da factura;
3. distribui base líquida e IVA separadamente pelos saldos remanescentes de cada linha;
4. conserva a classificação fiscal original de cada linha;
5. bloqueia se qualquer linha ultrapassar o saldo líquido, IVA ou bruto, ou se a soma final não coincidir exactamente com o recibo.

A separação entre base e imposto é matematicamente coerente em valores exactos: a base é distribuída segundo os pesos líquidos e o IVA segundo os pesos de imposto. Isso permite manter taxas e classes diferentes sem misturá-las. A coerência matemática não substitui, contudo, a regra AGT para a alocação de pagamentos parciais.

## 42.2. Arredondamento por excesso por recibo — risco de acumulação

Cada RG é um documento independente e o IVA do documento é arredondado por excesso ao cêntimo. Consequentemente, a soma do IVA de vários RG pequenos pode, em certos padrões de divisão, ser superior ao IVA calculado uma única vez sobre o total acumulado. O código detecta o excesso contra o IVA ainda disponível e bloqueia a emissão quando a alocação não cabe nos saldos restantes.

Este bloqueio evita ultrapassar o imposto da factura, mas pode deixar um saldo bruto residual que já não consegue ser recebido através do mesmo algoritmo, caso o IVA mínimo por excesso do último RG seja superior ao IVA remanescente. Não declarar isto como defeito confirmado sem executar uma matriz de casos e obter a regra AGT para pagamentos parciais.

## 42.3. Cobertura de testes existente e lacuna exacta

Os testes existentes cobrem:
- alocação de RG com uma linha tributada;
- preservação da classificação histórica de uma linha isenta;
- um recibo RG numa factura com classes fiscais diferentes por linha;
- detecção de adulteração de classificação, divergência de snapshot e excesso acumulado numa linha;
- reconciliação da soma de base + IVA + bruto de um recibo individual.

Não foi encontrada cobertura integrada que emita uma sequência de muitos RG pequenos até liquidar totalmente uma factura com:
- duas ou mais taxas de IVA;
- linhas isentas e tributadas;
- valores que gerem fracções de cêntimo;
- arredondamento por excesso em cada recibo;
- validação de que o último RG liquida exactamente os saldos de base, IVA e bruto, sem ficar bloqueado nem ultrapassar o imposto original.

Também não foi encontrada evidência HML que aprove esta estratégia de distribuição por linha para várias taxas e vários RG parciais.

## 42.4. Plano de verificação antes de alterar o algoritmo

1. Criar testes determinísticos com factura de uma taxa, várias taxas e mistura de linhas isentas/tributadas.
2. Em cada cenário, dividir o recebimento em 2, 3, 7, 10 e muitos RG de valores pequenos, variando a ordem e os montantes.
3. Registar para cada RG o bruto, base e IVA calculados; somar por documento e por linha.
4. Confirmar que nenhum RG excede saldos e que a liquidação integral termina com todos os saldos em zero.
5. Incluir cenários em que o arredondamento por excesso produz cêntimos residuais; não compensar silenciosamente IVA entre linhas nem alterar o valor assinado do recibo.
6. Submeter os casos representativos a HML e pedir à AGT confirmação da regra de alocação e arredondamento para RG parciais.

## 42.5. Estado

**Confirmado:** aritmética inteira, distribuição de restos estável, verificação de saldos por linha e bloqueio quando o IVA acumulado excede o saldo fiscal.

**Por comprovar:** se a estratégia de IVA por excesso em cada RG parcial permite liquidar todos os padrões de pagamento admitidos pela AGT, especialmente com várias taxas e muitos recibos.

Nenhuma lógica fiscal foi alterada. Nenhuma submissão HML/produção foi efectuada. `main` permanece intocada.


# 43. Nona ronda — interação entre abatimentos FA→FT e notas de crédito da FT

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `AbatimentoAdiantamentoService`, `NotaCreditoDebitoService::garantirLimiteDeCredito`, `ReciboService::resumoDaFatura` e testes de adiantamentos.

## 43.1. Defeito confirmado: a NC da FT não desconta abatimentos anteriores

O serviço de abatimentos valida que o montante não ultrapassa o saldo actual da FT e grava o movimento interno em `adiantamento_abatimentos`. O saldo da FT passa a ser calculado como:

`total da FT + notas de débito - recibos - notas de crédito - abatimentos`.

Porém, `NotaCreditoDebitoService::garantirLimiteDeCredito` limita as NC emitidas sobre uma factura ao total original da factura (com a tolerância de arredondamento documentada no próprio método), e depois valida a base por linha e por taxa. A função `garantirCreditoCompativelComAbatimentos` só aplica a regra especial quando a factura de origem é do tipo FA. Não existe verificação equivalente para uma FT que já tenha abatimentos FA→FT.

**Exemplo aritmético:** FT de 1.000.000 Kz, abatimento anterior de 500.000 Kz e NC posterior de 600.000 Kz. O limite de crédito actual compara 600.000 Kz com o total original de 1.000.000 Kz e pode aceitar a NC. O resumo da FT passa a apresentar saldo de -100.000 Kz, porque subtrai os dois movimentos.

Isto é uma inconsistência interna demonstrável pelo código. Não é uma afirmação de rejeição ou interpretação fiscal da AGT.

## 43.2. Cobertura de testes encontrada

`AdiantamentoNotaCreditoTest` cobre:
- crédito parcial na FA depois de parte do adiantamento ter sido abatida;
- bloqueio de NC na FA que invada a parte já abatida;
- bloqueio da anulação total da FA depois de abatimentos;
- disponibilidade remanescente do adiantamento.

Não foi encontrado teste que emita uma NC sobre a FT depois de esta receber um abatimento e confirme que o saldo não fica negativo. O teste actual de crédito que invade a parte abatida refere-se à própria FA, não à FT de destino.

## 43.3. Correcção proposta

Ao emitir uma NC sobre uma FT, sob o mesmo `lockForUpdate` já usado para serializar NC e abatimentos:
1. somar os abatimentos associados à FT;
2. somar as NC anteriores emitidas sobre a FT e a NC actual;
3. impedir que o crédito acumulado, somado aos abatimentos, ultrapasse o total bruto da FT, respeitando apenas a tolerância de arredondamento que seja tecnicamente justificada e testada;
4. manter as validações existentes por linha e por taxa;
5. garantir que o saldo final nunca fica negativo por combinação de abatimentos e NC.

A regra tem de considerar também os recibos emitidos: estes já reduzem o saldo disponível para novos abatimentos, mas a política de crédito posterior a recibos precisa de ser explicitamente definida e coberta, para evitar duplicação de regularizações. Não assumir que o abatimento pode ser convertido em NC ou vice-versa sem regra jurídica/AGT.

## 43.4. Testes de regressão obrigatórios

1. Emitir FT, abater parte do valor com FA e tentar emitir NC cujo valor isolado cabe no total original, mas que, somado ao abatimento, ultrapassa o total: deve bloquear.
2. Repetir com NC inferior ao saldo ainda não abatido: deve aceitar, se a política de crédito posterior ao abatimento for confirmada.
3. Verificar que o saldo da FT nunca fica negativo depois de qualquer sequência permitida de abatimentos, recibos e NC.
4. Testar duas operações concorrentes (abatimento e NC) sobre a mesma FT, confirmando que o lock da FT serializa a decisão e não permite ultrapassar o limite.
5. Cobrir a tolerância de cêntimos do método actual e demonstrar que não permite saldo negativo.
6. Confirmar o comportamento quando já existem recibos na FT antes do abatimento e quando são emitidos recibos depois.

## 43.5. Duas flags de salvaguarda — funções distintas, não equivalentes

A investigação confirmou duas configurações separadas:
- `faturacao.agt.abatimentos_homologados` (`FATURACAO_AGT_ABATIMENTOS_HOMOLOGADOS`): permite ao serviço criar abatimentos quando a comunicação AGT está activa;
- `faturacao.abatimentos_adiantamento_confirmados` (`FATURACAO_ABATIMENTOS_ADIANTAMENTO_CONFIRMADOS`): permite à pré-validação SAF-T não bloquear em produção por causa de abatimentos.

As flags protegem superfícies diferentes e não devem ser tratadas como sinónimos. Ambas têm valor por omissão falso. O risco é operacional: configuração parcial pode permitir a criação de abatimentos enquanto a exportação permanece bloqueada, ou retirar o bloqueio da pré-validação sem que a representação fiscal esteja de facto implementada. O ponto H3 continua aberto; nenhuma das flags deve ser activada sem evidência AGT e implementação completa. Os bloqueios independentes de FA e Payments continuam activos.

## 43.6. Estado

**Defeito confirmado:** NC posterior sobre FT não desconta abatimentos anteriores no limite global do crédito; pode produzir saldo interno negativo.

**Protecções existentes:** o serviço de abatimento bloqueia valor acima do saldo da FT no momento da operação; o lock da FT é usado pelo abatimento e pela emissão de NC; a validação das NC continua a limitar base por linha e taxa; as duas flags de salvaguarda têm valores por omissão falsos.

Nenhuma lógica fiscal foi alterada nesta ronda. Nenhuma submissão HML/produção foi efectuada. `main` permanece intocada.

# 44. Reavaliação do ciclo NC sobre FT depois de abatimento FA→FT

## 44.1. Verificação adicional do código

Foi relido o percurso completo de emissão da NC, abatimento, recibo e conta corrente:

- `NotaCreditoDebitoService::emitir()` bloqueia a nota e, para NC, bloqueia a FT de origem antes de recalcular e validar o crédito.
- `garantirLimiteDeCredito()` soma as NC anteriores e a actual, e aplica limites globais, por taxa e por linha.
- `garantirCreditoCompativelComAbatimentos()` só aplica a regra especial quando a origem é FA. Para FT, os abatimentos FA→FT não entram no limite da NC.
- `AbatimentoAdiantamentoService::abater()` bloqueia FA e FT por ordem de ID e valida o saldo da FT no momento do abatimento.
- `ReciboService::saldoDisponivelDaFatura()` impede recibos novos acima do saldo positivo disponível, já descontados NC, ND e abatimentos.
- `ReciboService::resumoDaFatura()` calcula o saldo assinado sem aplicar `max(0)`, pelo que pode apresentar valor negativo.
- `ContaCorrenteClienteService` regista o abatimento como crédito na conta corrente da FT, sem o tratar como novo recebimento de dinheiro. Uma NC posterior também aparece como crédito separado.

## 44.2. Precisão da conclusão anterior

O exemplo da secção 43 demonstra que a combinação de abatimento e NC pode produzir saldo negativo na FT. Porém, **saldo negativo não prova, isoladamente, erro fiscal ou saldo inválido**: pode representar valor a favor do cliente após uma rectificação emitida depois de já existir pagamento/regularização.

A lacuna comprovada é mais específica: o sistema não possui um fluxo autónomo que associe esse excedente a uma decisão financeira concluída — por exemplo, devolução, crédito transportado ou outra regularização permitida. Não foi encontrado fluxo de reembolso associado à NC, e o resumo negativo não prova que o dinheiro foi devolvido.

Também não se pode concluir, apenas pelo código, que todo o abatimento deva ser subtraído do limite fiscal da NC sobre FT. O abatimento é registado como utilização de crédito proveniente da FA; a regra fiscal para uma NC posterior e o destino do eventual excedente precisam de fundamento normativo/AGT. Não converter automaticamente o abatimento em NC, não anular recibos emitidos e não bloquear genericamente NC só porque houve pagamento.

## 44.3. Sequências e riscos que ficam por fechar

1. **FA recebida → FT emitida → abatimento → NC na FT:** o saldo da FT pode ficar negativo; não existe fluxo de devolução/transportação do excedente ligado à NC.
2. **FA recebida → FT emitida → abatimento parcial → recibos adicionais:** os recibos novos são limitados pelo saldo calculado, mas a sequência combinada com uma NC posterior não tem um contrato explícito de regularização do excedente.
3. **FT parcialmente ou totalmente recebida → NC:** a NC é permitida até aos limites fiscais do documento original; o saldo negativo pode representar crédito do cliente, mas não há movimento de devolução associado.
4. **ND após recibos/abatimentos:** o saldo aumenta pelo valor da ND, sem reescrever recibos anteriores; falta teste integrado da sequência e da conta corrente.
5. **Concorrência NC/abatimento:** ambos os percursos bloqueiam a FT, o que tende a serializar a decisão sobre o mesmo documento. Ainda falta teste concorrente real que demonstre o comportamento sob MySQL, incluindo a ordem de locks quando existem duas faturas FA/FT.

## 44.4. Decisão de auditoria

- Reclassificar a afirmação “saldo negativo é defeito” como **conclusão não demonstrada**.
- Manter como risco funcional confirmado a ausência de um fluxo explícito de tratamento do crédito/excedente após NC sobre FT liquidada total ou parcialmente por recibos/abatimentos.
- Não introduzir, nesta fase, limite novo de NC baseado em abatimentos, nem impor saldo nunca negativo, sem esclarecer a semântica fiscal e financeira.
- Preservar os bloqueios actuais de SAF-T Payments e de abatimentos enquanto a representação fiscal e a homologação não estiverem confirmadas.
- Antes de qualquer correcção de lógica, obter decisão documentada sobre: se o excedente fica como crédito do cliente ou deve ser devolvido; documento/movimento permitido; vínculo com NC, FA, FT e recibos; devoluções parciais; data, meio e evidência; idempotência; tratamento na conta corrente e SAF-T.
- Acrescentar testes integrados de sequências NC/ND/recibos/abatimentos e teste concorrente MySQL, sem alterar documentos assinados.

**Estado:** auditoria de código concluída para esta sequência; regra fiscal/operacional do excedente continua por esclarecer. Nenhuma lógica foi alterada, nenhuma chamada HML/produção foi efectuada e `main` permanece intocada.

# 45. Revalidação cruzada — Faturação e Estúdio de Música

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `ProjetoMusical`, `FaturacaoEstudioService`, `FaturacaoGateway` e testes de integração.

## 45.1. Estado real do fluxo de sinal no Estúdio

A leitura directa da branch confirma que `FaturacaoEstudioService::gerarFaturaSinal()` não emite qualquer documento: termina sempre com bloqueio explícito, mesmo com a comunicação AGT desactivada. A razão indicada é a ausência de fluxo FA e da regularização fiscal correspondente.

A emissão da factura final também recusa continuar se existir uma factura activa associada ao projecto com pivot `tipo = sinal`. Quando não existe sinal activo, o método emite uma FT apenas pelo restante do pacote ainda não facturado, depois da conclusão do projecto.

O teste `test_sinal_fica_bloqueado_e_factura_final_so_sai_apos_conclusao` confirma o bloqueio do sinal e a emissão de uma FT integral no cenário sem sinal. Portanto, o fluxo FA→FT integral ainda não está operacional no Estúdio; não deve ser descrito como funcional só porque o gateway central já dispõe de operações FA e abatimento.

## 45.2. Reconciliação monetária actualmente centralizada

O modelo `ProjetoMusical` usa `FaturacaoGateway::resumoDaFatura()` para calcular o resumo e a situação de cada factura. A fórmula agregada distingue:
- vendas do projecto: considera FT, acrescenta ND e subtrai NC;
- adiantamentos: não soma FA como uma segunda venda do pacote;
- recebimentos: soma os recibos das facturas associadas e evita voltar a somar recibos já cobertos pelo gateway;
- abatimentos: não os trata como novo dinheiro recebido.

A dívida do projecto por pacote é calculada a partir do valor contratual com os ajustes NC/ND das FT, comparado com o total efectivamente facturado. O recebido agrega os pagamentos reais ligados às facturas. Esta separação é coerente com o princípio de não contar o abatimento como um segundo recebimento, mas o fluxo futuro FA→FT continua a exigir testes integrados próprios, incluindo NC sobre FA e tratamento de eventual valor a devolver/transportar.

## 45.3. Lacuna de cobertura encontrada para ND

O teste do Estúdio `test_nota_de_debito_aumenta_o_devido_e_o_saldo_do_projeto` usa o helper `notaDebitoEmitida()`, que cria directamente uma linha emitida na tabela, sem passar por `NotaCreditoDebitoService::criarRascunho()` e `emitir()`.

Existem testes separados que exercitam a emissão real de ND pelo serviço, incluindo a regra sem IVA e a construção do payload AGT. Contudo, não foi encontrada cobertura integrada que combine uma ND realmente emitida e associada à FT com recibos parciais anteriores/posteriores e a conta corrente do projecto.

**Lacuna de teste confirmada:** o teste de integração do Estúdio prova a aritmética do resumo perante uma ND persistida, mas não prova a sequência completa de emissão e reconciliação dessa ND.

## 45.4. Testes necessários antes de fechar a reconciliação

1. Criar e emitir ND pela API real do serviço, associada a uma FT do projecto; verificar o resumo central e a conta corrente.
2. Combinar FT parcialmente recebida, ND emitida e recibo posterior limitado ao saldo actualizado.
3. Combinar FT totalmente recebida, ND posterior e novo recibo, confirmando que só o montante adicional é cobrado.
4. Manter teste explícito de que o sinal do Estúdio continua bloqueado enquanto o fluxo FA e a regularização não estiverem homologados.
5. Quando o fluxo FA→FT for autorizado, testar FA recebida, FT integral, abatimento, recibos directos na FT e NC sobre FA/FT, sem duplicar vendas ou recebimentos.

## 45.5. Estado

**Confirmado:** o sinal do Estúdio permanece bloqueado; a FT final é emitida pelo restante contratual; os resumos por factura recorrem ao gateway central; o teste de ND do Estúdio usa persistência directa em vez da emissão real.

**Por concluir:** teste integrado da emissão real de ND no Estúdio e, futuramente, homologação e testes do ciclo FA→FT integral.

Nenhuma lógica fiscal foi alterada. Nenhuma chamada HML/produção foi efectuada. `main` permanece intocada.

# 46. Estúdio — nota de crédito sobre FA pode sobrestimar a quitação do projecto

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `ProjetoMusical::recebidoCentimos()`, `devidoCentimos()`, `financeiramenteQuitado()`, `FaturacaoGateway::resumoDaFatura()` e regularização FA→FT.

## 46.1. Regra central já existente na Faturação

A Faturação calcula a disponibilidade de uma FA a partir dos recebimentos, menos notas de crédito e abatimentos anteriores. O contrato público `FaturacaoGateway` expõe `disponivelAdiantamentoCentimos()` com a descrição explícita «Saldo já recebido da FA, líquido de notas de crédito e abatimentos anteriores».

O serviço de abatimentos também calcula o montante disponível da FA como:

`recebido da FA - abatimentos anteriores - notas de crédito da FA`.

Isto significa que uma NC emitida sobre a FA reduz o montante dessa FA que pode ser aplicado à FT, mesmo que a FA tenha recebido dinheiro anteriormente. O abatimento não é tratado como um segundo recebimento.

## 46.2. Divergência no agregado do Estúdio

No modelo `ProjetoMusical`:
- `resumoDasFaturas()` recolhe, para cada factura, `recebido`, `creditado`, `debitado` e `abatido` através do gateway central;
- `devidoCentimos()`, para pacote, mantém o preço contratual e os ajustes de NC/ND das facturas de venda;
- `recebidoCentimos()` soma actualmente o campo `recebido` de todas as facturas, sem descontar as NC emitidas sobre FA.

A fórmula do projecto pode, assim, contar como pagamento do pacote dinheiro que a própria Faturação já considera consumido por uma NC da FA e que, por isso, não pode ser abatido à FT.

## 46.3. Cenário numérico reproduzível

Considere um pacote de 100.000 Kz sem IVA, com total de 114.000 Kz:
1. FA de 45.600 Kz, integralmente recebida.
2. NC de 11.400 Kz emitida sobre a FA.
3. A disponibilidade da FA passa a 34.200 Kz.
4. FT integral de 114.000 Kz.
5. Abatimento de 34.200 Kz da FA à FT.
6. Recibos directos na FT de 68.400 Kz.

O gateway central apresenta ainda 11.400 Kz em dívida na FT: 114.000 − 34.200 − 68.400 = 11.400 Kz.

Mas o agregado actual do projecto soma os recebimentos brutos da FA e da FT: 45.600 + 68.400 = 114.000 Kz. Como o devido contratual continua em 114.000 Kz, `saldoDevedor()` pode chegar a zero e `financeiramenteQuitado()` a true, apesar de a FT continuar com 11.400 Kz em dívida. Se a regra de libertação de ficheiros depender deste indicador, existe risco de libertação prematura.

O exemplo é uma demonstração aritmética da divergência entre as duas fórmulas, não uma afirmação sobre a forma legal de reembolsar o cliente.

## 46.4. Classificação e cautela

**Defeito de reconciliação interna confirmado por leitura do código:** o total recebido do projecto não reflecte as NC da FA, embora a disponibilidade central do adiantamento as desconte. O indicador agregado pode divergir do saldo da FT.

**Regra de negócio ainda a formalizar:** o tratamento de NC sobre FA deve distinguir a parte recebida, a parte ainda não recebida, a parte já abatida e eventual crédito/reembolso do cliente. Não basta subtrair indiscriminadamente todas as NC de todos os recebimentos sem preservar essa distinção.

Não se deve usar `disponivelAdiantamentoCentimos()` directamente como recebimento do projecto, porque esse método também subtrai abatimentos; o abatimento é aplicação do dinheiro recebido à FT, não uma saída de caixa nem um segundo recebimento. O agregado precisa de uma métrica própria, central e inequívoca para o valor líquido de NC da FA que pode ser reconhecido como pagamento do pacote, com tratamento separado de excedentes e reembolsos.

## 46.5. Testes obrigatórios antes da correcção

1. FA totalmente recebida, NC parcial, abatimento do remanescente, FT integral e recibo directo insuficiente: o projecto não pode aparecer quitado enquanto o gateway mostrar saldo na FT.
2. Repetir o cenário com recibo directo exactamente igual ao saldo central: projecto e FT devem ficar quitados no mesmo momento.
3. FA parcialmente recebida, NC sobre a FA e tentativa de abatimento: validar a disponibilidade e o eventual crédito do cliente sem gerar saldo negativo fictício.
4. NC sobre FA antes e depois de abatimentos parciais: impedir que o mesmo valor seja simultaneamente creditado e aplicado.
5. Verificar o indicador usado na autorização de downloads e qualquer outro bloqueio de acesso baseado em `financeiramenteQuitado()`.
6. Executar os cenários em MySQL e cobrir concorrência entre emissão de NC, abatimento e recibo, mantendo os locks da Faturação como autoridade.

## 46.6. Estado

**Achado prioritário para a Fase 1:** divergência entre o saldo documental central e a quitação agregada do Estúdio quando existe NC sobre FA.

**Não corrigido nesta ronda:** não foi alterada a fórmula de produção nem criada uma regra de reembolso. É necessário fechar a semântica do valor líquido do adiantamento e acrescentar testes de regressão integrados antes de alterar o modelo.

Nenhuma chamada HML/produção foi efectuada. Nenhuma alteração foi feita em `main`.



# 47. Estúdio — o falso estado de quitação também liberta o áudio original

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `ProjetoMusical::financeiramenteQuitado()`, `PortalClienteController::reproduzir()`, `PortalClienteController::descarregar()` e `LiberacaoDownloadAposQuitacaoTest`.

## 47.1. Impacto operacional confirmado

A verificação dos consumidores do indicador da secção 46 confirmou que o risco não fica limitado ao texto de estado ou ao saldo apresentado no painel:

- `PortalClienteController::descarregar()` recusa o download enquanto `financeiramenteQuitado()` for falso.
- `PortalClienteController::reproduzir()` entrega o ficheiro original quando `financeiramenteQuitado()` é verdadeiro e os termos estão aceites.
- Enquanto não estiver quitado, o player recebe apenas a pré-visualização de baixa qualidade.
- As duas rotas pertencem ao Portal do Cliente e passam pelo middleware de token do portal.

Assim, a divergência da secção 46 pode ter dois efeitos concretos: permitir descarregar o master original e permitir reproduzi-lo directamente, contornando na prática a intenção de manter o original protegido até ao pagamento integral. Não é apenas um erro visual de saldo.

## 47.2. Cadeia exacta do defeito

`ProjetoMusical::financeiramenteQuitado()` calcula:

`devidoCentimos() > 0 && devidoCentimos() - recebidoCentimos() <= 0`.

Para projectos por pacote, `devidoCentimos()` considera os ajustes NC/ND das FT de venda, mas não desconta NC emitidas sobre FA. Em contrapartida, `recebidoCentimos()` soma os recebimentos comunicados pelo gateway de todas as facturas associadas, incluindo FA, sem ajustar o recebimento da FA pelas respectivas NC.

A Faturação, no entanto, calcula a disponibilidade da FA como recebimentos menos NC e abatimentos anteriores. A mesma quantia pode, portanto, continuar a ser contada como recebimento do projecto, apesar de já não estar disponível para aplicar à FT. O exemplo numérico da secção 46 mantém-se válido para demonstrar a divergência.

## 47.3. Cobertura actual e lacuna

`LiberacaoDownloadAposQuitacaoTest` testa directamente o método do modelo e cria FT/recibos por persistência directa. Os casos cobrem factura não paga, pagamento parcial, pacote com sinal pago e projecto por hora integralmente recebido.

Não existe nesse ficheiro um caso integrado com FA recebida, NC emitida sobre FA, abatimento parcial, FT e recibo directo insuficiente. O próprio comentário do teste explica que não simula o fluxo fiscal completo. Também não foi encontrado teste HTTP que confirme, perante esse cenário, que o portal continua a servir preview e bloqueia o original e o download.

## 47.4. Correcção proposta e salvaguardas

1. Corrigir primeiro a métrica financeira do projecto, sem alterar documentos fiscais emitidos nem usar `disponivelAdiantamentoCentimos()` como recebimento agregado, pois essa métrica também subtrai abatimentos.
2. Definir uma métrica central inequívoca para o valor de FA que pode ser reconhecido como pagamento do preço do projecto, distinguindo NC sobre valores recebidos, não recebidos, já abatidos e eventuais reembolsos/créditos por regularizar.
3. Fazer com que a decisão de quitação compare o valor devido com movimentos financeiros reconciliados, e não com a soma bruta de recibos de FA e FT.
4. Adicionar testes integrados ao modelo e ao Portal: no cenário da secção 46, o original e o download devem continuar bloqueados; depois de um recibo que liquide exactamente o saldo da FT, o original e o download podem ser libertados, desde que os termos estejam aceites.
5. Cobrir também FA parcialmente recebida, NC antes/depois de abatimentos, recibos ligados directamente à FT e recibos legados sem factura, para impedir dupla contagem.

Não alterar a política de acesso de forma a libertar masters por simples ausência de dívida calculada: a condição tem de representar quitação financeira comprovada. Até a correcção estar testada, o bloqueio de emissão de FA no Estúdio e as salvaguardas existentes devem permanecer.

## 47.5. Estado

**Impacto confirmado:** o indicador potencialmente incorrecto é consumido por duas rotas que entregam o áudio original — reprodução e download — e não apenas pela interface.

**Lacuna de teste confirmada:** falta o cenário FA + NC + abatimento + FT + recibo insuficiente, incluindo a resposta HTTP do Portal.

**Ainda por esclarecer:** a semântica financeira exacta do crédito resultante de NC sobre FA e o tratamento de eventual excedente/reembolso. A correcção não deve inventar essa política.

Nenhuma lógica foi alterada nesta ronda. Nenhuma chamada HML/produção foi efectuada. `main` permanece intocada.


# 48. FA parcialmente recebida — a NC pode exceder o dinheiro recebido, sem fluxo explícito de excedente

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `NotaCreditoDebitoService::garantirLimiteDeCredito()`, `garantirCreditoCompativelComAbatimentos()`, `AbatimentoAdiantamentoService::disponivelCentimos()` e reconciliação financeira do Estúdio.

## 48.1. O limite actual da NC é documental, não um limite de caixa recebido

Na emissão de uma NC, `garantirLimiteDeCredito()`:
- bloqueia a factura de origem;
- soma as NC anteriores emitidas sobre a mesma factura;
- impede que o crédito bruto acumulado ultrapasse o total da FA, com a pequena tolerância técnica documentada para arredondamento;
- mantém limites adicionais por taxa de IVA e por linha;
- chama `garantirCreditoCompativelComAbatimentos()`, que só acrescenta uma restrição especial para FA quando já existem abatimentos.

A restrição especial da FA impede que NC + abatimentos consumam mais do que o total da FA e impede que a NC incida sobre a parte já abatida. **Não compara o valor da NC com o montante efectivamente recebido em recibos.**

Consequentemente, uma FA parcialmente recebida pode receber uma NC cujo valor bruto seja superior ao dinheiro já recebido, desde que a NC respeite os limites do documento e não invada valores já abatidos. O código não demonstra que isto seja fiscalmente inválido; demonstra apenas que o limite de emissão é o valor/documento original, não o caixa recebido.

## 48.2. O cálculo de disponibilidade elimina o valor negativo, mas não resolve o excedente

`AbatimentoAdiantamentoService::disponivelCentimos()` calcula:

`max(0, recebido da FA - NC emitidas sobre a FA - abatimentos anteriores)`.

O mesmo critério é revalidado dentro da transacção de abatimento. Quando NC + abatimentos excedem o recebido, o resultado disponível é zero. O excesso não é guardado por este método como crédito autónomo, nem é associado a uma ordem de reembolso.

A pesquisa do módulo não encontrou um fluxo de reembolso/estorno ligado à emissão de NC sobre FA. A documentação de mapeamento SAF-T também regista que não foi localizado fluxo de reembolso associado à emissão de NC. Isto não prova que não exista uma regularização manual fora do módulo; significa que não há neste percurso de código um movimento rastreável que feche automaticamente o excedente.

## 48.3. Consequência para o agregado do Estúdio

A conclusão da secção 46 tem de ser aplicada com cuidado: não se pode subtrair automaticamente o valor integral de cada NC sobre FA ao dinheiro recebido pelo projecto.

Uma NC pode corrigir parte ainda não recebida da FA. Nesse caso, reduzir os recibos reais do projecto pelo valor integral da NC seria incorrecto como representação de caixa. Se a NC atingir montantes já recebidos, pode existir um valor a devolver, manter como crédito do cliente ou regularizar por outro meio — mas a decisão e o movimento correspondente não estão representados neste percurso.

O agregado financeiro precisa, por isso, de distinguir pelo menos:
- montante da FA facturado;
- montante recebido em recibos emitidos;
- parte da NC que corrige valor ainda não recebido;
- parte da NC que afecta valor já recebido;
- montante já abatido à FT;
- excedente a reembolsar ou a transportar como crédito, quando aplicável.

A fórmula final depende da política de negócio/contabilística aprovada. Não deve ser inferida apenas de `recebido - NC - abatimentos`.

## 48.4. Testes e decisões em falta

1. FA de 1.140,00 Kz com recebimento parcial de 500,00 Kz; emitir NC documentalmente válida superior ao recebido e confirmar que a disponibilidade para abatimento fica em zero, sem criar saldo negativo.
2. Confirmar, com decisão contabilística, como o excedente da NC sobre o dinheiro recebido é classificado: redução de valor ainda por receber, crédito do cliente, devolução ou outra regularização aplicável.
3. FA parcialmente recebida com NC inferior ao recebido: testar separadamente a parte não recebida e a parte potencialmente reembolsável.
4. FA parcialmente recebida com abatimento anterior: confirmar que a emissão de NC não consome o valor já aplicado à FT.
5. Definir o movimento e a evidência necessários para reembolso/crédito do cliente, incluindo idempotência, conta corrente e eventual representação SAF-T, antes de implementar.
6. Acrescentar teste integrado no Estúdio para impedir que o indicador de quitação liberte o master quando a FT mantém saldo, sem assumir que toda a NC sobre FA é uma saída de caixa.

## 48.5. Estado

**Confirmado no código:** a emissão da NC sobre FA é limitada pelo total documental, pelas linhas/taxas e pelos abatimentos existentes; não há limite directo pelo total de recibos recebidos. A disponibilidade de abatimento é limitada a zero quando NC + abatimentos excedem o recebido.

**Não demonstrado:** que uma NC superior ao recebido seja, por si só, erro fiscal ou que deva ser bloqueada. Isso depende da natureza da correcção e da regra contabilística aplicável.

**Lacuna funcional:** não foi localizado fluxo de reembolso ou transporte do excedente ligado a esta emissão. A correcção do agregado do Estúdio deve aguardar definição dessa semântica para não confundir caixa, crédito fiscal e aplicação do adiantamento.

Nenhuma lógica foi alterada nesta ronda. Nenhuma chamada HML/produção foi efectuada. `main` permanece intocada.


# 49. Conta corrente do cliente — a NC é registada como crédito, mas não prova reembolso nem liquidação do crédito

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `ContaCorrenteClienteService::consultarMovimentos()`, `ReciboService::resumoDaFatura()` e testes de conta corrente/NC após pagamento.

## 49.1. Movimentos que a conta corrente efectivamente agrega

O extrato central da Faturação constrói os movimentos do cliente a partir de quatro fontes:
- facturas emitidas FT e FA como débito;
- notas de crédito emitidas como crédito e notas de débito como débito;
- recibos emitidos como crédito;
- abatimentos FA→FT como crédito de regularização, explicitamente sem os classificar como novo recebimento de dinheiro.

O saldo final é calculado em cêntimos como saldo de abertura + débitos − créditos. A consulta é limitada à empresa e ao cliente, e o extrato ordena os movimentos por data, tipo de ordem e identificador.

## 49.2. NC depois de recebimento integral: crédito visível, reembolso não demonstrado

Os testes `RecibosInterfaceTest::test_nota_de_credito_parcial_apos_pagamento_integral_preserva_recibos_e_reconcilia_saldo` e `test_anulacao_total_apos_pagamento_integral_nao_altera_o_recibo` demonstram que:
- a NC reduz o saldo documental da factura;
- o recibo original permanece emitido e imutável;
- o resumo da factura pode ficar com saldo negativo (por exemplo, -570,00 Kz após NC parcial sobre factura integralmente recebida; -1.140,00 Kz após anulação total).

A conta corrente regista a NC como crédito do cliente. Isto preserva a existência do valor credor no extrato, em vez de apagar ou reduzir retroactivamente o recibo. Porém, o movimento de NC não é um comprovativo de saída de dinheiro: neste percurso não existe registo separado de reembolso, data efectiva, meio de pagamento, referência bancária ou reconciliação com o crédito original.

**Conclusão:** o sistema consegue representar contabilisticamente um saldo credor do cliente no extrato, mas não demonstra que esse saldo tenha sido devolvido, utilizado noutra factura ou formalmente transportado por uma operação autónoma.

## 49.3. Abatimento: não duplica o recibo, mas é um movimento distinto

O teste `test_conta_corrente_nao_duplica_recebimento_ao_abater_adiantamento` cria uma FA, recebe 500,00 Kz e abate 200,00 Kz a uma FT. O extrato apresenta 2.280,00 Kz de débitos, 700,00 Kz de créditos e 1.580,00 Kz de saldo. Os 700,00 Kz correspondem ao recibo de 500,00 Kz e ao abatimento de 200,00 Kz.

Isto confirma a intenção do modelo: o abatimento é um crédito de regularização na conta corrente, não um segundo recebimento. Contudo, a conta corrente é um agregado cronológico por cliente; não associa explicitamente o crédito da NC a um reembolso, a uma factura de destino ou a uma parcela específica do adiantamento.

## 49.4. Implicação para o Estúdio e para a correcção

A conta corrente existente não deve ser confundida com uma carteira de crédito do cliente nem usada isoladamente para decidir se um projecto está pago:
- um saldo negativo pode representar valor a favor do cliente, mas não prova reembolso;
- um abatimento é transferência interna para uma FT, não entrada de caixa;
- uma NC sobre FA pode reduzir a disponibilidade de abatimento, mas a conta corrente não classifica a parcela da NC que corrige valor recebido ou ainda não recebido;
- somar recibos brutos no Estúdio continua insuficiente para calcular a quitação do projecto.

Antes de corrigir `financeiramenteQuitado()`, a Faturação precisa de expor ao gateway uma consulta central, tipada e reconciliada que distinga dívida documental, recebimentos efectivos, créditos por NC, abatimentos aplicados e reembolsos comprovados. A conta corrente pode servir como trilho de auditoria, mas não substitui essa semântica por documento/projecto.

## 49.5. Testes em falta

1. Emitir NC sobre FA totalmente recebida e verificar no extrato o crédito do cliente, sem criar falsamente um movimento de reembolso.
2. Emitir NC sobre FA parcialmente recebida em valor superior ao recebido; confirmar que o saldo credor permanece identificável e que não é automaticamente abatido à FT.
3. Registar um reembolso real apenas quando existir fluxo de domínio aprovado; verificar que o movimento reduz o crédito disponível sem alterar o recibo ou a NC emitidos.
4. Aplicar crédito a uma FT e garantir referência explícita entre origem, destino e montante, sem duplicar recebimento.
5. Cobrir dois projectos do mesmo cliente: o crédito de um projecto não deve libertar entregáveis de outro sem uma regra explícita de compensação.
6. Confirmar que a decisão de libertação do master consulta o saldo reconciliado do próprio projecto, não o saldo global da conta corrente do cliente.

## 49.6. Estado

**Confirmado:** a conta corrente regista NC como crédito e abatimentos como regularização, mantendo recibos originais; os testes demonstram saldos negativos após NC posterior ao pagamento integral.

**Não demonstrado:** reembolso, compensação entre projectos ou transporte formal do crédito para outra factura. Não foi localizado neste fluxo um movimento autónomo que comprove essas operações.

**Decisão de auditoria:** não inventar reembolso automático, não alterar recibos emitidos e não usar saldo global do cliente como quitação de projecto. A métrica de quitação do Estúdio deve ser reconciliada por projecto e suportada pelos movimentos centrais da Faturação.

Nenhuma lógica foi alterada nesta ronda. Nenhuma chamada HML/produção foi efectuada. `main` permanece intocada.


# 50. Estúdio — pivots permitem reutilizar a mesma factura ou recibo em vários projectos

**Data:** 14 de Dezembro de 2026  
**Âmbito:** migrations `projeto_musical_fatura` e `projeto_musical_recibo`, relações Eloquent de `ProjetoMusical` e agregação `recebidoCentimos()`.

## 50.1. Integridade estrutural observada

As duas tabelas pivot têm unicidade apenas do par:
- `projeto_musical_fatura`: unique(`projeto_musical_id`, `fatura_id`);
- `projeto_musical_recibo`: unique(`projeto_musical_id`, `recibo_id`).

Não existe unicidade global de `fatura_id` nem de `recibo_id). Portanto, a base de dados permite associar a mesma factura a dois projectos, ou o mesmo recibo a dois projectos diferentes, desde que cada par seja distinto.

As migrations também não impõem, através de chave composta ou trigger, que o projecto, factura e recibo pertençam à mesma empresa e ao mesmo cliente. As FKs garantem que os registos existem, mas não garantem essa coerência entre entidades.

## 50.2. Como a duplicação pode afectar a quitação

`ProjetoMusical::recebidoCentimos()` soma:
1. os recibos de todas as facturas presentes na pivot do projecto, via `FaturacaoGateway::resumoDaFatura()`;
2. os recibos ligados directamente à pivot `projeto_musical_recibo` quando não têm factura ou quando a factura não está na lista de facturas daquele projecto.

Daqui resultam dois riscos estruturais:
- se a mesma factura for associada a dois projectos, os recibos fiscais dessa factura entram no recebido de ambos;
- se um recibo de uma factura do projecto A for também associado directamente ao projecto B, como a factura não pertence à lista de B, o recibo pode entrar como legado no agregado de B, embora já esteja contabilizado no projecto A.

Em qualquer dos casos, o mesmo recebimento pode contribuir para a quitação de mais de um projecto. A segunda situação é especialmente relevante porque o filtro de compatibilidade histórica considera recibos ligados a facturas fora da relação actual do projecto como movimentos legados.

## 50.3. Limite da evidência

A auditoria confirmou que a estrutura da base de dados permite estas associações e que a fórmula de agregação as pode contar. Não foi demonstrado que a interface normal crie actualmente associações cruzadas: `FaturacaoEstudioService::registrarRecibo()` verifica que a factura pertence ao projecto antes de emitir e associar o recibo.

A verificação do serviço reduz o risco no caminho normal, mas não substitui integridade persistente. Outras escritas, importações, código futuro, operações administrativas ou dados históricos podem contornar essa pré-condição. O método de agregação deve também rejeitar associações incoerentes em vez de as converter silenciosamente em recebimentos do projecto.

## 50.4. Correcção proposta

1. Definir e documentar a regra de domínio: uma factura fiscal de venda pertence a, no máximo, um projecto musical; um recibo fiscal só pode ser atribuído ao projecto da sua factura, salvo recibo legado sem factura com associação explícita e exclusiva.
2. Antes de adicionar índices únicos globais, auditar dados existentes e resolver duplicados com procedimento rastreável; não executar migração que falhe ou elimine associações silenciosamente.
3. Reforçar o serviço central de associação com validação de empresa, cliente, factura e projecto dentro da mesma transacção e com locks adequados.
4. Adicionar integridade na base de dados (índice único ou mecanismo equivalente para a regra aprovada), incluindo protecção contra associações cruzadas entre empresas/clientes.
5. Na agregação, validar que cada factura e recibo pertence ao mesmo cliente e empresa do projecto; qualquer divergência deve bloquear a quitação e gerar erro auditável.
6. Preservar recibos legados sem factura apenas quando a sua associação exclusiva e origem forem comprovadas; não permitir que um recibo com factura seja contado como legado noutro projecto.

## 50.5. Testes necessários

- Associar a mesma factura a dois projectos: segunda associação rejeitada.
- Associar o mesmo recibo a dois projectos: segunda associação rejeitada, excepto política legada explicitamente aprovada.
- Tentar associar factura/recibo de outra empresa ou cliente: rejeição no serviço e na persistência.
- Criar recibo na factura do projecto A e tentar ligá-lo ao projecto B: B não pode somá-lo como recibo legado.
- Inserir dados incoerentes directamente na base de dados de teste: `financeiramenteQuitado()` deve falhar de forma segura, sem libertar master.
- Confirmar que um recibo legítimo é contado uma única vez no projecto correcto, inclusive quando está simultaneamente ligado à factura e à pivot de recibos.
- Testar concorrência de duas associações da mesma factura/recibo a projectos diferentes em MySQL.

## 50.6. Estado

**Confirmado:** as constraints actuais só impedem repetir o mesmo par projecto-documento; não impedem reutilizar a mesma factura ou recibo noutro projecto. A agregação do recebido permite que associações directas fora da lista fiscal sejam tratadas como legado.

**Não demonstrado:** ocorrência de dados cruzados na base de dados real ou criação dessas associações pelo fluxo normal da interface.

**Prioridade:** alta para integridade financeira e libertação de masters, mas a migração deve aguardar auditoria dos dados existentes e definição formal da excepção de recibos legados sem factura.

Nenhuma lógica foi alterada nesta ronda. Nenhuma chamada HML/produção foi efectuada. `main` permanece intocada.


# 51. Correcção da secção 50 — isolamento por empresa já existe; falta exclusividade e coerência por cliente

**Data:** 14 de Dezembro de 2026  
**Âmbito:** migrations de protecção dos pivots, `FaturacaoEstudioService`, testes de integridade e regras de associação.

## 51.1. Correcção explícita da conclusão anterior

A secção 50 afirmou que as migrations não impunham coerência entre empresa, factura e projecto/recibo. Essa afirmação ficou demasiado abrangente e deve ser corrigida:

- `2026_11_17_000001_proteger_vinculo_fatura_projeto_tenant` cria triggers INSERT e UPDATE para garantir que projecto e factura pertencem à mesma empresa.
- `2026_12_13_000002_proteger_vinculo_recibo_projeto_tenant` faz o mesmo para projecto e recibo.
- As migrations verificam dados incompatíveis antes de criar os triggers; os testes cobrem inserção/actualização cruzada entre empresas e alteração posterior da empresa dos registos ligados.

Logo, **a associação entre empresas diferentes já é bloqueada na base de dados**. A secção 50 continua válida apenas quanto à ausência de exclusividade global do documento e à possibilidade de associação repetida entre projectos da mesma empresa.

## 51.2. O que os triggers não garantem

Os triggers comparam apenas `empresa_id`. Não comparam `cliente_id` do projecto com `cliente_id` da factura ou do recibo.

Também não há índice único global sobre `fatura_id` ou `recibo_id`: as constraints originais continuam a ser únicas apenas por par projecto-documento. Portanto, a mesma factura ou recibo pode ser associado a projectos distintos da mesma empresa.

A auditoria do serviço encontrou uma segunda lacuna:
- `registrarRecibo()` confirma que a factura pertence à empresa do projecto e que já está ligada ao projecto;
- não confirma que `fatura.cliente_id === projeto.cliente_id`;
- depois de emitir, liga o recibo ao projecto com `syncWithoutDetaching()`.

Assim, se uma factura de outro cliente da mesma empresa for previamente ligada ao projecto por outro caminho, a verificação actual do serviço não rejeita essa divergência. Os triggers também não a rejeitam porque a empresa coincide.

## 51.3. Caminhos de escrita encontrados

Na pesquisa do código da branch:
- `gerarFaturaSaldoFinal()` associa a factura criada ao projecto;
- `cobrarSessao()` associa a factura da sessão ao projecto, quando a sessão tem projecto;
- `registrarRecibo()` valida a pertença da factura e associa o recibo;
- os testes criam associações directamente com `attach()`, incluindo cenários de sinal e dados históricos;
- não foi encontrado outro serviço de produção a escrever directamente nestes pivots na pesquisa efectuada.

A associação de factura a dois projectos continua tecnicamente possível se ambos forem da mesma empresa. Nesse cenário, `registrarRecibo()` pode ser chamado para ambos se a factura estiver ligada aos dois, e o recibo fiscal dessa factura pode acabar associado aos dois projectos.

## 51.4. Recibos ligados directamente e dupla contagem

A lógica actual evita contar duas vezes o mesmo recibo dentro de um projecto quando ele aparece tanto no resumo fiscal da factura como na pivot directa desse mesmo projecto. Isso é coberto por `test_recibo_ligado_pelas_duas_vias_nao_conta_a_dobrar`.

Essa protecção é local ao projecto. Não impede que o mesmo recibo esteja em dois projectos distintos. Também não impede que recibos de outro cliente da mesma empresa sejam ligados a um projecto, desde que a integridade de empresa seja respeitada.

## 51.5. Correcção proposta

1. Manter os triggers actuais de isolamento por empresa; não os duplicar nem substituí-los.
2. Acrescentar validação de cliente em todos os caminhos de associação: projecto, factura e recibo devem pertencer ao mesmo cliente, salvo excepção histórica documentada e explícita.
3. Decidir a regra de exclusividade: uma factura/recibo pode pertencer a apenas um projecto? Se sim, adicionar índice único global após auditoria dos dados e resolução controlada de duplicados.
4. Se houver recibos legados sem factura, exigir associação exclusiva a um projecto e registar a origem da atribuição.
5. Fazer a agregação bloquear a quitação quando detectar cliente divergente, documento repetido noutro projecto ou recibo ligado a factura que pertence a outro projecto.
6. Testar associação cruzada dentro da mesma empresa, tanto por escrita directa como através dos serviços, incluindo concorrência MySQL.

## 51.6. Estado

**Protecção existente e confirmada:** projecto/factura e projecto/recibo de empresas diferentes são rejeitados por triggers e testes.

**Lacunas confirmadas:** falta comparar cliente; falta exclusividade global dos documentos; o serviço de recibo valida empresa e associação da factura, mas não valida o cliente do projecto.

**Não demonstrado:** existência de dados históricos com factura/recibo associado a múltiplos projectos ou clientes diferentes. Não foi feita consulta a base de dados de produção.

**Decisão:** a secção 50 fica corrigida por esta secção. Não criar índices únicos nem alterar a quitação até definir a regra de exclusividade e auditar os dados existentes.

Nenhuma lógica foi alterada nesta ronda. Nenhuma base de dados de produção foi consultada. Nenhuma chamada HML/produção foi efectuada. `main` permanece intocada.


# 52. Integridade após alterações — triggers de empresa já cobrem updates; cliente continua sem vínculo persistente

**Data:** 14 de Dezembro de 2026  
**Âmbito:** migration `2026_12_13_000003_proteger_empresa_em_vinculos_fiscais_projeto.php`, rotas e requests do Estúdio, imutabilidade de documentos fiscais.

## 52.1. Resultado da verificação pedida

A hipótese de que a empresa poderia ser alterada livremente depois da associação estava desactualizada. Existe uma terceira migration, `2026_12_13_000003_proteger_empresa_em_vinculos_fiscais_projeto.php`, que cria três triggers adicionais:
- `projeto_musical_empresa_vinculos_fiscais_update`: impede mudar a empresa do projecto se isso o deixar incompatível com facturas ou recibos associados;
- `fatura_empresa_vinculo_projeto_update`: impede mudar a empresa da factura ligada a projecto de outra empresa;
- `recibo_empresa_vinculo_projeto_update`: impede mudar a empresa do recibo ligado a projecto de outra empresa.

Os testes `test_base_de_dados_impede_mudar_empresa_do_projeto_com_fatura_ou_recibo_vinculado`, `test_base_de_dados_impede_mudar_empresa_da_fatura_ligada_a_projeto_de_outra_empresa` e `test_base_de_dados_impede_mudar_empresa_do_recibo_ligado_a_projeto` exercitam estes três cenários. O teste de recuperação MySQL confirma a recriação dos três triggers depois de uma instalação parcial.

**Conclusão:** a integridade de `empresa_id` é protegida tanto ao criar/alterar pivots como ao alterar a empresa dos registos ligados. Não há fundamento para propor uma quarta camada duplicada para este mesmo caso.

## 52.2. A alteração de cliente tem protecção diferente

A emissão fiscal protege os documentos emitidos:
- `Fatura` usa `Imutavel` e trigger de imutabilidade quando está emitida;
- `Recibo` também usa `Imutavel` e trigger de imutabilidade quando está emitido.

Assim, não se deve conseguir mudar o `cliente_id` de uma factura ou recibo fiscal já emitido através de UPDATE normal da base de dados.

Para o projecto, o cenário é diferente:
- `ProjetoMusical::cliente()` é uma relação normal;
- `cliente_id` está em `fillable`;
- não foi encontrada constraint/trigger que impeça alterar `projetos_musicais.cliente_id` quando já existem documentos ligados;
- a rota actual só permite criar projecto; não foi encontrada rota HTTP de edição geral do projecto nem request de actualização de `cliente_id`;
- `GuardarProjetoMusicalRequest` valida na criação que o cliente pertence à empresa activa e não está apagado.

Portanto, a divergência de cliente não está exposta por uma rota de edição normal identificada nesta auditoria, mas continua possível por escrita directa, código interno futuro ou operação administrativa que actualize o modelo/base de dados.

## 52.3. Validação na sessão e lacuna no recibo

`GuardarSessaoEstudioRequest` já valida que `projeto_musical_id` pertence à mesma empresa e ao mesmo `cliente_id` enviado para a sessão. Isto protege o caminho normal de criação de sessões.

Porém, `FaturacaoEstudioService::registrarRecibo()` verifica que a factura pertence à empresa do projecto e está associada ao projecto, mas não compara `fatura.cliente_id` com `projeto.cliente_id`. Se uma associação incoerente for criada por outro caminho, o serviço não a detecta antes de pedir a emissão do recibo.

Os métodos de criação fiscal normal usam `projeto.cliente` para a factura final e `sessao.cliente` para a factura horária; a validação da sessão reduz o risco no fluxo HTTP, mas não substitui a validação final na fronteira de faturação.

## 52.4. Correcção proposta, sem duplicar protecções existentes

1. Não alterar os triggers de empresa existentes, excepto se um teste revelar uma falha concreta.
2. Na fronteira do serviço de faturação, exigir que projecto, factura e recibo tenham o mesmo `empresa_id` e o mesmo `cliente_id`, antes de calcular ou registar movimentos.
3. Se no futuro for criada edição de cliente do projecto, bloquear a mudança quando existirem facturas, recibos, sessões ou entregáveis associados, ou implementar uma operação explícita de transferência com histórico e reconciliação. Não permitir simples UPDATE de `cliente_id`.
4. Considerar trigger de base de dados para impedir mudança de `projetos_musicais.cliente_id` enquanto existirem documentos fiscais ligados, depois de definir se a regra admite alguma excepção.
5. Adicionar testes de tentativa de mudança de cliente do projecto com documentos ligados; associação de factura de outro cliente da mesma empresa; sessão com cliente divergente criada fora do FormRequest; e tentativa de registar recibo para factura de cliente diferente.
6. Manter os testes de integridade MySQL e SQLite alinhados; a migration MySQL de triggers tem de ser testada também quanto a actualização de cliente, não apenas de empresa.

## 52.5. Estado

**Confirmado:** a terceira migration já protege alterações de empresa nos três lados; os testes correspondentes existem. Facturas e recibos emitidos são imutáveis. A criação HTTP do projecto e da sessão valida cliente/empresa e coerência sessão-projecto.

**Lacuna confirmada:** não existe protecção persistente equivalente para alterar `cliente_id` do projecto com documentos associados, e `registrarRecibo()` não repete a validação de cliente na fronteira do serviço.

**Risco operacional limitado:** não foi encontrada rota HTTP de edição geral do projecto; a alteração do cliente parece depender de escrita directa/código interno futuro, não do fluxo de edição normal actualmente exposto.

Nenhuma lógica foi alterada nesta ronda. Nenhuma base de dados de produção foi consultada. Nenhuma chamada HML/produção foi efectuada. `main` permanece intocada.


# 53. Sessões e cobrança por hora — invariantes de cliente só no FormRequest

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `GuardarSessaoEstudioRequest`, `AgendamentoService`, `FaturacaoEstudioService`, esquema de `sessoes_estudio` e testes de isolamento.

## 53.1. O caminho HTTP valida correctamente

`GuardarSessaoEstudioRequest` exige:
- sala pertencente à empresa autenticada;
- cliente pertencente à mesma empresa;
- projecto, quando indicado, pertencente à mesma empresa e ao mesmo cliente da sessão;
- projecto não apagado nem cancelado.

O teste `test_nao_se_cria_projeto_nem_sessao_com_referencias_do_outro_estudio` cobre a recusa de referências de outra empresa. O próprio request também contém a regra de igualdade entre cliente da sessão e cliente do projecto.

## 53.2. A camada de serviço não repete a validação

`AgendamentoService::criarSessao(array $dados)` recebe os dados e:
- procura e bloqueia a sala;
- verifica se está activa;
- valida o intervalo e conflitos de agenda;
- cria `SessaoEstudio` com os dados recebidos.

Não volta a verificar se `empresa_id`, `cliente_id`, `sala_estudio_id` e `projeto_musical_id` formam uma associação coerente. A validação de cliente/empresa está, portanto, na fronteira HTTP, não na fronteira do serviço.

A migration de `sessoes_estudio` cria FKs simples para sala, cliente e projecto, mas não cria constraints compostas que assegurem que os registos relacionados pertencem à mesma empresa ou que sessão e projecto têm o mesmo cliente. Também não foi encontrada nesta pesquisa uma trigger que imponha essas igualdades.

**Conclusão:** não é uma falha demonstrada no percurso HTTP actual; é uma lacuna de defesa em profundidade para chamadas internas, jobs, comandos, testes ou futuras rotas que invoquem o serviço sem passar pelo FormRequest.

## 53.3. Cobrança por hora pode perpetuar uma associação incoerente

`FaturacaoEstudioService::cobrarSessao()` obtém o projecto a partir da sessão. Em seguida, cria a factura usando `$sessao->cliente` e, se existir projecto, associa a factura a esse projecto.

Não existe nessa fronteira uma verificação explícita de que:
- sessão e projecto pertencem à mesma empresa;
- sessão e projecto pertencem ao mesmo cliente;
- sala e sessão pertencem à mesma empresa.

No fluxo HTTP, o FormRequest reduz o risco inicial. Porém, se os dados forem incoerentes por escrita directa ou por outro chamador interno, o serviço pode emitir uma factura para o cliente da sessão e associá-la ao projecto de outro cliente.

## 53.4. A imutabilidade fiscal não corrige a associação de projecto

A migration `2026_03_01_000009_criar_triggers_imutabilidade.php` bloqueia UPDATE/DELETE de facturas e recibos já emitidos, inclusive operações SQL em massa. Isso protege o documento fiscal emitido, mas não impede que o `cliente_id` do projecto seja alterado ou que uma sessão seja criada com relações incoerentes antes da emissão.

A migration de protecção de empresa dos vínculos fiscais também não compara `cliente_id`; a sua responsabilidade é exclusivamente impedir divergência de `empresa_id`.

## 53.5. Correcção recomendada

1. Centralizar a validação de coerência no serviço de agendamento, sem remover as regras do FormRequest.
2. Antes de cobrar uma sessão, exigir que sessão, sala e projecto (se existir) pertençam à mesma empresa e que sessão e projecto tenham o mesmo cliente.
3. Antes de associar recibo a projecto, exigir igualdade de empresa e cliente entre projecto, factura e recibo; rejeitar inconsistências antes de emitir ou associar.
4. Avaliar constraints compostas e/ou triggers para sessão-sala-cliente-projecto, tendo em conta a portabilidade SQLite/MySQL e a ordem de criação das tabelas. Não criar constraints cegamente sem primeiro verificar todas as referências históricas.
5. Adicionar testes de serviço que chamem directamente `AgendamentoService::criarSessao()` com cliente de outro projecto da mesma empresa, cliente de outra empresa, sala de outra empresa e projecto de outra empresa.
6. Adicionar testes de `cobrarSessao()` com sessão/projecto de clientes diferentes e garantir que nenhuma factura é emitida nem pivot criado.
7. Adicionar teste de `registrarRecibo()` com factura do mesmo tenant mas de cliente diferente do projecto.

## 53.6. Estado

**Confirmado:** o FormRequest protege a criação HTTP; o serviço de agendamento não repete as validações de coerência; o serviço de cobrança usa o cliente da sessão e associa a factura ao projecto sem comparar os clientes; a migration de sessão não impõe integridade composta.

**Não demonstrado:** não foi provado que existam actualmente sessões incoerentes na base de dados, nem que uma rota HTTP permita criá-las. Não foi consultada qualquer base de dados de produção.

**Acção nesta ronda:** documentação e proposta de testes apenas. Nenhuma lógica, migration ou dado foi alterado. Nenhuma chamada HML/produção foi efectuada. `main` permanece intocada.


# 54. Quitação do projecto — recibos validam cliente da factura, mas o Estúdio não valida cliente do projecto

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `ProjetoMusical::recebidoCentimos()`, `financeiramenteQuitado()`, `FaturacaoEstudioService::registrarRecibo()`, `ReciboService::bloquearFatura()` e portal do cliente.

## 54.1. O que já está correctamente protegido

O serviço central `ReciboService`:
- procura o cliente dentro da empresa indicada;
- bloqueia a factura dentro da mesma empresa;
- exige que a factura esteja emitida;
- compara `faturas.cliente_id` com o `cliente_id` do recibo;
- valida o saldo antes de emitir.

Isto impede emitir um recibo para uma factura de outro cliente, mesmo que o chamador envie um `cliente_id` diferente.

## 54.2. A validação não chega ao projecto

`FaturacaoEstudioService::registrarRecibo()` verifica que a factura pertence à mesma empresa do projecto e que existe na relação `projeto_musical_fatura`. Depois chama o gateway usando o `cliente_id` da factura e associa o recibo ao projecto.

Não compara `fatura.cliente_id` com `projeto.cliente_id`. Consequentemente, a protecção do serviço central garante coerência recibo-factura, mas não garante coerência factura-projecto.

A associação pode ser criada por outro caminho e a validação do tenant não a detecta, porque os triggers actuais de vínculo fiscal comparam `empresa_id`, não `cliente_id`.

## 54.3. Efeito no cálculo de quitação e nos ficheiros

`ProjetoMusical::resumoDasFaturas()` percorre as facturas associadas ao projecto e usa `FaturacaoGateway::resumoDaFatura()`. `recebidoCentimos()` soma os recibos incluídos nesses resumos e ainda considera recibos legados ligados directamente ao projecto, sem factura actual na relação.

`financeiramenteQuitado()` compara o total devido com esse total recebido. O portal usa este resultado para decidir se serve o áudio original e permite descarregar os ficheiros.

Logo, se uma factura de outro cliente da mesma empresa for associada ao projecto, os recibos legítimos dessa factura podem entrar no total recebido do projecto e influenciar a libertação dos ficheiros. O recibo continua correcto relativamente à sua factura; a associação ao projecto é que está errada.

Não foi demonstrado que existam actualmente associações deste tipo na base de dados. Trata-se de um caminho de risco confirmado pela ausência da validação na fronteira, não de um incidente observado.

## 54.4. Recibos legados directos

O ramo de compatibilidade em `recebidoCentimos()` soma recibos directamente associados ao projecto quando não estão cobertos pelas facturas da relação. A consulta filtra estado emitido e evita duplicação por ID, mas não compara explicitamente `recibo.empresa_id` e `recibo.cliente_id` com o projecto antes de somar.

O serviço central de emissão garante que o recibo pertence ao cliente da factura, quando existe factura. Para recibos legados sem factura, essa ligação não prova que o cliente seja o cliente do projecto. A associação directa tem, por isso, de ser validada antes de ser aceite como movimento que quita o projecto.

## 54.5. Correcção proposta

1. Em `registrarRecibo()`, exigir igualdade de `empresa_id` e `cliente_id` entre projecto e factura antes de emitir o recibo.
2. Em `cobrarSessao()`, validar projecto, sessão e sala antes de emitir factura e antes de criar o vínculo; esta proposta complementa a secção 53.
3. Em `ProjetoMusical::resumoDasFaturas()` e `recebidoCentimos()`, validar a coerência de tenant e cliente de cada documento contado. Uma associação incoerente deve provocar erro fechado e revisão, nunca ser somada silenciosamente.
4. Para recibos legados sem factura, só contar no projecto se empresa e cliente coincidirem exactamente; caso contrário, bloquear a quitação e sinalizar reconciliação.
5. Adicionar testes de serviço para factura do mesmo tenant mas de cliente diferente, recibo directo de outro cliente, recibo legado sem factura e tentativa de quitação com movimentos mistos.
6. Adicionar teste HTTP do portal a confirmar que movimentos incoerentes não permitem servir o original nem descarregar ficheiros.
7. Auditar associações históricas antes de introduzir triggers ou constraints adicionais. Não criar unicidade global de recibos ou facturas sem definir primeiro a regra de negócio de reutilização entre projectos.

## 54.6. Estado

**Confirmado:** ReciboService protege cliente-recibo-factura; o serviço do Estúdio não protege cliente-factura-projecto; os cálculos de recebido incluem facturas associadas e recibos legados directos; a quitação controla a disponibilização do original no portal.

**Não demonstrado:** não há prova de dados históricos incoerentes nem de libertação indevida ocorrida.

**Acção nesta ronda:** documentação e proposta de testes apenas. Nenhuma lógica, migration ou dado foi alterado. Nenhuma chamada HML/produção foi efectuada. `main` permanece intocada.


# 55. Portal do cliente — cadeia de autorização dos ficheiros e ciclo de vida do token

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `VerificarTokenPortalCliente`, `PerfilArtistaService::gerarTokenPortal()`, `PortalClienteController`, rotas do portal e testes HTTP.

## 55.1. Cadeia de autorização confirmada

A leitura do código confirma estes controlos:
1. Todas as rotas do portal estão agrupadas sob `throttle:estudiomusica-portal` e `portal.cliente`.
2. O middleware lê o token exclusivamente do parâmetro da rota; não aceita `?token=`.
3. A base de dados guarda o SHA-256 do token, não o token em claro.
4. O token só é aceite enquanto `token_portal_expira_em > now()`.
5. O cliente é resolvido pela consulta Eloquent normal, que mantém o `SoftDeletes` e o tenant scope do modelo Cliente; depois o tenant é definido para o pedido.
6. O middleware limpa o cliente temporário e o TenantManager em `finally`, mesmo quando há excepções.
7. A listagem do portal filtra projectos por `cliente_id`.
8. Cada operação que recebe uma versão chama `autorizarVersao()`, que percorre versão → faixa → projecto e exige que o `cliente_id` do projecto coincida com o cliente autenticado.
9. Reprodução, download, comentário, aprovação e pedido de ajustes passam por essa autorização. O original ainda exige quitação e aceitação dos termos; sem isso, a reprodução tenta servir apenas a pré-visualização.

## 55.2. Ciclo de vida do token

`PerfilArtistaService::gerarTokenPortal()` cria um token aleatório com `Str::random(48)`, persiste apenas o seu SHA-256 e define a validade com `portal_token_validade_dias` (por omissão, 30 dias).

A geração de novo link substitui o hash e a expiração guardados no cliente. Portanto, o link anterior deixa de autenticar. O token é ao nível do cliente, não do projecto: o mesmo link lista todos os projectos associados àquele cliente. Isto parece coerente com o portal actual, mas significa que o link é uma credencial de acesso a todo o portal desse cliente, não apenas ao projecto que originou o envio.

O controller de geração obtém o cliente a partir do projecto e envia o link. Não foi encontrada uma autorização por projecto adicional no token; a separação é feita pelo cliente autenticado e pela relação do projecto.

## 55.3. Conclusão de segurança

**Não foi identificado nesta leitura um bypass directo de autorização de versão:** o token identifica um cliente, o tenant é definido antes do controller e a versão só é aceite quando o projecto pertence a esse cliente.

A cadeia de quitação/termos também está aplicada nos dois caminhos que podem servir o original: player e download. O middleware acrescenta `Cache-Control: private, no-store` e `Referrer-Policy: no-referrer` às respostas, reduzindo exposição acidental do token e cache partilhada.

## 55.4. Lacunas de testes a fechar

O teste `PortalRotasHttpTest` cobre resolução posicional dos parâmetros, limpeza do tenant, reprodução, ausência do ficheiro e entrega do original apenas com quitação e termos aceites. Nesta leitura não encontrei testes explícitos para:
- token expirado;
- token antigo depois de gerar um novo;
- cliente eliminado (SoftDeletes);
- tentativa de abrir uma versão pertencente a outro cliente da mesma empresa;
- tentativa de abrir uma versão de outra empresa;
- garantir 403/404 em todas as operações de versão, não apenas no fluxo de reprodução.

Adicionar estes testes é recomendado para fixar o contrato de segurança. Não implica que os controlos correspondentes estejam ausentes no código.

## 55.5. Estado e decisão

**Controlos confirmados:** hash do token, expiração, substituição/invalidação, tenant temporário, filtragem por cliente e autorização da versão através do projecto.

**Decisão:** manter o modelo actual de token ao nível do cliente, desde que o produto aceite explicitamente que um link dá acesso a todos os projectos desse cliente. Se for necessário partilhar apenas um projecto, isso exige um desenho diferente de credencial e escopo, não uma alteração improvisada no controller.

**Acção nesta ronda:** apenas documentação. Nenhuma lógica, migration, token real, dado ou configuração foi alterado. Nenhuma chamada HML/produção foi efectuada. `main` permanece intocada.


# 56. Armazenamento de áudio — caminhos privados, pré-visualizações e integridade entre empresa/faixa

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `VersaoAudioController`, `VersaoAudio`, `PreviewAudioService`, `GerarPreviewAudioJob`, `PortalClienteController`, migrations de `faixas_musicais` e `versoes_audio`, rotas e testes de upload/portal.

## 56.1. Controlos confirmados no caminho normal de upload

`VersaoAudioController::store()`:
- resolve a faixa por ID através do model `FaixaMusical`, que usa `BelongsToTenant`;
- valida rótulo e ficheiro, com limite de 51.200 KB;
- valida MIME detectado pelo conteúdo através de uma lista de formatos de áudio, em vez de confiar apenas na extensão;
- grava no disco `local`, em `estudiomusica/versoes-audio/{empresa_id}`, não no disco público;
- cria a versão usando o `empresa_id` da faixa;
- apaga o ficheiro se a criação da linha da versão falhar;
- despacha a geração da pré-visualização em segundo plano.

A rota de upload exige autenticação, tenant, subscrição activa, serviço Estúdio e a permissão `estudiomusica.upload-audio`. A permissão é atribuída a Administrador e Engenheiro, conforme o comentário da rota.

## 56.2. Pré-visualização

`PreviewAudioService` grava a pré-visualização em `estudiomusica/previews/{empresa_id}/{versao_id}.mp3`, com ficheiro temporário aleatório e movimento para o destino final apenas depois da conversão bem-sucedida.

O job recebe os IDs da versão e da empresa. Executa sem tenant e volta a filtrar a versão por ambos os valores antes de gerar o ficheiro. Isto evita que um ID isolado do job seja suficiente para processar uma versão de outra empresa.

A pré-visualização é guardada em `caminho_preview`; o portal serve-a a partir do disco privado. O original só é servido no portal quando o projecto está quitado e os termos estão aceites.

## 56.3. Protecção de acesso no portal e na equipa

O portal não recebe um caminho de ficheiro do utilizador: recebe o ID da versão, autoriza a relação versão → faixa → projecto → cliente e só depois usa o caminho persistido.

A equipa acede à reprodução por rota autenticada, tenant e permissão de leitura do Estúdio. A rota de upload está separada e exige permissão específica.

**Conclusão:** não encontrei neste percurso uma entrada HTTP que permita ao utilizador escolher directamente `caminho_ficheiro` ou `caminho_preview`. O caminho do original é gerado pelo armazenamento no upload; o caminho da pré-visualização é construído pelo serviço interno.

## 56.4. Lacuna de integridade persistente

As migrations criam:
- FK simples de `versoes_audio.empresa_id` para `empresas.id`;
- FK simples de `versoes_audio.faixa_musical_id` para `faixas_musicais.id`;
- FK simples de `faixas_musicais.empresa_id` para `empresas.id`;
- FK simples de `faixas_musicais.projeto_musical_id` para `projetos_musicais.id`.

Estas FKs garantem a existência dos registos relacionados, mas não impõem por si só que a empresa da versão seja a mesma empresa da faixa, nem que a empresa da faixa seja a mesma do projecto. O trait `BelongsToTenant` protege o percurso Eloquent normal, mas não substitui uma constraint relacional contra escritas SQL directas, bypasses ou futuras rotinas internas.

Não foi demonstrada qualquer linha incoerente na base de dados. Também não foi consultada base de dados de produção.

## 56.5. Testes existentes e lacunas

O teste `VersaoAudioStaffTest::test_upload_guarda_a_versao_e_pede_a_pre_visualizacao_em_segundo_plano` confirma upload, persistência no disco local e despacho do job com empresa correspondente.

Os testes de pré-visualização verificam geração, caminho por empresa/versão, ausência de temporários e falha sem FFmpeg. Os testes do portal cobrem isolamento entre artistas/empresas, token expirado e recusa de acesso a versões alheias.

Faltam testes específicos para:
1. impedir, ao nível da base de dados, uma versão cuja empresa difere da empresa da faixa;
2. impedir uma faixa cuja empresa difere da empresa do projecto;
3. impedir alteração de `empresa_id` ou `faixa_musical_id` de uma versão já criada, incluindo tentativas por SQL;
4. confirmar que um caminho legado malformado ou fora do prefixo privado nunca é servido como original ou pré-visualização;
5. testar as respostas e cabeçalhos de cache de player e download do original, não apenas da página do portal.

A ausência destes testes não prova, por si só, uma exploração possível no fluxo HTTP actual.

## 56.6. Correcção recomendada

1. Antes de criar constraints compostas, inventariar dados históricos e confirmar suporte em MySQL e SQLite. Não executar migração destrutiva nem alterar dados automaticamente.
2. Avaliar chaves únicas compostas e FKs compostas para assegurar `versao.empresa_id = faixa.empresa_id` e `faixa.empresa_id = projecto.empresa_id`, ou triggers equivalentes se a portabilidade e a estrutura actual assim o exigirem.
3. Tornar imutáveis, depois da criação, os campos de propriedade e localização da versão (`empresa_id`, `faixa_musical_id`, `caminho_ficheiro`), excepto numa operação administrativa explícita, auditada e com transferência segura de ficheiros.
4. Validar os prefixos de caminhos existentes antes de servir ficheiros legados; recusar caminhos absolutos, traversal e caminhos fora do prefixo de armazenamento privado esperado. Não corrigir caminhos silenciosamente.
5. Acrescentar testes de integridade MySQL e SQLite e testes HTTP de não exposição/cache dos originais.
6. Manter o disco privado; não criar ligações públicas directas para masters ou previews.

## 56.7. Estado

**Confirmado:** upload normal usa disco privado e prefixo por empresa; valida MIME e tamanho; o job restringe versão por empresa; preview tem caminho segregado por empresa e versão; o portal resolve a versão por autorização de cliente antes de servir o caminho.

**Lacuna confirmada:** as FKs actuais são simples e não impõem igualdade de empresa entre versão/faixa/projecto ao nível da base de dados.

**Não demonstrado:** não foi identificada uma rota HTTP que permita escolher o caminho físico; não há prova de caminhos maliciosos ou associações incoerentes em dados existentes; não foi observada exposição pública de ficheiros.

**Acção nesta ronda:** documentação e análise apenas. Nenhuma lógica, migration, ficheiro de áudio, configuração ou dado foi alterado. Nenhuma base de dados de produção nem endpoint HML/produção foi consultado. `main` permanece intocada.


# 57. Ciclo de vida dos masters — cascatas SQL não removem ficheiros e backup ainda é requisito operacional

**Data:** 14 de Dezembro de 2026  
**Âmbito:** `VersaoAudioController`, `VersaoAudio`, migrations de projectos/faixas/versões, rotas Estúdio e checklist de produção.

## 57.1. Não existe actualmente uma operação HTTP de apagar versão ou projecto

A leitura completa de `Modules/EstudioMusica/routes/web.php` não encontrou rotas DELETE para projectos, faixas ou versões de áudio. A gestão exposta permite criar projectos/faixas e alterar estados, mas não apagar masters pela interface normal identificada nesta auditoria.

`ProjetoMusical` usa `SoftDeletes`. Assim, apagar logicamente um projecto não activa as FKs `ON DELETE CASCADE`; as faixas e versões permanecem na base de dados e os ficheiros continuam no disco. Isto preserva o histórico, mas também significa que a política de retenção/arquivamento tem de ser definida explicitamente.

## 57.2. Apagamento físico em cascata deixa ficheiros órfãos

As migrations estabelecem:
- `faixas_musicais.projeto_musical_id` com `cascadeOnDelete()`;
- `versoes_audio.faixa_musical_id` com `cascadeOnDelete()`;
- `versoes_audio.empresa_id` com `cascadeOnDelete()`;
- `marcadores_audio.versao_audio_id` com `cascadeOnDelete()`.

O upload guarda o master no disco `local` e a pré-visualização é gerada em `estudiomusica/previews/{empresa_id}/{versao_id}.mp3`. Não foi encontrado observer, evento de modelo, serviço de eliminação ou rotina de limpeza que remova os dois ficheiros quando uma versão/faixa é eliminada fisicamente.

**Consequência confirmada pelo desenho:** uma eliminação SQL em cascata remove as linhas relacionadas, mas não apaga automaticamente os ficheiros do filesystem. O resultado provável é armazenamento órfão (master e preview), não remoção segura do conteúdo. Não foi demonstrado que tenha ocorrido uma eliminação física real.

## 57.3. Jobs e concorrência

O job `GerarPreviewAudioJob` recebe versão e empresa e volta a consultar por ambos. Se a versão já tiver sido apagada, não encontra registo e termina sem gerar preview. Porém, não existe no código analisado um mecanismo de limpeza que trate ficheiros já criados antes da eliminação.

O serviço de preview usa lock por versão e ficheiro temporário aleatório, removendo temporários em caso de falha. A auditoria ainda não demonstrou coordenação entre um eventual processo administrativo de eliminação e um job de preview já em execução; qualquer futura eliminação deve adquirir o mesmo lock ou implementar um protocolo equivalente antes de remover ficheiros.

## 57.4. Backups e recuperação

`docs/deploy-producao.md` exige que `storage/app/private` seja persistente, privado e incluído nos backups, e exige teste de restauração completa, incluindo acesso aos ficheiros. É uma checklist de preparação, não evidência de que exista actualmente um backup agendado, cifrado e restaurável.

A documentação operacional também indica que mudar `FILESYSTEM_DISK` para S3 não migra automaticamente ficheiros que continuam fixos no disco `local`. Logo, a alteração isolada de configuração não é um plano de migração nem garante continuidade dos masters.

Não foi consultada infraestrutura de produção, política real de backup, object storage ou cópia de segurança. Não se pode afirmar que os masters estejam actualmente protegidos por backups restauráveis.

## 57.5. Correcção recomendada

1. Manter a ausência de eliminação HTTP até existir política explícita de retenção, autorização e recuperação.
2. Implementar futuramente uma operação de eliminação/arquivamento através de serviço transaccional e auditável: marcar intenção, adquirir lock da versão, confirmar que não há job activo, remover master e preview, e só depois concluir a remoção lógica/física conforme política aprovada.
3. Preferir soft delete/arquivamento com período de retenção para masters; não usar cascata física como mecanismo de gestão de ficheiros.
4. Criar rotina de reconciliação em modo apenas leitura que compare caminhos referenciados na base de dados com ficheiros existentes, identificando órfãos e ficheiros em falta. A rotina não deve apagar nada automaticamente.
5. Antes de qualquer limpeza, gerar inventário, backup restaurável e relatório de impacto; exigir confirmação operacional explícita para eliminação definitiva.
6. Definir backup consistente de base de dados + `storage/app/private`, cifragem, retenção, cópia fora do ambiente e testes periódicos de restauro.
7. Testar falhas entre remoção do ficheiro e commit da base de dados, entre criação de versão e dispatch do job, e concorrência entre preview e eliminação.
8. Definir procedimento de migração para storage remoto com cópia, verificação de checksum, período de dupla leitura e rollback; não alterar apenas `FILESYSTEM_DISK`.

## 57.6. Estado

**Confirmado:** não foram encontradas rotas HTTP de eliminação de projectos/faixas/versões; projecto usa SoftDeletes; FKs físicas de faixas/versões usam cascata; os ficheiros são externos à base de dados; não foi encontrado mecanismo de limpeza associado à cascata; a checklist de produção exige backups privados e teste de restauro.

**Não demonstrado:** não há prova de que alguém tenha apagado fisicamente estes registos, de que existam ficheiros órfãos, ou de que os backups reais estejam ausentes. Não houve acesso a produção nem aos backups.

**Acção nesta ronda:** documentação e auditoria apenas. Nenhum ficheiro, registo, migration, backup ou configuração foi alterado. Nenhum comando destrutivo foi executado. `main` permanece intocada.


# 58. Integridade e recuperação de áudio — falhas absorvidas pelo serviço não activam retries da fila

**Data:** 15 de Dezembro de 2026  
**Âmbito:** `VersaoAudioController::store()`, `PreviewAudioService`, `GerarPreviewAudioJob`, `PortalClienteController::reproduzir()` e `VersaoAudioStaffTest`.

## 58.1. Falha de conversão é registada, mas considerada sucesso pelo worker

O serviço `PreviewAudioService::gerar()` executa FFmpeg e, quando o processo falha ou o ficheiro temporário não aparece, regista erro, apaga o temporário e devolve `null`. Também captura `Throwable`, regista a classe da excepção, apaga o temporário e devolve `null`. O timeout de espera pelo lock também é convertido em `null` por `garantir()`.

O job `GerarPreviewAudioJob` chama `garantir()` sem verificar o retorno e termina normalmente. Apesar de declarar `$tries = 2`, as falhas absorvidas pelo serviço não lançam excepção para o sistema de filas e, por isso, não activam uma nova tentativa automática. O teste `VersaoAudioStaffTest::test_sem_ffmpeg_a_pre_visualizacao_falha_em_silencio_e_sem_lixo` confirma precisamente que a falha sem FFmpeg devolve `null`, deixa `caminho_preview` vazio e não deixa ficheiros temporários.

**Conclusão:** o contador de tentativas não equivale a duas tentativas reais de conversão. Uma falha de FFmpeg pode deixar a versão sem preview e o job marcado como concluído, sem estado de falha da fila.

## 58.2. O portal tem recuperação por pedido, mas não garante recuperação automática

Quando o cliente reproduz uma versão ainda não quitada, `PortalClienteController::reproduzir()` chama novamente `PreviewAudioService::garantir()`. Se continuar sem preview, responde HTTP 503 com mensagem para tentar mais tarde ou contactar o estúdio.

Isto constitui uma segunda oportunidade de geração no pedido do cliente, protegida pelo lock por versão. Não é, contudo, uma recuperação agendada nem uma garantia de que a falha será corrigida: depende de novo pedido ao portal e de o problema de origem já estar resolvido. Se o FFmpeg continuar indisponível ou o original estiver ausente, a reprodução continuará indisponível.

## 58.3. O critério de preview pronto verifica existência, não integridade

`previewPronto()` considera o preview pronto quando `caminho_preview` está preenchido e o ficheiro existe no disco. Não verifica tamanho mínimo, descodificação, checksum, duração, codec nem relação entre o conteúdo do preview e o master.

A geração usa ficheiro temporário e move-o para o destino final apenas depois de FFmpeg indicar sucesso, o que evita escrever directamente um destino parcialmente convertido. Porém, a verificação posterior não detecta um ficheiro final truncado/corrompido que continue a existir, nem um preview antigo se o caminho ou o master forem alterados por uma operação interna futura.

Não foi encontrado fluxo HTTP normal para substituir o master de uma versão existente: cada upload cria uma nova versão. Assim, a possibilidade de preview desactualizado por substituição do master é uma lacuna de robustez para futuras operações internas, não um defeito reproduzido no fluxo normal actual.

## 58.4. Janelas de falha no upload e na persistência

O upload grava primeiro o master no disco local e depois cria o registo da versão. Se a criação do registo falhar, o controller tenta apagar o ficheiro, o que cobre a falha normal capturada por `Throwable`.

Depois da criação do registo, o controller despacha o job e envia a notificação, sem uma transacção/outbox que coordene estas operações com o registo e o ficheiro. Se o processo terminar abruptamente entre a gravação do master e a criação do registo, pode ficar um ficheiro sem referência na base de dados. Se o registo já tiver sido criado e o dispatch ou a notificação falhar, o master e a versão podem permanecer persistidos apesar de o pedido HTTP não terminar como sucesso. Uma repetição manual do upload poderá então criar uma segunda versão; não foi encontrado mecanismo de idempotência para impedir esse duplicado.

Estas são janelas de falha derivadas da ordem das operações; não foi observada ocorrência real nem executado teste de interrupção do processo.

## 58.5. Falha após mover preview

Depois de FFmpeg concluir, o serviço move o temporário para o destino final e só depois grava `caminho_preview` na versão. Se a gravação da base de dados falhar nesta última etapa, o ficheiro final pode permanecer no disco sem referência persistida. Uma execução posterior volta a gerar para o mesmo destino sob o lock e poderá substituí-lo, mas não existe reconciliação explícita para identificar esse órfão.

O código também não valida que o ficheiro temporário tenha tamanho superior a zero nem executa uma verificação independente de descodificação antes de o promover a destino final. O sucesso do processo FFmpeg e a existência do temporário são actualmente os critérios usados.

## 58.6. Lacunas de testes

O teste actual cobre geração bem-sucedida e falha por binário FFmpeg inexistente, incluindo ausência de temporários. Faltam testes para:
1. provar que uma falha de conversão é comunicada ao worker como falha recuperável, ou documentar explicitamente a política de não retry;
2. testar o job com falha FFmpeg e verificar tentativas, backoff, estado final e alerta operacional;
3. simular falha de dispatch depois de a versão estar persistida e assegurar que existe reconciliação/reprocessamento sem novo upload;
4. simular interrupção entre armazenamento do master e criação do registo, e detectar o ficheiro órfão;
5. simular falha ao guardar `caminho_preview` depois do move e reconciliar o preview sem referência;
6. rejeitar preview vazio/truncado ou não descodificável, e detectar preview cujo checksum/identidade não corresponde ao master;
7. confirmar resposta 503 do portal quando a geração falha e sucesso num pedido posterior depois de o FFmpeg recuperar;
8. verificar que pedidos simultâneos e jobs duplicados não produzem previews concorrentes nem substituem um preview validado.

## 58.7. Correcção recomendada

1. Separar falha recuperável de indisponibilidade esperada: o serviço deve expor resultado estruturado ou lançar uma excepção específica quando a geração falha por causa transitória, para que o job possa usar retries e backoff; não transformar ausência do master ou versão removida em retry infinito.
2. Definir política explícita de tentativas, backoff, timeout e `failed()`/alerta operacional; garantir que o worker só considera concluída uma geração quando o preview foi validado e persistido.
3. Usar uma outbox ou mecanismo de reconciliação para versões persistidas sem job despachado. A reconciliação deve poder reencaminhar o job de uma versão existente, sem pedir ao cliente que volte a carregar o master.
4. Introduzir inventário em modo apenas leitura para masters sem registo, previews sem referência e versões sem ficheiro; nunca apagar automaticamente ficheiros encontrados.
5. Validar o artefacto temporário antes do move (tamanho positivo e probe/descodificação), calcular checksum e persistir metadados que permitam confirmar a identidade do master e a versão do pipeline de conversão.
6. Manter o lock por versão e assegurar cache partilhada em múltiplos workers/instâncias; não remover nem substituir um preview validado sem coordenação.
7. Avaliar idempotência do upload para evitar versões duplicadas quando o cliente repete o pedido após falha posterior ao commit.
8. Acrescentar testes de falha em cada fronteira entre filesystem, base de dados, fila e notificação, incluindo execução concorrente e recuperação.

## 58.8. Estado

**Confirmado no código e teste:** falhas de FFmpeg, excepções de conversão e timeout de lock podem resultar em `null`; o job não verifica o retorno e termina normalmente; o teste existente confirma falha silenciosa sem FFmpeg; o portal tenta gerar novamente quando o cliente reproduz e devolve 503 se não conseguir; o preview pronto é determinado por caminho preenchido e existência do ficheiro.

**Risco de desenho confirmado:** janelas entre filesystem, base de dados, dispatch e notificação; falha após move antes de persistir o caminho; falta de validação independente de integridade do artefacto e falta de reconciliação automática.

**Não demonstrado:** não foram encontrados masters ou previews corrompidos, órfãos reais, duplicados causados por retry, nem falhas reais de worker. Não foi feita consulta à base de dados de produção nem executado FFmpeg de produção.

**Acção nesta ronda:** análise e documentação apenas. Nenhuma lógica, migration, ficheiro de áudio, configuração ou dado foi alterado. Nenhum job foi despachado e nenhum endpoint HML/produção foi chamado. `main` permanece intocada.


# 59. Fiabilidade operacional das filas — configuração coerente, recuperação parcial e lacunas de observabilidade

**Data:** 15 de Dezembro de 2026  
**Âmbito:** `config/queue.php`, `.env.example`, `CoreServiceProvider`, comandos de recuperação da Outbox, documentação operacional e testes do scheduler.

## 59.1. Ligação, persistência e tempos

A configuração de filas usa `QUEUE_CONNECTION=database` como valor de exemplo e o driver `database` tem:
- tabela `jobs` por omissão;
- `retry_after` configurável por `DB_QUEUE_RETRY_AFTER`, com default de 960 segundos;
- `after_commit=true` por omissão.

O `.env.example` fixa `DB_QUEUE_RETRY_AFTER=960`. O guia de produção exige que este valor seja superior ao maior timeout de job conhecido (900 segundos) e recomenda workers persistentes com `--timeout=900`. A documentação operacional do CORE-07 também exige Supervisor/systemd, cache partilhada para locks e classificação prévia da fila.

O job de preview do Estúdio declara timeout de 300 segundos e duas tentativas. O README contém um comando genérico `queue:work --tries=3 --max-time=3600`, sem explicitar `--timeout=900`; o guia de produção é mais específico e exige o timeout do worker. Esta diferença documental pode levar a uma instalação a copiar o comando simplificado do README sem aplicar os parâmetros de produção.

**Importante:** os 960/900 segundos são valores configurados/documentados, não medições de workers em execução. A configuração real de produção não foi consultada.

## 59.2. Reinício e recuperação de jobs

O driver database mantém os jobs pendentes na tabela, pelo que o reinício do processo worker não equivale, por si só, a apagar a fila. A documentação manda manter workers persistentes e executar `queue:restart` após deployment.

O mecanismo automático `notifications:recover` corre a cada minuto. Recupera notificações pendentes/retry paradas e identifica leases de processamento abandonados. Quando o worker foi interrompido durante uma tentativa cujo resultado externo é desconhecido, a rotina marca `unknown_result` e não reenvia automaticamente, para evitar duplicar uma mensagem possivelmente já entregue.

Este mecanismo é específico da Outbox de notificações. Não é um recuperador genérico de todos os jobs Laravel, nem reencaminha automaticamente jobs falhados de preview, faturação ou outras filas.

## 59.3. Jobs falhados, intervenção e retenção

A configuração usa `database-uuids` para persistir falhas em `failed_jobs`. O README indica `queue:failed` para consulta e revisão manual; o Laravel disponibiliza intervenção manual para reprocessamento. Não foi encontrado mecanismo geral que volte a executar automaticamente todos os registos de `failed_jobs`.

O Core agenda `queue:prune-failed --hours=720` diariamente às 03:40 (fuso da aplicação), com locks `withoutOverlapping` e `onOneServer`. O valor é configurável por `CORE_JOBS_FALHADOS_RETENCAO_HORAS`; zero desactiva a limpeza. O teste `ManutencaoEComandosDestrutivosTest::test_agenda_a_limpeza_diaria_de_jobs_falhados` confirma a expressão e o limite de 720 horas no scheduler.

A limpeza remove o histórico de jobs falhados com idade superior ao limite; não é uma recuperação. Se não houver triagem antes da retenção, perde-se o registo operacional necessário para análise/retry manual. A configuração de 30 dias deve ser validada face aos tempos reais de detecção, resposta e obrigações de auditoria; não deve ser reduzida sem política aprovada.

## 59.4. Observabilidade: o que existe e o que não está provado

Existe monitorização por logs para estados específicos da Outbox: abandonadas, dead letters e resultados desconhecidos. O comando emite mensagens de aviso com contagens e orienta para comandos de revisão.

O guia de produção exige monitorizar pendentes, falhados, duração, tentativas, Outbox e erros, mas isso é um requisito operacional, não prova de que exista actualmente dashboard, alerta externo, escalonamento ou responsável de turno.

No listener `JobFailed` analisado no `CoreServiceProvider`, o Core limpa o contexto de tenant e o team resolver do Spatie entre jobs. Não foi encontrado aí um alerta geral com identificação segura do tipo de job, duração, tentativas e fila. A ausência de um listener central não prova que o fornecedor de infraestrutura não tenha monitorização externa; essa infraestrutura não foi consultada.

## 59.5. Testes e lacunas

O teste de manutenção verifica o agendamento da limpeza de falhados. Os documentos descrevem os valores de produção e o fluxo de recuperação da Outbox. Não foi encontrada evidência, nesta leitura, de testes de integração que demonstrem:
1. um worker a ser terminado durante um job e o comportamento real após o período `retry_after`;
2. job database pendente a sobreviver a reinício do processo e a ser executado por worker substituto;
3. job genérico em falha a ficar disponível para triagem e retry manual sem duplicar efeitos;
4. retenção de `failed_jobs` a preservar registos dentro do prazo e eliminar apenas os expirados;
5. alerta operacional quando a fila acumula pendentes, aumenta a idade do job mais antigo ou cresce a taxa de falhas;
6. coerência entre o comando de worker do README e os parâmetros obrigatórios do guia de produção;
7. validação de que todas as instâncias usam a mesma ligação database/cache e a mesma configuração de fila.

## 59.6. Correcção recomendada

1. Unificar o comando de worker documentado: o README deve remeter para os parâmetros do guia de produção, sem sugerir um comando incompleto como configuração de produção.
2. Manter `retry_after` acima do maior timeout efectivo e garantir que o timeout do worker/job é inferior; validar também o comportamento de jobs com timeouts próprios.
3. Definir triagem periódica de `failed_jobs` antes da retenção: classificar, corrigir causa, decidir retry ou encerramento e registar responsável/resultado. Não reprocessar em massa.
4. Manter a recuperação da Outbox separada da recuperação genérica de jobs; nunca reenviar automaticamente estados `unknown_result` sem reconciliação do efeito externo.
5. Criar alertas externos com métricas agregadas e sem payloads privados: idade do job mais antigo, pendentes por fila, falhas por classe, retries, jobs em execução e falhas do scheduler.
6. Testar reinício de worker, timeout, retry, falha permanente, retry manual e retenção em ambiente isolado com efeitos externos simulados.
7. Antes de activar workers em qualquer ambiente com dados reais, classificar jobs pendentes por tipo, empresa, idempotência e efeito externo; não iniciar processamento às cegas.
8. Confirmar no ambiente-alvo Supervisor/systemd, cron, cache partilhada, permissões, logs, alertas e versões de configuração; documentação no repositório não substitui esta verificação.

## 59.7. Estado

**Confirmado no repositório:** driver database; `retry_after=960` por omissão e no exemplo; `after_commit=true`; documentação de worker `--timeout=900`; job de preview timeout 300; armazenamento de falhados em `database-uuids`; scheduler diário de retenção de 720 horas; recuperação automática específica da Outbox; limpeza do contexto de tenant nos eventos de ciclo de job.

**Lacuna documental confirmada:** o comando genérico do README não explicita `--timeout=900`, ao contrário do guia de produção. A retenção de falhados é limpeza e não retry. A recuperação da Outbox não cobre genericamente os restantes jobs.

**Não demonstrado:** estado real dos workers, cron, Supervisor/systemd, fila de produção, falhas reais, dashboard/alertas externos, política de triagem e execução efectiva do scheduler no ambiente-alvo. A informação histórica de seis jobs pendentes e zero falhados referia-se apenas ao Codespace observado anteriormente e não foi revalidada nesta ronda.

**Acção nesta ronda:** leitura do repositório e documentação. Nenhum worker, scheduler ou job foi executado. Nenhum job pendente foi processado, nenhum registo foi apagado, nenhuma base de dados ou endpoint de produção/HML foi consultado. Nenhuma lógica ou configuração foi alterada. `main` permanece intocada.


# 60. Idempotência e efeitos duplicados — pagamentos, recibos, AGT e notificações

**Data:** 15 de Dezembro de 2026  
**Âmbito:** webhook ProxyPay, `PagamentoService`, `ReciboService`, submissões AGT/SAF-T, Outbox do Core e notificações directas do Estúdio.

## 60.1. ProxyPay: inbox durável e deduplicação pelo corpo bruto

O controller valida a autenticidade antes de receber o pedido (middleware HMAC) e guarda o corpo autenticado em `webhook_eventos` antes de responder 2xx. A coluna `chave_evento` é única e calculada como SHA-256 de `gateway + newline + corpo bruto`. Se o corpo já existir, incrementa `recebimentos`; eventos em estados finais são respondidos como duplicados sem novo processamento. Se não conseguir guardar, responde 503 para o gateway repetir.

O job transporta apenas o ID do evento, não serializa o corpo, referência ou valor na fila. Tem cinco tentativas e backoff [10, 30, 60, 300, 900]. Falhas internas são convertidas numa excepção genérica e o estado fica `falhado`; falhas de interpretação ou de regra de negócio passam para revisão manual. O comando `subscricoes:reconciliar` reencaminha eventos recebidos/falhados com idade mínima e limite de tentativas.

**Limite da chave:** a deduplicação é por bytes exactos do corpo. O mesmo evento lógico enviado com espaços, ordem de propriedades JSON ou representação textual diferente produz outro hash e outro registo. A protecção final do pagamento reduz o risco de efeito financeiro duplicado, mas não evita a multiplicação de eventos e jobs para variantes do mesmo evento lógico. Recomenda-se confirmar se o contrato ProxyPay disponibiliza um identificador de evento estável; se não, definir uma chave semântica segura com gateway, referência, valor e identificador de transacção do fornecedor, sem colapsar pagamentos legítimos distintos.

## 60.2. Pagamento: efeito financeiro protegido por lock transaccional

`PagamentoService::confirmar()` reabre o pagamento com `lockForUpdate()` dentro de transacção. Se outro worker já o confirmou, a segunda execução devolve o registo sem estender novamente a subscrição. O serviço também bloqueia a subscrição e a empresa ao calcular a extensão, protegendo pagamentos diferentes que chegam em simultâneo e poderiam sobrescrever dias pagos.

A confirmação valida gateway, estado, expiração e valor recebido. Um webhook atrasado não reactiva automaticamente uma referência expirada/falhada; exige reconciliação manual. Os testes de `WebhookInboxTest` cobrem webhook repetido sem duplicar o evento nem prolongar a subscrição, bem como reconciliação de evento guardado.

**Conclusão:** a protecção do efeito financeiro é mais forte do que a deduplicação do evento bruto. A concorrência de dois corpos diferentes para a mesma referência deve continuar coberta por teste explícito com execução concorrente real em MySQL, além do teste sequencial existente.

## 60.3. Recibos: idempotência disponível, mas depende do chamador

`ReciboService::emitir()` e `emitirRegularizacao()` aceitam `chaveIdempotencia` opcional. Quando fornecida, o serviço:
- calcula hash dos dados semânticos do pedido (tipo, empresa, cliente, valor, meio, factura e mecanismo SAF-T);
- pesquisa a chave antes da emissão e volta a pesquisá-la depois de bloquear a factura;
- compara o hash e só devolve um recibo existente se estiver emitido e corresponder exactamente ao mesmo pedido;
- trata conflito de unicidade da chave e recupera o recibo existente;
- mantém emissão, numeração, hash e assinatura dentro da mesma transacção.

Isto protege repetições com a mesma chave e pedido. A chave ser opcional significa que uma repetição sem chave pode iniciar outra emissão. A validação do saldo da factura limita o total recebido, mas não substitui idempotência: numa factura parcialmente paga ainda pode existir saldo para um segundo recibo duplicado. É necessário confirmar que cada fluxo de pagamento/retry que possa repetir a operação gera e persiste uma chave estável antes da primeira chamada. A auditoria desta ronda não provou que todos os chamadores façam isso.

## 60.4. Submissões AGT e SAF-T

`EnviarSubmissoesAgtJob` implementa `ShouldBeUnique`, com chave por empresa, duração de 120 segundos, timeout de 90 e uma tentativa. O serviço usa lock partilhado por empresa e envia apenas submissões pendentes. Para submissões com UUID, agrupa os documentos do mesmo lote; em falhas de transporte mantém UUID e timestamp para repetir o mesmo pedido. Um reenvio manual exige ausência de `request_id` e, para payload divergente, confirmação explícita de que o documento não consta no portal AGT. Com requestID existente, a regra é consultar o pedido original, nunca criar outra submissão para o mesmo documento.

O job SAF-T é único por empresa e período, timeout 600 e `uniqueFor=900`. A versão publicada anterior é movida para histórico antes da publicação da nova versão validada; resultados sem validação ou rejeitados ficam em diagnóstico, não substituem o ficheiro publicado.

**Limite:** `ShouldBeUnique` e locks dependem de cache partilhada e da configuração operacional correcta. O código usa essa protecção, mas não prova a configuração real de todas as instâncias em produção. A auditoria não chamou a AGT nem gerou/exportou SAF-T.

## 60.5. Outbox do Core: idempotência e tratamento conservador de incerteza

`NotificationDispatcher` identifica uma notificação por empresa, canal e `idempotency_key`. A mesma chave com destinatário, payload ou fornecedor diferente é rejeitada. Só a criação inicial agenda o job; a recuperação periódica trata linhas pendentes cujo dispatch se perdeu.

`NotificationProcessor` reclama a linha com lock transaccional e token de lease. Uma mensagem aceite pelo fornecedor nunca volta a ser enviada. Timeout ou resultado indeterminado vai para `unknown_result`, sem retry automático; lease abandonado também não é reenviado sem reconciliação. Erros classificados como recuperáveis seguem política de retry/backoff. O desenho privilegia evitar duplicados quando não é possível saber se o fornecedor aceitou a mensagem.

No Estúdio, os lembretes de sessão usam a Outbox com chave determinística por sessão, janela, destinatário e conteúdo. Porém, vários outros avisos continuam a chamar directamente `EnviarMensagemClienteJob` (actualização de projecto/faixa, link do portal, nova demo, conclusão, decisões e reclamações). Esse job tem três tentativas e backoff [60, 300], mas não tem chave de idempotência persistida nem identificador de operação no fornecedor. Se um fornecedor aceitar a mensagem e a ligação falhar antes de a aplicação receber confirmação, um retry pode duplicar o envio. No e-mail, qualquer excepção de `Mail::raw()` é tratada como falha e pode provocar retry; não há tratamento específico de resultado indeterminado do transporte SMTP.

**Conclusão:** a Outbox reduz substancialmente o risco para fluxos que a usam, mas não cobre ainda todos os avisos do Estúdio. O caminho directo continua sujeito a entrega duplicada em resultados ambíguos.

## 60.6. Lacunas e testes necessários

1. Teste concorrente MySQL: dois webhooks distintos (mesma referência/valor) processados em paralelo confirmam o pagamento uma única vez e não somam dias duas vezes.
2. Teste de eventos semanticamente iguais com corpos JSON diferentes: medir duplicação de inbox e garantir um único efeito financeiro.
3. Confirmar no contrato ProxyPay a existência e estabilidade de um ID próprio de evento/transacção antes de alterar a chave.
4. Inventariar todos os chamadores de `ReciboService` e provar que cada retry de uma operação de pagamento reutiliza a mesma chave idempotente; identificar fluxos legítimos sem chave.
5. Testar concorrência e conflito da chave de recibo em MySQL, incluindo mesma chave com pedido diferente e factura parcialmente paga.
6. Verificar a constraint única efectiva da Outbox em todas as migrations suportadas e testar duas inserções simultâneas com a mesma chave.
7. Migrar gradualmente os avisos directos do Estúdio para a Outbox, com chaves determinísticas baseadas no evento de negócio; não derivar chave só do texto se eventos repetidos forem legítimos.
8. Para e-mail/SMTP e canais externos, documentar se o fornecedor suporta idempotency key ou consulta por message ID. Sem isso, timeout depois da aceitação deve ser tratado como resultado desconhecido, não como falha segura para retry.
9. Manter a política de não reenviar automaticamente `unknown_result` sem reconciliação; não trocar prevenção de duplicados por retries agressivos.

## 60.7. Estado

**Confirmado no código/testes:** inbox ProxyPay com hash do corpo bruto e unicidade; job de webhook apenas com ID; lock transaccional do pagamento e protecção contra extensão duplicada; idempotência opcional e hash do pedido em recibos; jobs únicos e lock por empresa para submissão AGT; job SAF-T único por empresa/período; Outbox idempotente com lease e estado desconhecido; lembretes de sessão do Estúdio usam Outbox; outros avisos do Estúdio usam job directo com retries.

**Riscos de desenho confirmados:** deduplicação ProxyPay por corpo bruto não por ID semântico do evento; recibos podem ser repetidos se o chamador não fornecer chave; notificações directas do Estúdio podem repetir depois de aceitação externa ambígua; protecções de unicidade distribuída dependem de cache partilhada.

**Não demonstrado:** ocorrência real de cobrança duplicada, recibo duplicado, submissão duplicada na AGT ou mensagem duplicada; suporte de idempotency key por ProxyPay/SMTP/fornecedores de mensagens; execução concorrente real em MySQL nesta ronda; cobertura de todos os chamadores de ReciboService.

**Acção nesta ronda:** leitura do código e testes existentes. Nenhum webhook foi enviado, pagamento confirmado, recibo emitido, job executado, mensagem enviada, pedido AGT submetido ou SAF-T gerado. Nenhuma migration/lógica foi alterada. `main` permanece intocada.


# 61. Concorrência transaccional — locks, ordem de acesso e testes MySQL

**Data:** 15 de Dezembro de 2026  
**Âmbito:** emissão fiscal, recibos, movimentos de stock, pagamentos, agendamento de sessões e concorrência real em processos separados.

## 61.1. Emissão de facturas: serialização e testes de concorrência real existentes

`FaturaService::emitir()` abre uma transacção com até cinco tentativas, relê a factura por empresa com `lockForUpdate()`, devolve a mesma factura se já estiver emitida e só depois valida, recalcula, reserva numeração, lê o hash anterior e assina. A emissão e os movimentos de stock da FT decorrem na mesma transacção. Cada saída de stock recebe chave determinística `fatura:{id}:linha:{id}`.

`NumeracaoService::proximoNumero()` bloqueia a série antes de incrementar `ultimo_numero`. A criação concorrente da primeira série usa a constraint única e, em caso de conflito, relê a série com lock. A leitura do hash anterior usa locking read, evitando snapshot desactualizado em MySQL REPEATABLE READ.

Existe `EmissaoConcorrenciaRealTest`, opt-in por `SAAS1_CONCORRENCIA_REAL=1`, exclusivo de MySQL com nome de base contendo `test`, e com processos PHP independentes:
- oito facturas diferentes emitidas em paralelo têm de produzir numeração 1..8 sem lacunas e cadeia de hash contínua;
- seis processos a emitir a mesma factura têm de obter o mesmo documento e consumir apenas um número.

**Conclusão:** a numeração e a emissão têm testes de concorrência real, não apenas testes sequenciais. Estes testes não foram executados nesta ronda; a existência do teste não equivale a CI verde.

## 61.2. Recibos: unicidade concorrente demonstrada por testes dedicados

`ReciboService` usa transacção com até cinco tentativas. Com factura de origem, bloqueia a factura, volta a consultar a chave idempotente sob lock e valida o saldo. Sem factura, a constraint única por empresa/chave é a barreira final. Em conflito de unicidade, recupera o recibo e compara o hash semântico do pedido; chave reutilizada com dados diferentes não deve ser aceite.

Existe `ReciboIdempotenciaConcorrenciaRealTest`, com processos independentes MySQL, que cobre:
- dois processos com a mesma chave, sem factura, obtêm o mesmo recibo e deixam uma única linha;
- dois processos com a mesma chave e factura obtêm o mesmo recibo e deixam uma única linha.

**Limite:** os testes cobrem a mesma chave e o mesmo pedido. Não demonstram que chamadores sem chave sejam seguros contra repetição, nem cobrem todos os conflitos de chaves diferentes para a mesma factura.

## 61.3. Stock: bloqueio forte por empresa, armazém e saldo

`ArmazemStockService` executa entrada, saída e ajuste dentro de transacções com até três tentativas. `prepararOperacao()` bloqueia primeiro a empresa, depois o armazém e por fim a linha de saldo. A empresa é deliberadamente o lock abrangente que serializa as operações da primeira versão e evita corridas na criação do saldo e na verificação da chave idempotente. A linha de saldo também é lida com `lockForUpdate()`. A escrita do movimento, actualização do saldo físico e actualização da projecção legada decorrem na mesma transacção.

Quando a chave idempotente é fornecida, o serviço valida armazém, produto, tipo, motivo e quantidade/saldo esperado antes de devolver o movimento anterior. A chave nula deixa a operação sem deduplicação de negócio, embora o lock evite perda de actualizações concorrentes.

`FaturaService` passa uma chave por factura/linha ao registar saída. O `StockService` legado encaminha para o serviço de armazém e mantém a projecção agregada compatível.

**Limite operacional:** o lock por empresa é simples e seguro, mas reduz paralelismo entre produtos e armazéns da mesma empresa. Não encontrei, nesta ronda, um teste dedicado de concorrência real para stock. Recomenda-se teste MySQL com duas saídas concorrentes para o mesmo saldo, duas chaves iguais, e operações em produtos/armazéns diferentes; qualquer optimização futura para locks por produto exige preservar uma ordem global de locks e provar a criação concorrente do saldo.

## 61.4. Pagamentos: ordem de locks e protecção contra perda de dias

`PagamentoService::confirmar()` bloqueia pagamento, subscrição e empresa dentro da mesma transacção. O lock na empresa serializa pagamentos diferentes que poderiam ler a mesma data de expiração e sobrescrever a extensão. O serviço verifica novamente o estado depois do lock e não aplica novamente um pagamento já confirmado. A notificação é enviada depois do commit, de modo que uma falha de e-mail não desfaz a confirmação financeira.

**Limite:** o código mostra a ordem de locks pagamento → subscrição → empresa. A auditoria não identificou nesta ronda um teste de concorrência real com dois pagamentos diferentes da mesma empresa confirmados em processos MySQL separados. Esse cenário deve ser coberto para provar que ambos os períodos pagos são somados, sem perda de dias. Deve também ser testada a corrida entre cancelamento da renovação e confirmação do webhook, cuja regra está implementada sob lock.

## 61.5. Sessões de Estúdio: controladores bloqueiam, serviço isolado não garante

`AgendamentoService::criarSessao()` bloqueia a sala dentro da transacção antes de verificar sobreposição e criar a sessão. `reagendar()` bloqueia sessão e sala antes de verificar conflito. Nos controladores HTTP, check-in, check-out e cancelamento são envolvidos em transacção e a sessão é relida com `lockForUpdate()`; a cobrança após check-out também relê/bloqueia a sessão e é descrita como idempotente.

Os métodos `registrarCheckIn()`, `registrarCheckOut()` e `cancelar()` no serviço, porém, actualizam o model recebido e não fazem eles próprios a releitura bloqueante. A protecção actual depende, portanto, do chamador respeitar o protocolo transaccional do controller. Uma chamada directa a estes métodos por job, comando, listener ou outro serviço não herda automaticamente essa protecção.

Isto confirma e aprofunda a lacuna de fronteira de serviço já registada na secção 53: não é prova de corrida explorável no fluxo HTTP actual, mas é um risco de manutenção/integração futura. A solução deve centralizar o lock e a releitura no próprio serviço, sem duplicar transacções nos controladores. Antes de alterar, inventariar todos os chamadores e os testes existentes.

## 61.6. Deadlocks, retries e ordem global

Foram encontrados retries transaccionais em FaturaService (5), ReciboService (5), ArmazemStockService (3) e operações de abatimento (5). Retries ajudam em deadlocks/erros transitórios que o driver identifica, mas não substituem ordem consistente de locks. Os fluxos têm ordens locais diferentes por natureza; antes de unificar ou alterar a ordem, é necessário mapear as relações que podem ser bloqueadas simultaneamente.

Pontos para uma matriz de locks e testes:
1. Fatura → série → hash anterior → empresa/stock → saldo/armazém.
2. Recibo → factura → série → hash anterior.
3. Abatimento FA/FT: confirmar a ordem exacta dos dois locks de factura por ID ascendente em todos os caminhos, e verificar se as chamadas a ReciboService introduzem locks adicionais na mesma ordem.
4. Pagamento → subscrição → empresa.
5. Stock: empresa → armazém → saldo.
6. Sessão → sala → factura/recibo, conforme o fluxo de cobrança.

A regra do serviço de abatimento de bloquear FA e FT por ordem de ID é uma defesa explícita contra deadlocks; não se deve reordenar sem preservar essa propriedade.

## 61.7. Lacunas de cobertura identificadas

1. Executar, em MySQL descartável, os testes já existentes `EmissaoConcorrenciaRealTest`, `ReciboIdempotenciaConcorrenciaRealTest` e `AgtTimeoutConcorrenciaRealTest`, com opt-in explícito; recolher os resultados reais de CI.
2. Criar teste concorrente de dois pagamentos distintos da mesma empresa, verificando soma integral dos períodos.
3. Criar teste concorrente de movimentos de stock no mesmo saldo, incluindo insuficiência de stock, chave idempotente repetida e falha/rollback.
4. Criar teste de concorrência de duas sessões na mesma sala e de reagendamento contra nova reserva.
5. Cobrir check-in/check-out/cancelamento através do serviço em processos concorrentes, não apenas via controller.
6. Inventariar os chamadores não HTTP de `AgendamentoService` e reforçar a fronteira de serviço.
7. Testar abatimentos FA→FT concorrentes e ordens cruzadas de duas operações sobre as mesmas facturas.
8. Verificar constraints únicas efectivas das tabelas de saldo/movimento e séries nas migrations suportadas.
9. Recolher deadlock/lock-wait metrics em ambiente de teste controlado; não extrapolar para produção sem telemetria.

## 61.8. Estado

**Confirmado no código:** bloqueios e transacções na emissão de FT, numeração, recibos, pagamentos, stock, criação/reagendamento de sessões; controladores HTTP de sessão envolvem check-in/check-out/cancelamento em transacções com lock; operações fiscais e de stock têm retries configurados.

**Confirmado como cobertura existente:** testes MySQL com processos PHP independentes para oito emissões simultâneas, seis emissões da mesma factura e duas emissões de recibo com a mesma chave (com e sem factura); teste real de corrida timeout/resposta final AGT. São opt-in e exclusivos de MySQL de testes.

**Lacunas confirmadas:** métodos de transição de estado do AgendamentoService dependem de o chamador fazer lock; não foi encontrado teste de concorrência real dedicado a stock, pagamentos concorrentes diferentes ou transições de sessão; ainda não se executaram os testes opt-in nesta ronda.

**Não demonstrado:** deadlock real em produção, perda real de stock/dias pagos, dupla cobrança ou numeração duplicada; falha dos testes existentes; saturação causada pelo lock abrangente da empresa.

**Acção nesta ronda:** leitura de código, controladores, worker e testes existentes. Nenhum teste foi executado, nenhuma operação de base de dados foi feita, nenhuma lógica/migration foi alterada, nenhum PR foi criado e `main` permanece intocada.


# 62. Constraints únicas e integridade multi-tenant nas migrations

**Data:** 15 de Dezembro de 2026  
**Âmbito:** séries, facturas, notas, recibos, submissões AGT, Outbox, stock, inventários e compras.

## 62.1. Constraints únicas fiscais

- `series`: unique `(empresa_id, tipo_documento, ano, prefixo)`. A numeração de documentos é também unique `(serie_id, numero_sequencial)` nas facturas, notas e recibos. Isto impede repetir o número sequencial dentro da mesma série, mas permite séries distintas por prefixo no mesmo ano/tipo.
- `recibos`: unique `(empresa_id, chave_idempotencia)`, adicionada na migration `2026_12_13_000003_adicionar_idempotencia_recibos`. A chave é nullable: em MySQL, múltiplos NULL são permitidos, pelo que recibos sem chave continuam possíveis e não são deduplicados por esta constraint. O índice não substitui a obrigação de o chamador reutilizar a mesma chave em retries.
- `notification_outbox`: unique `(empresa_id, idempotency_key, channel)`; UUID também único. A tabela de tentativas tem unique `(notification_outbox_id, attempt_number)` e FK composta `(notification_outbox_id, empresa_id)` para o registo Outbox. Esta última impede associar uma tentativa a uma notificação de outra empresa.
- `webhook_eventos`: `chave_evento` é globalmente unique e calculada pelo código a partir do gateway e corpo bruto. Não inclui empresa porque a inbox é resolvida antes de a associação ao pagamento ser confirmada.
- `agt_submissoes`: unique `(documento_type, documento_id)`, global para o par polimórfico. Evita duas submissões para o mesmo model/documento, mas não prova por FK que `empresa_id` corresponde à empresa do documento referido.
- `agt_series_reconciliacoes`: unique `(serie_id, resposta_hash)`, impedindo guardar duas vezes o mesmo snapshot de resposta para a série.

## 62.2. Stock e inventários: protecção estrutural mais completa

As migrations de Armazém criam unique `(empresa_id, armazem_id, produto_id)` em saldos e unique `(empresa_id, chave_idempotencia)` em movimentos. A migration `2026_11_18_000001_proteger_tenant_stock_inventarios` acrescenta FKs compostas para exigir que armazém, produto, inventário, linha e contagem pertençam à mesma empresa e ao mesmo inventário, conforme a relação.

A migration executa verificações prévias de dados existentes e interrompe-se se encontrar referências cruzadas; não tenta corrigir nem apagar os dados automaticamente. As FKs compostas de stock também protegem saldos, movimentos e mínimos contra referências a armazém/produto de outra empresa.

**Conclusão:** este é um exemplo de garantia multi-tenant no próprio motor SQL, não apenas no Eloquent.

## 62.3. Facturas, notas e recibos: FKs simples deixam coerência de tenant fora da constraint

Nas migrations base:
- factura tem FKs independentes para `empresa_id`, `serie_id` e `cliente_id`;
- nota de crédito/débito tem FKs independentes para empresa, série, cliente e factura original;
- recibo tem FKs independentes para empresa, série, cliente e factura opcional.

A migration `2026_10_09_000010_endurecer_imutabilidade_linhas_series_e_fks` protege imutabilidade das linhas e séries e altera a eliminação da empresa para RESTRICT nos documentos fiscais. Não acrescenta FKs compostas que obriguem série/cliente/factura a pertencer à mesma empresa do documento.

A migration `2026_11_10_000025_integridade_abatimentos_e_fks_fiscais` protege explicitamente os dois documentos ligados por um abatimento, mas não cria constraints compostas gerais para todas as relações factura/nota/recibo.

**Impacto:** uma escrita directa à base de dados, ou um novo caminho de código que não execute as validações dos serviços, pode construir relações com IDs válidos mas de empresas diferentes. A FK simples confirma que cada ID existe; não confirma que os registos pertencem ao mesmo tenant. Isto não demonstra que o fluxo HTTP actual aceite esses dados, nem que existam registos cruzados na base de dados.

**Acção recomendada para a fase de correcção:** estudar FKs compostas `(empresa_id, serie_id)`, `(empresa_id, cliente_id)` e, quando aplicável, `(empresa_id, fatura_id)`. Exige primeiro índices únicos correspondentes nas tabelas referenciadas e uma auditoria de dados legados. Não aplicar constraints cegamente: as relações polimórficas e os documentos históricos requerem tratamento próprio.

## 62.4. Compras e pagamentos a fornecedores: integridade multi-tenant incompleta

As migrations de compras declaram `empresa_id`, `fornecedor_id`, `compra_id` e `produto_id` com FKs simples. Existem unique `(empresa_id, numero)` em compras, `(empresa_id, nif)` em fornecedores e unique `(empresa_id, chave_idempotencia)` em pagamentos de compra.

Contudo, as FKs simples não garantem na base de dados que fornecedor, compra e produto associados pertençam todos à empresa indicada. A migration de idempotência de pagamentos acrescenta a chave e o hash do payload, mas não fecha essa coerência de tenant. Também não foi identificada, nas migrations consultadas, FK composta entre pagamento e compra por empresa.

**Impacto:** a unicidade da chave impede repetição dentro da empresa, mas não impede por si só uma associação cruzada se uma escrita ignorar a validação da aplicação. É uma lacuna estrutural a tratar separadamente da idempotência.

## 62.5. Submissões AGT: unicidade sem FK polimórfica

A tabela `agt_submissoes` guarda `documento_type` e `documento_id`, sem FK SQL para factura/nota/recibo, porque a relação é polimórfica. A unique global sobre o par evita duplicação do registo de submissão para o mesmo tipo/ID. `empresa_id` tem FK para empresas e passou de CASCADE para RESTRICT, preservando evidência fiscal quando a empresa é encerrada.

A integridade entre `empresa_id` e a empresa real do documento depende de validação da aplicação. É necessário testar explicitamente tentativas de associar uma submissão à empresa errada e garantir que consultas/serviços sempre comparam ambos os lados.

## 62.6. Matriz de conclusão

| Área | Unicidade/constraint | Coerência de tenant |
|---|---|---|
| Séries e números fiscais | Unique por série e sequência | Serviço; sem FK composta geral |
| Recibos | Unique empresa/chave idempotente | FKs fiscais simples |
| Outbox e tentativas | Unique idempotência e FK composta tentativa/outbox | Protegida para tentativa/outbox |
| Webhook inbox | Hash do corpo único | Associação ao pagamento validada no processamento |
| Submissão AGT | Unique tipo/ID do documento | Serviço; relação polimórfica |
| Stock e inventários | Unique saldo/movimento e FKs compostas | Fortemente protegida em SQL |
| Compras e pagamentos | Unique número/chave | FKs simples; falta coerência composta |
| Abatimentos | Constraints/triggers de mesma empresa | Protegida para as duas facturas ligadas |

## 62.7. Testes e correcções propostos

1. Testes MySQL de integridade: tentar inserir factura com série de outra empresa, factura com cliente de outra empresa, nota com factura/cliente de outra empresa e recibo com factura/série/cliente incompatíveis. Confirmar primeiro quais são bloqueados pela camada de serviço e quais passam por SQL directo.
2. Repetir a matriz para fornecedor/compra/produto/pagamento de compra.
3. Testar submissão AGT com empresa divergente do documento polimórfico.
4. Confirmar que múltiplos recibos com chave NULL são aceites pelo comportamento esperado e que a aplicação exige chave estável nos fluxos sujeitos a retry.
5. Confirmar semântica de unicidade para prefixos diferentes na mesma empresa/tipo/ano com as regras de séries AGT aplicáveis; não reduzir a chave única sem evidência fiscal.
6. Para cada nova FK composta, criar índice único referenciado e query de pré-validação de dados existentes; migração deve abortar sem apagar ou reatribuir registos.
7. Testar migrations em MySQL limpo e numa cópia descartável de dados legados, incluindo rollback apenas onde seja seguro.
8. Não executar estas migrações em produção antes de relatório de inconsistências, backup verificado e plano de recuperação.

## 62.8. Estado

**Confirmado nas migrations:** unique e FKs descritas nas secções anteriores; stock/inventários têm protecção composta multi-tenant; Outbox/tentativas têm FK composta; recibos têm unique idempotência nullable; facturas/notas/recibos e compras usam FKs simples para várias relações; submissões AGT têm relação polimórfica sem FK ao documento.

**Risco estrutural confirmado:** nas relações fiscais e de compras enumeradas, as FKs simples não garantem igualdade de `empresa_id`. O código pode validar os fluxos normais, mas a base de dados não oferece a mesma garantia para toda e qualquer escrita.

**Não demonstrado:** existência de registos inconsistentes em dados reais, exploração por utilizador, aceitação de relações cruzadas pelo fluxo HTTP actual, falha de migrations em produção ou violação fiscal causada por estes casos.

**Acção nesta ronda:** leitura das migrations e constraints no branch de consolidação. Nenhuma query foi executada contra uma base de dados, nenhuma migration foi aplicada ou alterada, nenhum dado foi modificado, nenhum PR foi criado e `main` permanece intocada.


# 63. Paridade MySQL/SQLite nas protecções fiscais e de retenção

**Âmbito:** migrations `2026_10_09_000010_endurecer_imutabilidade_linhas_series_e_fks.php`, `2026_11_10_000025_integridade_abatimentos_e_fks_fiscais.php` e `2026_12_07_000004_proteger_recibos_anulados.php`.

## 63.1. Diferença confirmada: eliminação de empresa e documentos fiscais

A migration `000010` cria triggers de imutabilidade das linhas e das séries em MySQL e SQLite. Porém, a conversão das FKs de `empresa_id` de CASCADE para RESTRICT é executada apenas quando o driver é MySQL (`if ($driver === 'mysql')`). No SQLite, as FKs originalmente criadas com `cascadeOnDelete()` permanecem em CASCADE.

A migration `000025` também aplica em MySQL a alteração de `agt_submissoes.empresa_id` para RESTRICT, mas não executa essa alteração em SQLite. Os triggers de abatimentos são criados em ambos os drivers; a mudança da FK de submissões não é.

**Efeito prático:** numa base SQLite com FKs activas, apagar fisicamente uma empresa pode eliminar em cascata facturas, séries, notas e recibos que no MySQL seriam protegidos por RESTRICT. O mesmo desvio existe para submissões AGT. Isto é uma diferença real de schema entre os dois motores, não apenas uma diferença de execução de testes.

A política documentada na migration — empresa com documentos fiscais não pode ser eliminada definitivamente — está, portanto, mais fortemente garantida pelo schema MySQL do que pelo schema SQLite.

## 63.2. Outras protecções e paridade

- Linhas de facturas e notas: triggers de impedir inserção/alteração/eliminação depois de emissão são criados para MySQL e SQLite na migration `000010`.
- Séries: triggers de impedir retrocesso do contador e apagar série usada também existem nos dois drivers.
- Abatimentos: a migration `000024` inicial cria triggers de imutabilidade apenas em MySQL; a migration `000025` acrescenta triggers SQLite para UPDATE/DELETE e trigger de mesma empresa para INSERT. A protecção de imutabilidade passa assim a existir em ambos após a segunda migration.
- Recibos: a migration `000007_proteger_recibos_anulados` cria triggers equivalentes para impedir criação já anulada, alteração de documento emitido/anulado e eliminação de documento emitido/anulado em MySQL e SQLite.
- A conversão para RESTRICT de `agt_submissoes` não tem essa paridade, ao contrário dos triggers acima.

## 63.3. Consequência para a confiança dos testes

Uma suite SQLite pode confirmar a imutabilidade das linhas, séries, abatimentos e recibos, mas não prova a regra de retenção por FK RESTRICT que existe em MySQL. Um teste de eliminação de empresa executado apenas em SQLite pode passar por cascata e apagar documentos fiscais, enquanto o mesmo comando falharia no MySQL.

Não se deve interpretar a aprovação de testes SQLite como evidência de equivalência completa do schema fiscal. Os testes reais de integridade referencial e retenção devem correr também em MySQL.

## 63.4. Correcção recomendada

1. Decidir explicitamente se SQLite deve reproduzir a política RESTRICT. Para testes de domínio e integridade, a recomendação é manter a mesma semântica.
2. Criar migration correctiva compatível com os motores suportados para substituir as FKs relevantes de empresa por RESTRICT também em SQLite, sem apagar documentos ou dados.
3. Para SQLite, validar a estratégia de reconstrução das tabelas/FKs com a versão real do Laravel e SQLite utilizada no CI; não presumir que `dropForeign`/alteração in-place funciona sem rebuild.
4. Acrescentar testes de integração que tentem eliminar empresa com facturas, séries, notas, recibos e submissões AGT existentes, e confirmem falha nos dois motores.
5. Manter os testes MySQL como referência para constraints compostas e comportamento de produção; não substituir por SQLite.
6. Rever a reversibilidade: a migration `000010` declara intencionalmente que as FKs RESTRICT não são revertidas no `down()`; `000025` também não reverte a FK de submissões. Uma migration correctiva deve documentar se a protecção é deliberadamente monotónica e evitar rollback que reabra CASCADE.

## 63.5. Estado e limites

**Confirmado por leitura estática:** as conversões para RESTRICT de documentos fiscais e submissões AGT estão condicionadas a MySQL; triggers de imutabilidade enumerados têm implementação MySQL/SQLite; abatimentos ganharam triggers SQLite numa migration posterior.

**Risco confirmado:** diferença de retenção por eliminação de empresa entre SQLite e MySQL, com potencial de apagar em cascata dados fiscais em SQLite se houver force delete.

**Não demonstrado:** execução efectiva de force delete em qualquer base, perda real de documentos, configuração de FKs SQLite no CI, nem falha actual de testes. Não foi executada query nem migration nesta auditoria.

**Acção nesta ronda:** apenas leitura das migrations e registo documental. Nenhum código, schema, dado ou ambiente foi alterado; nenhum PR foi criado; `main` permanece intocada.


# 64. Recuperação de migrations parcialmente aplicadas no Armazém

**Âmbito:** migrations `2026_11_17_000003`, `2026_11_18_000001` e `2026_11_19_000001`; configuração de testes em `phpunit.xml`.

## 64.1. Migrations 17 e 18 não são idempotentes perante aplicação parcial

A migration `2026_11_17_000003_proteger_tenant_transferencias` executa, em sequência:
- validação dos dados existentes;
- criação incondicional do unique `armazens(empresa_id,id)`;
- criação condicional do unique `produtos(empresa_id,id)` por `garantirIndiceUnico()`;
- criação de uniques e FKs compostas em transferências, linhas, receções e linhas de receção.

A migration `2026_11_18_000001_proteger_tenant_stock_inventarios` também cria, sem verificar existência, índices únicos e FKs compostas em inventários, linhas, saldos, movimentos, mínimos e contagens.

Não existe nestas migrations uma rotina global de detecção/reconciliação de estado parcial. Se uma execução falhar depois de algumas alterações terem sido aplicadas, uma nova execução pode encontrar índices/constraints já existentes e falhar ao tentar criá-los novamente.

A excepção parcial da migration 17 é o índice de produtos: verifica se existe índice único com as colunas esperadas, independentemente do nome. Essa salvaguarda não cobre as restantes operações.

## 64.2. Porque o risco é maior em MySQL

O MySQL efectua commits implícitos em operações DDL relevantes. Não se pode assumir que toda a sequência de `Schema::table()` de uma migration é revertida como uma única transacção se um passo posterior falhar.

Consequentemente, pode existir um estado intermédio: algumas constraints já existem, mas a migration ainda não consta da tabela `migrations`. O próximo `migrate` volta a executar o método `up()`.

**Não foi reproduzida uma falha real.** O risco decorre da sequência estática de operações não guardadas e do comportamento DDL do MySQL; a probabilidade e o ponto exacto dependem do erro e do estado do schema.

## 64.3. Migration 19: progresso parcialmente persistido e recuperação

A migration `2026_11_19_000001_proteger_relacao_transferencia_rececao_linhas`:
1. valida relações existentes;
2. adiciona `transferencia_id` nullable;
3. preenche a coluna por subquery correlacionada à recepção;
4. aborta se restarem NULL;
5. torna a coluna NOT NULL;
6. cria uniques compostos nas tabelas de linhas e recepções;
7. substitui duas FKs por FKs compostas com `transferencia_id`.

A migration trata explicitamente o SQLite ao remover FKs por lista de colunas, enquanto no MySQL usa os nomes declarados. É uma adaptação positiva, mas a sequência não verifica previamente se a coluna, os índices, os índices auxiliares e as FKs já foram parcialmente criados.

Se a execução falhar depois de adicionar/preencher a coluna ou criar apenas alguns índices, a repetição pode falhar em `addColumn`, `unique` ou `index`. Se o backfill tiver sido concluído, os dados preenchidos permanecem e devem ser validados antes de qualquer continuação manual.

O `down()` também pressupõe que todas as FKs e índices da versão final existem. Não é um mecanismo seguro de recuperação para qualquer estado intermédio.

## 64.4. Cobertura dos testes e diferença de motores

O `phpunit.xml` define por omissão `DB_CONNECTION=sqlite` e `:memory:`. Assim, uma execução comum da suite testa primeiro o schema SQLite. O repositório tem um trabalho separado de CI para MySQL, mas não foram encontrados, nas pesquisas efectuadas nesta ronda, testes de migração dedicados que provoquem falhas entre os passos 17, 18 e 19 e depois repitam a migration.

A migration 19 inclui ramos específicos para SQLite, mas isso não prova, por si só, que a reconstrução interna de tabelas, preservação de índices e FKs, `change()` para NOT NULL e rollback funcionem em todas as versões reais do Laravel/SQLite usadas no CI.

**Não afirmar falha de compatibilidade SQLite:** sem execução controlada, permanece uma questão de cobertura e prova, não um defeito reproduzido.

## 64.5. Plano de correcção seguro

1. Criar testes de migração dedicados para SQLite e MySQL que construam o schema anterior, introduzam dados coerentes e executem cada migration.
2. Simular falha controlada após cada fase DDL e verificar exactamente quais os objectos que permanecem em cada motor.
3. Definir recuperação explícita: ou migration verdadeiramente reentrante com verificação rigorosa de colunas/índices/FKs e validação da definição existente, ou procedimento operacional versionado para reconciliar o estado antes de repetir. Não basta verificar apenas o nome do índice.
4. Para constraints existentes, comparar colunas, ordem, tabela referenciada, colunas referenciadas e acções ON DELETE/UPDATE; não aceitar um índice/constraint com o mesmo nome mas definição diferente.
5. Na migration 19, validar também que todos os `transferencia_id` preenchidos correspondem à recepção e à linha da mesma transferência antes de criar as FKs.
6. Testar `migrate`, falha parcial, nova execução, `migrate:status`, rollback em schema completo e rollback em estado parcial. O rollback parcial deve ser explicitamente suportado ou explicitamente proibido com instruções de recuperação.
7. Executar a matriz em MySQL igual ao de produção e na versão SQLite do CI; guardar logs e schema antes/depois como evidência.
8. Não editar estas migrations já aplicadas em ambientes partilhados. Qualquer correcção deve ser uma migration nova, compatível com os schemas existentes.

## 64.6. Estado

**Confirmado por leitura estática:** migrations 17 e 18 criam várias constraints sem guardas de existência; migration 19 adiciona coluna, faz backfill, altera nulabilidade e substitui FKs em várias etapas, também sem recuperação geral de estado parcial; `phpunit.xml` usa SQLite em memória por omissão.

**Risco confirmado:** no MySQL, uma falha após DDL parcialmente persistido pode deixar o schema num estado em que a repetição da migration não é segura. A mesma necessidade de testar estado parcial aplica-se ao SQLite, embora o comportamento transaccional seja diferente.

**Não demonstrado:** migration interrompida em ambiente real, falha concreta de repetição, perda/corrupção de dados, erro reproduzido em SQLite, nem incompatibilidade com a versão exacta de produção.

**Acção nesta ronda:** auditoria estática e documentação. Nenhuma migration foi executada, nenhum teste foi executado, nenhuma base de dados foi consultada ou alterada, nenhum código/migration foi modificado, nenhum PR foi criado e `main` permanece intocada.


# 65. O que a CI do Armazém prova — e o que ainda não prova

**Âmbito:** `.github/workflows/ci.yml`, `phpunit.xml` e migrations de integridade do Armazém das secções 63–64.

## 65.1. Cobertura que existe

A CI tem dois percursos distintos:
- `qualidade`: PHP 8.4 com `pdo_sqlite`, suite de testes com a configuração normal de `phpunit.xml`, que define SQLite em memória;
- `testes-mysql`: serviço MySQL 8.4, extensão `pdo_mysql`, suite de testes com `DB_CONNECTION=mysql`.

O job MySQL executa também `php artisan migrate:fresh --force` antes do grupo de concorrência real. Portanto, a pipeline cobre instalação limpa do schema completo em ambos os motores e exercita testes funcionais em MySQL, além do percurso SQLite.

## 65.2. Lacuna específica

A instalação limpa não equivale a testar atualização de uma base já existente. Não foi identificada na configuração consultada uma etapa que:
- construa explicitamente o schema imediatamente anterior às migrations 17, 18 e 19 do Armazém;
- insira dados representativos e execute essas migrations como upgrade;
- injecte falha depois de cada operação DDL;
- repita a migration depois da falha;
- valide que rollback e nova aplicação recuperam o schema e os dados.

Também não foram encontrados, nas pesquisas efectuadas nesta ronda, testes dedicados a estes três ficheiros de migration. A pesquisa não prova que não exista cobertura indirecta noutro teste, pelo que a conclusão é limitada ao que foi localizado.

## 65.3. Interpretação correcta dos resultados

- **Comprovado pela configuração:** CI usa SQLite e MySQL 8.4; MySQL recebe `migrate:fresh` antes dos testes de concorrência.
- **Não comprovado:** upgrade de schema legado, recuperação de execução parcial, idempotência após falha, rollback parcial, preservação de índices/FKs em reconstruções SQLite.
- **Não alegar:** que as migrations falham no CI, que SQLite não suporta as constraints, ou que houve corrupção. Nenhuma dessas ocorrências foi reproduzida nesta auditoria.

## 65.4. Testes a acrescentar antes de fechar a fase

1. Criar fixtures de schema anterior às migrations 17–19, separadas por motor.
2. Executar upgrade normal com dados coerentes e confirmar constraints e relações.
3. Executar cenários de dados inconsistentes e confirmar que a validação aborta sem alterar dados.
4. Injectar falha controlada em pontos DDL intermédios; guardar estado de tabelas, colunas, índices e FKs.
5. Reexecutar e provar uma recuperação determinística, ou documentar um procedimento manual seguro e testado.
6. Fazer rollback integral em schema completo e reaplicar; testar explicitamente o comportamento em estado parcial.
7. Guardar evidências de MySQL 8.4 e da versão SQLite usada no CI.

Os testes devem usar bases descartáveis isoladas. O passo de concorrência já existente usa `migrate:fresh` e deve continuar isolado, sem partilhar base com testes que preservem dados.

## 65.5. Estado desta ronda

**Auditoria de configuração concluída:** a CI actual dá evidência de instalação limpa SQLite/MySQL e execução da suite em MySQL 8.4, mas não demonstra recuperação de migrations interrompidas.

Nenhum workflow foi executado por esta auditoria; nenhum teste, migration ou base de dados foi executado/alterado; nenhum código funcional foi modificado; nenhum PR foi criado; `main` permanece intocada.



# 66. Evidência real de integridade das receções de transferências

**Âmbito:** `tests/Feature/ArmazemTransferenciaRececaoIntegridadeTest.php`, migrations 17 e 19 do Armazém e workflow `.github/workflows/ci.yml`.

## 66.1. Correcção à conclusão de cobertura da secção 65

A pesquisa adicional localizou um teste específico que não tinha sido identificado na pesquisa anterior: `ArmazemTransferenciaRececaoIntegridadeTest`.

O teste:
- consulta `Schema::getForeignKeys()` e confirma que as duas FKs antigas foram substituídas pelas FKs compostas que incluem `empresa_id` e `transferencia_id`;
- confirma que uma linha de receção não pode referenciar uma linha de outra transferência da mesma empresa;
- confirma que a receção não pode indicar uma transferência diferente da transferência da linha;
- confirma que o serviço persiste `transferencia_id` na linha de receção.

Assim, a afirmação da secção 65 de que não tinham sido localizados testes dedicados às migrations 17–19 precisa de ser delimitada: **existe cobertura funcional específica para o resultado da migration 19 e para a integridade da relação receção/transferência**.

## 66.2. O que este teste prova — e limites

Como usa `RefreshDatabase`, o teste verifica o schema produzido pela cadeia de migrations e não apenas uma validação isolada do serviço. O workflow executa a suite tanto no percurso SQLite como no job MySQL 8.4, pelo que o teste está incluído nos dois percursos normais da CI, salvo exclusões externas não identificadas no ficheiro consultado.

No entanto, este teste não:
- constrói uma base de dados legada imediatamente anterior às migrations 17–19 e executa apenas a actualização;
- injecta uma falha entre operações DDL;
- reexecuta uma migration depois de uma falha parcial;
- verifica o rollback de um estado intermédio;
- cobre de forma equivalente todas as FKs compostas criadas pelas migrations 17 e 18.

A existência deste teste melhora a evidência de instalação limpa e integridade funcional da relação de receções, mas **não elimina a lacuna de recuperação de migrations parcialmente aplicadas** identificada nas secções 64–65.

## 66.3. Estado corrigido da evidência

- **Comprovado por código de teste:** a migration 19 produz as FKs compostas esperadas e a base rejeita associações entre receção e linha de transferências diferentes.
- **Comprovado pela configuração da CI:** a suite é executada nos percursos SQLite e MySQL 8.4.
- **Ainda não comprovado:** upgrade a partir de schema legado, falha parcial, repetição segura, rollback parcial e cobertura comportamental equivalente de todas as constraints das migrations 17 e 18.
- **Não alegar:** que a migration 19 está sem testes, ou que as migrations 17–19 falham na CI. Não foram executados workflows nesta ronda.

**Acção nesta ronda:** correcção documental baseada na leitura do teste e do workflow. Nenhum teste/migration foi executado, nenhuma base de dados foi consultada ou alterada, nenhum código funcional foi modificado, nenhum PR foi criado e `main` permanece intocada.
