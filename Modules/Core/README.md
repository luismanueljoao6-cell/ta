# Módulo Core

Infraestrutura comum da plataforma SaaS: multi-tenancy, autenticação, empresas,
serviços contratados e notificações (Outbox). Os contratos públicos abaixo são a
fronteira recomendada para integrações entre módulos. Existem integrações legadas que
ainda dependem de serviços ou modelos internos do Core; essas exceções devem ser
migradas por fases, com testes, e não devem servir de padrão para código novo.

## Contratos públicos (`Modules\Core\Contracts`)

| Contrato | Implementação | Para quê |
|---|---|---|
| `TenantContextInterface` | `Services\TenantContext` | Ler a empresa atual. `requireTenant()` lança `TenantNaoEncontradoException` se não houver empresa (fail-closed). |
| `FeatureAccessInterface` | `Services\FeatureAccess` | `servicoAtivo(Servico\|string, ?int)`: a empresa contratou e tem ativo o serviço? Sem empresa, ou com empresa diferente da do contexto, devolve `false`. Não é feature flag nem limite comercial. |
| `NotificationDispatcherInterface` | `Notifications\NotificationDispatcher` | Enviar notificações pela Outbox, idempotentes por (empresa, canal, chave). |
| `TenantProvisionerInterface` | `Services\TenantProvisionerRegistry` | Registar o que cada módulo precisa por empresa. Os provisionadores têm de ser idempotentes. |
| `AuthorizationInterface` | `Services\Authorization` | Consultar capacidades e políticas através do Gate do Laravel. |
| `ModuleRegistryInterface` | `Services\ModuleRegistry` | Consultar o catálogo de módulos instalados e o seu estado; sem operações de ativação. |
| `AuditLoggerInterface` | `Services\AuditLogger` | Registar eventos explícitos através do Activitylog, sem expor o pacote aos módulos. |
| `LimitesDaEmpresa` (já existia) | `Services\SemLimites` (substituível por Subscrições) | Limites comerciais do plano. |
| `EmpresaRepositoryInterface` (já existia, em `Repositories\Contracts`) | `Repositories\EmpresaRepository` | Acesso a dados da empresa. |

## Regras para quem desenvolve um módulo

- Código novo injeta as **interfaces**, não o `TenantManager` nem classes concretas. O `TenantManager` continua a ser o mecanismo interno (scopes, middleware, jobs).
- Rotas autenticadas de negócio usam os middlewares `tenant` e, quando for um serviço contratado, `servico:<valor>`.
- Não consultar tabelas nem controladores de outros módulos; comunicar por contratos e eventos.
- O Core não calcula impostos nem emite documentos fiscais: isso é da Faturação.

```php
public function __construct(
    private TenantContextInterface $tenant,
    private NotificationDispatcherInterface $notificacoes,
) {}

public function notificar(string $destino): void
{
    $this->notificacoes->dispatch('email', $destino, ['assunto' => '...'], 'exemplo:'.$this->tenant->requireTenant());
}
```

## Autenticação (CORE-03)

| Fluxo | Rotas (nome) | Notas |
|---|---|---|
| Login / logout / registo | `core.login`, `core.logout`, `core.registo` | Limitador por e-mail+IP e por IP. |
| Recuperar palavra-passe | `password.request`, `password.email`, `password.reset`, `password.update` | Resposta idêntica exista ou não a conta; contas desativadas não recebem ligação. Revoga tokens Sanctum e remember_token. |
| Verificar e-mail | `verification.notice`, `verification.verify`, `verification.send` | Ligação assinada e temporária; reenvio limitado. |
| Convites | `core.convite.mostrar`, `core.convite.aceitar` | Token de 64 caracteres (na BD só o SHA-256), expira, uma só vez; e-mail, empresa e papel vêm sempre do convite. |
| 2FA (TOTP) | `core.2fa.desafio`, `core.seguranca.index` | Segredo e códigos cifrados; sem sessão até o código ser aceite; ações sensíveis pedem a palavra-passe. |
| Conta | `core.seguranca.palavra-passe`, `core.seguranca.sessoes.terminar` | Alterar palavra-passe e terminar outras sessões; revogam tokens de API. |

