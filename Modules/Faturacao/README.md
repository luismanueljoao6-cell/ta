# Faturação & Gestão Financeira

Terceira entrega: clientes, produtos/serviços, faturas com numeração
sequencial sem lacunas e cadeia de assinatura RSA, notas de crédito/débito,
recibos, e um exportador SAF-T (AO). Depende do módulo Core.

> **Estado documental (30/12/2026):** este README reúne decisões de várias fases e algumas listas de tarefas são históricas. A reconciliação no final do documento é a referência para distinguir implementação local, bloqueios de segurança fiscal, validação XSD e homologação AGT. Não considerar o exportador SAF-T nem os fluxos FA/RC/Payments homologados.

## ⚠️ Antes de tudo: o que "estar em conformidade com a AGT" exige

Pesquisei o enquadramento legal atual antes de escrever uma linha de
código, porque a arquitetura certa depende disto. Três factos que mudam o
que esta entrega pode e não pode garantir sozinha:

1. **Desde 1 de janeiro de 2026, a faturação eletrónica é obrigatória em
   Angola para grandes contribuintes**, alargando-se a todas as empresas
   em 2027. O enquadramento atual vem do **Decreto Presidencial n.º 71/25**
   (Regime Jurídico das Facturas) e do **Decreto Executivo n.º 317/20**
   (estrutura do ficheiro SAF-T de contabilidade).
2. **É preciso usar software certificado pela AGT.** Isto é uma resposta
   direta e confirmada, não uma dedução minha. Construir bem a cadeia de
   hash, a numeração sem lacunas e a imutabilidade — que é o que esta
   entrega faz — é necessário, mas **não é, por si só, suficiente** para
   emitir faturas legalmente válidas em nome de terceiros. Isso exige um
   processo de certificação da AGT (ou usar/embeber um motor já
   certificado).
3. **O titular e o ciclo de vida da chave de assinatura documental ainda
   não estão fechados nesta implementação.** O código resolve actualmente
   uma chave por NIF, enquanto a documentação histórica do módulo descreve
   uma chave do produtor do software e comunicação da chave pública por
   declaração Modelo 24. Não tratar nenhuma dessas descrições como decisão
   normativa final: a titularidade, a origem, a comunicação e a rotação das
   chaves usadas em `jwsDocumentSignature`, `jwsSignature` e
   `jwsSoftwareSignature` estão registadas como H10 em
   `docs/homologacao-agt.md` e exigem confirmação formal da AGT.

**O que isto significa na prática para ti:** usa este módulo para
desenvolvimento, para validar o fluxo interno da tua aplicação, e como
ponto de partida técnico sólido — mas antes de qualquer empresa real
emitir uma fatura real através dele, confirma com a AGT (ou um contabilista
certificado em Angola) o caminho de certificação, porque isso é um
processo administrativo, não uma linha de código.

## Sobre o mecanismo de hash — o que encontrei

A AGT descreve o mecanismo num ofício (Ofício Circulado 50001/2013, do
Gabinete do Subdiretor-Geral da Inspeção Tributária), remetendo para as
regras da **Portaria n.º 363/2010** — a mesma referência legal usada em
Portugal para o SAF-T-PT, o que sugere fortemente que o mecanismo da AGT
foi desenhado sobre esse modelo. As regras que encontrei, e que implementei
tal como descritas:

- Cada documento é assinado com **RSA** no comportamento técnico actual; o titular normativo da chave continua pendente de confirmação (H10).
- A assinatura fica guardada em claro na base de dados (não encriptada),
  ligada ao documento.
- Regista-se também a **versão da chave** usada (inteiro sequencial) — a
  troca de chaves só pode ser feita pelo produtor do software, e implica
  comunicar a nova chave pública à AGT.
- **A assinatura de cada documento depende do hash do documento anterior
  da MESMA série/tipo.** No primeiro documento de cada série, esse campo
  fica vazio.

Isto está implementado no `AssinaturaFiscalService` e testado no
`CadeiaFiscalTest`. O que **não** confirmei com a mesma certeza é o
formato exato da string assinada campo a campo — reconstruí-a a partir do
que é conhecido publicamente sobre a família SAF-T lusófona
(`Fatura::construirStringParaAssinar()` tem o detalhe e o aviso). Confirma
isto contra a documentação técnica atual da AGT antes de produção.

## Estrutura entregue

