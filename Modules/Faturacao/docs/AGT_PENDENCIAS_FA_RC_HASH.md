> **AVISO — documento histórico, substituído.** Esta análise antecede a consolidação da investigação do Schema 2 e contém conclusões provisórias sobre RC que não devem orientar novas alterações. A referência actual é [AGT_SCHEMA_2_INVESTIGACAO_CONSOLIDADA.md](./AGT_SCHEMA_2_INVESTIGACAO_CONSOLIDADA.md). Consultar o documento novo para as regras do Schema 2 e para o estado actualizado das questões em aberto.

---

# Pendências técnicas AGT — FA, RC e Hash SAF-T

**Verificação:** 14 de Dezembro de 2026  
**Estado:** análise documentada; sem alteração do comportamento fiscal.  
**Regra de segurança:** não remover bloqueios nem inventar estruturas de documentos fiscais sem resposta escrita da AGT e evidência reproduzível em homologação.

## Resumo de decisão

| Tema | Evidência confirmada | Decisão actual |
|---|---|---|
| FA — factura de adiantamento | O DP 71/25 exige factura para adiantamentos e determina regularização por nota de crédito. A API inclui FA na enumeração de tipos. O XSD SAF-T 1.01_01 não inclui FA em InvoiceType. | Manter bloqueio de exportação SAF-T de FA; não converter FA para FT, AR ou outro tipo. Confirmar payload API, recebimento e representação SAF-T com a AGT. |
| RC — recibo | Os artefactos técnicos consultados divergem quanto ao payload RC: Anexo I do DE 683/25/documentação operacional apontam paymentReceipt sem lines; o schema 2.0 observado pelo projecto aponta lines para RC e paymentReceipt apenas para AR/RG. | Manter RC bloqueado com AGT activa. Não converter RC em RG nem escolher payload por palpite. |
| Hash SAF-T | O XSD adoptado limita Hash a 172 caracteres e HashControl a 70. A API usa RS256 e RSA de pelo menos 2048 bits; a assinatura Base64URL isolada já excede 172 caracteres. O JWS compacto é ainda maior. | Não truncar, derivar nem substituir o valor. Manter exportação bloqueada quando o XSD rejeita o Hash. Pedir à AGT o mapeamento oficial de Hash e HashControl. |

## 1. FA — recebimento e regularização

### O que está sustentado

- O Decreto Presidencial n.º 71/25, artigo 4.º, trata a emissão de factura em adiantamentos/pagamentos antecipados.
- O artigo 8.º, n.º 10, determina expressamente que a regularização de facturas de adiantamento seja feita por notas de crédito.
- A documentação da API de facturação electrónica inclui FA entre os tipos de documento.
- A enumeração InvoiceType do XSD SAF-T AO 1.01_01 não contém FA.

