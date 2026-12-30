# API da plataforma SaaS — convenções para módulos

O Core fornece autenticação, contexto multiempresa e limites transversais. Cada módulo declara apenas as suas rotas e regras de autorização.

## Rotas

- Ficheiro: `Modules/<Modulo>/routes/api.php` (montado pelo provider do módulo sob o prefixo `/api`).
- Endpoints novos devem usar `/api/v1/...`. Alterações incompatíveis exigem nova versão e período de migração.
- O resumo da empresa está disponível em `GET /api/v1/core/empresa` com envelope `data` e campos explícitos.
- A Faturação disponibiliza `GET /api/v1/faturacao/faturas`, uma consulta paginada e somente de leitura com `FaturaResumoResource`; aceita os filtros `q` e `estado` e expõe apenas número/tipo/data/estado/total/moeda e nome do cliente.
- A rota antiga `GET /api/core/empresa` mantém a resposta original durante a transição; não remover sem política de descontinuação e aviso aos clientes.
- Rotas privadas usam `auth:sanctum`, `tenant`, `throttle:api` e, depois, `api.permissao:<permissão>` (ver "Tokens e abilities"). Quando aplicável, os middlewares de subscrição e serviço são inseridos depois de `tenant` e antes do throttle.
- O middleware `tenant` determina a empresa a partir do utilizador autenticado. Nunca aceitar `empresa_id` do corpo, query string ou cabeçalhos como fonte de autoridade.
- O grupo `api` não tem sessão: `auth:sanctum` só aceita tokens Bearer nestas rotas.
- Webhooks de terceiros validam a assinatura do emissor e aplicam limites próprios; não reutilizam autenticação de utilizador.

## Respostas

- Pedidos em `/api/*` recebem JSON mesmo sem `Accept: application/json`.
- Respostas esperadas: 401 sem autenticação, 403 sem autorização, 422 para validação e 429 quando excedido o limite.
- Usar API Resources ou seleção explícita de campos. Não devolver modelos Eloquent completos nem segredos.

## Tokens Sanctum

- A expiração global fica desativada por omissão para não invalidar tokens já emitidos (`SANCTUM_EXPIRATION` pode ser configurada após uma política de migração).
- Prefixo padrão: `saas1_` (`SANCTUM_TOKEN_PREFIX`).
- Validade dos tokens novos: `CORE_API_TOKEN_EXPIRATION_DAYS` (30 por omissão, entre 1 e 365).
- **Emissão:** só para o próprio utilizador, com 2FA ativo, palavra-passe atual e código TOTP de uso único (5 pedidos por minuto). As regras vivem em `Modules\Core\Services\ApiTokenService` e há duas entradas:
  - `POST /api/core/tokens`: exige já um token válido (serve para criar ou rodar tokens a partir de um cliente já autenticado).
  - `/conta/seguranca/tokens` (página web, com sessão): é por onde se obtém o **primeiro** token.
- `GET /api/core/tokens` lista, `DELETE /api/core/tokens/{token}` revoga um e `DELETE /api/core/tokens` revoga todos. Só os da própria conta; o id de outra conta responde 404.
- O segredo em claro só é devolvido na resposta de emissão, que não é guardada em cache.
- Revogação automática: alterar a palavra-passe, terminar as outras sessões, ativar ou desativar o 2FA, reposição administrativa do 2FA e desativar o utilizador.
- Não existe endpoint público de login ou de emissão sem sessão; criar um exige desenho de produto e testes próprios.

## Tokens e abilities

- As abilities de um token são as permissões efetivas do utilizador na empresa no momento da emissão. O cliente não as escolhe: campos enviados são ignorados.
- `api.permissao:<permissão>` (`ExigirPermissaoApi`) exige as duas coisas: o utilizador tem agora a permissão **e** o token traz a ability explícita. Recusa tokens transitórios (sessão) e tokens com `*`.
- Se o utilizador perder uma permissão depois da emissão, perde o acesso logo; se a ganhar, só a usa com um token novo.
- `GET /api/v1/faturacao/faturas` é a primeira rota de negócio com `api.permissao:faturacao.acesso`. Além da autenticação, exige subscrição com acesso e adesão ao serviço Faturação. A consulta reutiliza a mesma query e filtros da lista web, mantém o TenantScope e devolve um Resource com campos permitidos.
- Tokens criados fora deste fluxo (por exemplo, no tinker) trazem `*` e são recusados por `api.permissao`.

## Limites

- `throttle:api`: 60 pedidos por minuto por utilizador autenticado.
- O IP é usado apenas como fallback quando não existe identidade autenticada.
- Endpoints caros ou sensíveis devem declarar limitadores próprios com `RateLimiter::for(...)`.
