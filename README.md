# Plataforma de Gestão Empresaria
l e Faturação (Angola)

Aplicação SaaS multi-tenant de gestão empresarial e faturação, construída
em Laravel 13 com arquitetura modular (`nwidart/laravel-modules`). Este
README cobre o projeto como um todo; cada módulo tem o seu próprio README
com os detalhes de arquitetura e as decisões tomadas.

## Estado atual

Estado reconciliado em 30/12/2026: ver [auditoria global e mapa de pendências](docs/estado-atual-projeto.md). Os estados abaixo distinguem implementação no código, validação automatizada e validação operacional externa.

| Módulo | Estado | README |
|---|---|---|
| **Core** (empresas, autenticação, permissões, navegação) | Base funcional integrada; CSP com nonce e isolamento por módulo integrados; validação operacional em staging HTTPS pendente | `Modules/Core/README.md` |
| **Subscrições e Pagamentos** (planos, ProxyPay, grace period) | Implementado e coberto por testes; integração real ProxyPay e operação em produção por validar | `Modules/Subscricoes/README.md` |
| **Faturação & Gestão Financeira** (faturas, hash fiscal, SAF-T) | Núcleo fiscal implementado; SAF-T Payments e cenários fiscais bloqueados aguardam fecho técnico/clarificação e homologação; **não certificado/homologado pela AGT** | `Modules/Faturacao/README.md` |
| **Atelier de Costura** | Módulo implementado; integrações externas e fluxo fiscal com pendências documentadas | `Modules/Atelier/README.md` |
| **Estúdio de Música** | Módulo implementado; integrações externas por validar | `Modules/EstudioMusica/README.md` |

Os módulos Core, Subscrições e Faturação têm histórico de validações automatizadas e uso em Codespace. Isso não comprova a conformidade integral do SAF-T nem substitui a execução dos testes/CI da branch actual e a homologação externa.

## Preparação para produção

Antes de qualquer implantação real, seguir o [guia de preparação e validação para produção](docs/deploy-producao.md) e o [guia operacional do CORE-07](docs/operacao-core-07.md). Os testes automatizados não substituem backups restauráveis, homologação, validação dos serviços externos nem aceitação no ambiente de destino.

## ⚠️ Conformidade AGT — ler antes de qualquer uso real

O módulo de Faturação implementa a numeração sequencial, a cadeia de
assinatura RSA e a imutabilidade de documentos exigidas pela AGT, mas isto
**não substitui a certificação do software junto da AGT**, obrigatória
para faturação eletrónica real em Angola desde janeiro de 2026 (grandes
contribuintes) e a alargar a todas as empresas em 2027. Detalhes completos
em `Modules/Faturacao/README.md`.

## Stack

- **Backend**: Laravel 13, PHP 8.4+ (o `composer.lock` fixa Symfony 8, que usa sintaxe 8.4)
- **Base de dados**: MySQL (SQLite em memória nos testes automatizados)
- **Frontend**: Tailwind CSS 4, Alpine.js (via CDN), Vite
- **Módulos**: `nwidart/laravel-modules`
- **Permissões e auditoria**: `spatie/laravel-permission` (com "teams" por
  empresa), `spatie/laravel-activitylog`
- **Filas**: driver `database` (Redis/Horizon ainda não configurados — ver
  "Próximos passos")

## Arquitetura em duas frases

Cada empresa (tenant) é isolada por `empresa_id` em cada tabela de
negócio, aplicado automaticamente por um Global Scope com política
*fail-closed* (bloqueia por omissão, nunca expõe dados de outra empresa
por engano) — ver `Modules/Core/app/Scopes/TenantScope.php` e
`Modules/Core/app/Traits/BelongsToTenant.php`. A navegação entre módulos
é resolvida por um registo central (`Modules\Core\Services\MenuRegistry`)
ao qual cada módulo acrescenta os seus próprios itens no `boot()` do seu
`ServiceProvider` — o Core nunca precisa de saber que os outros módulos
existem.

## Serviços e fluxo de adesão

Fluxo do utilizador: **página de apresentação (`/`) → registo (`/registo`) ou login (`/login`) → painel**.

- No registo a empresa escolhe um ou vários **serviços**: `faturacao`, `atelier`, `estudio`
  (enum `Modules\Core\Support\Servico`). Atelier e Estúdio incluem sempre a Faturação, porque
  emitem recibos e faturas internamente.