Fontes:
- [DP 71/25 — texto integral](https://lex.ao/docs/presidente-da-republica/2025/decreto-presidencial-n-o-71-25-de-20-de-marco/)
- [AGT — Registar Factura, Schema 2.0](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html)
- [XSD SAF-T AO 1.01_01 adoptado no módulo](../resources/xsd/SAFTAO1.01_01.xsd)

### O que não está definido pelas fontes consultadas

1. Estrutura exacta do pedido registarFactura para documentType=FA.
2. Como se evidencia o recebimento do adiantamento e a ligação do recibo à FA.
3. Campo de referência da nota de crédito à FA e suporte para regularizações parciais.
4. Se a factura final deve referenciar a FA e em que campo.
5. Como FA e a nota de crédito de regularização devem ser representadas no SAF-T.

### Implementação actual e decisão

O serviço fiscal permite criar rascunhos FA, mas não se deve concluir daí que o payload/API/SAF-T está homologado. O exportador SAF-T rejeita FA porque o tipo não existe no XSD adoptado. O abatimento interno FA→factura final não substitui a nota de crédito legalmente exigida. Manter os bloqueios actuais.

## 2. RC — formato e semântica

### Divergência identificada

- A leitura do Anexo I do Decreto Executivo n.º 683/25 registada na auditoria do projecto classifica RC entre os tipos sem lines e com paymentReceipt.
- A documentação operacional de Registar Factura consultada pelo projecto também descreve RC sem lines e com paymentReceipt.
- O schema 2.0 observado pelo projecto descreve paymentReceipt como obrigatório para AR e RG, deixando RC na estrutura lines.
- A lista de séries descreve RC como “Recibo em numerário (cash)”, enquanto a documentação Registar Factura usa “Recibo Emitido”.

Referências do projecto:
- [Decisão técnica sobre paymentReceipt](../../../docs/auditorias/fase-1/decisao-alocacoes-paymentReceipt.md)
- [AGT — Registar Factura, Schema 2.0](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html)
- [AGT — Solicitar Criação de Série](https://portaldoparceiro.minfin.gov.ao/doc-agt/faturacao-electronica/1/servicos/solicitar.html)

A documentação pública acessível não resolve qual artefacto prevalece. A hipótese de RC ser exclusivo do regime de IVA de caixa também não deve ser tratada como regra confirmada sem fonte normativa específica.

### Implementação actual e decisão

O ReciboService bloqueia a comunicação de RC quando a AGT está activa. O AgtDocumentoBuilder só constrói paymentReceipt para RG, condicionado à flag de homologação. Manter o bloqueio de RC até existir esclarecimento escrito ou homologação reproduzível dos dois formatos.

## 3. Hash e HashControl no SAF-T

### Limites e assinaturas

O XSD adoptado declara:
- Hash: tipo SAFAOtextTypeMandatoryMax172Car.
- HashControl: tipo SAFAOtextTypeMandatoryMax70Car.
- A anotação do XSD diz que HashControl deve ser “0” quando o documento é gerado por programa não validado.

A documentação AGT da assinatura electrónica descreve RS256 (RSA + SHA-256), com chave RSA de pelo menos 2048 bits. Uma assinatura RSA-2048 codificada em Base64URL sem padding ocupa 342 caracteres; RSA-3072 e RSA-4096 ocupam mais. Logo, nem a assinatura Base64URL isolada nem o JWS compacto cabem no limite de 172.

Há uma segunda divergência documental: a página de estrutura JWS descreve a serialização compacta header.payload.signature; a página Registar Factura descreve jwsDocumentSignature como resultado Base64URL e apresenta ao mesmo tempo um comprimento fixo de 256 e comprimento variável conforme a chave. O projecto guarda o JWS compacto na coluna hash e envia esse valor em jwsDocumentSignature. Não alterar esta representação sem confirmação da AGT.

Fontes:
- [AGT — Estrutura das Assinaturas Digitais (JWS)](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/estrutura.html)
- [AGT — Registar Factura, Schema 2.0](https://portaldoparceiro.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html)
- [XSD SAF-T AO 1.01_01 adoptado](../resources/xsd/SAFTAO1.01_01.xsd)

### Consequência

O exportador escreve actualmente o JWS guardado no documento em Hash e a versão da chave em HashControl. A validação XSD é a barreira que impede a publicação de XML incompatível. A semântica oficial de HashControl para documentos emitidos pela API electrónica também precisa de confirmação; o valor “0” para programas não validados não deve ser usado como forma de contornar a validação do software.

Não:
- truncar o JWS;
- guardar apenas um fragmento ou digest não especificado pela AGT;
- escrever “0” para contornar o limite;
- enfraquecer a chave RSA;
- trocar silenciosamente para uma assinatura legada RSA-1024/SHA-1;
- declarar SAF-T válido só porque o XML está bem formado.

## Perguntas formais à AGT

### FA
1. Qual é o payload completo aceite por registarFactura para documentType=FA? Como se regista o recebimento e a referência da FA no recibo?
2. Como devem FA e as notas de crédito que a regularizam constar no SAF-T AO 1.01_01? Existe XSD actualizado ou mapeamento oficial?

### RC
3. Para RC no Schema 2.0, qual estrutura prevalece: paymentReceipt sem lines ou lines sem paymentReceipt? Qual artefacto técnico é normativo?
4. Qual é a semântica exacta de RC e em que situações se usam RC, RG e AR? Existe restrição legal ao regime de IVA de caixa?

### Hash
5. Para documentos de facturação electrónica, que valor exacto deve constar em Hash e HashControl no SAF-T? Como se relaciona o JWS RS256 com o formato legado do SAF-T?
6. Em jwsDocumentSignature, a AGT espera JWS compacto (header.payload.signature) ou apenas a assinatura Base64URL? Como se explica a indicação de 256 caracteres face a RSA-2048/3072/4096?

## Critérios para fechar

- [ ] Resposta escrita da AGT guardada em evidências, sem dados pessoais ou segredos.
- [ ] Payload e mapeamento aprovados por ponto (FA, RC e Hash).
- [ ] Testes automatizados de regressão e validação com o XSD exacto.
- [ ] Cenários correspondentes executados em HML, com requestID/documentNo e resposta real arquivados.
- [ ] Só então rever os bloqueios e as flags de activação, num PR separado e revisto.

**Esta análise não declara homologação nem conformidade fiscal. Os bloqueios existentes permanecem intencionais.**