```
Modules/Faturacao/
├── module.json, composer.json
├── config/config.php                    # chave RSA, algoritmo, taxa de IVA geral
├── database/migrations/                 # series, clientes, produtos, faturas(+linhas),
│                                         # notas_credito_debito(+linhas), recibos
├── app/
│   ├── Contracts/DocumentoFiscalInterface.php   # unifica Fatura/NotaCreditoDebito/Recibo
│   ├── Models/{Serie,Cliente,Produto,Fatura,FaturaLinha,NotaCreditoDebito,NotaCreditoDebitoLinha,Recibo}.php
│   ├── Services/
│   │   ├── NumeracaoService.php         # numeração sequencial sem lacunas, com lock
│   │   ├── AssinaturaFiscalService.php  # cadeia de hash RSA
│   │   ├── FaturaService.php            # criar rascunho + emitir
│   │   ├── NotaCreditoDebitoService.php # idem, incl. anular uma fatura
│   │   └── SafTExportService.php        # gera o XML SAF-T (AO)
│   ├── Traits/Imutavel.php              # bloqueia alteração/exclusão pós-emissão
│   ├── Http/Controllers/{Cliente,Produto,Fatura,SafTExport}Controller.php
│   ├── Jobs/GerarSafTJob.php
│   └── Providers/{FaturacaoServiceProvider,RouteServiceProvider}.php
├── routes/web.php
├── resources/views/{clientes,produtos,faturas,saft}/*.blade.php
└── tests/Feature/CadeiaFiscalTest.php
```

## Decisões de arquitetura mais importantes

**1. `DocumentoFiscalInterface` unifica Fatura, Nota de Crédito/Débito e
Recibo.** A AGT aplica a mesma disciplina (numeração + hash encadeado) a
vários tipos de documento, não só à fatura — por isso `NumeracaoService` e
`AssinaturaFiscalService` não sabem o que é uma "Fatura"; sabem falar com
qualquer coisa que implemente o contrato. Acrescentar um novo tipo de
documento fiscal no futuro é implementar a interface, não reescrever a
cadeia de assinatura.

**2. Emissão em duas fases: `prepararParaEmissao()` + `confirmarEmissao()`.**
A string a assinar precisa do número e da data já atribuídos, mas o hash
só existe depois de assinar — por isso o model primeiro recebe os dados
"provisórios" (fase 1), o `AssinaturaFiscalService` constrói e assina a
string, e só na fase 2 o documento passa a `emitida`. Antes disso, a
`Imutavel` trait não bloqueia nada — o bloqueio olha sempre para o estado
ORIGINAL do registo, nunca para o novo.

**3. Numeração sem lacunas sob concorrência real.** `NumeracaoService`
usa `lockForUpdate()` dentro de uma transação: duas emissões em
simultâneo para a mesma empresa/série nunca saem com o mesmo número nem
saltam um. A criação da própria Serie (na primeira fatura do ano) trata a
race condition da unique constraint explicitamente — ver comentários.

**4. Imutabilidade é só a primeira camada de defesa.** A trait `Imutavel`
protege ao nível do Eloquent (mesmo um super admin da plataforma não
consegue alterar uma fatura emitida por este caminho). Para produção,
considera reforçar com uma segunda camada ao nível da base de dados —
por exemplo, revogar o privilégio `UPDATE`/`DELETE` do utilizador de
aplicação nas tabelas `faturas`, `notas_credito_debito` e `recibos` para
linhas com `estado` final, ou um trigger. A trait não substitui isso.

**5. Correção = novo documento, nunca edição.** `NotaCreditoDebitoService::criarParaAnularFatura()`
é o caminho para corrigir um erro numa fatura já emitida — replica as
linhas da fatura original numa nota de crédito nova, com a sua própria
numeração e cadeia de hash (série `NC`, nunca misturada com `FT`).

**6. `Empresa::podeEmitirFaturas()` é verificado no controller, não só no
middleware.** O Core deixou isto pronto: `subscricao.ativa` bloqueia
acesso total fora do grace period, mas `FaturaController` verifica
adicionalmente `podeEmitirFaturas()` antes de criar ou emitir — durante o
grace period, consegues consultar faturas antigas mas não criar novas
(ver `garantirQuePodeEmitirFaturas()`).

## O que fica para depois (por desenho)

- **Certificação AGT do software** — é um processo administrativo, não
  técnico; ver aviso no topo.
- **Recibos e notas de crédito/débito não têm UI própria** — os models e
  services existem e estão testados (`NotaCreditoDebitoService`), falta o
  controller/views equivalentes aos de Fatura.