- A adesão fica na tabela `empresa_servicos` (uma linha por empresa e serviço). O resto do código usa
  `Empresa::temServico()`, `Empresa::servicosAderidos()` e `Empresa::aderirServicos()`.
- O acesso é bloqueado pelo middleware `servico:<nome>` (`ExigirServico`), aplicado ao grupo de rotas
  autenticadas de cada módulo de negócio. Um serviço não aderido redireciona para o painel (pedidos
  JSON: 403). Super-admins não são afetados e um nome de serviço desconhecido nunca dá acesso.
- O menu (`MenuRegistry`) esconde sozinho os itens cujas rotas exigem um serviço não aderido, e o painel
  só mostra os cartões dos serviços aderidos.
- Os administradores gerem os serviços em `/servicos` (item "Serviços" do menu). Remover um serviço
  **desativa-o, nunca apaga dados**: voltar a aderir restaura o acesso. A Faturação nunca se remove,
  porque todos os outros serviços dependem dela (`Empresa::definirServicos()`).
- As landing pages públicas (`/loja/{slug}`, `/estudio/{empresa}`) passam pelo middleware
  `servico.empresa:<nome>`, que lê a empresa da própria URL e responde 404 se ela não aderiu ao serviço.
  Os portais de cliente (link assinado / token) ainda não são afetados.
- Empresas criadas antes desta funcionalidade receberam todos os serviços na migration.
- Todos os serviços partilham o mesmo período experimental e a mesma subscrição.

**Novo módulo vertical:** um caso novo no enum `Servico` e `servico:<nome>` nas rotas autenticadas do
módulo. Nada mais no Core muda.

### Preços e pacotes

A subscrição é por **pacote** (tabela `planos`): Faturação, Faturação + Atelier, Faturação + Estúdio e
Completo. Cada pacote lista os serviços que inclui (`planos.servicos`) e, ao confirmar o pagamento, os
serviços da empresa passam a ser os do pacote — os que ficam de fora são desativados, nunca apagados.

Os preços iniciais (`PlanosSeeder`, Kz/mês, IVA incluído) vêm de uma pesquisa de mercado de outubro de 2026
e são **hipóteses de lançamento**. Para alterar um preço:

```bash
php artisan planos:preco faturacao 6500
```

O novo preço aplica-se às próximas cobranças; pagamentos já gerados mantêm o valor, e repetir o seeder
nunca repõe preços alterados. Os planos de exemplo antigos são desativados, não apagados.

Testes: `php artisan test --filter=ServicosAderidosTest`.

## Histórico da montagem inicial no GitHub Codespaces

> **Esta secção é histórica e não deve ser seguida como procedimento de instalação actual.**
> Regista a montagem inicial do repositório, quando apenas Core, Subscrições e Faturação
> estavam a ser integrados. O projecto actual já inclui Atelier, Estúdio de Música e Armazém,
> além de alterações posteriores em Composer, migrations, configuração e segurança. Repetir
> estes passos num checkout actual pode duplicar trabalho ou deixar módulos de fora. Para
> preparar um ambiente novo, usa o guia de [preparação e validação para produção](docs/deploy-producao.md)
> como checklist de configuração e adapta-o ao ambiente; não existe ainda um instalador
> automatizado nem um procedimento de staging validado de ponta a ponta.

O texto abaixo preserva o registo dos passos históricos e dos problemas encontrados durante
a primeira montagem. Não representa uma receita actual nem prova que um ambiente novo foi
instalado com sucesso a partir do estado presente da branch.

1. **Criar o Codespace** a partir do repositório.

2. **Instalar o Laravel 13 de raiz**, numa pasta temporária e depois mover
   para a raiz do repositório (o Composer recusa instalar em pastas não
   vazias, mesmo só com `.git` lá dentro):
```bash
   composer create-project laravel/laravel tmp-laravel "13.*"
   shopt -s dotglob && mv tmp-laravel/* . && rmdir tmp-laravel
```

3. **Instalar as dependências dos módulos**:
```bash
   composer require nwidart/laravel-modules spatie/laravel-permission spatie/laravel-activitylog laravel/sanctum
```

