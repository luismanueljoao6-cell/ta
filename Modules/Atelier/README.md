# Atelier de Costura

Módulo de negócio para ateliers de costura/alfaiataria: fichas de medidas com
histórico, pedidos de peça com fluxo de produção e provas, integração com o contrato público
`FaturacaoGateway` do motor fiscal (fatura final e recibo do saldo; sinal/FA bloqueado), notificações automáticas
ao cliente, CRM/marketing básico, portal do cliente por link assinado e
página pública com portfólio. Depende dos módulos **Core** e **Faturacao**.

## Sobre os canais externos (WhatsApp/SMS) — o que encontrei

Sem acesso à rede neste ambiente de desenvolvimento (e sem uma conta/número
reais para testar), `WhatsAppCanal` e `SmsCanal` foram escritos a partir da
documentação pública da WhatsApp Business Cloud API e de um contrato REST
genérico para SMS — **não testados contra um fornecedor real**, ao contrário
do email (que funciona de imediato, via `Notification`). Antes de produção,
confirma sobretudo:

- **WhatsApp**: se a mensagem precisa de um *template* pré-aprovado pela Meta
  (fora da janela de 24h de conversa, texto livre é normalmente recusado) e
  a versão exata da Graph API.
- **SMS**: qual fornecedor angolano vais usar — o requisito não especificava
  um, ao contrário do pagamento (onde o Subscrições já tinha escolhido
  ProxyPay/Multicaixa) — e ajustar `SmsCanal` ao formato exato dele.

Por omissão, `atelier.canais_notificacao` só tem `mail` — os outros dois só
disparam quando preencheres as credenciais em `.env` (ver `config/config.php`).

## Estrutura entregue

- **Medidas** (`Medida`) — cada registo é uma fotografia completa; nunca se
  edita uma linha, cria-se sempre uma nova (é assim que "histórico" existe
  sem tabela de auditoria à parte).
- **Pedidos** (`Pedido`) — tipo de serviço, descrição, fotos, materiais
  extra, fluxo de 8 estados com transições validadas (`PedidoStatusService`),
  responsável + prazos.
- **Provas** (`Prova`) — agendamento de 1ª/2ª prova e entrega, lembrete
  automático (job horário) e reagendamento pedido pelo cliente.
- **Faturação** (`PedidoFaturacaoService`) — o registo de sinal está bloqueado;
  após conclusão cria-se um rascunho de Fatura (linha da peça + uma por
  material), cuja emissão é feita no módulo Faturação; depois da emissão,
  o saldo pode ser recebido por Recibo ligado à fatura, desde que não exista
  um sinal legado sem associação fiscal.
- **Notificações** (`NotificadorClienteService` + `PedidoMudouEstado`) —
  mudança de estado, lembrete de prova, "pronto para retirada" com saldo.
- **CRM/Marketing** (`Campanha`, `CrmService`) — aniversários automáticos
  (diário) e campanhas manuais (todos / aniversariantes do mês / inativos).
- **Equipa** (`EquipaService`) — atribuição dos papéis Secretária/Costureira
  a utilizadores já existentes, com Costureira sem acesso a dados
  financeiros (`podeVerFinancas` nas views, `AvancarEstadoPedidoRequest` nos
  estados finais).
- **Portal do cliente** (`/portal/atelier/{cliente}`) — link assinado
  (`URL::temporarySignedRoute`), sem conta/password.
- **Landing + portfólio** (`/loja/{empresa:slug}`) — perfil institucional,
  galeria filtrável e formulário de orçamento (`PedidoOrcamento`, um lead,
  não um `Pedido`).

## Decisões de arquitetura mais importantes

- **O sinal comercial e o documento fiscal de adiantamento são conceitos diferentes.** O método `PedidoFaturacaoService::registarSinal()` está actualmente bloqueado em todos os ambientes e não cria recibo, mesmo com a comunicação AGT desligada. O adiantamento exige documento próprio (`FA`) e regularização/abatimento fiscal; não deve ser substituído por um `RC` genérico. O contrato central já expõe operações de FA e abatimento, mas a integração completa do fluxo Atelier continua por implementar e validar.
- **O Atelier não implementa numeração nem assinatura fiscal.** `PedidoFaturacaoService` depende apenas de `FaturacaoGateway`; a fachada delega em `FaturaService` e `ReciboService`, preservando uma única implementação das regras fiscais.
- **CRM não altera o model `Cliente` do Faturacao.** Aniversário e opt-in de
  marketing vivem em `atelier_clientes_crm`, uma tabela 1-para-1 só deste
  módulo — mantém o Faturacao intocado.
- **A Fatura final é sempre um rascunho.** A emissão fica a cargo do ecrã
  normal de faturas do Faturacao — não duplicamos essa UI de revisão aqui.
- **`empresas.slug` nasce neste módulo, não no Core**, porque a Landing Page
  é a primeira página pública identificada por tenant do projeto todo. Se
  um segundo módulo precisar do mesmo conceito, faz sentido promovê-lo para
  o Core numa refactorização futura.