- **Conformidade integral do SAF-T** — o XSD 1.01_01 de referência já está incluído
  e fixado por SHA-256; o `SafTExportService` ainda gera uma estrutura provisória e não
  passa todos os elementos/limites do esquema. O job mantém os ficheiros não conformes
  apenas para diagnóstico, sem os publicar.
- **Faturas de outros módulos** (ex.: a subscrição SaaS da própria
  plataforma) não passam por aqui — este módulo fatura AS EMPRESAS
  clientes da plataforma aos SEUS PRÓPRIOS clientes, não a relação entre
  a plataforma e as empresas (essa é o Módulo de Subscrições).

## Instalação

1. **Copiar o módulo** (a seguir ao Core) e `composer dump-autoload`.

2. **Gerar uma chave RSA de desenvolvimento** (nunca committer a privada):
   ```bash
   mkdir -p storage/app/faturacao/chaves
   openssl genrsa -out storage/app/faturacao/chave-privada-local.pem 2048
   echo "storage/app/faturacao/" >> .gitignore
   ```
   A chave genérica é aceite apenas em `local/testing` com a comunicação AGT desligada.
   A implementação de produção procura a chave privada por NIF em
   `FATURACAO_CHAVES_DIR/{NIF}.pem`. O âmbito jurídico da chave (produtor do software
   ou empresa emitente) continua pendente de confirmação na homologação; ver H10.

3. **Variáveis de ambiente**:
   ```
   FATURACAO_CHAVE_PRIVADA_PATH=storage/app/faturacao/chave-privada-local.pem
   FATURACAO_CHAVES_DIR=storage/app/faturacao/chaves
   FATURACAO_CHAVE_VERSAO=1
   FATURACAO_TAXA_IVA_GERAL=14.0
   FATURACAO_SAFT_SOFTWARE_VALIDATION_NUMBER=0
   ```

4. **Migrar**
   ```bash
   php artisan migrate
   ```
   A migration `faturacao_chaves_publicas` guarda a chave pública e o fingerprint
   por empresa/versão no momento da emissão. O registo é imutável por versão e é
   usado para verificar JWS na submissão AGT e na pré-validação SAF-T.
   Documentos emitidos antes desta migration não são preenchidos automaticamente:
   sem a chave original correspondente, ficam bloqueados para envio/exportação fiscal.
   Não associes a chave actual a documentos antigos sem prova de que foi a chave usada.
   Não há seeder — as séries de numeração criam-se sozinhas na primeira
   emissão de cada ano (ver `NumeracaoService::obterOuCriarSerie`).

5. **Correr os testes** (geram e descartam a sua própria chave RSA de teste,
   não usam a chave de produção):
   ```bash
   php artisan test --filter=CadeiaFiscalTest
   ```

## Rotas principais

| Rota | Método | Descrição |
|---|---|---|
| `/faturacao/clientes` | GET/POST | Listar/criar clientes |
| `/faturacao/produtos` | GET/POST | Listar/criar produtos |
| `/faturacao/faturas` | GET | Listar faturas na interface web |
| `/api/v1/faturacao/faturas` | GET | API versionada de consulta paginada (token Sanctum + `faturacao.acesso`) |
| `/faturacao/faturas/criar` | GET | Formulário de nova fatura |
| `/faturacao/faturas` | POST | Guardar rascunho |
| `/faturacao/faturas/{fatura}` | GET | Ver fatura (rascunho ou emitida) |
| `/faturacao/faturas/{fatura}/emitir` | POST | Emitir (numeração + hash, irreversível) |
| `/faturacao/saft` | GET/POST | Pedir exportação SAF-T (AO) |

## Sugestão para a próxima entrega

Core, Subscrições e Faturação cobrem o essencial "genérico" do sistema.
Atelier de Costura e Estúdio de Música ficam agora como módulos de negócio
verticais — cada um só precisa de `BelongsToTenant` nos seus models e,
onde vender bens/serviços a clientes gerar necessidade de fatura, podem
chamar `FaturaService` diretamente (ex.: fechar uma encomenda do Atelier e
criar logo o rascunho de fatura correspondente).


## Assinatura JWS (AGT) — regime atual

Desde a Fase 1 da adequação à Facturação Electrónica (Decreto Presidencial
71/25 e Decreto Executivo 683/25), cada documento é assinado segundo a
especificação oficial da AGT (quiosque AGT > Facturação Electrónica):

- **JWS compacto, RS256** (RSA + SHA-256), cabeçalho `{"alg":"RS256","typ":"JWT"}`,
  Base64URL sem padding, **chave RSA de pelo menos 2048 bits** (chaves mais
  fracas são recusadas).