4. **Copiar `Modules/Core`, `Modules/Subscricoes` e `Modules/Faturacao`** para a pasta `Modules/` do projeto.

5. **Registar os módulos no autoload da raiz** — o `composer.json` de cada
   módulo não chega sozinho; o `composer.json` da RAIZ do projeto precisa
   de apontar para lá também (`app/` e `database/seeders/` de cada um):
```json
   "autoload": {
       "psr-4": {
           "App\\": "app/",
           "Database\\Factories\\": "database/factories/",
           "Database\\Seeders\\": "database/seeders/",
           "Modules\\Core\\": "Modules/Core/app/",
           "Modules\\Subscricoes\\": "Modules/Subscricoes/app/",
           "Modules\\Faturacao\\": "Modules/Faturacao/app/",
           "Modules\\Core\\Database\\Seeders\\": "Modules/Core/database/seeders/",
           "Modules\\Subscricoes\\Database\\Seeders\\": "Modules/Subscricoes/database/seeders/",
           "Modules\\Faturacao\\Database\\Seeders\\": "Modules/Faturacao/database/seeders/"
       }
   },
```
```bash
   composer dump-autoload
   php artisan module:enable Core Faturacao Subscricoes
```

6. **Apontar a autenticação para o `User` do Core** — em `config/auth.php`,
   `providers.users.model` para `\Modules\Core\Models\User::class`, e
   apagar `app/Models/User.php` (o Core substitui-o por completo).

7. **Publicar e configurar o spatie/laravel-permission e o
   spatie/laravel-activitylog**:
```bash
   php artisan vendor:publish --provider="Spatie\Permission\PermissionServiceProvider"
   php artisan vendor:publish --provider="Spatie\Activitylog\ActivitylogServiceProvider"
```
   Em `config/permission.php`: `'teams' => true` e
   `'team_foreign_key' => 'empresa_id'`.

8. **Variáveis de ambiente** — ver a secção seguinte.

9. **Gerar a chave RSA da Faturação**:
```bash
   mkdir -p storage/app/faturacao
   openssl genrsa -out storage/app/faturacao/chave-privada.pem 2048
   openssl rsa -in storage/app/faturacao/chave-privada.pem -pubout -out storage/app/faturacao/chave-publica.pem
   echo "storage/app/faturacao/" >> .gitignore
```

10. **Migrar e semear**:
```bash
    php artisan migrate
    php artisan db:seed --class="Modules\Core\Database\Seeders\CoreDatabaseSeeder"
    php artisan db:seed --class="Modules\Subscricoes\Database\Seeders\PlanosSeeder"
```

11. **Ligar o CSS do Core ao Vite** — em `vite.config.js`, acrescentar
    `'Modules/Core/resources/css/app.css'` à lista `input` do plugin
    `laravel(...)`. Depois:
```bash
    npm install
    npm run build
```

12. **Registar as tabelas e o worker de filas** (o Laravel 13 já costuma
    trazer as migrations de `jobs`/`failed_jobs`; confirma antes de
    recriar):
```bash
    ls database/migrations/ | grep -i -E "jobs|failed"
    php artisan migrate   # só se o passo acima não mostrar nada
```
    `QUEUE_CONNECTION=database` no `.env`.

13. **Acrescentar a testsuite dos módulos ao `phpunit.xml`** (por omissão
    só conhece `tests/Unit` e `tests/Feature`):
```xml
    <testsuite name="Modules">
        <directory>Modules/*/tests/Feature</directory>
        <directory>Modules/*/tests/Unit</directory>
    </testsuite>
```

### Particularidades do GitHub Codespaces (não são do Laravel em si)

Estas três só aparecem porque o Codespaces corre atrás de um proxy — não
acontecem num servidor normal:

- **`ASSET_URL`**: sem isto no `.env`, os `<link>`/`<script>` gerados pelo
  Vite apontam para `localhost`, que não existe fora do próprio
  Codespace. Define `ASSET_URL` para o domínio público
  (`https://<nome-do-codespace>-8000.app.github.dev`, visível em
  `echo "https://${CODESPACE_NAME}-8000.${GITHUB_CODESPACES_PORT_FORWARDING_DOMAIN}"`).
