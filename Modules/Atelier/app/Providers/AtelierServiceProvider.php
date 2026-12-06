<?php

namespace Modules\Atelier\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Services\CatalogoCapacidades;
use Modules\Atelier\Console\EliminarDadosClienteCommand;
use Modules\Atelier\Console\ExportarDadosClienteCommand;
use Modules\Atelier\Console\LimparFotosLegadasCommand;
use Modules\Atelier\Console\ReativarNotificacoesClienteCommand;
use Modules\Atelier\Console\ReconciliarCampanhasCommand;
use Modules\Atelier\Events\PedidoMudouEstado;
use Modules\Atelier\Jobs\EnviarCampanhasAgendadasJob;
use Modules\Atelier\Jobs\LembretesProvaJob;
use Modules\Atelier\Jobs\VerificarAniversariosJob;
use Modules\Atelier\Listeners\EnviarNotificacaoMudancaEstado;
use Modules\Atelier\Listeners\SincronizarEstadoCampanhaOutbox;
use Modules\Atelier\Listeners\SincronizarLembreteProvaOutbox;
use Modules\Atelier\Notifications\Outbox\AtelierMailOutboxChannel;
use Modules\Atelier\Notifications\Outbox\AtelierSmsOutboxChannel;
use Modules\Atelier\Notifications\Outbox\AtelierWhatsAppOutboxChannel;
use Modules\Atelier\Support\PapeisAtelier;
use Modules\Core\Events\NotificationStateChanged;
use Modules\Core\Notifications\NotificationChannelRegistry;
use Modules\Core\Services\MenuRegistry;
use Modules\Core\Services\TenantProvisionerRegistry;
use Modules\Core\Support\Acesso;

class AtelierServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/config.php', 'atelier');
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'atelier');
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        $this->registarCatalogoCapacidades();

        $this->app->register(RouteServiceProvider::class);

        $this->publishes([
            __DIR__.'/../../config/config.php' => config_path('atelier.php'),
        ], 'atelier-config');

        $this->registarProvisionador();
        $this->registarMenu();
        $this->registarCanaisOutbox();
        $this->registarListeners();
        $this->registarComandos();
        $this->agendarTarefas();
    }

    /**
     * Regista os canais de notificação do Atelier no pipeline persistente do Core.
     * O registo é preguiçoso: o canal só é construído quando a Outbox o usa,
     * para que um erro de configuração não impeça a aplicação de arrancar.
     * Os fluxos transacionais e de marketing usam chaves de idempotência e os
     * estados assíncronos da Outbox.
     */
    protected function registarProvisionador(): void
    {
        $this->app->make(TenantProvisionerRegistry::class)->register(
            'atelier',
            fn (int $empresaId) => PapeisAtelier::provisionar($empresaId),
        );
    }

    protected function registarCanaisOutbox(): void
    {
        $registry = $this->app->make(NotificationChannelRegistry::class);
        $registry->registerLazy('atelier.mail', fn () => $this->app->make(AtelierMailOutboxChannel::class));
        $registry->registerLazy('atelier.whatsapp', fn () => $this->app->make(AtelierWhatsAppOutboxChannel::class));
        $registry->registerLazy('atelier.sms', fn () => $this->app->make(AtelierSmsOutboxChannel::class));
    }

    protected function registarMenu(): void
    {
        $menu = $this->app->make(MenuRegistry::class);

        $menu->adicionar('atelier.pedidos.index', 'Pedidos (Atelier)', 60, visivel: fn (): bool => Acesso::podeAlguma(auth()->user(), ['atelier.pedidos.ver', 'atelier.pedidos.gerir']));
        $menu->adicionar('atelier.equipa.index', 'Equipa do Atelier', 65, visivel: fn (): bool => Acesso::pode(auth()->user(), 'atelier.equipa.gerir'));
        $menu->adicionar('atelier.perfil.editar', 'Perfil Público', 70, visivel: fn (): bool => Acesso::pode(auth()->user(), 'atelier.perfil.gerir'));
        $menu->adicionar('atelier.orcamentos.index', 'Pedidos de Orçamento', 74, visivel: fn (): bool => Acesso::pode(auth()->user(), 'atelier.orcamentos.gerir'));
        $menu->adicionar('atelier.campanhas.index', 'Campanhas', 78, visivel: fn (): bool => Acesso::pode(auth()->user(), 'atelier.campanhas.gerir'));
    }

    protected function registarListeners(): void
    {
        Event::listen(PedidoMudouEstado::class, EnviarNotificacaoMudancaEstado::class);
        Event::listen(NotificationStateChanged::class, SincronizarEstadoCampanhaOutbox::class);
        Event::listen(NotificationStateChanged::class, SincronizarLembreteProvaOutbox::class);
    }

    /** Direitos do titular dos dados (acesso e eliminação) — ver os comandos. */
    protected function registarComandos(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                ExportarDadosClienteCommand::class,
                EliminarDadosClienteCommand::class,
                LimparFotosLegadasCommand::class,
                ReconciliarCampanhasCommand::class,
                ReativarNotificacoesClienteCommand::class,
            ]);
        }
    }

    /**
     * Mesmo padrão de SubscricoesServiceProvider::agendarVerificacaoDiaria()
     * — registado dentro de $this->app->booted() porque o Schedule só fica
     * disponível depois de a aplicação arrancar por completo, e requer
     * `php artisan schedule:run` no cron do servidor.
     */
    protected function agendarTarefas(): void
    {
        $this->app->booted(function () {
            $schedule = $this->app->make(Schedule::class);

            $schedule->job(new LembretesProvaJob)
                ->hourly()
                ->name('atelier:lembretes-prova')
                ->withoutOverlapping();

            $schedule->job(new VerificarAniversariosJob)
                ->dailyAt('08:00')
                ->name('atelier:verificar-aniversarios')
                ->withoutOverlapping();

            $schedule->job(new EnviarCampanhasAgendadasJob)
                ->hourly()
                ->name('atelier:enviar-campanhas-agendadas')
                ->withoutOverlapping();

            // Rede de segurança: um evento da Outbox perdido deixaria uma
            // campanha em 'em_processamento' para sempre (o botão recusa-a).
            $schedule->command('atelier:campanhas-reconciliar')
                ->everyTenMinutes()
                ->name('atelier:campanhas-reconciliar')
                ->withoutOverlapping();
        });
    }

    /** O Atelier declara as capacidades do seu domínio sem expor regras internas ao Core. */
    protected function registarCatalogoCapacidades(): void
    {
        $descricoes = [
            'atelier.pedidos.ver' => 'Consultar pedidos do Atelier',
            'atelier.pedidos.gerir' => 'Criar e gerir pedidos do Atelier',
            'atelier.pedidos.estado' => 'Atualizar o estado de produção dos pedidos',
            'atelier.pedidos.fotos.ver' => 'Consultar fotografias dos pedidos',
            'atelier.pedidos.fotos.gerir' => 'Gerir fotografias dos pedidos',
            'atelier.pedidos.financeiro' => 'Consultar e gerir informação financeira dos pedidos',
            'atelier.provas.gerir' => 'Gerir provas e respetivas marcações',
            'atelier.medidas.ver' => 'Consultar medidas dos clientes',
            'atelier.medidas.gerir' => 'Registar e atualizar medidas dos clientes',
            'atelier.crm.gerir' => 'Gerir clientes e relações comerciais',
            'atelier.equipa.gerir' => 'Gerir a equipa operacional do Atelier',
            'atelier.perfil.gerir' => 'Gerir o perfil público do Atelier',
            'atelier.portfolio.gerir' => 'Gerir o portefólio do Atelier',
            'atelier.campanhas.gerir' => 'Gerir campanhas de comunicação do Atelier',
            'atelier.orcamentos.gerir' => 'Gerir pedidos e propostas de orçamento',
        ];
        $delegaveis = [
            'atelier.pedidos.ver', 'atelier.pedidos.gerir', 'atelier.pedidos.estado',
            'atelier.pedidos.fotos.ver', 'atelier.pedidos.fotos.gerir',
            'atelier.provas.gerir', 'atelier.medidas.ver', 'atelier.medidas.gerir',
            'atelier.crm.gerir', 'atelier.equipa.gerir', 'atelier.perfil.gerir',
            'atelier.portfolio.gerir', 'atelier.campanhas.gerir', 'atelier.orcamentos.gerir',
        ];

        $capacidades = [];
        foreach ($descricoes as $id => $descricao) {
            $capacidades[$id] = [
                'descricao' => $descricao,
                'delegavel' => in_array($id, $delegaveis, true),
                'reservada' => $id === 'atelier.pedidos.financeiro',
            ];
        }

        $this->app->make(CatalogoCapacidades::class)->registar('atelier', $capacidades);
    }
}
