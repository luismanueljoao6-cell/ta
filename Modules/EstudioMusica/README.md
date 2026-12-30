# Módulo EstudioMusica

Gestão de estúdio de música para o SaaS: artistas, projetos/faixas, agendamento de salas, portal do
cliente com player de demos, notificações automáticas, faturação por hora ou pacote (sinal/FA actualmente bloqueado),
marketing automático e landing page pública.

Depende de **Core** (tenancy, menu, `RegistoEmpresaService`) e **Faturacao** (contrato público
`FaturacaoGateway`, além dos modelos `Cliente`, `Fatura` e `Recibo`). A numeração, assinatura,
emissão e validação de pagamentos são responsabilidade exclusiva do módulo Faturação.

> ✅ **Verificação.** O módulo tem testes de feature (`php artisan test --testsuite=Modules --filter=EstudioMusica`)
> que correm contra o motor real do Faturação (emissão, notas de crédito, recibos), o portal por HTTP e os jobs.
> O que **continua sem teste contra o serviço real**: o WhatsApp Cloud API e o Twilio (só se testa o
> comportamento do job quando o canal falha) e o `ffmpeg` (os testes usam um executável falso). A auditoria
> mais recente e o que ficou de fora estão em [docs/AUDITORIA.md](docs/AUDITORIA.md).

## Ativar

```bash
composer dump-autoload                       # novos namespaces PSR-4 (já em composer.json)
php artisan migrate                          # migrations do módulo (prefixos 2026_04_01_ e 2026_10_)
php artisan db:seed --class="Modules\EstudioMusica\Database\Seeders\EstudioMusicaPermissoesSeeder"
php artisan test                             # inclui os testes do módulo
```

- **Papéis/permissões**: o seeder cria, **por empresa** (o spatie está com `teams`), os papéis
  `Recepcao` e `Engenheiro` e junta as permissões `estudiomusica.*` ao `Administrador` que o
  `RegistoEmpresaService` já cria. Empresas novas só ganham isto quando o seeder correr para elas.
  Depois atribui o papel a cada utilizador da equipa (`$user->assignRole('Recepcao')`, com o team da
  empresa definido).
- **Agendador + queue** (lembretes de sessão, aniversários, follow-up, envio de mensagens): precisa do
  cron `* * * * * php artisan schedule:run` e de um worker (`php artisan queue:work`) — o
  `.env.example` usa `QUEUE_CONNECTION=database`.
- **Pré-visualização do portal**: enquanto o projeto não está quitado, o portal serve uma versão mono de baixa
  qualidade gerada com **ffmpeg** (instala-o no servidor; `ESTUDIOMUSICA_FFMPEG_BIN`). O original só sai após quitação.
- **Consentimento de marketing** (Lei 22/11 e 23/11): as campanhas só chegam a clientes com `aceita_marketing`
  (ficha do artista) — por omissão ninguém. Cada mensagem promocional leva uma ligação assinada para sair.
- **Direitos do titular e retenção** (Lei 22/11): `php artisan estudiomusica:exportar-dados-artista {empresa} {cliente}`
  exporta o que o Estúdio guarda; `estudiomusica:limpar-dados-artista` apaga ficha, consentimentos, cupões e pedidos
  (nunca o cliente nem documentos fiscais). Pedidos de orçamento com mais de 12 meses (`retencao_solicitacoes_meses`)
  são apagados semanalmente.
- **Conformidade com a lei angolana**: ver `docs/CONFORMIDADE-ANGOLA.md` (o que o módulo faz, o que exige ação
  humana — APD, contratos, Livro de Reclamações — e o dossier para o advogado). WhatsApp/SMS ficam bloqueados até
  `ESTUDIOMUSICA_APD_AUTORIZACAO` estar definido.