- **Cada módulo compila o seu próprio CSS** — o comentário já existente em
  `Modules/Core/resources/css/app.css` dizia isto, mas `core::layouts.app`
  não tinha nenhum ponto de extensão para um módulo injetar o seu próprio
  `@vite`. Acrescentei um `@stack('estilos')` a essa layout (a única
  alteração a um ficheiro fora deste módulo) — sem nenhuma view a usar
  `@push('estilos')`, isto não muda nada do que já existia.
- **Portal e Landing resolvem o tenant "às cegas".** `Cliente`/`Pedido`/
  `Prova` usam `BelongsToTenant`, mas estas rotas não passam por
  `IdentificarTenant` (o "cliente" não é um `User`). O controlador resolve o
  `Cliente` dentro de `TenantManager::semTenant()` e só depois chama `set()`
  — nunca deixa o bypass "aberto" mais tempo do que essa única resolução.
- **Validações `exists:` reforçadas por empresa.** A regra `exists:` do
  Laravel corre em SQL puro e ignora qualquer *global scope* — por isso
  `cliente_id`/`medida_id`/`responsavel_id`/`utilizador_id` usam
  `Rule::exists(...)->where('empresa_id', ...)` explicitamente, e
  `EquipaController` resolve o utilizador pela relação `empresa->utilizadores()`
  em vez de `User::find()` (o próprio `User` não pode usar `BelongsToTenant`
  — seria um ciclo, já que é o `Auth::user()` que identifica o tenant).

## O que fica para depois (por desenho)

- **Convite de novos utilizadores.** `EquipaService` só atribui papéis a
  utilizadores já existentes — criar Secretária/Costureira de raiz depende
  de uma funcionalidade de gestão de equipa que ainda não existe no Core.
- **Segmentação de campanhas além dos 3 filtros atuais** (todos /
  aniversariantes do mês / inativos). Um construtor de segmentos mais fino
  é uma entrega à parte.
- **WhatsApp/SMS reais** — ver a secção acima.
- **Edição de materiais depois de criado o pedido** — hoje só se adicionam
  na criação; editar/remover depois exigiria também recalcular
  `valorTotalComIva()` sobre um pedido possivelmente já com sinal cobrado.

## Instalação

```bash
composer dump-autoload
php artisan migrate
php artisan storage:link   # apenas ficheiros públicos, como o portfólio
npm run build              # compila Modules/Atelier/resources/css/app.css
```

**Fotografias de pedidos:** ficam exclusivamente no disco privado `local` e são servidas pela rota autenticada. O `storage:link` não deve expor fotografias de pedidos. A migration `2026_12_02_000001_remover_fotos_legadas_publicas` não altera ficheiros. A limpeza é separada: `php artisan atelier:fotos-legadas-limpar` faz apenas simulação e valida checksums; só `php artisan atelier:fotos-legadas-limpar --confirmar` move ficheiros sem referência para quarentena privada e remove originais públicos após validar todas as cópias. Antes da confirmação em produção, exige backup restaurável, inventário e janela de manutenção.

Garante que `config/atelier.php` (ou as variáveis `ATELIER_*` no `.env`) tem
o que precisares para WhatsApp/SMS — sem isso, esses canais ficam
silenciosamente desativados e só `mail` dispara.

O scheduler do projeto precisa de `php artisan schedule:run` no cron (tal
como já é preciso para o Subscrições) para os lembretes de prova, o envio de
campanhas agendadas e a verificação diária de aniversários.

## Rotas principais

- `/atelier/pedidos` — lista e criação de pedidos (autenticado)
- `/atelier/clientes/{cliente}/medidas` — histórico e nova ficha de medidas
- `/atelier/equipa`, `/atelier/perfil`, `/atelier/portfolio`, `/atelier/campanhas`
- `/portal/atelier/{cliente}` — portal do cliente (link assinado, sem login)
- `/loja/{empresa:slug}` — página pública + formulário de orçamento

## Sugestão para a próxima entrega

A funcionalidade de gestão de equipa no Core (convidar/criar utilizadores
com um papel já atribuído) desbloquearia por completo o requisito G deste
módulo — hoje a Secretária/Costureira têm de ser criadas manualmente antes
de `EquipaService` lhes poder atribuir o papel.


## Auditoria técnica e de conformidade (outubro de 2026)

Alterações feitas:

- **Campanhas**: todas as ações exigem Administrador; lock por campanha (clique duplo não duplica envios); campanhas já enviadas podem reenviar só os envios que falharam; o job ignora empresas sem acesso ativo/serviço atelier.
- **Aniversários**: só empresas ativas com o serviço atelier; no máximo uma mensagem por cliente por dia.
- **Estado do pedido**: o evento `PedidoMudouEstado` é disparado só depois do commit; a entrega exige fatura final emitida (e saldo pago, quando houver); cancelar com fatura emitida é recusado (exige nota de crédito no módulo Faturação); cancelar com sinal recebido avisa para regularizar a devolução/retenção.
- **Total do pedido**: `Pedido::totalComIvaEmCentimos()` usa `Dinheiro::calcularLinha` linha a linha, igual à fatura.
- **Autorização**: a Costureira só vê/avança os pedidos que lhe estão atribuídos; lista da equipa só para Administrador; leads de orçamento só para Administrador/Secretária.
- **Portal**: `throttle` nas rotas; links gerados a partir de um link aberto nunca expiram depois dele; só reagenda provas futuras em estado reagendável; exige empresa ativa com o serviço atelier.
- **Proteção de dados (Lei n.º 22/11)**: marketing passa a ser opt-in com prova (`consentimento_em`, `consentimento_origem`, revogação); ecrã para registar o consentimento (`atelier.crm.editar`); link de cancelamento em todas as mensagens de marketing; formulário público com aviso, consentimento e honeypot; fotos de pedidos em disco privado servidas por rota autenticada; `atelier_pedidos.empresa_id` deixa de apagar em cascata.

Por fazer (precisa de decisão ou de alterações no módulo Faturacao):

- Implementar o fluxo fiscal de adiantamento (`FA`), a associação/abatimento na fatura final e a validação do tratamento de IVA com contabilista/AGT. Até lá, manter o registo de sinal bloqueado.
- Fluxo de nota de crédito/devolução do sinal ao cancelar pedidos já faturados.
- Exportação/eliminação de dados de um cliente a pedido (respeitando a retenção fiscal).
- Confirmar com a APD as obrigações de notificação do tratamento de dados.

### 2.ª varredura

- **Provas**: não se agendam em pedidos entregues/cancelados; a nova data tem de ser futura; os lembretes ignoram pedidos finalizados e empresas sem acesso/serviço.
- **Medidas corporais**: a Costureira só vê o histórico dos clientes dos pedidos que lhe estão atribuídos; o formulário de novas medidas é só para Administrador/Secretária.
- **Pedidos**: a medida tem de ser do mesmo cliente; limites de valores, datas e fotos (máx. 10, jpg/png/webp); pedidos cancelados não recebem sinal, fatura final nem pagamentos.
- **Notificações**: números angolanos normalizados para +244; timeout nas chamadas HTTP; logs sem o número completo; a mensagem de cancelamento ao cliente já não inclui o motivo interno.
- **Direitos do titular (Lei n.º 22/11)**: `php artisan atelier:exportar-dados-cliente {empresa} {cliente}` e `php artisan atelier:eliminar-dados-cliente {empresa} {cliente} [--force]` (mantêm-se pedidos, faturas e recibos por retenção fiscal).

### 2.ª varredura

- **Provas**: não se agendam em pedidos entregues/cancelados; a nova data tem de ser futura; os lembretes ignoram pedidos finalizados e empresas sem acesso/serviço.
- **Medidas corporais**: a Costureira só vê o histórico dos clientes dos pedidos que lhe estão atribuídos; o formulário de novas medidas é só para Administrador/Secretária.
- **Pedidos**: a medida tem de ser do mesmo cliente; limites de valores, datas e fotos (máx. 10, jpg/png/webp); pedidos cancelados não recebem sinal, fatura final nem pagamentos.
- **Notificações**: números angolanos normalizados para +244; timeout nas chamadas HTTP; logs sem o número completo; a mensagem de cancelamento ao cliente já não inclui o motivo interno.
- **Direitos do titular (Lei n.º 22/11)**: `php artisan atelier:exportar-dados-cliente {empresa} {cliente}` e `php artisan atelier:eliminar-dados-cliente {empresa} {cliente} [--force]` (mantêm-se pedidos, faturas e recibos por retenção fiscal).


## Autorização (CORE-05)

As rotas administrativas declaram permissões explícitas `atelier.*` no middleware `permission:`. O catálogo e o provisionamento aditivo vivem em `Support\\PapeisAtelier` e são registados no `TenantProvisionerRegistry`; não criam um segundo motor de autorização. O Administrador recebe o catálogo completo, a Secretária recebe as capacidades operacionais e a Costureira mantém apenas leitura/estado/fotos/medidas dos pedidos que lhe estão atribuídos. A autorização individual continua a ser revalidada nos FormRequests e controladores. O provisionamento é idempotente e preserva permissões personalizadas. Para empresas existentes, executar `php artisan core:provisionar-servicos` após a implantação.

## Reconciliação documental (2026-12-30)

A limitação de criação de utilizadores da equipa continua confirmada no código: a página `/atelier/equipa` atribui papéis a utilizadores já existentes da empresa; a vista informa que a criação/convite de novos membros ainda não está disponível no Core. Não remover esta pendência até existir fluxo Core de convite/criação e teste de isolamento multiempresa.

Os canais WhatsApp/SMS permanecem dependentes de credenciais e fornecedor real; a implementação por si só não comprova entrega. A integração fiscal continua centralizada no `FaturacaoGateway`; os casos de sinal, cancelamento e notas de crédito devem respeitar os bloqueios AGT documentados no módulo Faturação.