- **`trustProxies`**: sem confiar no proxy, os `redirect()->route(...)` também
  saltam para `localhost`. O `bootstrap/app.php` já trata disto: no Codespaces
  (`CODESPACES=true`) confia em tudo automaticamente; em qualquer outro ambiente
  tens de definir `TRUSTED_PROXIES` (IPs do teu proxy/load balancer, separados
  por vírgula) — nunca `*` em produção.

## Variáveis de ambiente

Além das do Laravel, o `.env.example` traz as da plataforma:

| Variável | Para quê |
|---|---|
| `APP_TIMEZONE` | Fuso horário (`Africa/Luanda`) |
| `QUEUE_CONNECTION`, `DB_QUEUE_RETRY_AFTER` | Fila em base de dados; o `retry_after` (960 s por omissão) tem de ser **maior** que o maior timeout de um job: `DispararCampanhaJob`, lembretes, campanhas e aniversários do Atelier (900 s), e `GerarSafTJob` (600 s) |
| `FATURACAO_CHAVE_PRIVADA_PATH`, `FATURACAO_CHAVE_VERSAO` | Chave RSA privada que assina as faturas (fora do repositório) e a sua versão |
| `FATURACAO_TAXA_IVA_GERAL`, `FATURACAO_TAXAS_IVA_PERMITIDAS` | Taxas de IVA aceites na emissão |
| `FATURACAO_SAFT_SOFTWARE_VALIDATION_NUMBER` | Número `SoftwareValidationNumber` atribuído pela AGT; em produção, SAF-T e API ficam bloqueados enquanto for `0` |
| `TRUSTED_PROXIES` | IPs do proxy/load balancer; vazio = não confiar em ninguém |
| `SUBSCRICOES_GATEWAY`, `PROXYPAY_BASE_URL`, `PROXYPAY_API_KEY`, `PROXYPAY_ENTITY_ID` | Gateway ProxyPay; a API key também valida a assinatura HMAC do webhook |

## Correr a aplicação

```bash
php artisan serve --host=0.0.0.0    # terminal 1
php artisan queue:work --verbose    # terminal 2 — processa Jobs em fila
```

(`npm run dev` não é necessário para correr a aplicação — só para
desenvolvimento ativo de CSS/JS, e nem sempre funciona bem através do
proxy do Codespaces; `npm run build` gera os ficheiros finais que o
`php artisan serve` já serve sozinho.)

## Testes

```bash
php artisan test --filter=IsolamentoTenantTest    # Core
php artisan test --filter=FluxoPagamentoTest       # Subscrições
php artisan test --filter=CadeiaFiscalTest         # Faturação
php artisan test --filter=ServicosAderidosTest     # Serviços aderidos (Core)
```

## Próximos passos