- **Termos de Serviço**: versionados, publicados em *Termos e Privacidade*; o cliente aceita no portal antes de aprovar/descarregar.
- **Reclamações**: canal digital na landing + lista em *Reclamações* (não substitui o Livro de Reclamações físico).
- **Recebimentos**: `FaturacaoEstudioService::registrarRecibo()` emite recibos pelo Gateway central. Existe formulário na ficha do projecto (`resources/views/projetos/show.blade.php`), servido pela rota `estudiomusica.projetos.recibos` e protegido por `estudiomusica.emitir-cobranca`. A rota ainda não envia chave de idempotência de negócio; ver FIN-03 no plano mestre.
- **Pedidos de orçamento**: "Converter em cliente" cria (ou reaproveita) o cliente e leva o consentimento de marketing.
- **`valor_pacote` é SEM IVA**: o IVA é acrescentado na factura final do pacote; o sinal/adiantamento permanece bloqueado até à integração fiscal de FA e abatimento.
- **Upload de áudio**: o limite do módulo é 50 MB, mas o PHP por omissão só aceita 2 MB — sobe
  `upload_max_filesize` e `post_max_size` no `php.ini`.
- Ficheiros de áudio ficam no disco `local` (privado, **sem** `storage:link`); só são servidos por
  rotas do módulo.
- Variáveis novas em `.env.example` (todas opcionais).

## Mapa requisito → código

| Secção | Onde |
|---|---|
| A. Ficha do artista | migration `…000001` (colunas em `clientes`) + `PerfilArtistaService` + `PerfilArtistaController` |
| A. Projetos/faixas, 8 estados | `ProjetoMusical`, `FaixaMusical`, `config('estudiomusica.estados_projeto')` |
| B. Salas, sessões, sem double booking | `SalaEstudio`, `SessaoEstudio`, `AgendamentoService` (transação + `lockForUpdate` na sala) |
| C. Portal (token temporário, player, marcadores, aprovação, download só após quitação) | `VerificarTokenPortalCliente`, `PortalClienteController`, `VersaoAudio`, `MarcadorAudio`, view `portal/mostrar` |
| D. Notificações (WhatsApp/SMS/e-mail) | `NotificacaoEstudioService` → `EnviarMensagemClienteJob`; canais em `Notifications/Channels`; `EnviarLembretesSessaoJob` (24h e 2h) |
| E. Cobrança por hora/pacote, faturas/recibos | `FaturacaoEstudioService` (usa `FaturacaoGateway`); sinal/FA bloqueado; pivots `projeto_musical_fatura/recibo` |
| F. Marketing (aniversário + cupão, follow-up 30 dias) | `CampanhaMarketingService`, `EnviarCampanhaAniversarioJob`, `EnviarFollowUpPosLancamentoJob`, `CupomDesconto`, `CampanhaEnviada` |
| G. Landing pública + formulário | `LandingController`, `SolicitacaoOrcamento`, view `landing/index`; rota `/estudio/{empresa}` |
| H. Papéis | `EstudioMusicaPermissoesSeeder` + `permission:` nas rotas. **Artista/Cliente não é um `User`** — acede só pelo portal |

## Decisões que convém conheceres

1. **Nada fora do módulo foi alterado** (além de registar o módulo: `composer.json`,
   `modules_statuses.json`, `.env.example`). `Cliente` do Faturação não sabe destes campos —
   `PerfilArtistaService` usa `forceFill()` e trata o JSON à mão.
2. **Sem binding implícito de models com tenant nas rotas.** Os controllers recebem `int $id` e fazem
   `findOrFail()` lá dentro. A posição de `SubstituteBindings` face a `tenant`/`portal.cliente` na
   pipeline não está garantida neste projeto (não há `priority()` em `bootstrap/app.php`); se o
   binding corresse antes do tenant estar definido, a `TenantScope` (fail-closed) daria 404 em tudo.
   *(Pode valer a pena verificar se as rotas `/faturas/{fatura}` do Faturação sofrem disto.)*
3. **Quitação** (`ProjetoMusical::financeiramenteQuitado()`): mede contra o **valor do pacote**, não só
   contra o faturado — o sinal/adiantamento continua bloqueado até existir FA/abatimento fiscal. Projetos
   por hora: quitado quando tudo o que já foi faturado está recebido. A audição é livre; só o **download** é bloqueado.
4. **Recibos**: `registrarRecibo()` usa `FaturacaoGateway`, que encaminha para o serviço fiscal central. Existe formulário na ficha do projecto (`resources/views/projetos/show.blade.php`), servido pela rota `estudiomusica.projetos.recibos` e protegido por `estudiomusica.emitir-cobranca`. A operação emite pelo Gateway central; a chave de idempotência de negócio ainda não faz parte do contrato e está registada como FIN-03 no plano mestre.
5. **Jobs multi-empresa** usam `TenantManager::semTenant()` e passam sempre `empresa_id` explícito nos
   `create()` (o bypass desliga a atribuição automática).

