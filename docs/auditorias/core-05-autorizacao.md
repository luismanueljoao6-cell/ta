# CORE-05 — Permissões e autorização

Estado: **migração base concluída; matriz operacional da Faturação em refinamento**. Armazém, Atelier, Estúdio e Faturação usam permissões explícitas. A matriz completa, gerada do código, está em
[`core-05-matriz-autorizacao.md`](core-05-matriz-autorizacao.md).

## O que foi verificado na `main`

- Spatie Permission com Teams ligado (`teams = true`, `team_foreign_key = empresa_id`): os papéis
  são por empresa; as permissões são globais (`config/permission.php`).
- `register_permission_check_method = true`: `can()`, `@can` e o `Gate` consultam as permissões do Spatie.
- O middleware `papel:` (`ExigirPapel`) decide pelo **nome** de um papel (`hasAnyRole`); `papel.nao:`
  exclui por nome. Ambos correm depois de `tenant`, que define a empresa em que o Spatie avalia.
- A Faturação foi migrada na PR #181: as 54 rotas autenticadas da matriz usam `permission:faturacao.*`, com provisionamento aditivo por empresa. O Armazém usa `permission:armazem.*`; Atelier e Estúdio usam catálogos próprios.
- No Core, a rota de serviços usa `papel:Administrador` e o menu mostra "Serviços" e "Utilizadores" com
  `hasRole('Administrador')`.
- `AuthorizationInterface` (CORE-01) é um adaptador fino do `Gate` (`allows`, `authorize`).

O Atelier foi auditado nesta fase: as rotas administrativas, os controladores, os FormRequests e o menu passaram a usar permissões explícitas. O Estúdio já tinha sido migrado; Subscrições mantém o seu próprio escopo e não foi alterado nesta PR.

## Passo 1 — matriz e baseline (concluído)

- `AutorizacaoMatriz` inventaria as rotas autenticadas e a verificação declarada **na rota**:
  `permissao`, `papel`, `papel-negativo` ou `nenhuma`. "Nenhuma" **não prova que a rota está aberta**:
  o controlador pode autorizar por dentro (Policy, `authorize()`, `FormRequest`). A matriz só mede o que
  se vê na rota.
- `php artisan core:autorizacao-matriz [--formato=tabela|md|json] [--modulo=x] [--atualizar-baseline]`.
- `MatrizAutorizacaoTest` exige que o conjunto de rotas autenticadas sem `permission:`/`can:` seja igual à
  baseline (`Modules/Core/tests/Fixtures/autorizacao-baseline.json`). Uma rota nova com permissão não
  mexe na baseline; uma rota nova sem permissão, ou uma que passe a tê-la, obriga a atualizá-la e o
  diff fica visível na revisão. É uma catraca: o número de rotas sem permissão só pode descer.

## Passo 2 — catálogo de permissões do Core e provisionamento aditivo (concluído)

- `PapeisCore::PERMISSOES`: `core.empresa.gerir`, `core.servicos.gerir`, `core.utilizadores.ver`,
  `core.utilizadores.convidar`, `core.utilizadores.gerir`, `core.utilizadores.2fa.repor` (reservada a Administrador) e `core.utilizadores.permissoes.delegar` (não delegável individualmente, provisionada para Administrador/Gestor). No Spatie com Teams as permissões são globais;
  quem as tem é decidido pelo papel **de cada empresa**, por isso o que o Administrador da empresa A tem
  nunca vale na B (teste `test_as_permissoes_do_core_nao_atravessam_empresas`).
- `PapeisCore::provisionar($empresaId)`: cria as permissões e dá-as ao papel `Administrador` dessa empresa.
  Aditivo e idempotente (`givePermissionTo`): nunca retira nada. Corre no registo de empresa, dentro da
  mesma transação.
- `php artisan core:permissoes-sincronizar [--empresa=ID]`: o mesmo para as empresas que já existem
  (ignora as eliminadas). **Tem de correr uma vez em cada ambiente antes do passo 3**, que passa as rotas
  do Core de `papel:` para `permission:`; sem isso os administradores antigos ficariam sem acesso.
