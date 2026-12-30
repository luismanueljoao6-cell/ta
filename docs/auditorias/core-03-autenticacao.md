# CORE-03 — Autenticação e identidade

Auditoria inicial feita sobre a branch `core/02-multitenancy` (Laravel 13.17, PHP ^8.4,
Sanctum 4, Spatie Permission 8 com Teams, Activitylog 5; sem Fortify). As secções de atualização
abaixo registam o estado integrado na `main` até 2026-12-05.

## Estado encontrado

| Requisito | Estado inicial | Estado após a Parte A |
|---|---|---|
| Login, logout, registo | Existem; limitador por e-mail+IP e por IP | Sem alterações |
| Recuperação de palavra-passe | **Não existia** (rotas, controllers, views, e-mail) | Implementado, resposta anti-enumeração |
| Verificação de e-mail | Model implementa `MustVerifyEmail`, mas **sem rotas nem envio** | Implementado; exigência configurável |
| Reenvio de verificação | Não existia | Implementado (`throttle:6,1`) |
| Sessões ao mudar a palavra-passe | Sessões antigas continuavam válidas | `AuthenticateSession` no grupo `web` |
| Tokens Sanctum ao mudar a palavra-passe | Mantinham-se | Revogados na redefinição |
| Convites | Admin define palavra-passe temporária e comunica por fora | Convite por e-mail com token (hash na BD), expiração, revogação e aceitação pelo próprio utilizador |
| 2FA | Só colunas na BD (sem UI nem fluxo); segredo sem cifra no model | TOTP, segredo e códigos cifrados, desafio no login e definições de segurança (Parte C) |
| Alterar a palavra-passe estando autenticado | Não existia (só o fluxo "esqueci") | Página de segurança, exige a atual (Parte D) |
| Terminar outras sessões | Não existia | Disponível, com a palavra-passe (Parte D) |
| Cabeçalhos de segurança | Nenhum | Middleware no grupo `web` (Parte D) |

## Decisões

- **Sem Fortify.** O Core já tem fluxos próprios (registo de empresa, tenant,
  serviços). O Fortify registaria rotas e ações paralelas e a compatibilidade com
  Laravel 13 não foi verificada. Reaproveitam-se os brokers e notificações do
  próprio Laravel.
- **Verificação de e-mail desligada por omissão** (`CORE_EXIGIR_EMAIL_VERIFICADO=false`),
  para não bloquear contas existentes nem os testes dos outros módulos. Quando
  ligada, aplica-se no middleware `tenant`, ou seja, a todos os módulos.
- **Rotas de verificação sem `tenant`**, para evitar ciclo de redirecionamento.
- **Contas desativadas** não recebem ligação de recuperação nem conseguem redefinir.
- Redefinir a palavra-passe marca o e-mail como verificado (a ligação provou o controlo da caixa).

## Riscos residuais da Parte A

- O envio de e-mail só acontece para contas existentes; em SMTP síncrono o tempo
  de resposta pode distinguir contas existentes. Mitigação futura: enviar em fila.
- `MAIL_MAILER=log` (desenvolvimento) escreve a ligação com o token em `storage/logs`.
- O registo continua a dizer "já existe uma conta com este e-mail" (validação `unique`).
- Com `SESSION_DRIVER=database`, `AuthenticateSession` invalida as sessões no
  pedido seguinte; não apaga as linhas da tabela `sessions`.

## Parte C — 2FA

- TOTP (RFC 6238): SHA-1, 6 dígitos, passo de 30 s, tolerância de ±1 passo, comparação em tempo
  constante. Cada passo só pode ser usado uma vez (`two_factor_ultimo_passo`).
- O segredo e os códigos de recuperação ficam cifrados na BD (casts `encrypted`, chave `APP_KEY`).
  São 8 códigos de uso único, guardados como HMAC-SHA256.
- Login: palavra-passe certa + 2FA ativo ⇒ a sessão **não** é aberta. Fica só um estado pendente
  (10 minutos); o código tem limite de 5 tentativas por 5 minutos por utilizador+IP.
- Ativação em dois passos (segredo pendente + confirmação por código): só então passa a valer.
  Ativar, desativar e gerar novos códigos pedem a palavra-passe atual.

### Riscos residuais da Parte C