- O que se assina é o **objecto JSON do documento** (`documentNo`,
  `taxRegistrationNumber`, `documentType`, `documentDate`, `customerTaxID`,
  `customerCountry`, `companyName`, `documentTotals`), em JSON canónico — não
  uma string concatenada. Comprador sem NIF => `999999999`.
- O JWS completo fica na coluna `hash` de cada documento (a antiga assinatura
  RSA-SHA1 de 172 caracteres, do Ofício Circulado 50001/2013, **já não se usa**).
  `hash_anterior` mantém-se apenas como cadeia interna para deteção de lacunas;
  não faz parte do objecto assinado.
- **O IVA é arredondado por excesso** ao cêntimo (regra do campo `taxContribution`).
- Chaves por empresa: `storage/app/faturacao/chaves/{NIF}.pem` (emitidas pela AGT
  no Portal do Contribuinte). Sem esse ficheiro a emissão **falha**: a chave por omissão só
  é aceite em desenvolvimento/testes (`APP_ENV` local/testing e AGT desligada). Ver
  `docs/CHAVES.md` e `php artisan faturacao:verificar-chaves`.

Ainda **não** feito (fases seguintes): pedido de séries à AGT, envio
`registarFactura`, QR Code, tipos de operação, códigos de isenção e SAF-T(AO).
Este módulo continua a não substituir a certificação do software pela AGT.


## Séries da AGT (Fase 2a)

Com `FATURACAO_AGT_ATIVO=true` o módulo deixa de numerar localmente: só emite em
**séries autorizadas pela AGT**. O `documentNo` passa a ser `{tipo} {seriesCode}/{n}`
(ex.: `FT FT6325S2C/10006`) e a numeração pára no último número autorizado.

1. Pede as credenciais de produtor à AGT (e-mail a `produtores.dfe.dcrr.agt@minfin.gov.ao`
   com o nome e o NIF da empresa) e regista o software/chave pública do software.
2. Cada empresa adere à faturação eletrónica no Portal do Contribuinte e a sua chave
   privada vai para `storage/app/faturacao/chaves/{NIF}.pem`.
3. Pede a série: `php artisan faturacao:agt-solicitar-serie <empresa> FT`
   (repete para NC, ND e RG; RC permanece bloqueado enquanto a forma do payload divergir entre o Anexo I do Decreto 683/25 e o schema vivo 2.0 da AGT).

A implementação local de envio, consulta de estado e QR Code existe; a aceitação real continua dependente de homologação AGT.


## Envio à AGT (Fase 2b)

Com `FATURACAO_AGT_ATIVO=true`, cada documento suportado emitido (FT, NC, ND, RG) fica registado em
`agt_submissoes` na mesma transação da emissão. Depois do commit, um job por empresa tenta
submeter imediatamente os pendentes (`registarFactura`) através do worker da fila. O comando
`php artisan faturacao:agt-sincronizar` (agendado de minuto a minuto) funciona como recuperação
e consulta os estados dos enviados (`obterEstado`): `valido`, `invalido` (erros da AGT
guardados em `erros`), `rejeitado` ou `erro`. O que se envia é copiado do JWS guardado
no documento, por isso é igual ao que foi assinado.

Limitações atuais (os documentos nestes casos ficam em `erro`, sem bloquear os outros):
isenções enquanto a tabela de motivos não estiver confirmada (ver "Fase 2 da auditoria"),
documentos em divisa, recibos sem fatura (recusados logo na emissão com a AGT ativa).
`operationType` usa `SG` como padrão para linhas sem produto associado; com a AGT activa,
linhas ligadas a produtos do catálogo exigem classificação explícita (`TB`, `SG`, etc.), porque
o catálogo ainda não distingue bens de serviços. Só a taxa de 14% (`NOR`) está mapeada em
`agt.codigos_taxa`; outras taxas continuam bloqueadas até existir mapeamento confirmado.
Um documento `invalido`/`rejeitado` só se corrige com um documento novo
(regra E46): `php artisan faturacao:agt-corrigir <id>` (só faturas).

Submissões **sem `requestID`** que ficam paradas — em `erro` técnico ou a aguardar intervenção por
`PAYLOAD_DIVERGENTE` (o corpo reconstruído já não coincide com o pedido original do UUID) — têm saída
operacional: `php artisan faturacao:agt-reenviar` lista-as e `php artisan faturacao:agt-reenviar <id>` repõe a
submissão em `pendente` para o próximo job de envio ou para `faturacao:agt-sincronizar`. Em `PAYLOAD_DIVERGENTE` o pedido original
pode já ter sido aceite pela AGT: o comando pede confirmação (`--confirmo-ausencia-na-agt` dispensa-a, e só deve ser usada depois de confirmar no portal da AGT que o documento não consta) e o reenvio segue com um
UUID novo, por isso confirma antes no portal da AGT que o documento não está registado. Com `requestID` nunca
se reenvia: consulta-se o estado original.


