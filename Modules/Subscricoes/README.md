# Subscrições e Pagamentos (SaaS Billing)

Segunda entrega do sistema: controla o ciclo de vida da subscrição de cada
empresa (plano, referência de pagamento, confirmação, renovação) e liga-se
ao **Core** — que já tinha os campos (`estado_subscricao`,
`periodo_tolerancia_ate`) e os métodos (`TenantService::ativar/suspender`)
preparados precisamente para este módulo.

> **Depende do módulo Core.** Instala o Core primeiro — este módulo usa
> `Modules\Core\Models\Empresa`, `Modules\Core\Services\TenantManager` e
> `Modules\Core\Services\TenantService` diretamente.

## Sobre o gateway de pagamento — o que encontrei

Pesquisei as opções para "Multicaixa Express" antes de escrever código,
porque não faz sentido inventar uma API. Eis o que está realmente
disponível hoje:

- **EMIS GPO** é o gateway "oficial" por trás do Multicaixa Express. A
  adesão faz-se através de um banco (vi um formulário de adesão do Access
  Bank), com três formas de integração: API completa (com certificação),
  iFrame simples, ou através de um PST-SP (integrador certificado). O
  cliente final paga pela app MCX Express, por número de telemóvel ou QR
  Code. É um processo robusto mas com fricção de arranque — não dá para
  gerar uma referência de teste sem passar pela adesão bancária.
- **ProxyPay** (proxypay.co.ao) é um agregador de pagamento por referência
  no Multicaixa, com documentação pública e SDKs de terceiros em vários
  ecossistemas (Ruby, Node.js, PHP, plugins Magento/WooCommerce). É a opção
  com o caminho de integração mais direto para arrancar — por isso é a que
  implementei (`ProxyPayGateway`).
- Também encontrei **AppyPay** e **Ekwanza**, dois wrappers não-oficiais
  que também dão acesso ao GPO/Multicaixa Express (incluindo cobrança
  "push" por número de telemóvel, não só referência). Não os implementei
  para não multiplicar integrações não testadas nesta entrega, mas como a
  arquitetura está desenhada por trás de `GatewayPagamentoInterface`,
  qualquer um destes é, no limite, uma nova classe.

**Limite de validação:** a integração foi comparada com a documentação pública da API v2, mas ainda não foi testada com credenciais reais. Antes de produção, confirma os pedidos e respostas no sandbox da ProxyPay, sobretudo a criação da referência e os campos aceites. Os webhooks usam `X-Signature`, HMAC-SHA-256 do corpo HTTP original, com a API key como segredo; a aplicação rejeita assinaturas inválidas e não aceita tokens na query string.

## Estrutura entregue

```
Modules/Subscricoes/
├── module.json, composer.json
├── config/config.php                      # gateway ativo, credenciais, moeda
├── database/
│   ├── migrations/                        # planos, subscricoes, pagamentos
│   └── seeders/PlanosSeeder.php           # 3 planos de exemplo (ajustar preços)
├── app/
│   ├── Models/{Plano,Subscricao,Pagamento}.php
│   ├── Services/
│   │   ├── Gateways/
│   │   │   ├── Contracts/GatewayPagamentoInterface.php
│   │   │   └── ProxyPayGateway.php
│   │   ├── SubscricaoService.php          # inicia subscrição + referência
│   │   └── PagamentoService.php           # confirma pagamento (idempotente)
│   ├── Http/
│   │   ├── Controllers/{PlanoController,SubscricaoController,Webhooks/ProxyPayWebhookController}.php
│   │   ├── Requests/IniciarSubscricaoRequest.php
│   │   └── Middleware/VerificarAssinaturaWebhook.php
│   ├── Jobs/{ProcessarPagamentoConfirmadoJob,VerificarSubscricoesExpiradasJob}.php
│   ├── Notifications/PagamentoConfirmadoNotification.php
│   ├── Exceptions/GatewayPagamentoException.php
│   └── Providers/{SubscricoesServiceProvider,RouteServiceProvider}.php
├── routes/{web,api}.php
├── resources/views/{planos/index,subscricao/pendente}.blade.php
└── tests/Feature/FluxoPagamentoTest.php
```

## Decisões de arquitetura mais importantes

**1. `Empresa.estado_subscricao` continua a ser a fonte usada para
controlo de acesso; `Subscricao` é a fonte de verdade detalhada.** Sempre
que uma subscrição muda de estado, o `SubscricaoService`/`PagamentoService`
chamam o `TenantService` do Core para manter os dois sincronizados. O
middleware `VerificarSubscricaoAtiva` do Core continua a só olhar para
`Empresa`, sem precisar de saber que este módulo existe — é isto que
permite que os módulos futuros (Atelier, Estúdio) não tenham de repetir
esta lógica.