- Perder a `APP_KEY` inutiliza os segredos e os códigos de 2FA: guardar a chave em cofre e planear a rotação.
- A reposição administrativa do 2FA e a política de exigência por empresa foram implementadas e integradas (PRs #111 e #177). A obrigatoriedade por papel continua por decidir/implementar.
- Redefinir a palavra-passe por e-mail não pede o 2FA; o login seguinte pede.

## Parte D — fecho

- **Alterar palavra-passe** (`core.seguranca.palavra-passe`): exige a atual, recusa nova igual à atual,
  roda o `remember_token` e revoga os tokens Sanctum. A sessão atual mantém-se: o `AuthenticateSession`
  regrava o hash novo no fim do pedido; as outras sessões ficam com o hash antigo e caem no pedido seguinte.
- **Terminar outras sessões** (`core.seguranca.sessoes.terminar`): `Auth::logoutOtherDevices` + revoga tokens.
- **Cabeçalhos de segurança** (`CabecalhosDeSeguranca`, grupo `web`): `nosniff`, `X-Frame-Options: SAMEORIGIN`,
  `Referrer-Policy`, `Permissions-Policy` e HSTS apenas sobre HTTPS. Nunca substitui um cabeçalho já definido.
  Desligável com `CORE_CABECALHOS_SEGURANCA=false`.

## Fora do CORE-03 (passa para as fases seguintes)

- **CORE-05** — autorização: a política de 2FA por empresa foi implementada; a obrigatoriedade por papel continua pendente, assim como decisões de produto sobre enumeração de e-mails.
- **CORE-06** — API versionada, emissão/gestão de tokens e primeira rota de negócio estão integradas; continuam pendentes os contratos DTO/eventos entre módulos e a política de descontinuação da rota legada.
- **CORE-08** — auditoria: eventos de segurança no Activitylog (hoje só `Log::info`).
- **CORE-11** — Content-Security-Policy (exige nonce no script do tema e remover o Alpine por CDN).
- Registo e convites continuam a revelar se um e-mail já tem conta (validação `unique`).
- **Estado inicial, superado pela PR #113:** não existia lista de sessões ativas por dispositivo; a gestão por dispositivo foi integrada em 30/11/2026. Ver a reconciliação documental no final deste ficheiro.

## Parte B — convites

- Token aleatório de 64 caracteres; na BD fica só o SHA-256. Um só convite pendente
  por e-mail (convidar outra vez revoga o anterior). Validade: `core.convites.validade_dias`
  (por omissão 7 dias).
- O e-mail, a empresa e o papel vêm sempre do convite, nunca do formulário de aceitação.
- A vaga do plano conta convites pendentes ao convidar e é verificada outra vez ao
  aceitar, sob bloqueio da empresa.
- A ligação responde 404 igual para token desconhecido, expirado, revogado ou já usado,
  com `Referrer-Policy: no-referrer` e sem cache.
- Aceitar cria o utilizador com o e-mail verificado (a ligação provou o controlo da caixa).

### Riscos residuais da Parte B

- Ao convidar, o administrador fica a saber se um e-mail já tem conta na plataforma.
- O e-mail de convite é enviado de forma síncrona: uma falha de SMTP deixa o convite
  criado (convidar o mesmo e-mail outra vez substitui-o).
- Convites só podem ser aceites por visitantes: quem já tem sessão aberta é reencaminhado.

## Parte E — limite do desafio 2FA por utilizador

- O limite de 5 tentativas em 5 minutos era por utilizador **e IP**: quem já tinha a
  palavra-passe e trocava de IP contornava-o (o `throttle:10,1` da rota também é por IP).
  Passa a existir ainda um limite de 15 falhas em 15 minutos **por utilizador**, somando todos os IPs.
- Custo assumido: sob ataque, o próprio utilizador espera até 15 minutos. Só chega ao
  desafio quem já sabe a palavra-passe, e os códigos de recuperação não escapam ao limite.

## Atualização (2026-12-01)

Depois desta auditoria foram integrados na `main`:

- #110 — rotação da `APP_KEY` nos códigos 2FA (`APP_PREVIOUS_KEYS`).
- #111 — reposição administrativa do 2FA (`core.utilizadores.repor-2fa`).
- #113 — sessões por dispositivo: listar e terminar uma a uma, com a palavra-passe.
- #114, #115, #116, #119, #120, #121 e #122 — CSP: Report-Only, recolha de relatórios, tema sem script
  inline, isolamento às rotas do Core e `enforce` por omissão nessas rotas.

Ficam resolvidos riscos descritos acima: reposição do 2FA por administrador, lista de sessões por
dispositivo e CSP nas rotas do Core.

Continua em aberto:

- CSP nas páginas dos outros módulos (scripts inline e Alpine) e validação no browser.
- 2FA obrigatório por papel (CORE-05); a política por empresa está descrita na atualização de 2026-12-04 abaixo.
- Registo e convites revelam se um e-mail já tem conta.
- Envio síncrono do e-mail de convite.


## Atualização (2026-12-04) — estado atual da CSP

A descrição anterior desta secção registava o estado antes da migração dos módulos. Desde então, foram integradas na `main` as seguintes alterações:

- PRs #167 a #170: migração das views de Armazém, Atelier, Estúdio de Música e Subscrições para remover código inline/diretivas Alpine e deixar de carregar Alpine clássico no layout partilhado nessas rotas.
- PR #171: remoção do Alpine clássico das rotas da Faturação; as views foram auditadas para ausência de scripts/estilos inline, handlers HTML, diretivas Alpine e URLs `javascript:`.
- PR #172: inclusão da página pública `inicio` no âmbito da CSP.
- PR #173: inclusão das rotas `faturacao.*` em `Report-Only`, mesmo quando o modo global está em `enforce`; o modo `off` continua a ser respeitado.
- PR #174: alinhamento do README do Core e do comentário do middleware com este âmbito.

**Estado atual após PR #179:** a CSP em modo `enforce` cobre as rotas do Core e a página pública `inicio`. A Faturação, Armazém, Atelier, Estúdio de Música e Subscrições recebem CSP em `Report-Only`; esta expansão não bloqueia recursos nem promove os módulos para `enforce`.

**Pendente:** rever relatórios reais do browser e testar fluxos funcionais em cada módulo antes de decidir promoções individuais para `enforce`. A confirmação de que o endpoint de relatórios responde sem erro, isoladamente, não prova que não existam violações no browser.

## Atualização (2026-12-04) — exigência de 2FA por empresa

- A opção `configuracoes.seguranca.exigir_2fa` é lida por `Empresa::exigeDoisFatores()`; não requer migração.
- O middleware central `IdentificarTenant` aplica a regra a todos os módulos que usam `tenant`. O superadministrador global, sem empresa, mantém o bypass próprio.
- Sem 2FA, o utilizador pode abrir as definições da conta e executar os passos de ativação; a gestão de tokens API não é uma exceção. Os pedidos JSON/API recebem 403 e os pedidos web são encaminhados para a ativação.
- A desativação voluntária é recusada pelo serviço enquanto a empresa exigir 2FA. A reposição administrativa continua disponível como recuperação: a conta reposta volta a ter de configurar 2FA antes de aceder aos módulos.
- A atualização fiscal e a política de segurança são mescladas a partir da configuração relida sob bloqueio da empresa; o utilizador que altera é também relido e bloqueado, com autorização e 2FA revalidados dentro da transação.
- O evento `empresa.seguranca.alterada` regista a alteração; `POST /utilizadores` tem limite de 20 pedidos por minuto.
- Testes dedicados cobrem isolamento entre empresas, Armazém, superadministrador global, ativação, bloqueio de desativação e preservação de configurações.

**Estado:** integrada na `main` pela PR #177, após CI e auditoria de dependências aprovados. A política é configurável por empresa; a obrigatoriedade por papel não está incluída nesta entrega.



## Atualização (2026-12-04) — expansão controlada de Report-Only

- As rotas de Armazém, Atelier, Estúdio de Música e Subscrições passam a receber a mesma política CSP em modo Report-Only.
- A alteração não bloqueia recursos nem muda o modo global do Core; as rotas dos módulos continuam em diagnóstico mesmo quando CORE_CSP_MODO=enforce.
- A opção explícita CORE_CSP_MODO=off continua a desligar a política, incluindo nestes módulos.
- A cobertura HTTP confirma os cabeçalhos em cada prefixo de rota e a preservação do modo off.
- Esta expansão não equivale a aprovação dos relatórios reais: é necessário exercitar os fluxos em browser, recolher violações, corrigir origens/recursos legítimos e repetir a validação antes de promover qualquer módulo para enforce.


## Atualização (2026-12-30) — nonce por resposta e isolamento por módulo

A PR #281 acrescenta nonce CSP gerado antes da renderização Blade e aplicado aos scripts autorizados do layout. A política só é enviada em respostas HTML; cada HTML com nonce recebe `Cache-Control: private, no-store`. O Core e a página pública seguem `CORE_CSP_MODO`; todas as restantes rotas web HTML, incluindo rotas sem classificação e módulos futuros, ficam em `Report-Only` até auditoria própria. O modo explícito `off` continua a desligar a CSP em todas as rotas.

O endpoint `POST /api/csp-report` limita o corpo a 16 KB, aplica throttle de 30 pedidos por minuto, remove query strings e fragmentos dos campos de URL e não regista `script-sample`. A suite E2E Playwright valida nonces diferentes entre respostas, navegação autenticada pelos módulos preparados e envio real de uma violação `style-src` em Report-Only.

**Validação pendente:** a CI passou, mas ainda não existe staging HTTPS com tráfego representativo. Não promover a CSP para `enforce` nos módulos até recolher e rever relatórios reais e repetir os fluxos funcionais em staging.

## Reconciliação documental (2026-12-30)

As observações anteriores sobre ausência de sessões activas por dispositivo são históricas e foram ultrapassadas pela PR #113, integrada na main. A gestão usa a tabela `sessions` do Laravel, lista sessões da própria conta, identifica a sessão actual e permite revogar uma sessão específica com reautenticação; não cria tabela paralela. A reposição administrativa de 2FA revoga sessões web do utilizador-alvo e tokens API (PR #111). A rotação de APP_KEY para códigos de recuperação foi tratada na PR #110.

A secção CORE-03 anterior continua válida quanto às pendências que não foram substituídas: obrigatoriedade de 2FA por papel permanece decisão/implementação pendente; a validação CSP real continua dependente de staging HTTPS (PR #281 já integrada); e a exposição da existência de e-mails e o envio síncrono de convites devem ser tratados como riscos de produto/privacidade ainda não fechados. Esta nota não altera o histórico da auditoria inicial.
