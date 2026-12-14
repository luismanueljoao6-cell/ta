# Pedido de esclarecimento técnico à AGT — FA, RC e SAF-T

**Destinatário:** canal oficial de suporte a produtores de software de facturação electrónica (confirmar o endereço/canal em vigor antes do envio).  
**Assunto:** Esclarecimento técnico sobre FA, RC e campos Hash/HashControl no SAF-T AO 1.01_01.

Exmos. Senhores,

No âmbito da integração do software [NOME DO SOFTWARE], versão [VERSÃO], com a API de Facturação Electrónica e com o SAF-T (AO), identificámos divergências entre os documentos técnicos consultados. Para evitar a emissão ou exportação de documentos com estruturas presumidas, solicitamos esclarecimento escrito sobre os pontos seguintes.

## 1. Factura de adiantamento (FA)

1. Para `documentType=FA` no serviço `registarFactura`, qual é a estrutura JSON integral aceite? É idêntica à estrutura de FT ou existem campos/regras específicos?
2. Como deve ser evidenciado o recebimento do adiantamento? Deve existir recibo próprio e, em caso afirmativo, qual o tipo de documento e a referência à FA?
3. A nota de crédito que regulariza a FA deve referenciar a FA em que campo? É aceite regularização parcial e como se determina o valor ainda regularizável?
4. A factura final da operação deve referenciar a FA? Em que campo e com que regra?
5. Como devem FA e a respectiva nota de crédito de regularização ser representadas no SAF-T AO 1.01_01, cujo `InvoiceType` não enumera FA? Existe XSD ou mapeamento oficial actualizado?

## 2. Recibo RC

6. Para `documentType=RC` no Schema 2.0, qual estrutura deve ser enviada?
   - `paymentReceipt` sem `lines`, conforme a documentação operacional/Anexo I consultados; ou
   - `lines` sem `paymentReceipt`, conforme o schema 2.0 observado pelo produtor?
   
   Qual artefacto prevalece em caso de divergência?
7. Qual é a semântica exacta de RC (“recibo emitido” ou “recibo em numerário/cash”)? Em que situações se devem usar RC, RG e AR? RC está legalmente limitado ao regime de IVA de caixa?

## 3. Hash e HashControl no SAF-T

8. O XSD SAF-T AO 1.01_01 limita `Hash` a 172 caracteres e `HashControl` a 70. A documentação da facturação electrónica descreve assinaturas RS256 com RSA de pelo menos 2048 bits, cuja assinatura Base64URL isolada ultrapassa 172 caracteres. Qual o valor exacto que deve constar em `Hash` e `HashControl` no SAF-T para documentos emitidos através da API?
9. O JWS da facturação electrónica deve ser transposto para o SAF-T como JWS compacto, apenas como assinatura Base64URL, ou através de outro mecanismo? Qual é a relação com o formato legado do SAF-T e com o valor de `HashControl`?
10. Na descrição de `jwsDocumentSignature`, como se deve interpretar a indicação de comprimento fixo de 256 caracteres face à referência a comprimento variável conforme RSA-2048, RSA-3072 ou RSA-4096? A API espera JWS compacto (`header.payload.signature`) ou apenas a assinatura Base64URL?

## 4. Homologação

Solicitamos, se possível, indicação dos cenários e do ambiente HML adequados para validar:
- emissão de FA, recebimento e regularização total/parcial por nota de crédito;
- emissão de RC com cada uma das estruturas acima;
- exportação SAF-T de documentos assinados, incluindo os valores de Hash e HashControl.

Agradecemos que a resposta identifique a versão do schema/XSD e a data de vigência das regras indicadas.

Com os melhores cumprimentos,

[NOME]  
[CARGO / EMPRESA PRODUTORA]  
[NIF]  
[IDENTIFICAÇÃO DO SOFTWARE / NÚMERO DE VALIDAÇÃO, SE APLICÁVEL]  
[CONTACTO]