## Como interpretei o requisito (confirma)

- **Sinal/saldo final só para projetos por pacote** — por hora não há total conhecido de antemão;
  cobra-se sessão a sessão no check-out. O sinal de pacote continua bloqueado até FA/abatimento estarem integrados.
- **"Aviso de Aprovação Pendente"**: botão manual da Receção (`lembrete-aprovacao`), sem prazo
  inventado. **"Campanhas para datas comemorativas"**: comando manual
  `php artisan estudiomusica:campanha-generica {empresa} {id} "{assunto}" "{mensagem}"` — o
  requisito só dá exemplos de ocasiões, não datas.
- **"BPE/Tom base"** lido como **BPM**. **`data_nascimento`** foi acrescentada ao cliente porque a
  campanha de aniversário não funciona sem ela.
- **Landing**: identificada por `/estudio/{id da empresa}` (sem slug/subdomínio — não existe no
  projeto). Equipamentos/história do estúdio ficam como texto simples; o portfólio vem de projetos
  marcados `destaque_portfolio` com `link_publico`. Marca-se na página do projeto (cartão «Portfólio na
  página pública», só Administrador — permissão `estudiomusica.gerir-marketing`), com a confirmação de
  que o artista autorizou a divulgação.
- **Formulário público** → `SolicitacaoOrcamento` (lead); a Receção converte à mão em Cliente/Sessão.
- **Link do portal**: ao gerá-lo, é enviado de imediato ao cliente por `NotificacaoEstudioService`
  (WhatsApp/SMS/e-mail) — e também mostrado numa mensagem flash à equipa, para reenvio manual se precisar.

## Limitações conhecidas

- **Adiantamentos/sinais**: `FaturacaoEstudioService::gerarFaturaSinal()` está bloqueado em todos os ambientes e não emite uma FT normal. O contrato central já disponibiliza operações para criar/emitar FA e abater o adiantamento à factura final, mas o fluxo do Estúdio ainda não as integra nem está homologado.

- **WhatsApp Cloud API e Twilio** foram reconstruídos da documentação pública, sem teste real. Por
  omissão os dois canais são `log` (só registam). WhatsApp fora da janela de 24h exige *message
  templates* aprovados pela Meta; este canal envia texto livre.
- Faltam ecrãs dedicados para: editar os dados de um projeto depois de criado (prazo, valor do pacote,
  percentagem do sinal, produtor/engenheiro) e ver o calendário em grelha (a lista de sessões é uma
  tabela). A ficha do artista, as salas (editar/desativar), o portfólio, os recibos e o agendamento
  (projeto, engenheiro, reagendar, cancelar, faturar) têm ecrã.
- O estado de sessão `confirmada` existe (e o check-in aceita-o) mas nada o atribui: não há ação
  «confirmar sessão».
- Sem paginação/filtros nas listas do portal. O portal tem *rate limit* por token; o formulário de
  orçamento e as reclamações da landing têm o seu próprio `throttle`.
- A landing continua a usar o id numérico da empresa (`/estudio/{id}`), o que permite enumerar
  estúdios. Há `slug` na tabela `empresas`, mas é do módulo Atelier — usá-lo aqui criava uma
  dependência entre verticais, por isso ficou por decidir.

## Reconciliação documental (2026-12-30)

A auditoria do módulo e a vista de sessões confirmam que continuam sem ecrã/ação dedicada: editar os dados principais de um projecto após criação, calendário em grelha e transição manual para o estado `confirmada`. A lista de sessões continua em tabela e o estado `confirmada` não é atribuído pelo fluxo actual. Estes pontos permanecem pendentes, não resolvidos.

Continuam igualmente por validar contra serviços reais WhatsApp Cloud API/Twilio e `ffmpeg`; os testes com canais simulados/executável falso não comprovam integração no servidor. A landing `/estudio/{id}` usa identificador numérico e mantém o risco de enumeração descrito acima. O fluxo de sinais com AGT activa não deve ser usado como pronto enquanto o tipo fiscal FA não estiver suportado/homologado no núcleo Faturação.