**2. Webhooks e jobs agendados correm com bypass explícito de tenant.**
Descobri isto a meio da implementação: `Pagamento` e `Subscricao` usam a
trait `BelongsToTenant` do Core (correto — são dados de negócio de uma
empresa), mas um webhook do gateway não tem nenhum utilizador autenticado,
logo não há tenant definido, e a `TenantScope` fail-closed bloquearia
sempre a busca pela referência. A solução foi usar
`TenantManager::semTenant()` explicitamente nos dois sítios onde isso
acontece (`PagamentoService::localizarPorReferencia/confirmar` e
`VerificarSubscricoesExpiradasJob`) — nunca de forma automática ou ampla.
Vale a pena leres os comentários nesses ficheiros.

**3. Confirmação de pagamento é idempotente.** Gateways reenviam webhooks
(falhas de rede, timeouts). `PagamentoService::confirmar()` verifica o
estado atual antes de qualquer escrita — confirmar duas vezes o mesmo
pagamento nunca duplica o período de subscrição.

**4. O webhook nunca faz trabalho pesado.** `ProxyPayWebhookController`
só interpreta o payload e despacha `ProcessarPagamentoConfirmadoJob` — a
escrita na base de dados e o envio de notificações correm em fila, para o
gateway receber um 200 rápido (evita reenvios desnecessários por timeout).