- **Defeito encontrado e corrigido:** `PapeisEstudio::provisionar` usava `syncPermissions` nos papéis,
  o que **substitui** todas as permissões do papel. Ao registar uma empresa com Estúdio, ao ativá-lo mais
  tarde ou ao correr `core:provisionar-servicos`, o Administrador podia ficar só com as permissões do
  Estúdio e perder as do Armazém (e, a partir deste passo, as do Core). Passa a `givePermissionTo` nos
  três papéis, o que também preserva permissões personalizadas. Há um PR antigo sobre o mesmo assunto
  (#57, em rascunho). Teste de integração: `ProvisionamentoPermissoesEntreModulosTest`.
- Nenhuma rota, menu ou verificação de acesso muda neste passo; a baseline da matriz não se altera.

## Plano proposto (por fazer)

3. Rotas e menu do Core passam de nomes de papel para permissões (feito no passo 3, com fallback transitório).
4. Policies para os recursos do Core (empresa, utilizadores, convites).
5. Testes: permissões não atravessam empresas (Teams), cache do Spatie, `AuthorizationInterface`.
6. Migração dos módulos concluída: Armazém, Atelier, Estúdio e Faturação usam permissões explícitas nos respetivos escopos.

## Riscos residuais

- A matriz só vê middleware de rota; autorização feita dentro dos controladores não aparece.
- Nas empresas existentes, o provisionamento da Faturação depende da execução de `php artisan core:provisionar-servicos` após implantação. A CI pós-merge da PR #181 passou em SQLite, MySQL, concorrência e auditorias de subscrições.
- A baseline é gerada com `APP_ENV=testing`; rotas registadas condicionalmente por ambiente podem diferir.

## Passo 3 — rotas, menu e controladores do Core por permissão

A transição foi feita em duas etapas para não deixar empresas antigas sem acesso:

- `Support\Acesso::pode($utilizador, $permissao)` consulta exclusivamente `can($permissao)`. Não há autorização implícita por nome de papel.
- Novo middleware `acesso:<permissão>` (`ExigirAcesso`). Rotas do Core: `/servicos` → `core.servicos.gerir`;
  `/utilizadores` → `ver`; convidar e revogar convite → `convidar`; ativar/desativar → `gerir`; definições da
  empresa → `core.empresa.gerir`. As verificações dentro dos controladores e dos `FormRequest` ficam
  (defesa em profundidade) e passam a usar `Acesso`. O menu (`Navegacao` e `MenuRegistry`) também.
- A matriz conta `acesso:` como decisão por permissão: 7 rotas saem da baseline (a catraca desceu).
- **Não é preciso** correr `core:permissoes-sincronizar` antes de integrar. Sem o fallback seria.
- `php artisan core:permissoes-verificar` (só leitura) diz que empresas ainda não têm as permissões
  no papel Administrador.

Efeito visível: o super admin deixa de ver "Serviços" e "Utilizadores" no menu; já recebia 403 nessas páginas.

**Passo 3b (concluído em 2026-12-02):** no único ambiente ativo, `core:permissoes-sincronizar` reportou `Empresas sincronizadas: 1. Falhas: 0.` e `core:permissoes-verificar` confirmou `Todas as 1 empresas têm as permissões do Core no papel Administrador.` Esta PR remove o fallback; os testes cobrem Administrador sem permissões (403) e Administrador provisionado (acesso mantido).

## Atualização (2026-12-02) — resolver central em implementação

Na branch `core-05/resolver-permissoes-e-delegacao`:

- `permission.register_permission_check_method` passa a `false` para impedir que o callback automático do Spatie aprove permissões diretas de utilizadores antes do Core.
- `ResolverAutorizacao` é registado em `Gate::before`: só intercepta abilities com nome de permissão existente no catálogo Spatie; Policies e Gates sem permissão catalogada continuam no fluxo normal do Laravel.
- A decisão catalogada exige conta ativa, team ID igual à empresa do utilizador e permissão herdada de um papel da empresa. Sem tenant, nega. Permissões atribuídas diretamente ao utilizador pelo Spatie não são aceites.
- `core.empresa.gerir`, `core.servicos.gerir` e `core.utilizadores.2fa.repor` ficam reservadas ao papel Administrador, mesmo que sejam atribuídas indevidamente a outro papel.
- Os menus Armazém e Estúdio já usam `Acesso::podeAlguma()`, evitando `hasAnyPermission()`, que não passa pelo Gate.
- Testes adicionados para herança de papel, permissões diretas, capacidades reservadas, ausência de tenant, middleware `permission:` e Gates não catalogados.

- A tabela `concessoes_permissoes` guarda uma concessão atual por empresa/utilizador/permissão, com ator, motivo, estado e datas; o histórico de concessões/revogações é registado pelo `AuditLoggerInterface`.
- `ServicoConcessaoPermissoes` revalida ator e destinatário sob bloqueio da empresa, exige que o ator possua a permissão e a capacidade de delegar, impede autoelevação, aplica teto do papel e recusa permissões reservadas/não delegáveis.
- A interface de utilizadores permite conceder/revogar permissões; o convite passou a aceitar papéis Administrador, Gestor, Operador e Utilizador, com promoção para Gestor/Admin exclusiva de Administrador.
- `PapeisCore::provisionar` cria Gestor e Operador por empresa; Gestor recebe gestão operacional e delegação limitada, Operador não recebe gestão por defeito. A capacidade de reposição 2FA permanece Admin-only.

**Validação técnica concluída nesta branch (02-12-2026):** PHPUnit, Pint e CI passaram. A execução global #46905213378 terminou `completed / success`: job `qualidade` aprovado (inclui build, Pint, testes SQLite e auditoria de subscrições); job `testes-mysql` aprovado com MySQL 8.4 (1313 testes aprovados, 4486 assertions, 6 skipped e 1 incomplete; concorrência real separada: 3 testes aprovados, 78 assertions; auditorias de subscrições aprovadas). A PR #139 permanece Draft e ainda não foi integrada. Antes da ativação operacional após integração, executar `core:permissoes-sincronizar` e `core:permissoes-verificar` no ambiente alvo, confirmando o resultado sem falhas.

## Atualização (2026-12-02) — proteção de segurança da conta

- A permissão `core.utilizadores.2fa.repor` foi separada de `core.utilizadores.gerir`.
  A gestão operacional pode ativar/desativar utilizadores; repor os fatores de autenticação
  de outra conta fica reservado a Administrador.
- A nova capacidade é incluída em `PapeisCore::PERMISSOES` e no provisionamento aditivo.
  A rota, a Policy e a revalidação dentro da transação usam a mesma capacidade.
- Testes cobrem Gestor sem autorização de reposição e Administrador provisionado com acesso.
- A alteração exige sincronização aditiva das permissões nas empresas existentes após integração:
  `php artisan core:permissoes-sincronizar`, seguida de `php artisan core:permissoes-verificar`.

## Atualização (2026-12-01)

- #123 (integrado): a verificação de permissões passou a usar a equipa Spatie da empresa.
- Passo 3b concluído após execução bem-sucedida dos comandos de sincronização e verificação no único ambiente ativo; a alteração de código para remover o fallback está nesta PR.
- A implementação dos passos 4 e 5 foi integrada na PR #134:
  `EmpresaPolicy`, `UserPolicy` e `ConvitePolicy` estão registadas no Gate e aplicadas
  nos controladores/FormRequests do Core. As verificações explícitas de empresa e as
  revalidações dentro das transações foram mantidas como defesa em profundidade.
- Testes novos cobrem o registo efetivo das Policies no Gate, permissões específicas,
  isolamento entre empresas e invalidação da cache Spatie ao conceder/revogar permissões.
- `ContratosPublicosTest::test_contrato_de_autorizacao_delega_no_gate_do_laravel` já cobre
  o contrato `AuthorizationInterface`; foi mantido sem duplicar essa cobertura.
- A validação CI da PR #134 foi concluída com sucesso antes da integração.
- Continua pendente a migração dos módulos de `papel:` para `permission:`; será feita por módulo e sem ampliar acessos.

## Atualização (2026-12-06) — matriz operacional da Faturação

A revisão da matriz aprovada identificou que o catálogo anterior era demasiado grosso:
o Operador recebia acesso a documentos emitidos e ações de catálogo, enquanto o Gestor
não recebia gestão de compras nem emissão normal de faturas/recibos.

A correção em preparação separa capacidades por operação:

- Gestor: consulta documentos, emite faturas e recibos, gere produtos, supervisiona
  orçamentos, gere fornecedores/compras e gere stock.
- Operador: clientes e produtos em leitura, rascunhos e orçamentos, preparação de compras,
  consulta de fornecedores e movimentos normais de stock. Só consulta faturas/orçamentos/
  compras em rascunho; não vê recibos nem documentos emitidos.
- Operador não pode criar produtos/categorias, alterar estados/converter orçamentos,
  gerir fornecedores, receber/cancelar/pagar compras ou fazer ajustes diretos de stock.
- Administrador mantém as operações fiscais sensíveis: anulação, correção, notas,
  evidências do adquirente e SAF-T. Gestor pode emitir faturas e recibos, mas não pode
  executar essas operações fiscais reservadas.
- Os filtros por papel também se aplicam às listas, detalhes, painel e API de faturas;
  não dependem apenas de esconder botões na interface.

Novas capacidades: `faturacao.documentos.ver`, `faturacao.documentos.emitir`,
`faturacao.catalogo.gerir`, `faturacao.orcamentos.supervisionar`,
`faturacao.compras.preparar` e `faturacao.stock.movimentar`. O provisionamento é
aditivo/idempotente e continua a preservar permissões personalizadas.

A PR deve permanecer sem integração até Pint, testes SQLite/MySQL e auditoria de
dependências passarem no commit final. Após implantação, executar
`php artisan core:provisionar-servicos` para provisionar as novas capacidades nas
empresas existentes.

## Atualização (2026-12-06) — teto do papel Operador no Armazém

A decisão funcional registada na issue #67 esclareceu que o Operador não deve receber
por defeito capacidades que executam movimentos efetivos de stock ou que submetem
inventários para fecho/aprovação:

- O Operador mantém consulta, criação/preparação de inventários, registo de contagens,
  consulta/criação de rascunhos de transferências e consulta de relatórios.
- `armazem.inventarios.concluir` fica fora do papel até decisão funcional explícita:
  concluir um inventário sem diferenças fecha-o, e com diferenças encaminha-o para
  aprovação; não deve ser confundido com a simples contagem.
- `armazem.transferencias.expedir` e `armazem.transferencias.receber` ficam fora
  do papel, pois retiram/creditam stock entre armazéns.
- Aprovar/rejeitar/cancelar inventários, cancelar transferências, gerir armazéns e
  configurar mínimos continuam fora do Operador. O Gestor mantém a matriz operacional
  já provisionada, incluindo aprovação sujeita à segregação de funções do serviço.

O provisionamento revoga especificamente as permissões antigas conhecidas do Armazém
que ultrapassam o novo teto do Operador. Não usa `syncPermissions()` e não remove
permissões personalizadas nem capacidades de outros módulos. A suite cobre também
um papel Operador legado que já tinha recebido as três permissões agora retiradas.

Após implantação, executar `php artisan core:provisionar-servicos` para reconciliar
os papéis das empresas existentes; confirmar a saída sem falhas antes de considerar
a matriz aplicada em produção.

## Reconciliação documental (2026-12-30)

O estado resumido no início deste documento (matriz da Faturação em refinamento) é anterior às PRs #257–#263 e deve ser lido como fotografia histórica. Estas PRs foram integradas e avançaram a matriz Gestor/Operador da Faturação e do Armazém, a integridade multiempresa das concessões, o catálogo central de capacidades, o registo das capacidades dos módulos, a consulta das capacidades efectivas e o alinhamento dos papéis operacionais de Atelier/Estúdio.

A issue #67 permanece aberta porque esta evolução não prova, por si só, que todos os requisitos de delegação individual, limites de concessão e protecção do último Administrador estejam concluídos. A matriz em `core-05-matriz-autorizacao.md` é um artefacto gerado e deve ser regenerada a partir do código quando o catálogo/middleware mudar; não editar manualmente como fonte de verdade. Nas empresas existentes, confirmar a execução sem falhas de `php artisan core:provisionar-servicos` antes de considerar a matriz provisionada no ambiente.
