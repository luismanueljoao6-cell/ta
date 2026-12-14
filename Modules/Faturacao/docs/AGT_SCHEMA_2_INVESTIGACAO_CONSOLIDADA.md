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