- `CORE_EXIGIR_EMAIL_VERIFICADO=true` faz o middleware `tenant` exigir e-mail verificado em **todos** os módulos (omissão: `false`).
- O grupo `web` inclui `AuthenticateSession`: mudar a palavra-passe termina as outras sessões.
- `CORE_CABECALHOS_SEGURANCA=false` desliga os cabeçalhos de segurança (omissão: ligados).
- Estado, decisões e riscos residuais: `docs/auditorias/core-03-autenticacao.md`.
- Sessões por dispositivo: `conta/seguranca` lista as sessões da conta (IP, navegador, última atividade) e termina uma de cada vez com a palavra-passe (`core.seguranca.sessoes.revogar`). Exige `SESSION_DRIVER=database`.
- Reposição administrativa do 2FA: `core.utilizadores.repor-2fa` (permissão exclusiva `core.utilizadores.2fa.repor`, provisionada apenas para Administrador). Pede a palavra-passe do administrador, revoga os tokens de API do alvo e, com sessões em base de dados, as sessões web dele.
- Rotação da `APP_KEY`: os códigos 2FA aceitam as chaves anteriores indicadas em `APP_PREVIOUS_KEYS`. Perder a chave antiga continua a inutilizar o que já estava cifrado com ela.
- CSP (`CORE_CSP_MODO`: `off`, `report-only` ou `enforce`; omissão `report-only`): aplica-se às respostas HTML das rotas web. As rotas do Core (nomes `core.*`, `password.*`, `verification.*` e controladores do Core) e a página pública `inicio` seguem o modo global; todas as restantes rotas web, incluindo módulos existentes, rotas sem classificação e módulos futuros, ficam em `Report-Only` enquanto decorre a validação, mesmo quando o modo global é `enforce`. A opção explícita `off` desliga a CSP em todas as rotas. Cada resposta HTML recebe nonce próprio; o HTML usa `Cache-Control: private, no-store`. As violações são recebidas em `POST /api/csp-report` e registadas de forma limitada no log da aplicação. Só promover rotas para `enforce` depois de rever relatórios reais do browser e validar os fluxos funcionais.

## Ciclo de vida da empresa (CORE-04)

- `php artisan core:empresa-eliminar {id} --confirmar` e `core:empresa-restaurar {id}`: eliminação lógica
  (só `deleted_at`, nunca apaga dados), idempotente. Enquanto eliminada, o middleware `tenant` termina a sessão
  (web) ou responde 403 (API), o login é recusado e os convites pendentes deixam de valer.
- `php artisan core:provisionar-servicos`: tudo-ou-nada por empresa; continua nas restantes e mostra a causa.
- Estado, decisões e riscos residuais: `docs/auditorias/core-04-empresas-provisionamento.md`.

## Módulos (CORE-04)

`ModuleValidatorInterface` (`Services\ModuleValidator`) lê os módulos instalados e valida as
dependências, o serviço que cada módulo de negócio declara no `module.json` (`"servico"`) e os
provisionadores. `php artisan core:modulos` mostra o estado e falha se houver incoerências. O catálogo público (só de leitura) dos módulos instalados é o `ModuleRegistryInterface`.
Um módulo que acompanha o serviço de outro (o Armazém acompanha a Faturação) regista o
provisionador com a sua chave e indica o serviço no 3.º argumento de `register()` (`servico:`).

## Autorização (CORE-05)

- Spatie Permission com Teams: os **papéis são por empresa** (`empresa_id`) e as permissões são globais. O que o Administrador da empresa A tem nunca vale na B.
- Permissões do Core (`PapeisCore::PERMISSOES`): `core.empresa.gerir`, `core.servicos.gerir`, `core.utilizadores.ver`, `core.utilizadores.convidar`, `core.utilizadores.gerir`, `core.utilizadores.2fa.repor` e `core.utilizadores.permissoes.delegar`. `core.empresa.gerir`, `core.servicos.gerir` e `core.utilizadores.2fa.repor` são reservadas a Administrador; `core.utilizadores.permissoes.delegar` é provisionada apenas aos papéis Administrador e Gestor e não pode ser concedida individualmente. O Gestor recebe capacidades operacionais limitadas; o Operador começa sem permissões de gestão. O provisionamento dá o conjunto completo ao papel Administrador no registo da empresa (`PapeisCore::provisionar`, aditivo e idempotente).
- Rotas, controladores, Policies e menu do Core exigem permissões explícitas através de `acesso:<permissão>` (`Support\Acesso`) e do Gate. Não existe fallback por nome de papel: Administrador recebe as permissões no provisionamento da empresa e nas sincronizações aditivas.
- Comandos: `core:autorizacao-matriz` (inventário das rotas autenticadas e da verificação declarada na rota; `--atualizar-baseline` regenera `tests/Fixtures/autorizacao-baseline.json`, uma catraca que só deixa o número de rotas sem permissão descer), `core:permissoes-sincronizar [--empresa=ID]` (aditivo, para empresas existentes) e `core:permissoes-verificar` (só leitura).
- Código novo de módulos: preferir `permission:<módulo>.<ação>` ou `can:` a autorizar só pelo nome do papel.
- Estado e plano: `docs/auditorias/core-05-autorizacao.md`.

## API (CORE-06)

Convenções para módulos em `docs/api.md`. O que o Core já expõe:

| Rota | Para quê |
|---|---|
| `GET /api/v1/core/empresa` | Resumo versionado da empresa (`EmpresaResumoResource`, envelope `data`, campos explícitos). |
| `GET /api/v1/faturacao/faturas` | Primeira rota de negócio versionada da Faturação; leitura paginada, `FaturaResumoResource` e `api.permissao:faturacao.acesso`. |
| `GET /api/core/empresa` | Rota legada mantida com a resposta original durante a transição. |
| `GET /api/core/tokens` | Lista os tokens da própria conta (sem o segredo). |
| `POST /api/core/tokens` | Emite um token: 2FA ativo, palavra-passe atual e código TOTP, 5 pedidos por minuto. O segredo só aparece uma vez. |
| `DELETE /api/core/tokens` e `/{id}` | Revoga todos os tokens ou um, sempre da própria conta. |
| `/conta/seguranca/tokens` (web) | A mesma emissão e gestão pela interface, com sessão (`core.seguranca.tokens.*`). **É por aqui que se obtém o primeiro token**: o grupo `api` não tem sessão e `POST /api/core/tokens` exige já um token. |

- As regras de emissão estão num só sítio: `Services\ApiTokenService`. As abilities são as permissões efetivas do utilizador na empresa; o cliente nunca as escolhe.
- Configuração: `SANCTUM_TOKEN_PREFIX` (omissão `saas1_`), `SANCTUM_EXPIRATION` (expiração global, desligada) e `CORE_API_TOKEN_EXPIRATION_DAYS` (validade dos tokens novos: 30 por omissão, entre 1 e 365).
- Rotas de negócio da API: `auth:sanctum`, `tenant`, `throttle:api` (60 por minuto por utilizador) e `api.permissao:<permissão>`, que exige a permissão atual **e** a ability explícita no token. A primeira rota versionada de perfil é `GET /api/v1/core/empresa`; a primeira rota de negócio é `GET /api/v1/faturacao/faturas`, com tenant, subscrição, serviço e ability explícita.
- Os tokens são revogados ao alterar a palavra-passe, terminar as outras sessões, ativar ou desativar o 2FA, repor o 2FA e desativar o utilizador.
- Estado e decisões: `docs/auditorias/core-06-api.md`.

## Ainda por fazer neste módulo

Os contratos públicos de autorização, catálogo de módulos e auditoria foram
acrescentados após revisão das APIs instaladas (Spatie Permission, Nwidart e
Spatie Activitylog). O catálogo é deliberadamente somente de leitura; a
ativação/desativação de módulos exige um fluxo administrativo próprio, com
validação de dependências e impacto operacional.

Em aberto por fase (detalhe em `docs/auditorias/`):

- **CORE-02:** observar os avisos de staging de `CORE_TENANT_ESCRITAS_SEM_CONTEXTO` e só depois ativar `bloquear`; os jobs por empresa, a revisão dos bypasses e o isolamento das fotografias foram tratados na CORE-07. A configuração não deve ser endurecida sem evidência operacional.
- **CORE-03:** validar relatórios CSP reais no browser antes de promover qualquer módulo para `enforce`; a política 2FA por empresa está implementada, mas a obrigatoriedade por papel continua pendente; registo e convites ainda revelam se um e-mail já tem conta e o envio do convite continua síncrono.
- **CORE-05:** permissões explícitas no Core, fallback por papel removido e Policies integradas. Resolver central do Gate, limites Admin, concessões individuais tenant-scoped, delegação com teto por papel, convites por papel e auditoria implementados na PR #139. A migração dos módulos de `papel:` para `permission:` está concluída: Armazém, Estúdio, Atelier e Faturação usam permissões explícitas. Depois de implantar esta versão, corre `php artisan core:provisionar-servicos` para provisionar as permissões da Faturação nas empresas existentes.
- **CORE-06:** primeira rota de negócio integrada (`GET /api/v1/faturacao/faturas`); continuam pendentes contratos DTO/eventos entre módulos, política de descontinuação da rota legada e identificação/revogação de tokens por dispositivo.

## Reconciliação documental (2026-12-30)

- **Sessões web:** a lista e revogação de sessões por dispositivo estão implementadas pela PR #113, usando a tabela `sessions` do Laravel e limitando a consulta à própria conta. A referência antiga a “terminar todas as outras” não descreve a capacidade completa actual.
- **Reposição 2FA:** a reposição administrativa segura, com reautenticação, isolamento por empresa e revogação das sessões web/tokens do alvo, foi integrada pela PR #111.
- **Rotação:** códigos de recuperação 2FA podem ser verificados com `APP_PREVIOUS_KEYS` durante a rotação controlada, PR #110.
- **CSP:** a PR #281 está integrada; nonce por resposta, isolamento por módulo e testes E2E estão no código. A validação de staging HTTPS continua pendente e módulos fora do Core ficam em Report-Only até auditoria/validação próprias.
- **Permissões:** o catálogo central e os papéis operacionais avançaram nas PRs #257–#263. A issue #67 continua aberta para confirmar os critérios restantes de delegação individual e limites administrativos.
- **API:** Sanctum e gestão de tokens estão integrados pelas PRs #126 e #130. Permanecem por decidir DTOs/eventos entre módulos, descontinuação da rota legada e identificação de tokens por dispositivo/app.

Esta secção substitui apenas afirmações de estado contraditórias; os detalhes históricos e os critérios de segurança mantêm-se.
