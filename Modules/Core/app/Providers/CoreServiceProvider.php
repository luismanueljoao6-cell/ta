<?php

namespace Modules\Core\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Modules\Core\Console\Commands\AutorizacaoMatrizCommand;
use Modules\Core\Console\Commands\EliminarEmpresaCommand;
use Modules\Core\Console\Commands\ListUnknownNotifications;
use Modules\Core\Console\Commands\ModulosCommand;
use Modules\Core\Console\Commands\ProducaoVerificarCommand;
use Modules\Core\Console\Commands\RecifrarSegredosCommand;
use Modules\Core\Console\Commands\RecoverNotificationOutbox;
use Modules\Core\Console\Commands\ResolveUnknownNotification;
use Modules\Core\Console\Commands\RestaurarEmpresaCommand;
use Modules\Core\Console\Commands\SincronizarPermissoesCommand;
use Modules\Core\Console\Commands\VerificarPermissoesCommand;
use Modules\Core\Console\ProvisionarServicosCommand;
use Modules\Core\Contracts\AuditLoggerInterface;
use Modules\Core\Contracts\AuthorizationInterface;
use Modules\Core\Contracts\CatalogoCapacidadesInterface;
use Modules\Core\Contracts\FeatureAccessInterface;
use Modules\Core\Contracts\LimitesDaEmpresa;
use Modules\Core\Contracts\ModuleRegistryInterface;
use Modules\Core\Contracts\ModuleValidatorInterface;
use Modules\Core\Contracts\NotificationDispatcherInterface;
use Modules\Core\Contracts\SecretStorageInterface;
use Modules\Core\Contracts\TenantContextInterface;
use Modules\Core\Contracts\TenantProvisionerInterface;
use Modules\Core\Http\Middleware\ExigirAcesso;
use Modules\Core\Http\Middleware\ExigirPapel;
use Modules\Core\Http\Middleware\ExigirPermissaoApi;
use Modules\Core\Http\Middleware\ExigirServico;
use Modules\Core\Http\Middleware\ExigirServicoDaEmpresa;
use Modules\Core\Http\Middleware\IdentificarTenant;
use Modules\Core\Http\Middleware\NegarPapeis;
use Modules\Core\Http\Middleware\VerificarSubscricaoAtiva;
use Modules\Core\Models\Convite;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Notifications\NotificationChannelRegistry;
use Modules\Core\Notifications\NotificationDispatcher;
use Modules\Core\Policies\ConvitePolicy;
use Modules\Core\Policies\EmpresaPolicy;
use Modules\Core\Policies\UserPolicy;
use Modules\Core\Repositories\Contracts\EmpresaRepositoryInterface;
use Modules\Core\Repositories\EmpresaRepository;
use Modules\Core\Services\AuditLogger;
use Modules\Core\Services\AuditPropertySanitizer;
use Modules\Core\Services\Authorization;
use Modules\Core\Services\CatalogoCapacidades;
use Modules\Core\Services\FeatureAccess;
use Modules\Core\Services\MenuRegistry;
use Modules\Core\Services\ModuleRegistry;
use Modules\Core\Services\ModuleValidator;
use Modules\Core\Services\ResolverAutorizacao;
use Modules\Core\Services\SecretStorage;
use Modules\Core\Services\SemLimites;
use Modules\Core\Services\TenantContext;
use Modules\Core\Services\TenantManager;
use Modules\Core\Services\TenantProvisionerRegistry;
use Modules\Core\Support\Acesso;
use Modules\Core\Support\PapeisCore;
use Spatie\Permission\PermissionRegistrar;

class CoreServiceProvider extends ServiceProvider
{
    protected string $nome = 'Core';

    protected string $nomeMinusculas = 'core';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/config.php', 'core');

        // Scoped: partilhado dentro do pedido/job atual, mas limpo entre
        // ciclos de vida em servidores persistentes (Octane/queue workers).
        // Singleton poderia conservar o tenant do pedido anterior.
        $this->app->scoped(TenantManager::class);

        // Idem para o MenuRegistry — cada módulo instalado regista aqui os
        // seus próprios itens (ver boot() de cada ServiceProvider); tem de
        // ser a MESMA instância em toda a aplicação, daí o singleton.
        $this->app->singleton(MenuRegistry::class);
        $this->app->singleton(CatalogoCapacidades::class);
        $this->app->singleton(CatalogoCapacidadesInterface::class, fn ($app) => $app->make(CatalogoCapacidades::class));
        $this->app->singleton(TenantProvisionerRegistry::class);
        $this->app->singleton(NotificationChannelRegistry::class);
        $this->app->singleton(AuditPropertySanitizer::class);

        // Por omissão, sem limites. bindIf: se o módulo Subscrições já
        // registou a sua implementação (por ordem de carregamento), esta
        // linha não a substitui.
        $this->app->bindIf(LimitesDaEmpresa::class, SemLimites::class);

