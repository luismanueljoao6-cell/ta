# CORE-06 — Auditoria da API e da comunicação modular

Estado: **em curso** (passos 1 a 5 concluídos; contratos DTO/eventos e evolução da API continuam pendentes). Convenções para módulos em [`docs/api.md`](../api.md).

## Passo 1 — base segura (PR #126)

### Estado inicial verificado na `main`

- A API do Core expõe `GET /api/core/empresa`, protegida por `auth:sanctum` e `tenant`.
- A rota de relatório CSP é pública por desenho, limita o corpo recebido e aplica `throttle:30,1`.
- O webhook da ProxyPay usa validação de assinatura no módulo Subscrições.
- O bootstrap força respostas JSON em `/api/*`.
- O Sanctum está instalado como dependência, mas não existia `config/sanctum.php`; por isso não havia prefixo configurado nem política explícita de expiração global.
- A rota autenticada não declarava um limitador próprio e não existia teste dedicado à API.

### Alterações

1. Publica `config/sanctum.php` com expiração global desativada por omissão (preserva tokens existentes) e prefixo `saas1_` (`SANCTUM_TOKEN_PREFIX`).
2. Regista `ApiServiceProvider` no Core e define `throttle:api`: 60 pedidos por minuto por utilizador autenticado; usa IP como fallback sem identidade.
3. Executa o limitador depois de `auth:sanctum` e `tenant`. Esta ordem é necessária: se o throttle correr antes da autenticação, todos os utilizadores atrás do mesmo IP partilham o mesmo contador.
4. Acrescenta testes para 401 em JSON, isolamento da empresa, prefixo, compatibilidade de tokens existentes e limites por utilizador, incluindo dois utilizadores a partilhar o mesmo IP.
5. Documenta as convenções transversais em `docs/api.md`.

## Passo 2 — emissão e gestão de tokens (PR #130)

- Emissão autenticada: 2FA ativo, palavra-passe atual e código TOTP de uso único (`throttle:5,1`).
- Abilities calculadas no servidor a partir das permissões efetivas do utilizador na empresa atual; campos enviados pelo cliente são ignorados.
- Validade individual por `CORE_API_TOKEN_EXPIRATION_DAYS` (30 por omissão, entre 1 e 365). Nenhum token anterior é apagado nem alterado por migração.
- Listagem de metadados, revogação individual e revogação global, só da própria conta.
- Ativar ou desativar o 2FA revoga os tokens existentes; alterar a palavra-passe e a reposição administrativa do 2FA já revogavam.
- `api.permissao:<permissão>` (`ExigirPermissaoApi`) exige a permissão atual do utilizador **e** a ability explícita no token; recusa tokens transitórios e `*`.
- O segredo em claro é devolvido uma única vez, em resposta sem cache.

## Passo 3 — o primeiro token

**Defeito encontrado.** `POST /api/core/tokens` exige `auth:sanctum`, e o grupo `api` não tem sessão: o `RouteServiceProvider` do Core monta `routes/api.php` só com o grupo `api` e o `bootstrap/app.php` não usa `statefulApi()`. Sem um token já emitido (só possível pelo tinker), ninguém chegava ao endpoint. Os testes não o apanhavam porque criam o token inicial com `createToken()`.

**Correção.**

- `Services\ApiTokenService` concentra as regras de emissão (2FA, palavra-passe, TOTP, abilities, validade). O `TokenApiController` passou a usá-lo, sem mudar a resposta da API.
- Página `conta/seguranca/tokens` (`core.seguranca.tokens.*`, `auth` + `tenant`): emitir, listar, revogar um e revogar todos, com a mesma exigência de 2FA, palavra-passe e código. Ligada a partir de `conta/seguranca`.
- A baseline da matriz de autorização ganha 4 rotas da própria conta, sem permissão por desenho (como o resto de `conta/seguranca`).
- Testes: `TokensContaWebTest`.

**Alternativa rejeitada.** Ligar `statefulApi()` para a API aceitar o cookie de sessão obrigaria a configurar CSRF e `SANCTUM_STATEFUL_DOMAINS` por ambiente e a escrever o cliente JavaScript; a página web reutiliza a sessão e o 2FA que já existem.

## Passo 4 — primeira rota versionada (PR #183, integrada)

- `GET /api/v1/core/empresa` expõe `EmpresaResumoResource`, com envelope `data` e lista explícita de campos.
- A rota antiga `GET /api/core/empresa` permanece inalterada para compatibilidade; não é removida nesta fase.
- Ambas usam `auth:sanctum`, `tenant` e `throttle:api`; a empresa é obtida exclusivamente pela relação do utilizador autenticado.
- A nova rota é de autoatendimento: devolve apenas o resumo da empresa associada à identidade autenticada; não permite escolher empresa por parâmetro nem consultar dados de negócio. Por isso, a matriz de autorização regista explicitamente `GET api/v1/core/empresa` como rota autenticada sem middleware de permissão, tal como o endpoint legado de perfil.
- Testes cobrem 401 sem token, resposta estruturada, campos expostos e empresa do próprio utilizador.

## Passo 5 — primeira rota de negócio de módulo (PR #184, integrada)

- `GET /api/v1/faturacao/faturas` é somente de leitura e usa `FaturaResumoResource` com seleção explícita de campos; não expõe hash, snapshot fiscal, observações, NIF ou contactos.
- Reutiliza a consulta, os filtros e a paginação da lista web de faturas, evitando duplicar regras de consulta.
- Middleware: `auth:sanctum`, `tenant`, `subscricao.ativa`, `servico:faturacao`, `throttle:api` e `api.permissao:faturacao.acesso`.
- O tenant vem exclusivamente do utilizador autenticado. A consulta mantém o scope global `BelongsToTenant`.
- Testes cobrem token obrigatório, ability explícita, permissão atual, campos expostos, filtros e isolamento entre empresas. CI SQLite/MySQL, concorrência MySQL, auditorias de subscrição e dependências passaram antes da integração.

## Ainda por fazer

- A primeira rota de negócio está implementada nesta fase; antes de ampliar a superfície pública, cada endpoint deve ter contrato, Resource, autorização explícita e testes de isolamento.
- Definir DTOs e contratos de eventos entre módulos, reutilizando os contratos/Outbox existentes em vez de criar uma segunda infraestrutura.
- Política de descontinuação e prazo para a rota antiga, quando existirem clientes externos identificados. Não foi identificada app cliente em produção.
- Identificação do dispositivo ou da app em cada token e revogação por dispositivo.
- Tokens criados fora do fluxo (por exemplo, no tinker) trazem `*` e são recusados por `api.permissao`.

## Dados

As alterações são aditivas. Não apagam empresas, utilizadores nem tokens existentes.

## Reconciliação documental (2026-12-30)

As fases de base Sanctum e emissão/gestão de tokens descritas acima foram integradas (PR #126 e PR #130). O fluxo de emissão exige palavra-passe e 2FA, calcula abilities no servidor a partir das permissões efectivas no tenant, limita a validade e permite listar/revogar tokens da própria conta. As sessões web por dispositivo são uma funcionalidade separada, integrada pela PR #113.

Continuam pendentes os contratos DTO/eventos entre módulos e a política de descontinuação da rota legada. A identificação e revogação de tokens API por dispositivo/app também não deve ser confundida com a gestão de sessões web: a PR #130 não implementa essa associação. Não alargar endpoints sem Resource, autorização explícita, tenant, testes de isolamento e contrato versionado.