**5. Confirmação manual reutiliza o mesmo caminho.** `PagamentoService::confirmar()`
aceita um `$confirmadoPor` opcional — é o gancho para um super admin
confirmar uma transferência bancária reconciliada manualmente (o "outros
métodos alternativos" do pedido original), sem duplicar lógica.

## O que fica para depois (por desenho)

- **Confirmação manual sem UI web dedicada** — existe o comando de suporte `php artisan subscricoes:confirmar-manual`, com operador, valor, comprovativo e justificação obrigatórios e registo de auditoria. Continua a faltar um ecrã/controller web de administração; o comando não substitui essa interface.
- **Lembrete de renovação** — `aviso_renovacao_dias` já está na
  configuração, mas a notificação em si não foi escrita nesta entrega.
- **EMIS GPO direto / AppyPay / Ekwanza** — ficam como implementações
  alternativas de `GatewayPagamentoInterface`, não construídas aqui.
- **Faturas geradas pela subscrição em si** (a "fatura da fatura", por
  assim dizer) pertencem ao Módulo de Faturação, não a este.

## Instalação

1. **Copiar o módulo** (a seguir ao Core) e correr `composer dump-autoload`.

2. **Variáveis de ambiente** — acrescenta ao `.env`:
   ```
   SUBSCRICOES_GATEWAY=proxypay
   PROXYPAY_BASE_URL=https://api.proxypay.co.ao
   PROXYPAY_API_KEY=
   SUBSCRICOES_MOEDA=AOA
   SUBSCRICOES_VALIDADE_REFERENCIA_DIAS=3
   SUBSCRICOES_AVISO_RENOVACAO_DIAS=3
   ```

3. **Migrar e semear**
   ```bash
   php artisan migrate
   php artisan db:seed --class="Modules\Subscricoes\Database\Seeders\PlanosSeeder"
   ```
   Edita os preços em `PlanosSeeder` antes disto — os valores incluídos são
   apenas exemplos para desenvolvimento.

4. **Configurar o webhook na ProxyPay** — no painel da tua conta, aponta as
   notificações de pagamento para:
   ```
   https://<o-teu-dominio>/api/webhooks/proxypay
   ```
   O endpoint valida `X-Signature` com HMAC-SHA-256 do corpo HTTP original,
   usando `PROXYPAY_API_KEY` como segredo, conforme a documentação oficial
   da API v2. Não uses tokens na query string.

5. **Garantir que o scheduler e as filas estão a correr** — no Codespace
   (ou no servidor):
   ```bash
   php artisan schedule:work   # ou schedule:run via cron a cada minuto
   php artisan queue:work      # idealmente gerido pelo Laravel Horizon (ver Core)
   ```
   Sem isto, os pagamentos ficam confirmados na fila mas nunca processados,
   e as subscrições vencidas nunca transitam para suspensa/expirada.

6. **Correr os testes**
   ```bash
   php artisan test --filter=FluxoPagamentoTest
   ```

## Rotas principais

| Rota | Método | Descrição |
|---|---|---|
| `/planos` | GET | Página de preços |
| `/subscricao` | POST | Inicia subscrição a um plano (gera referência) |
| `/subscricao/pagamentos/{pagamento}` | GET | Mostra a referência gerada |
| `/api/webhooks/proxypay` | POST | Recebe confirmação de pagamento (ProxyPay) |

## Sugestão para a próxima entrega

Com o Core e as Subscrições prontos, já dá para uma empresa se registar,
subscrever, pagar e manter o acesso — o essencial do "SaaS" em si está
fechado. A partir daqui, tanto o **Atelier de Costura** como o **Estúdio
de Música** são módulos de negócio "normais" (cada um só precisa de
`BelongsToTenant` nos seus models), sem mais nenhuma peça de infraestrutura
em falta. Diz qual preferes.

## Operação e reconciliação

- **Caixa de entrada de webhooks** (`webhook_eventos`): todo o webhook autenticado é guardado antes de ser confirmado ao gateway; reenvios idênticos são deduplicados.
- `php artisan subscricoes:reconciliar` — reprocessa webhooks pendentes, repete cancelamentos remotos falhados e lista anomalias (código de saída 1 se houver). Corre de 10 em 10 min no scheduler. Use `--resolver=ID` para marcar um evento tratado manualmente.
- `php artisan subscricoes:saude` — verifica scheduler, fila e webhooks por processar (de hora a hora).
- Requer `php artisan queue:work` e `php artisan schedule:run` (cron) ativos.
- Renovações: `SUBSCRICOES_RENOVACAO_PRECO=contratado|atual`.

## Operações de suporte

```bash
# Valida chave, entidade Multicaixa e sandbox/produção (corre também diariamente)
php artisan subscricoes:verificar-configuracao

# Confirmação manual — só super admin; valor, comprovativo e justificação obrigatórios.
# Cada tentativa fica na auditoria (log "pagamentos"). Não repete pagamentos já confirmados.
php artisan subscricoes:confirmar-manual 42 \
  --operador=admin@exemplo.ao --valor=15000.00 \
  --comprovativo="BAI-2026-10-17-00123" \
  --justificacao="Transferência recebida após expirar a referência"
```

Uma confirmação manual também aplica um pagamento recebido depois de a renovação
automática ter sido cancelada (a via automática continua a recusá-lo).

## Reconciliação documental (2026-12-30)

A confirmação manual de pagamentos **não é apenas um método interno sem interface operacional**: existe o comando de consola `php artisan subscricoes:confirmar-manual`, documentado em “Operações de suporte”, com operador, valor, comprovativo e justificação obrigatórios e registo de auditoria. A limitação continua a ser a ausência de uma interface web administrativa dedicada; não afirmar que existe um ecrã de confirmação manual.

A integração ProxyPay permanece por validar com credenciais reais/sandbox do fornecedor. Os testes automatizados e a reconciliação de webhooks não substituem a confirmação do fluxo real de referência, webhook e liquidação.


## Limites financeiros identificados na auditoria (2026-12-30)

A revisão do código integrado em `main` identificou limites que devem ser
considerados antes de tratar o módulo como um sistema completo de pagamentos:

- **Correspondência exacta do montante:** `PagamentoService::validarValorRecebido()`
  compara o valor recebido com o valor devido em unidades menores (duas casas
  decimais). Um valor inferior ou superior lança `DomainException`; não existe
  acumulação de pagamentos parciais, tolerância de diferença ou crédito automático
  de excedente.
- **Tratamento de divergências no webhook:** o job
  `ProcessarPagamentoConfirmadoJob` marca o evento como `rejeitado` quando uma
  regra de negócio falha e regista que é necessária revisão manual. O pagamento
  não é confirmado por esse caminho. A inbox preserva o evento para investigação.
- **Cancelamento não é reembolso:** `ProxyPayGateway::cancelarReferencia()`
  executa `DELETE /references/{id}`. O método trata a referência externa, não
  representa uma devolução de fundos já liquidados. Não foi encontrado no módulo
  um fluxo de reembolso, estorno, chargeback ou reversão de pagamento confirmado,
  nem estados/entidades próprios para registar esses movimentos.
- **Idempotência da inbox:** `webhook_eventos.chave_evento` é SHA-256 do identificador do gateway e do corpo HTTP bruto. Reenvios byte-a-byte são deduplicados; o mesmo conteúdo semântico com JSON serializado de forma diferente pode originar outro evento. A confirmação do pagamento continua protegida pelo lock/idempotência em `PagamentoService`, mas não existe deduplicação semântica por referência + tipo de evento. O teste `WebhookInboxTest` cobre reenvio do mesmo corpo, não esta variação de serialização.
- **Reconciliação actual:** `subscricoes:reconciliar` reprocessa eventos
  recebidos/falhados, repete cancelamentos remotos pendentes e lista eventos
  rejeitados/ilegíveis, pagamentos sem referência, pagamentos confirmados com
  subscrição pendente e referências por cancelar. Ainda não consulta a fila
  persistente de eventos da API v2 (`GET /payments`) nem reconhece eventos
  processados com `DELETE /payments/{id}`. A documentação v2 consultada não
  lista consulta `GET /references`; não assumir endpoints da v1. Também não
  reconcilia liquidações, reembolsos ou chargebacks com o saldo bancário/ProxyPay.
- **Contrato do gateway:** `GatewayPagamentoInterface` define criação de
  referência e validação/interpretação de webhook, mas ainda não define
  operações normalizadas para listar/reconhecer eventos de pagamento, consultar
  referências, cancelar, reembolsar ou estornar. O cancelamento é actualmente
  chamado por capacidade opcional (`method_exists`).

**Trabalho necessário antes de produção:** definir com o fornecedor e com a
contabilidade a política para pagamentos parciais/excedentes, devoluções,
chargebacks, taxas e diferenças de liquidação; confirmar quais os endpoints e
eventos realmente disponíveis na conta ProxyPay; desenhar registos financeiros
imutáveis e reconciliação auditável; e acrescentar testes de integração e
concorrência. Não tratar uma referência apagada como dinheiro devolvido, nem
marcar um pagamento como reembolsado sem confirmação/evidência externa.

**Cobertura de testes a completar:** existem testes do serviço para rejeição de montantes inferiores/superiores e testes da inbox para webhook válido, duplicado byte-a-byte, ilegível e falhas de fila. Na suite inspeccionada não encontrei um teste ponta-a-ponta que envie um webhook com montante divergente e confirme simultaneamente o estado `rejeitado`, a preservação do pagamento como `pendente` e a necessidade de revisão. Também falta testar a mesma notificação com serialização JSON diferente. Estes são gaps de cobertura, não prova de falha do comportamento implementado.

## Integridade entre pagamento de subscrição e documento fiscal (2026-12-30)

A confirmação em `PagamentoService::confirmar()` actualiza o pagamento,
activa/estende a subscrição, actualiza a empresa e envia notificações depois
do commit. Não chama `FaturacaoGateway`, não cria factura/recibo e não grava
uma referência a documento fiscal.

O modelo/migração `pagamentos` contém empresa, subscrição, gateway, referência,
valor, moeda, estado, payload, expiração e dados de confirmação; não contém
`fatura_id`, `recibo_id`, chave fiscal de idempotência ou estado de emissão
fiscal. A enumeração de estados é operacional
(`pendente`, `confirmado`, `falhado`, `expirado`), sem estados de emissão,
falha fiscal ou reembolso. Assim, a aplicação não consegue provar por relação
persistida que cada pagamento confirmado tem exactamente um documento fiscal.

O contrato público `FaturacaoGateway` já oferece `emitirRecibo()` e
`emitirRegularizacao()`, delegando no `ReciboService`; contudo, estas
operações exigem `empresaId` emissora e `clienteId` da mesma empresa. No
modelo actual, o pagamento de subscrição pertence à empresa cliente, enquanto
o documento da subscrição deve ser emitido pela operadora SaaS. A fronteira
multi-tenant e a identidade fiscal da operadora ainda não suportam esse caso.
Não se deve contornar isto usando a empresa cliente como emissora nem
enfraquecendo o isolamento de tenants.

Também não existe parâmetro de chave de idempotência no contrato público
`emitirRecibo()` nem associação única entre pagamento e recibo. Uma futura
tentativa automática que repita a chamada após timeout poderá criar documentos
duplicados, salvo se a idempotência for implementada no domínio fiscal com
chave persistente e restrição única.

**Conclusão:** pagamentos confirmados sem documento fiscal associado são um
risco de conformidade e reconciliação. A ausência de ligação foi confirmada
estaticamente; não foi feita consulta a dados de produção para contar casos
reais. Não se pode afirmar quantos pagamentos estão sem recibo.

**Desenho necessário antes da implementação:**
1. Definir e provisionar a identidade fiscal própria da operadora SaaS, separada
   dos tenants e dos utilizadores superadmin.
2. Estender o contrato de integração fiscal com um comando idempotente para
   documento de subscrição, mantendo emissão, série, assinatura, snapshots e
   regras AGT dentro de Faturação.
3. Persistir uma ligação única entre pagamento confirmado e documento fiscal,
   com chave estável, estado da emissão, tentativas, erro e auditoria.
4. Executar a emissão por outbox/job após a confirmação do pagamento; falha
   fiscal não deve reverter nem apagar o recebimento financeiro.
5. Criar reconciliação que detecte pagamento confirmado sem documento, documento
   sem pagamento correspondente e duplicação; permitir recuperação sem emitir
   um segundo documento.
6. Definir com contabilidade o documento correcto (factura/recibo ou outro),
   momento de emissão, tratamento de taxas, cancelamentos, reembolsos e
   documentos correctivos antes de homologar o fluxo.

**Limite da evidência:** esta conclusão resulta da inspecção estática do código
e dos testes existentes em `main`. Não prova ausência de funcionalidades
operadas fora da aplicação e não substitui ensaios com sandbox/credenciais reais
da ProxyPay.


## Integridade do preço e do período contratado (auditoria de 30/12/2026)

A leitura de `SubscricaoService`, `PagamentoService`, dos modelos e dos testes confirmou os seguintes comportamentos:

- **Compra inicial:** ao iniciar a subscrição, o sistema copia para a linha `subscricoes` o preço, a moeda, o período em dias, os limites e os serviços do plano. O pagamento é criado a partir desse snapshot, não de uma leitura posterior do plano.
- **Valor congelado por pagamento:** `criarPagamento()` grava o valor e a moeda em `pagamentos`. Alterar o preço do plano depois de a referência ter sido criada não altera o pagamento pendente. `PacotesTest::test_alterar_o_preco_nao_muda_um_pagamento_ja_gerado` cobre este caso.
- **Preço de renovação:** `SUBSCRICOES_RENOVACAO_PRECO=contratado` (valor por omissão no código e em `.env.example`) usa o preço guardado na subscrição; `atual` usa o preço corrente do plano. A segunda política exige comunicação prévia e transparente da alteração ao cliente, conforme comentário da configuração. O teste de renovação existente cobre a manutenção do preço contratado.
- **Duração:** a confirmação usa `subscricoes.periodo_dias` (snapshot) e só recorre a `plano.periodo_dias` como fallback. O teste `SegurancaPagamentoTest::test_alterar_plano_nao_muda_termos_de_uma_compra_ja_iniciada` altera o plano de 30 para 60 dias depois da compra iniciada e verifica que o pagamento continua a activar 30 dias.
- **Extensão antecipada:** se a subscrição da empresa ainda estiver activa e tiver data futura, os novos dias são somados à data de expiração existente; caso contrário, contam a partir de `now()`. A confirmação repetida do mesmo pagamento não volta a estender o período.
- **Precisão monetária:** os valores são guardados em `DECIMAL(12,2)` e a comparação do valor recebido usa unidades menores, rejeitando notação científica, negativos e mais de duas casas decimais. A moeda é guardada por pagamento; o default do plano é AOA.

### Limites e riscos que permanecem

1. **Sem histórico de versões contratuais:** o snapshot actual está na própria linha de subscrição e não existe, na estrutura inspeccionada, histórico append-only de alterações de preço, duração, serviços, limites, autor, data de vigência e motivo. A subscrição actual não permite reconstruir todos os termos anteriores depois de uma futura alteração administrativa.
2. **Política `atual` sem versão/aceitação persistida:** a configuração permite cobrar o preço corrente na renovação, mas não foi encontrada uma versão contratual nem prova persistida de que o cliente recebeu e aceitou a alteração antes da cobrança. Não activar esta política como prática comercial sem esse mecanismo.
3. **Combinação livre de módulos ainda não é tarifário modular:** a confirmação aplica o snapshot `servicos` da subscrição à empresa. O fluxo inspeccionado cria subscrições a partir de um plano e não calcula preço por módulo, adições/remoções durante o ciclo, prorrata, data efectiva ou crédito. A selecção flexível de módulos decidida para o produto precisa de um contrato modular versionado e de regras comerciais próprias; não deve ser simulada alterando o snapshot de uma compra já paga.
4. **Renovação e mudança de plano:** o código inspeccionado gera renovações para a subscrição existente e conserva os termos contratados, salvo a opção explícita `atual`. Não foi encontrada uma operação completa de mudança de plano com cotação, consentimento, acerto proporcional e vigência programada.
5. **Sem histórico de preço de referência externa:** o valor local fica congelado, mas a validação com a ProxyPay real continua pendente; é necessário confirmar que o montante apresentado/cobrado pelo fornecedor corresponde ao valor persistido e que os eventos reais trazem o valor esperado.

**Conclusão:** a cobrança base e a duração de uma compra iniciada estão protegidas contra alterações posteriores do plano, e a extensão/idempotência estão cobertas por testes existentes. O que falta não é corrigir uma divergência demonstrada nesse caminho; é desenhar histórico contratual, tarifário modular, alteração de preço com consentimento, prorrata e reconciliação real do montante com o gateway. Não foram alterados fluxos funcionais nesta auditoria.


## Gestão dos módulos durante o contrato (auditoria complementar de 30/12/2026)

A revisão cruzada de `ServicoController`, `Empresa::definirServicos()`, `SubscricaoService`, `PagamentoService`, `PlanoController`, interface de planos e testes confirmou:

- O Core permite ao Administrador escolher a lista activa de serviços, com dependências automáticas (Atelier/Estúdio incluem Faturação). Remover um serviço desactiva-o sem apagar os dados; voltar a aderir reactiva o registo.
- A subscrição continua a ser criada a partir de um dos quatro pacotes fixos do `PlanosSeeder`: Faturação (5.500 AOA), Faturação + Atelier (11.000 AOA), Faturação + Estúdio (12.000 AOA) e Completo (16.500 AOA), todos com 30 dias no seeder actual. Estes valores são hipóteses de lançamento, não um tarifário modular.
- O teste `PacotesTest::test_pagar_um_pacote_menor_desativa_os_servicos_que_ficam_de_fora` confirma expressamente que comprar um pacote menor desactiva módulos activos fora desse pacote. O teste é coerente com o código actual, mas contradiz a decisão de produto de permitir combinação livre e gestão autónoma dos módulos.
- `SubscricaoController::iniciar()` recebe apenas `plano_id`; não existe selecção de módulos, cotação por combinação, data efectiva, prorrata ou consentimento de alteração. A página diz “Podes mudar de plano a qualquer momento”, mas a operação é na realidade uma nova compra de pacote, não um fluxo completo de mudança contratual com acerto.
- `PagamentoService::confirmar()` aplica `subscricao.servicos` (snapshot) ou, em subscrições antigas, `plano.servicos`, chamando `Empresa::definirServicos()`. Assim, se o Administrador activar/desactivar módulos depois de o pagamento pendente ter sido iniciado, a confirmação desse pagamento pode substituir a lista actual pela lista antiga do snapshot. O mesmo pode ocorrer na renovação, porque o pagamento é criado para a subscrição existente e a confirmação reaplica os seus serviços.
- O Core regista a adesão em `empresa_servicos`, mas o modelo inspeccionado não mostra histórico de preço, origem contratual, versão, data efectiva de remoção/adição, valor cobrado por módulo ou vínculo a pagamento. A relação operacional de módulos activos não constitui histórico comercial.
- A confirmação fecha subscrições anteriores activas da empresa e activa a subscrição paga, evitando manter duas subscrições activas simultaneamente. Contudo, isso não resolve a perda de alterações modulares feitas depois da criação do snapshot.

### Requisito de desenho antes de corrigir

Separar **direito de acesso ao módulo** de **termos comerciais pagos**. A lista operacional de módulos da empresa não deve ser substituída por um snapshot antigo durante uma confirmação. O contrato deverá guardar versões imutáveis da combinação, preço total, moeda, ciclo, limites, módulos e dependências, início/fim de vigência, estado de aceitação e actor. Uma alteração deve gerar uma nova versão/ajuste com cotação e regra comercial definida; o pagamento deve referenciar exactamente essa versão. É necessário decidir se a adição tem cobrança imediata proporcional, cobrança no próximo ciclo ou período experimental, e como funcionam remoção, reembolso/crédito e módulos dependentes. Até essa decisão, não alterar o comportamento fiscal nem a confirmação de pagamentos.

**Prioridade:** P1 para impedir que a confirmação de uma compra/renovação reverta alterações de módulos feitas pelo Administrador; P1 de produto/arquitectura para desenhar tarifário modular e versionamento antes de activar cobrança individual por módulo. Sem alteração funcional nesta auditoria.