        $this->app->bind(EmpresaRepositoryInterface::class, EmpresaRepository::class);

        // Contratos públicos (CORE-01): os módulos injetam estas interfaces.
        $this->app->bind(AuditLoggerInterface::class, AuditLogger::class);
        $this->app->bind(AuthorizationInterface::class, Authorization::class);
        $this->app->singleton(ModuleRegistryInterface::class, ModuleRegistry::class);
        $this->app->bind(ModuleValidatorInterface::class, ModuleValidator::class);
        $this->app->bind(TenantContextInterface::class, TenantContext::class);
        $this->app->bind(FeatureAccessInterface::class, FeatureAccess::class);
        // Não singleton: o serviço depende do tenant do pedido/job atual.
        $this->app->bind(SecretStorageInterface::class, SecretStorage::class);
        // Não singleton: o dispatcher guarda o TenantManager (scoped) e não pode
        // reter o tenant de um pedido/job anterior em workers persistentes.
        $this->app->bind(NotificationDispatcherInterface::class, NotificationDispatcher::class);
        // Mesma instância do registo singleton acima.
        $this->app->singleton(
            TenantProvisionerInterface::class,
            fn ($app) => $app->make(TenantProvisionerRegistry::class),
        );
    }

    public function boot(): void
    {
        // Regista o catálogo Core sem alterar a autorização efetiva das rotas.
        app(CatalogoCapacidades::class)->registar('core', [
            PapeisCore::EMPRESA_GERIR => ['descricao' => 'Gerir os dados e definições da empresa', 'delegavel' => false, 'reservada' => true],
            PapeisCore::SERVICOS_GERIR => ['descricao' => 'Gerir os serviços contratados pela empresa', 'delegavel' => false, 'reservada' => true],
            PapeisCore::UTILIZADORES_VER => ['descricao' => 'Consultar utilizadores da empresa', 'delegavel' => true, 'reservada' => false],
            PapeisCore::UTILIZADORES_CONVIDAR => ['descricao' => 'Convidar utilizadores para a empresa', 'delegavel' => false, 'reservada' => false],
            PapeisCore::UTILIZADORES_GERIR => ['descricao' => 'Gerir contas e estado dos utilizadores', 'delegavel' => false, 'reservada' => false],
            PapeisCore::UTILIZADORES_2FA_REPOR => ['descricao' => 'Repor a autenticação de dois fatores de um utilizador', 'delegavel' => false, 'reservada' => true],
            PapeisCore::UTILIZADORES_PERMISSOES_DELEGAR => ['descricao' => 'Delegar capacidades operacionais autorizadas', 'delegavel' => false, 'reservada' => false],
        ]);

        // Substitui o callback automático do Spatie: o Core decide permissões
        // catalogadas e deixa abilities não catalogadas seguir Policies/Gates.
        Gate::before(fn ($utilizador, $ability): ?bool => app(ResolverAutorizacao::class)->decidir($utilizador, (string) $ability));

        Gate::policy(Empresa::class, EmpresaPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Convite::class, ConvitePolicy::class);

        Gate::define('core.plataforma.empresas.gerir', fn ($utilizador): bool => $utilizador instanceof User && $utilizador->ehSuperAdminDaPlataforma());

        $this->registerViews();
        $this->registerMigrations();
        $this->commands([
            RecifrarSegredosCommand::class,
            ProducaoVerificarCommand::class,
            RecoverNotificationOutbox::class,
            ResolveUnknownNotification::class,
            ListUnknownNotifications::class,
            EliminarEmpresaCommand::class,
            RestaurarEmpresaCommand::class,
            ModulosCommand::class,
            AutorizacaoMatrizCommand::class,
            SincronizarPermissoesCommand::class,
            VerificarPermissoesCommand::class,
            ProvisionarServicosCommand::class,
        ]);
        $this->registerMiddlewareAliases();
        $this->registerMenuItems();
        $this->limparTenantEntreJobs();
        $this->agendarRecuperacaoDaOutbox();
        $this->agendarManutencao();
        $this->definirPoliticaDePalavraPasse();
        $this->proibirComandosDestrutivos();

        $this->app->register(RouteServiceProvider::class);
        $this->app->register(ApiServiceProvider::class);

        $this->publishes([
            __DIR__.'/../../config/config.php' => config_path('core.php'),
        ], 'core-config');
    }

    /**
     * Sem isto, linhas perdidas da Outbox (job nunca despachado, worker morto
     * a meio de um envio) ficariam presas para sempre: o recuperador só existia
     * como comando manual. --min-age evita reagendar jobs que a fila acabou de
     * receber e ainda não teve tempo de executar. Requer o cron do Laravel
     * (`php artisan schedule:run`), como as restantes tarefas agendadas.
     */
    protected function agendarRecuperacaoDaOutbox(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('notifications:recover', ['--min-age=60'])
                ->everyMinute()
                ->name('core:notifications-recover')
                ->withoutOverlapping(10)
                ->onOneServer();
        });
    }

    /**
     * Manutenção diária, na hora de Luanda, com locks partilhados entre instâncias.
     * A limpeza do histórico de auditoria fica deliberadamente fora do scheduler:
     * a retenção é uma decisão legal/fiscal.
     */
    protected function agendarManutencao(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('sanctum:prune-expired', ['--hours=48'])
                ->dailyAt('03:30')
                ->name('core:sanctum-prune-expired')
                ->withoutOverlapping(60)
                ->onOneServer();

            $schedule->command('auth:clear-resets')
                ->dailyAt('03:35')
                ->name('core:auth-clear-resets')
                ->withoutOverlapping(60)
                ->onOneServer();

            $horas = (int) config('core.manutencao.jobs_falhados_horas', 720);

            if ($horas > 0) {
                $schedule->command('queue:prune-failed', ['--hours='.$horas])
                    ->dailyAt('03:40')
                    ->name('core:queue-prune-failed')
                    ->withoutOverlapping(60)
                    ->onOneServer();
            }
        });
    }

    /**
     * Política única para palavras-passe novas: comprimento mínimo configurável,
     * sem impor regras artificiais de composição. A verificação de fugas públicas
     * só é feita em produção, usando o mecanismo k-anonymity do Laravel.
     */
    protected function definirPoliticaDePalavraPasse(): void
    {
        Password::defaults(function (): Password {
            $regra = Password::min(max(8, (int) config('core.password_min', 12)));

            return $this->app->isProduction() ? $regra->uncompromised() : $regra;
        });
    }

    /**
     * Bloqueia os comandos destrutivos suportados pelo Laravel e, explicitamente,
     * migrate:rollback, que não faz parte do conjunto coberto pelo método DB.
     */
    protected function proibirComandosDestrutivos(): void
    {
        $proibir = $this->app->isProduction()
            && (bool) config('core.seguranca.proibir_comandos_destrutivos', true);

        DB::prohibitDestructiveCommands($proibir);
        RollbackCommand::prohibit($proibir);
    }

    protected function registerViews(): void
    {
        $this->loadViewsFrom(__DIR__.'/../../resources/views', $this->nomeMinusculas);
    }

    protected function registerMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }

    protected function registerMiddlewareAliases(): void
    {
        /** @var Router $router */
        $router = $this->app['router'];

        $router->aliasMiddleware('tenant', IdentificarTenant::class);
        $router->aliasMiddleware('subscricao.ativa', VerificarSubscricaoAtiva::class);
        $router->aliasMiddleware('papel', ExigirPapel::class);
        $router->aliasMiddleware('acesso', ExigirAcesso::class);
        $router->aliasMiddleware('papel.nao', NegarPapeis::class);
        $router->aliasMiddleware('servico', ExigirServico::class);
        $router->aliasMiddleware('servico.empresa', ExigirServicoDaEmpresa::class);
        $router->aliasMiddleware('api.permissao', ExigirPermissaoApi::class);
    }

    protected function registerMenuItems(): void
    {
        $menu = $this->app->make(MenuRegistry::class);

        $menu->adicionar('core.painel', 'Painel', 10);

        $menu->adicionar(
            'core.servicos.index',
            'Serviços',
            85,
            null,
            fn () => Acesso::pode(auth()->user(), PapeisCore::SERVICOS_GERIR),
        );

        $menu->adicionar(
            'core.utilizadores.index',
            'Utilizadores',
            60,
            null,
            fn () => Acesso::pode(auth()->user(), PapeisCore::UTILIZADORES_VER),
        );

        $menu->adicionar(
            'core.empresa.editar',
            'Empresa',
            90,
            fn () => [auth()->user()?->empresa_id],
            fn () => auth()->user()?->empresa_id !== null,
        );
    }

    /**
     * Num `queue:work` o processo é reutilizado: sem isto, o tenant definido
     * por um job vazaria para o seguinte. Ignora o driver 'sync' (corre dentro
     * do próprio pedido, onde o tenant tem de se manter).
     */
    protected function limparTenantEntreJobs(): void
    {
        Event::listen([JobProcessing::class, JobProcessed::class, JobFailed::class], function ($evento): void {
            if ($evento->connectionName === 'sync') {
                return;
            }

            $this->app->make(TenantManager::class)->clear();

            // O team resolver do Spatie é estado separado do TenantManager.
            // Um worker persistente não pode herdar a empresa definida por
            // um job anterior, mesmo que esse job tenha terminado com erro.
            if (class_exists(PermissionRegistrar::class)) {
                $this->app->make(PermissionRegistrar::class)->setPermissionsTeamId(null);
            }
        });
    }
}