## Cliente congelado e QR Code (Fase 3a)

- **Cliente congelado:** na emissão, o NIF, o nome e o país do cliente ficam gravados no documento
  (`cliente_nif`, `cliente_nome`, `cliente_pais`). Editar o cliente depois já não altera o que foi
  assinado, mostrado ou enviado à AGT. Documentos anteriores (sem estes campos) usam os dados atuais.
- **QR Code:** com `FATURACAO_AGT_ATIVO=true`, a fatura mostra o QR Code da AGT
  (`.../consultar-fe?emissor={NIF}&document={documentNo}`, espaços => `%20`), PNG 350x350
  (escrito sem GD nem zlib, por isso funciona em qualquer PHP). A AGT indica "versão 4 (33x33)", mas o URL tem ~120 bytes e a
  versão 4 só comporta 62 com correção M: usa-se a menor versão que o comporta. O logótipo da AGT
  no centro (opcional, <20%) não está incluído. O QR é gerado por `Support/QrEncoder` (PHP puro, sem dependências), validado módulo a módulo contra a biblioteca de referência python-qrcode (versões 1 a 10, correção M).

**Bloqueado (SAF-T):** o exportador SAF-T grava o JWS completo (~750 caracteres) no campo `Hash`.
O esquema SAF-T(AO) público (SAFTAO1.01_01, 2020) limita esse campo a 172 caracteres. Falta a
especificação atual da AGT para o SAF-T com faturação eletrónica; até a haver, não uses o SAF-T
exportado para submissões.

## Auditoria técnica — estado das correções

Revisão feita contra o código de `main`. Distingue-se **implementado**, **testado
automaticamente** e **validado em homologação AGT**. Nada neste módulo está
certificado pela AGT.

**Já corrigido antes desta revisão (verificado no código):** chave genérica só em
`local`/`testing` e com a AGT desligada; nota de crédito exige a fatura de origem;
`GuardaEmissao` aplicada a faturas, recibos e notas; série AGT escolhida por
estabelecimento; `Dinheiro` rejeita entradas inválidas; `ValidacaoLinhas` central
chamada pelos serviços; recibos de adiantamento recusados com a AGT ativa;
produtos filtrados por empresa no `AgtDocumentoBuilder`.

**Corrigido nesta revisão:**
- Nota de débito não liquida IVA (`FATURACAO_ND_LIQUIDA_IVA=false`, por omissão);
  o pedido à AGT segue sem bloco `taxes` — confirmar em homologação.
- Limite de crédito também por taxa de IVA, além do total bruto.
- SAF-T: `ProductID`/`ProductVersion` configuráveis; o XSD 1.01_01 de referência
  está incluído em `resources/xsd/` e é fixado por SHA-256. `FATURACAO_SAFT_XSD_PATH`
  serve apenas para apontar para uma cópia externa com a mesma identidade verificada.
  Só um XML validado por esse esquema pode ser publicado ou descarregado; ficheiros sem
  validação ficam em `rejeitados/` apenas para diagnóstico e versões anteriormente
  validadas do mesmo período ficam em `historico/`. O exportador continua provisório:
  a presença do XSD não corrige os campos/estruturas ainda em falta nem substitui certificação.

**Em aberto (não resolvido):**
- SAF-T (AO) completo: `TaxTable`, `DocumentTotals`, recibos e o limite do campo
  `Hash` dependem do XSD oficial.
- Isenções de IVA (códigos M) e demais códigos de taxa AGT.
- Fluxo de correção de documentos rejeitados; rotas/interface de notas e recibos;
  edição/eliminação de rascunhos.
- Matriz de requisitos legais; testes em MySQL com concorrência real;
  homologação com a AGT.

### Rascunhos e anulação (parte 2)

- Rascunhos de fatura podem ser editados (`GET/PUT /faturacao/faturas/{id}`) e
  eliminados (`DELETE`); com lock na linha, para não colidir com a emissão.
  Faturas emitidas continuam imutáveis (trait, triggers e `DomainException`).
- Anulação total por nota de crédito a partir da página da fatura
  (`POST /faturacao/faturas/{id}/anular`, só Administrador): criar + emitir na
  mesma transação; o motivo tem no máximo 60 caracteres (o limite enviado à AGT).
