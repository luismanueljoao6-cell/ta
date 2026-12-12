# Referências oficiais e técnicas — Fase 1

**Datas de consulta:** 2026-11-17, 2026-11-18 e 2026-11-23  
**Commit analisado:** `87c854322e255e79195fcd20c8ae7df881f79fbf` (head da PR #58 nesta data)  
**Regra:** só se regista aqui o que foi efectivamente consultado. Nada é inferido nem inventado.

Hierarquia aplicável (missão da Fase 1): 1) legislação angolana; 2) especificações e documentação oficial da AGT; 3) repositórios oficiais da AGT; 4) testes e comportamentos comprovados no SaaS1; 5) referências comerciais.

## 1. Organização GitHub «AGT-Angola» — NÃO VERIFICADA

Tentativas em 2026-11-17:

- `GET https://github.com/AGT-Angola` → erro de cliente (página não devolvida).
- API de pesquisa do GitHub, consulta `org:AGT-Angola` → «os recursos não existem ou não há permissão para os ver».

Consequência: **nenhum repositório, versão, endpoint ou campo foi registado a partir desta origem.**  
Acção pendente (decisão do responsável): confirmar o URL exacto da organização, ou confirmar que a AGT não publica repositórios no GitHub. Enquanto isso, a fonte de nível 2 é a documentação do Quiosque AGT (secção 2).

## 2. Documentação oficial AGT — reconsultada em 2026-11-23

- Serviço «Registar Factura» (schema 2.0): https://quiosqueagt.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_solicitar_registo.html
- Serviço «Consultar Factura»: https://quiosqueagt.minfin.gov.ao/doc-agt/doc-agt/2/servicos/servicos_consultar.html
- Decreto Presidencial n.º 71/25, de 20 de Março: https://www.ucm.minfin.gov.ao/cs/groups/public/documents/document/aw40/otu2/~edisp/minfin4956210.pdf
- Decreto Executivo n.º 683/25, de 22 de Agosto: https://www.ucm.minfin.gov.ao/cs/groups/public/documents/document/aw40/otuy/~edisp/minfin4952361.pdf
- Resenha Legislativa AGT, Janeiro–Agosto de 2025: https://www.ucm.minfin.gov.ao/cs/groups/public/documents/document/aw40/otkw/~edisp/minfin4990676.pdf
- Comunicado AGT «Sobre a preparação para a adesão à facturação electrónica», publicado em 02-10-2026: https://agt.minfin.gov.ao/PortalAGT/ (portal oficial; aplicação web sem texto legível nesta consulta). Evidência auxiliar da mensagem do portal capturada em 21-10-2026: https://www.lookuptax.com/docs/img/evidence/ao/2026-10-21-ao-einvoicing-phase-2-2027-correction.webp. A captura é secundária e não substitui a fonte primária.

Estado: **consultadas directamente em 2026-11-23**. As divergências entre o anexo normativo e a página técnica em produção estão registadas em `atualizacao-normativa-2026-11-23.md`; não se presume que uma fonte substitui a outra sem esclarecimento da AGT.

## 3. XSD do SAF-T (AO) — fonte secundária de terceiros

| Campo | Valor |
|---|---|
| Repositório | https://github.com/assoft-portugal/SAF-T-AO (terceiro, **não é da AGT**) |
| Licença | MIT |
| Afirmação do README | «XSD Oficial do Governo de Angola para uso no SAF-T AO» |
| Ficheiro | `XSD/SAFTAO1.01_01.xsd` |
| Release de origem | `1.01_01.0.008` |
| Blob SHA (git) da origem | `c0825ac2872202efdfd65fae097b02416100fac6` |
| SHA-256 publicado na release | `8b48b5a834ac91ad49e1d0e73fb843ce938db0b26182a3c020813a7b033389e2` |
| SHA-256 da cópia versionada no SaaS | `c0d3410861cf2256a4088f05f92ba75dc616019af0ed69825c164bc15c7bb952` |
| targetNamespace | `urn:OECD:StandardAuditFile-Tax:AO_1.01_01` |
| Versão declarada no XSD | `1.01_01` |

A cópia do SaaS é fixada pelo seu próprio SHA-256; o validador verifica esse hash local, não presume que o hash publicado da release seja o hash dos bytes versionados após a normalização de codificação/linhas.

