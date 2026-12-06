<?php

namespace Modules\EstudioMusica\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Modules\Core\Events\NotificationStateChanged;
use Modules\Core\Notifications\NotificationChannelRegistry;
use Modules\Core\Services\CatalogoCapacidades;
use Modules\Core\Services\TenantProvisionerRegistry;
use Modules\EstudioMusica\Console\Commands\EnviarCampanhaGenericaCommand;
use Modules\EstudioMusica\Console\Commands\ExportarDadosArtistaCommand;
use Modules\EstudioMusica\Console\Commands\LimparDadosArtistaCommand;
use Modules\EstudioMusica\Console\Commands\ReconciliarCampanhasMarketingCommand;
use Modules\EstudioMusica\Http\Middleware\VerificarTokenPortalCliente;
use Modules\EstudioMusica\Jobs\EnviarCampanhaAniversarioJob;
use Modules\EstudioMusica\Jobs\EnviarFollowUpPosLancamentoJob;
use Modules\EstudioMusica\Jobs\EnviarLembretesSessaoJob;
use Modules\EstudioMusica\Jobs\PurgarSolicitacoesAntigasJob;
use Modules\EstudioMusica\Listeners\SincronizarEstadoCampanhaMarketingOutbox;
use Modules\EstudioMusica\Notifications\Channels\Contracts\CanalSmsInterface;
use Modules\EstudioMusica\Notifications\Channels\Contracts\CanalWhatsAppInterface;
use Modules\EstudioMusica\Notifications\Channels\LogChannel;
use Modules\EstudioMusica\Notifications\Channels\TwilioSmsChannel;
use Modules\EstudioMusica\Notifications\Channels\WhatsAppCloudApiChannel;
use Modules\EstudioMusica\Notifications\Outbox\EstudioEmailOutboxChannel;
use Modules\EstudioMusica\Notifications\Outbox\EstudioSmsOutboxChannel;
use Modules\EstudioMusica\Notifications\Outbox\EstudioWhatsAppOutboxChannel;
use Modules\EstudioMusica\Support\PapeisEstudio;
use RuntimeException;

class EstudioMusicaServiceProvider extends ServiceProvider
{
    /**
     * Mesma ideia de Subscricoes\SubscricoesServiceProvider::$gateways:
     * trocar de canal é só mexer em config('estudiomusica.canal_whatsapp'
     * / 'canal_sms'), nunca no código que os consome (NotificacaoEstudioService).
     */
    protected array $canaisWhatsapp = [
        'log' => LogChannel::class,
        'whatsapp_cloud_api' => WhatsAppCloudApiChannel::class,
    ];

    protected array $canaisSms = [
        'log' => LogChannel::class,
        'twilio' => TwilioSmsChannel::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/config.php', 'estudiomusica');

        // Duas interfaces distintas (não a mesma duas vezes) de propósito:
        // o Laravel resolve bindings de construtor por TIPO, não por nome
        // de parâmetro — não há como pedir "dá-me o canal X" e "dá-me o
        // canal Y" ao container se ambos type-hintarem a mesma interface.
        // Ver Notifications\Channels\Contracts\CanalMensagemInterface.
        $this->app->bind(CanalWhatsAppInterface::class, fn ($app) => $app->make(
            $this->resolverCanal($this->canaisWhatsapp, config('estudiomusica.canal_whatsapp'), 'WhatsApp')
        ));

        $this->app->bind(CanalSmsInterface::class, fn ($app) => $app->make(
            $this->resolverCanal($this->canaisSms, config('estudiomusica.canal_sms'), 'SMS')
        ));
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'estudiomusica');
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        $this->registarCatalogoCapacidades();

        /** @var Router $router */
        $router = $this->app['router'];
        $router->aliasMiddleware('portal.cliente', VerificarTokenPortalCliente::class);

        $this->app->register(RouteServiceProvider::class);

        $this->registarLimitadores();
        $this->registarProvisionador();
        $this->registarCanaisOutbox();
        Event::listen(NotificationStateChanged::class, SincronizarEstadoCampanhaMarketingOutbox::class);

        $this->publishes([
            __DIR__.'/../../config/config.php' => config_path('estudiomusica.php'),
        ], 'estudiomusica-config');

        if ($this->app->runningInConsole()) {
            $this->commands([
                EnviarCampanhaGenericaCommand::class,
                ExportarDadosArtistaCommand::class,
                LimparDadosArtistaCommand::class,
                ReconciliarCampanhasMarketingCommand::class,
            ]);
        }