- Continua por fazer: notas de crédito **parciais** e notas de débito pela
  interface, recibos pela interface, e o fluxo de correção de documentos rejeitados.

## Fase 2 da auditoria (complemento)

Acrescenta ao que está acima o que ainda faltava. Cada ponto tem teste automático.

- **Isenções (IVA 0%)**: cada linha a 0% exige `motivo_isencao` (tabela `faturacao.motivos_isencao`);
  segue para a AGT como IVA/`ISE` ou NS conforme o tipo do motivo, sempre com `taxExemptionCode`.
  Para ativar: `FATURACAO_TAXAS_IVA_PERMITIDAS=14,0`. **A tabela é uma transcrição de terceiros, não o
  Anexo 6.4 oficial**: com a AGT ativa, as isenções só funcionam depois de a comparares com o anexo e
  definires `FATURACAO_MOTIVOS_ISENCAO_CONFIRMADOS=true`.
- **Nota de débito**: continua a seguir sem bloco `taxes`. Se preferires enviá-la como não sujeita,
  define `FATURACAO_AGT_ND_CODIGO_NS` (código de tipo NS da tabela, com a tabela confirmada):
  segue com `taxType` NS + `taxExemptionCode`. Confirma em homologação qual das duas a AGT aceita.
- **Preço, quantidade e taxa são obrigatórios**: um valor em falta ou vazio nunca vira 0 em silêncio.
- **Chaves**: assinar sem empresa já não cai na chave genérica fora de desenvolvimento;
  `php artisan faturacao:verificar-chaves` e `docs/CHAVES.md` (verificação e rotação).
- **Correção de faturas rejeitadas**: `php artisan faturacao:agt-corrigir <id da submissão>` cria o
  rascunho do documento novo; ao emitir segue com `documentStatus` C + `rejectedDocumentNo`.
  Só faturas; NC/ND/recibos rejeitados exigem tratamento manual.
- **Auditoria da cadeia**: `faturacao:verificar-cadeia` usa a chave pública de cada empresa, confere o
  número do documento e o intervalo autorizado pela AGT, e com `--agt` a correspondência com a AGT.
- **SAF-T**: a estrutura ganhou `TaxTable`, `DocumentTotals` e o imposto/isenção por linha, mas
  **continua provisória** (sem namespace, sem recibos, `Hash` > 172 caracteres).
- **Documentação**: `docs/CHAVES.md`, `docs/HOMOLOGACAO_AGT.md` (checklist e evidências) e
  `docs/MATRIZ_REQUISITOS_FISCAIS.md` (rascunho a validar contra a lei).

**Continua em aberto** (não se resolve só com código): conformidade fiscal integral e certificação do
software; XSD oficial e estrutura SAF-T completa; confirmação da tabela de motivos de isenção (Anexo 6.4);
homologação real com a AGT; descontos, divisas, retenções e os restantes tipos de documento; versão
para impressão com o layout fiscal.

## Fase 3 da auditoria (interface)

A interface passa a mostrar o que o serviço já fazia. Cada ponto tem teste HTTP.

- **Estado na AGT à vista** (com a comunicação AGT ativa) nas faturas, notas e recibos e nas listas:
  «Enviado» não é confirmação fiscal — só «Válido» o é; erros da AGT visíveis.
- **Correção de fatura inválida/rejeitada** pelo botão «Criar rascunho de correção» (Administrador), com a
  mesma lógica do comando `faturacao:agt-corrigir`: a fatura rejeitada e a correção apontam uma para a outra.
- **Notas de crédito e de débito**: lista, rascunho, emissão (Administrador) e eliminação de rascunhos. A
  nota de crédito parte das linhas da fatura (reduz quantidades para creditar só uma parte); a de débito
  não leva IVA. Erros de regra voltam ao formulário com a mensagem, sem perder as linhas.
- **Recibos**: lista e emissão a partir da fatura (Administrador), com o valor em dívida
  (total − recibos − notas de crédito) e recusa de valores acima disso.
- **Na fatura**: «Recebimentos» (recebido, creditado, em dívida) e as ações «Registar recibo», «Nota de
  crédito (parcial)» e «Nota de débito».
- O formulário de nova fatura conserva as linhas depois de um erro.

Fica por fazer: versão para impressão (o layout fiscal tem de ser validado contra a lei), recibos de
adiantamento (a AGT ainda não os suporta aqui), edição de notas em rascunho (elimina-se e recria-se) e
correção assistida de notas de crédito/débito e recibos rejeitados.