Classificação: **nível 5 até ser confrontado com o ficheiro publicado pela AGT.** A origem é uma afirmação do próprio repositório de terceiros. Serve para validação técnica provisória; **não** prova conformidade nem aceitação pela AGT.

## 4. Estado da validação XSD no SaaS1 (evidência no código)

- A branch `fiscal/01-conformidade-integral` inclui `Modules/Faturacao/resources/xsd/SAFTAO1.01_01.xsd`, cópia versionada da release ASSOFT `1.01_01.0.008`, com licença MIT e SHA-256 local fixado.
- `config/config.php` usa esse ficheiro por omissão; `FATURACAO_SAFT_XSD_PATH` só permite apontar para uma cópia externa cuja identidade SHA-256 seja a mesma.
- `SafTValidadorXsdTest` passa a verificar a presença, o namespace e a identidade do XSD incluído. A validação do XML efectivamente gerado continua pendente porque o exportador permanece provisório e não cumpre ainda toda a estrutura/limites do esquema.
- O job e o controlador mantêm a regra fail-closed: ficheiros sem validação e referência adoptada ficam apenas para diagnóstico.

**Conclusão actualizada:** o esquema de referência está versionado e fixado; a conformidade do XML exportado continua PENDENTE. Ver `saft-ao.md`.

## 5. Evidência de execução da CI (head `87c8543`)

Fonte: execuções de verificação da PR #58 (API do GitHub, 2026-11-17).

| Job | Resultado |
|---|---|
| `qualidade` | success (terminou 11:52:06Z) |
| `testes-mysql` | success (terminou 11:56:13Z) |
| `composer-audit` | success (terminou 11:51:25Z) |

Limitações conhecidas (leitura de `.github/workflows/ci.yml`):

- A quantidade de testes executados **não foi obtida** (o registo dos jobs não estava acessível). Não declarar contagens sem evidência; usar `bash fase1-bloco1-saft-xsd.sh --suite` para a obter.
- O Pint corre **só nos ficheiros PHP alterados** pela PR (lint incremental).
- Os dois jobs principais excluem o grupo `auditoria` e executam-no por lista de nomes. Os 10 testes de `AuditoriaSubscricoesTest` estavam todos listados, mas `test_servico_recusa_retoma_de_renovacao_de_subscricao_vencida` corria **só em SQLite**; o Bloco 1 acrescenta-o ao passo MySQL.
- Estes resultados vêm exclusivamente da CI do GitHub: a auditoria estática não executou testes.

## 6. Referência comercial (Vendus)

Não consultada. Quando for, registar só como comparação de boas práticas (nível 5), nunca como regra fiscal.

## 7. Legislação e especificação AGT revalidadas em 2026-11-23

Ver `atualizacao-normativa-2026-11-23.md` para o cruzamento por artigo, datas, campos técnicos e divergência RC entre o Decreto Executivo n.º 683/25 e a página viva do Quiosque AGT.

Conclusões confirmadas nas fontes oficiais consultadas:

- O DP 71/25 revoga o DP 292/18 e o DP 144/23 e derroga os n.os 1 e 5 do artigo 2.º do DP 312/18.
- O DP 71/25 prevê reporte bimestral da actividade e vendas globais pelo produtor de software e bloqueio de novas facturas após falha de comunicação superior a 60 dias.
- O DP 683/25 define a estrutura técnica e determina que as séries de facturas electrónicas são geradas pela AGT.
- O calendário literal do artigo 37.º do DP 71/25 aponta para cerca de 21-09-2026; porém, o comunicado operacional da AGT de 02-10-2026 indica extensão da obrigação aos restantes contribuintes dos Regimes Geral e Simplificado a partir de 01-01-2027. A articulação jurídica entre o prazo do artigo 37.º e o comunicado não foi formalmente esclarecida nesta auditoria; ambos ficam registados, sem decisão fiscal definitiva.
- O anexo normativo e a documentação técnica viva divergem no tratamento estrutural de RC; o código mantém o bloqueio preventivo até esclarecimento/homologação.
- O XSD SAF-T guardado em repositório de terceiros continua sem prova de que seja a versão publicada directamente pela AGT; certificação e aceitação do SaaS1 não estão demonstradas.