        $this->agendarTarefas();
    }

    /**
     * Chave 'estudio' = Servico::Estudio->value: o registry só corre este
     * provisionador para empresas com o serviço ativo.
     */
    protected function registarProvisionador(): void
    {
        $this->app->make(TenantProvisionerRegistry::class)->register(
            'estudio',
            fn (int $empresaId) => PapeisEstudio::provisionar($empresaId),
        );
    }

    /**
     * Regista adaptadores do Estúdio no pipeline persistente do Core.
     * Mantém os bindings existentes (incluindo a seleção de fornecedor por
     * configuração) e a política de transferência internacional.
     *
     * Registo preguiçoso: construir o canal aqui resolveria o fornecedor
     * configurado, e um erro em ESTUDIOMUSICA_CANAL_WHATSAPP/SMS deitaria
     * abaixo a aplicação inteira no arranque.
     */
    protected function registarCanaisOutbox(): void
    {
        $registry = $this->app->make(NotificationChannelRegistry::class);
        $registry->registerLazy('estudio.whatsapp', fn () => $this->app->make(EstudioWhatsAppOutboxChannel::class));
        $registry->registerLazy('estudio.sms', fn () => $this->app->make(EstudioSmsOutboxChannel::class));
        $registry->registerLazy('estudio.telefone', fn () => $this->app->make(EstudioTelefoneOutboxChannel::class));
        $registry->registerLazy('estudio.email', fn () => $this->app->make(EstudioEmailOutboxChannel::class));
    }

    /**
     * Limite do portal POR TOKEN (e um teto por IP). Só por IP, várias
     * pessoas atrás do mesmo IP (redes móveis com CGNAT) partilhavam o
     * limite e o player — que faz vários pedidos Range por faixa — era
     * bloqueado com falsos positivos.
     */
    protected function registarLimitadores(): void
    {
        RateLimiter::for('estudiomusica-portal', fn (Request $request) => [
            Limit::perMinute(300)->by('token:'.hash('sha256', (string) $request->route('token'))),
            Limit::perMinute(600)->by('ip:'.$request->ip()),
        ]);
    }

    /**
     * Regista os 4 Jobs agendados do módulo (secções D e F). Usa
     * callAfterResolving() — a forma segura para pacotes/módulos — em vez
     * de $this->app->make(Schedule::class) diretamente: assim os jobs são
     * sempre acrescentados à instância de Schedule que o Laravel de facto
     * usa em `schedule:run`, seja qual for a ordem em que o kernel a
     * constrói, e nada é feito em pedidos web normais (onde o Schedule
     * nem chega a ser resolvido).
     *
     * O scheduler só corre se o servidor tiver o cron do Laravel ativo
     * (`* * * * * php artisan schedule:run`) e um worker de queue a
     * processar os jobs — ver o README do módulo.
     */
    protected function agendarTarefas(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(new EnviarLembretesSessaoJob)
                ->hourly()
                ->name('estudiomusica:lembretes-sessao')
                ->onOneServer()
                ->withoutOverlapping();

            $schedule->job(new EnviarCampanhaAniversarioJob)
                ->dailyAt('08:00')
                ->name('estudiomusica:campanha-aniversario')
                ->onOneServer()
                ->withoutOverlapping();

            $schedule->job(new EnviarFollowUpPosLancamentoJob)
                ->dailyAt('09:00')
                ->name('estudiomusica:follow-up-lancamento')
                ->onOneServer()
                ->withoutOverlapping();

            // Retenção de dados: apaga pedidos de orçamento antigos (Lei n.º 22/11).
            $schedule->job(new PurgarSolicitacoesAntigasJob)
                ->weeklyOn(0, '03:00')
                ->name('estudiomusica:purgar-solicitacoes')
                ->onOneServer()
                ->withoutOverlapping();

            // Recupera alterações de estado da Outbox cujo evento não tenha sido processado.
            $schedule->command('estudiomusica:campanhas-reconciliar')
                ->everyTenMinutes()
                ->name('estudiomusica:campanhas-reconciliar')
                ->onOneServer()
                ->withoutOverlapping();
        });
    }

    /**
     * @param  array<string, class-string>  $mapa
     */
    protected function resolverCanal(array $mapa, ?string $identificador, string $tipo): string
    {
        $classe = $mapa[$identificador] ?? null;

        if (! $classe) {
            throw new RuntimeException("Canal de {$tipo} \"{$identificador}\" não está registado em EstudioMusicaServiceProvider.");
        }

        return $classe;
    }

    /** O Estúdio mantém a propriedade das suas capacidades e respetivos metadados. */
    protected function registarCatalogoCapacidades(): void
    {
        $descricoes = [
            'estudiomusica.gerir-salas' => 'Gerir salas e recursos do estúdio',
            'estudiomusica.gerir-projetos' => 'Gerir projetos musicais',
            'estudiomusica.atualizar-estado-projeto' => 'Atualizar o estado dos projetos',
            'estudiomusica.emitir-cobranca' => 'Emitir cobranças de sessões e serviços',
            'estudiomusica.gerir-sessoes' => 'Gerir sessões e respetiva agenda',
            'estudiomusica.checkin-checkout' => 'Registar entrada e saída de sessões',
            'estudiomusica.upload-audio' => 'Carregar ficheiros de áudio dos projetos',
            'estudiomusica.gerir-marketing' => 'Gerir ações de marketing do estúdio',
            PapeisEstudio::EQUIPA_GERIR => 'Gerir os utilizadores da equipa do estúdio',
            PapeisEstudio::TERMOS_PUBLICAR => 'Publicar e atualizar os termos do estúdio',
        ];

        $delegaveis = [
            'estudiomusica.gerir-salas',
            'estudiomusica.gerir-projetos',
            'estudiomusica.atualizar-estado-projeto',
            'estudiomusica.emitir-cobranca',
            'estudiomusica.gerir-sessoes',
            'estudiomusica.checkin-checkout',
            PapeisEstudio::EQUIPA_GERIR,
            PapeisEstudio::TERMOS_PUBLICAR,
            'estudiomusica.gerir-marketing',
        ];

        $capacidades = [];
        foreach ($descricoes as $id => $descricao) {
            $capacidades[$id] = [
                'descricao' => $descricao,
                'delegavel' => in_array($id, $delegaveis, true),
                'reservada' => false,
            ];
        }

        $this->app->make(CatalogoCapacidades::class)->registar('estudiomusica', $capacidades);
    }
}