## Gestão de fornecedores e compras

- Fornecedores são registados no âmbito da empresa e o NIF é único por empresa.
- Uma compra é criada como rascunho, com fornecedor, datas, referência externa e linhas de artigos.
- As linhas guardam uma fotografia da descrição, quantidade, preço unitário e taxa de IVA registadas no momento.
- Os totais monetários são calculados através de `Dinheiro`, evitando operações com `float`.
- Guardar a compra não altera o stock.
- A confirmação de receção é transacional: bloqueia a compra, cria entradas através do `StockService` e muda o estado para `recebida`.
- Cada linha usa uma chave de idempotência própria (`compra:{id}:linha:{id}`) para impedir entradas duplicadas.
- O fluxo não emite faturas de venda nem substitui documentos fiscais emitidos pelo fornecedor. O registo contabilístico e fiscal de compras será uma fase separada, sujeita às regras aplicáveis em Angola.

### Contas a pagar e pagamentos de compras

- Cada compra mantém o total pago e o estado financeiro separado do estado de receção da mercadoria.
- Permite registar pagamentos parciais e liquidar o saldo, com data, método, referência e observações.
- A operação bloqueia a compra em transação e impede pagamentos superiores ao saldo em dívida.
- O histórico de pagamentos fica associado à empresa e à compra.
- A listagem de compras mostra saldo em dívida, compras vencidas e valor vencido, com filtros por estado financeiro e vencimento.
- O registo de pagamento é um controlo interno de tesouraria; não emite recibo fiscal nem substitui o documento do fornecedor.

### Resolução segura de registos por empresa

Em rotas protegidas pelo middleware `tenant`, os controladores devem receber os identificadores como valores escalares (`int`) e resolver os modelos com `Model::query()->findOrFail($id)` apenas dentro da ação. Evita-se assim o route model binding implícito antes da identificação do tenant. Esta regra aplica-se também a operações de compras e fornecedores; a validação de pertença à empresa permanece obrigatória nos serviços que executam alterações.


## Recibos RG no Schema 2 — activação condicionada

Os recibos RG usam paymentReceipt e referenciam as linhas da factura de origem.
A aplicação guarda um snapshot imutável das alocações de base, IVA e bruto por
linha. O builder valida a reconciliação com os três totais assinados e com o
valor do recibo; a homologação operacional continua separada.

Por segurança, a comunicação RG fica bloqueada por omissão. A flag
FATURACAO_AGT_RG_ALOCACAO_HOMOLOGADA permanece false até os cenários de
pagamento parcial, arredondamentos e múltiplas linhas terem sido confirmados
no ambiente HML da AGT. Só depois dessa confirmação operacional deve ser
definida como true.

Mesmo com a flag activa, continuam bloqueados RG com notas de crédito/débito,
abatimentos ou recibos anteriores sem snapshot completo. A alocação distribui base
e IVA separadamente pelos saldos de cada linha, preservando a classificação fiscal
original, incluindo taxas diferentes; os testes de regressão correspondentes ainda
aguardam execução. RC permanece bloqueado com AGT activa: o Anexo I do Decreto 683/25
descreve `paymentReceipt`, mas o schema vivo 2.0 da AGT indica `lines` para RC. Não
converter RC em RG nem activar um payload presumido antes de esclarecimento oficial
ou homologação reproduzível.

Esta flag não representa certificação do software pela AGT.

## Adiantamentos e abatimentos FA→FT

O abatimento actual é um movimento de reconciliação interna e não emite, por si só, a nota de crédito necessária à regularização fiscal do adiantamento. Por isso, com a comunicação AGT activa, a operação fica bloqueada por omissão. `FATURACAO_AGT_ABATIMENTOS_HOMOLOGADOS` deve permanecer `false` até a representação documental estar definida e confirmada em homologação AGT; não activar apenas para desbloquear o fluxo.
## Autorização por empresa

As rotas autenticadas usam o middleware `permission:` depois de `tenant`.
O catálogo `Support\\PapeisFaturacao` provisiona capacidades por empresa,
de forma aditiva e idempotente:

- `faturacao.acesso`: áreas correntes, clientes e criação/gestão de rascunhos.
- **Gestor**: consulta documentos, emite faturas e recibos, gere catálogo,
  supervisiona orçamentos, fornecedores, compras e stock.
- **Operador**: consulta produtos/clientes, cria orçamentos e rascunhos,
  prepara compras e regista entradas/saídas de stock.