- **Staging HTTPS e CSP** — provisionar um ambiente representativo, exercitar os fluxos de todos os módulos, recolher e classificar relatórios CSP e só depois decidir a promoção gradual para `enforce`. A PR #281 já está integrada; staging continua pendente.
- **Faturação/SAF-T** — concluir a estrutura `Payments`, confirmar as regras de FA/RC/AR/RG e alocações fiscais com documentação/homologação AGT. Não remover bloqueios fiscais por conveniência.
- **Armazém** — decidir e concluir divergências, valorização, selecção de armazém em compras/vendas e devoluções (issue #100).
- **Matriz de permissões** — a fase CORE-05/CORE-13 já avançou com catálogo e capacidades dos módulos; falta reconciliar delegação individual e critérios remanescentes da issue #67.
- **Operação** — provisionar infraestrutura, domínio/TLS, backups restauráveis, workers/scheduler, monitorização e integrações reais conforme `docs/deploy-producao.md`.
- **Integrações externas** — validar ProxyPay, e-mail, WhatsApp/SMS e serviços de áudio nos ambientes de homologação aplicáveis.

## Processos em segundo plano (obrigatórios em produção)

> **Ativação segura do CORE-07:** antes de iniciar workers ou scheduler num ambiente com dados reais, segue o [guia operacional do CORE-07](docs/operacao-core-07.md). Classifica primeiro os jobs e notificações pendentes e confirma backups, cache partilhada e storage privado persistente.

Sem estes dois processos a faturação da plataforma **não funciona**:

| Processo | Para quê | Comando |
|---|---|---|
| **Worker de filas** | Confirmar pagamentos (webhook), exportar SAF-T, enviar e-mails em fila | `php artisan queue:work --tries=3 --max-time=3600` |
| **Agendador** | Tarefas de subscrições, lembretes e campanhas do Atelier, aniversários e sincronização fiscal AGT | cron: `* * * * * cd /caminho && php artisan schedule:run >> /dev/null 2>&1` |

Em desenvolvimento: `php artisan queue:work` e `php artisan schedule:work` em terminais separados.
Em produção, mantém o worker vivo com Supervisor ou systemd e reinicia-o em cada deploy (`php artisan queue:restart`).

Em instalações com mais de uma instância/worker, configura `CACHE_STORE=database` ou `redis` sobre um serviço partilhado por todos os workers: os locks de jobs e de reconciliação não podem depender de cache local (`file`) ou em memória (`array`).

A expiração do acesso é avaliada em tempo real (`Empresa::subscricaoAtiva()`), por isso um
atraso do agendador não dá acesso gratuito; o job apenas atualiza estados e gera renovações.

### Webhook ProxyPay

URL a configurar no painel da ProxyPay: `https://SEU-DOMINIO/api/webhooks/proxypay`.
A aplicação valida o cabeçalho `X-Signature` como HMAC-SHA-256 dos bytes originais do corpo HTTP,
usando `PROXYPAY_API_KEY` como segredo. Não adicionar token à query string. A fila processa a
notificação de forma idempotente; eventos autenticados ficam guardados para reconciliação se o
despacho do job falhar.

<!-- integridade-fiscal -->
## Integridade fiscal da emissão

- **Requisitos:** PHP 8.4 ou superior (o `composer.lock` fixa Symfony 8).
- **Caminho único de emissão:** Faturas (`FaturaService`), Notas de Crédito/Débito (`NotaCreditoDebitoService`) e Recibos (`ReciboService`) numeram sem lacunas, encadeiam o hash e assinam dentro de uma transação. Atelier e EstudioMusica usam o `ReciboService`; não há emissores duplicados.
- **Hash do documento anterior:** lido por `NumeracaoService::hashDoDocumentoAnterior()` com *locking read*. Em MySQL (REPEATABLE READ) um `SELECT` normal usaria o snapshot da transação e podia ignorar uma emissão concorrente, gravando `hash_anterior` vazio. Se o documento anterior não existir, a emissão aborta.
- **Subscrição:** emitir faturas e recibos exige subscrição ativa (`GuardaEmissao`, aplicada nos serviços). As notas de crédito/débito não são bloqueadas, para permitir corrigir faturas em período de tolerância.
- **Recibos:** o total recebido contra uma fatura nunca excede o valor da fatura.
- **Auditoria:** `php artisan faturacao:verificar-cadeia [--empresa=ID] [--chave-publica=caminho]` valida numeração, ligação de hashes e assinatura RSA. Termina com erro se encontrar problemas. Documentos assinados com uma versão antiga da chave precisam da chave pública dessa versão.
- **CI:** o workflow corre os testes em SQLite e em MySQL 8.4 (triggers e locks só se exercitam em MySQL).

<!-- servicos-papeis -->
## Serviços, papéis e provisionamento

- **Provisionamento por empresa:** cada módulo regista no `TenantProvisionerRegistry` o que precisa de existir por empresa (papéis, permissões). A chave é o valor do serviço (`estudio`). O registry só corre para serviços ativos e os provisionadores são idempotentes.
- **Quando corre:** no registo da empresa, ao ativar serviços em `/servicos` (tudo-ou-nada, na mesma transação) e sob demanda com `php artisan core:provisionar-servicos [--empresa=ID]` (repara empresas existentes).
- **Papéis do Estúdio:** `Recepcao` e `Engenheiro` são criados por empresa (com `empresa_id`, por causa do *teams* do Spatie). O Administrador atribui-os em *Equipa do Estúdio* (`/estudiomusica/equipa`). O `EstudioMusicaPermissoesSeeder` é só um atalho para o mesmo código.
- **Ordem dos middlewares:** `IdentificarTenant` corre antes do route model binding (`prependToPriorityList` em `bootstrap/app.php`), por isso models com `BelongsToTenant` podem usar binding implícito. Há um teste de regressão em `Modules/Core/tests`.
- **Rotas:** sem closures, para `php artisan route:cache` funcionar em produção.