- **Administrador**: recebe o catálogo completo, incluindo anulações,
  correções, notas fiscais, evidências do adquirente e SAF-T.
- **Operador** não consulta documentos emitidos, recibos, notas ou conta corrente
  de clientes, não gere produtos/fornecedores, não aprova/recebe/paga/cancela
  compras, não altera estados/converte orçamentos e não faz ajustes diretos de stock.
- Costureira e Engenheiro ficam bloqueados no módulo mesmo que acumulem outro
  papel; só Administrador mantém a exceção quando acumula um papel especializado.

As permissões `faturacao.documentos.emitir`, `faturacao.documentos.ver`,
`faturacao.catalogo.gerir`, `faturacao.orcamentos.supervisionar`,
`faturacao.compras.preparar` e `faturacao.stock.movimentar` separam as
operações delegáveis das operações fiscais reservadas. A emissão continua
sujeita às regras de regime IVA, assinatura, comunicação AGT e subscrição;
permissões não contornam esses bloqueios.

Para empresas já existentes, depois de implantar a versão, executar uma vez:

```bash
php artisan core:provisionar-servicos
```

O comando percorre os provisionadores dos serviços ativos. Não altera
documentos, séries, numeração, assinaturas, configurações fiscais ou dados
financeiros.


## SAF-T AO 1.01: Hash legado e assinatura JWS

O campo `Hash` do XSD SAF-T AO 1.01 tem limite de 172 caracteres e pertence ao formato de assinatura legado definido para o ficheiro SAF-T. A API de Facturação Electrónica regulada pelo Decreto Executivo n.º 683/25 usa o campo distinto `jwsDocumentSignature` (JWS/RS256). O JWS completo guardado actualmente na coluna `hash` não pode ser exportado directamente como `Hash` SAF-T.

O exportador mantém a serialização provisória sem converter, truncar ou extrair segmentos do JWS. A validação XSD é a barreira obrigatória antes da publicação: um XML cujo `Hash` não respeite o XSD 1.01_01 é rejeitado e guardado apenas para diagnóstico, nunca publicado. A coluna `hash_anterior` é a cadeia interna da assinatura JWS e também não constitui uma assinatura SAF-T legada. Até existir uma especificação e persistência separadas para o formato SAF-T aplicável, os documentos electrónicos actuais não podem ser publicados como SAF-T 1.01. Esta limitação não altera a assinatura nem a comunicação de Facturação Electrónica à AGT.

## Reconciliação documental — estado verificado em 30/12/2026

Este documento contém várias notas de fases anteriores. Para evitar que um estado histórico seja interpretado como actual, aplicam-se as seguintes distinções:

- **Facturação Electrónica AGT:** o envio, consulta de estado e QR Code têm implementação local; os testes com `Http::fake` não comprovam aceitação pela AGT. A homologação real continua pendente.
- **SAF-T AO 1.01_01:** o exportador permanece provisório. O JWS RS256 completo não é uma assinatura SAF-T legada e não pode ser copiado/truncado para o campo `Hash`. A validação XSD integral e a aceitação AGT não estão demonstradas.
- **Payments:** a existência de classes/serializador não significa que o bloco esteja concluído. A pré-validação bloqueia períodos com recibos enquanto o mapeamento completo de origem, linhas, impostos, estados e totais não estiver validado.
- **FA/adiantamentos:** não assumir que uma factura de adiantamento está suportada pelo XSD adoptado nem que o abatimento à factura final está homologado. Os fluxos de sinal Atelier/Estúdio permanecem bloqueados para submissão AGT.
- **RC:** a divergência entre o Anexo I do Decreto Executivo n.º 683/25 e o schema operacional AGT 2.0 permanece por esclarecer. Manter bloqueio com AGT activa.
- **Notas de crédito parciais:** existe correcção para a tolerância de arredondamento por linha, mas isso não prova que todas as combinações de abatimentos, impostos e documentos de origem estejam homologadas.
- **Regimes simplificado/exclusão:** os bloqueios locais são intencionais até existir mapeamento legal e aceitação HML; não remover para permitir emissão.
- **CI:** os workflows da PR #281 passaram nos respectivos testes de qualidade, MySQL/concorrência, E2E CSP e auditorias de dependências. Estes resultados não são uma execução integral do XSD SAF-T nem homologação fiscal.

As secções e listas de tarefas anteriores mantêm-se como histórico de auditoria. Quando uma tarefa tiver sido substituída por implementação posterior, deve ser actualizada com referência à PR/commit e teste correspondente; não se deve apagar o histórico nem marcar como homologado sem prova externa.
