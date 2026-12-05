<?php

namespace Modules\EstudioMusica\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Modules\Core\Notifications\NotificationDispatcher;
use Modules\Core\Services\TenantManager;
use Modules\EstudioMusica\Models\CampanhaEnviada;
use Modules\EstudioMusica\Models\CampanhaEnviadaCanal;
use Modules\EstudioMusica\Models\CupomDesconto;
use Modules\EstudioMusica\Models\ProjetoMusical;
use Modules\EstudioMusica\Notifications\Channels\Contracts\CanalSmsInterface;
use Modules\EstudioMusica\Notifications\Channels\Contracts\CanalWhatsAppInterface;
use Modules\EstudioMusica\Support\Aniversario;
use Modules\EstudioMusica\Support\EmpresasDoEstudio;
use Modules\EstudioMusica\Support\NumeroTelefone;
use Modules\EstudioMusica\Support\TransferenciaInternacional;
use Modules\Faturacao\Models\Cliente;

/**
 * "Marketing Automático & CRM para Músicos" (secção F). As duas
 * automações com um gatilho claro e verificável (aniversário do artista;
 * 30 dias após um projeto concluído) correm sozinhas via Jobs agendados —
 * ver Jobs\EnviarCampanhaAniversarioJob e Jobs\EnviarFollowUpPosLancamentoJob.
 *
 * "Campanhas para Datas Comemorativas" fica de fora desse agendamento
 * automático de propósito: o requisito dá só exemplos de ocasiões (Dia da
 * Música, Fim de Ano...), não datas nem regras concretas para o sistema
 * decidir sozinho quando disparar — inventar esse calendário seria
 * ultrapassar o que foi pedido. enviarCampanhaGenerica() dá à Receção/
 * Administrador um envio em massa, disparado manualmente quando quiserem
 * lançar uma dessas campanhas, com a mesma proteção de idempotência.
 *
 * CampanhaEnviada reserva a chave idempotente no momento do dispatch.
 * A aceitação de cada destino é registada separadamente em
 * CampanhaEnviadaCanal, através dos estados da Outbox do Core.
 */
class CampanhaMarketingService
{
    public function __construct(protected NotificacaoEstudioService $notificacao) {}

    /**
     * Corre para TODAS as empresas — ver Jobs\EnviarCampanhaAniversarioJob
     * para o porquê do bypass via TenantManager.
     */
    public function enviarAniversarios(TenantManager $tenantManager): int
    {
        $enfileirados = 0;
        $hoje = now();

        $tenantManager->semTenant(function () use ($hoje, &$enfileirados): void {
            Cliente::query()
                ->whereIn('empresa_id', EmpresasDoEstudio::ativas())
                ->whereNotNull('data_nascimento')
                ->where('aceita_marketing', true)
                ->chunkById(100, function ($clientes) use ($hoje, &$enfileirados): void {
                    foreach ($clientes as $cliente) {
                        if (! Aniversario::hoje($cliente->data_nascimento, $hoje)) {
                            continue;
                        }

                        if ($this->jaEnviadaEsteAno($cliente, 'aniversario', (string) $hoje->year)) {
                            continue;
                        }

                        if (! $this->notificacao->podeEnviar($cliente)) {
                            continue;
                        }

                        $cupom = $this->cupomAniversarioDoAno($cliente) ?? $this->gerarCupomAniversario($cliente);
                        $nome = $cliente->nome_artistico ?: $cliente->nome;

                        if (! $this->registarEEnfileirar($cliente, 'aniversario', (string) $hoje->year,
                            'Parabéns!',
                            "Parabéns pelo teu dia, {$nome}! Ganhaste {$this->percentagemLegivel($cupom->percentual_desconto)}% de desconto em horas de estúdio, válido até {$cupom->valido_ate->format('d/m/Y')} — aplicado automaticamente na tua próxima sessão (cupão {$cupom->codigo}).".$this->rodapeSaida($cliente)
                        )) {
                            continue;
                        }

                        $enfileirados++;
                    }
                });
        });

        return $enfileirados;
    }

    /**
     * Corre para TODAS as empresas. `referencia` = id do projeto, para
     * cada projeto só disparar este follow-up uma única vez, sempre.
     */
    public function enviarFollowUpsPosLancamento(TenantManager $tenantManager): int
    {
        $enfileirados = 0;
        // Janela de recuperação: se o agendador falhar no dia exato, o follow-up
        // sai no dia seguinte (a idempotência vem de CampanhaEnviada).
        $dataAlvo = now()->subDays(30)->toDateString();
        $dataLimite = now()->subDays(60)->toDateString();

        $tenantManager->semTenant(function () use ($dataAlvo, $dataLimite, &$enfileirados): void {
            ProjetoMusical::query()
                ->whereIn('empresa_id', EmpresasDoEstudio::ativas())
                ->where('estado', 'concluido')
                ->whereDate('concluido_em', '<=', $dataAlvo)
                ->whereDate('concluido_em', '>=', $dataLimite)
                ->with('cliente')
                ->chunkById(100, function ($projetos) use (&$enfileirados): void {
                    foreach ($projetos as $projeto) {
                        if ($projeto->cliente === null || $projeto->cliente->trashed()) {
                            continue;
                        }

                        // Mensagem promocional: só com consentimento (Lei n.º 22/11 / 23/11).
                        if (! $projeto->cliente->aceita_marketing) {
                            continue;
                        }

                        if ($this->jaEnviadaEsteAno($projeto->cliente, 'follow_up_lancamento', (string) $projeto->id)
                            || ! $this->notificacao->podeEnviar($projeto->cliente)) {
                            continue;
                        }

                        if (! $this->registarEEnfileirar($projeto->cliente, 'follow_up_lancamento', (string) $projeto->id,
                            'Como foi o lançamento?',
                            "Como foi o lançamento de \"{$projeto->nome}\"? Que tal gravar o próximo?".$this->rodapeSaida($projeto->cliente)
                        )) {
                            continue;
                        }

                        $enfileirados++;
                    }
                });
        });

        return $enfileirados;
    }

    /**
     * Envio manual, disparado por um utilizador autenticado — corre
     * dentro do tenant já identificado pelo middleware, sem bypass.
     */
    public function enviarCampanhaGenerica(string $identificadorCampanha, string $assunto, string $mensagem): int
    {
        $enfileirados = 0;

        // O ano faz parte da referência: a mesma campanha (ex.: "natal") volta
        // a poder ser enviada no ano seguinte, mas nunca duas vezes no mesmo ano.
        $referencia = $identificadorCampanha.'-'.now()->year;

        // Só clientes que consentiram mensagens promocionais (Lei n.º 22/11 / 23/11).
        Cliente::query()
            ->where('aceita_marketing', true)
            ->chunkById(100, function ($clientes) use ($referencia, $assunto, $mensagem, &$enfileirados): void {
                foreach ($clientes as $cliente) {
                    if ($this->jaEnviadaEsteAno($cliente, 'data_comemorativa', $referencia)
                        || ! $this->registarEEnfileirar($cliente, 'data_comemorativa', $referencia, $assunto, $mensagem.$this->rodapeSaida($cliente))) {
                        continue;
                    }

                    $enfileirados++;
                }
            });

        return $enfileirados;
    }

    /**
     * Ligação assinada (sem login) para o cliente deixar de receber
     * mensagens promocionais — direito de oposição ao marketing direto.
     * Ver LandingController::cancelarMarketing().
     */
    /** "15.00" → "15"; "12.50" → "12.5". */
    protected function percentagemLegivel(string|float $percentual): string
    {
        return rtrim(rtrim(number_format((float) $percentual, 2, '.', ''), '0'), '.');
    }

    protected function rodapeSaida(Cliente $cliente): string
    {
        $url = URL::signedRoute('estudiomusica.landing.marketing-sair', [
            'empresa' => $cliente->empresa_id,
            'cliente' => $cliente->id,
        ]);

        return "\n\nPara deixares de receber mensagens promocionais: {$url}";
    }

    protected function cupomAniversarioDoAno(Cliente $cliente): ?CupomDesconto
    {
        return CupomDesconto::query()
            ->where('cliente_id', $cliente->id)
            ->where('motivo', 'aniversario')
            ->whereYear('created_at', now()->year)
            ->first();
    }

    protected function gerarCupomAniversario(Cliente $cliente): CupomDesconto
    {
        return CupomDesconto::create([
            'empresa_id' => $cliente->empresa_id,
            'cliente_id' => $cliente->id,
            'codigo' => 'ANIV-'.strtoupper(Str::random(6)),
            'percentual_desconto' => config('estudiomusica.percentual_desconto_aniversario'),
            'motivo' => 'aniversario',
            'valido_ate' => now()->addDays((int) config('estudiomusica.validade_cupom_aniversario_dias')),
        ]);
    }

    /**
     * `referencia` já identifica o ciclo (ano do aniversário, id do projeto,
     * campanha-ano), por isso basta procurar por ela.
     */
    protected function jaEnviadaEsteAno(Cliente $cliente, string $tipo, string $referencia): bool
    {
        return CampanhaEnviada::query()
            ->where('empresa_id', $cliente->empresa_id)
            ->where('cliente_id', $cliente->id)
            ->where('tipo', $tipo)
            ->where('referencia', $referencia)
            ->exists();
    }

    /**
     * Cria o marcador idempotente e uma entrega independente por canal.
     * "enviada_em" mantém compatibilidade histórica e representa o início do
     * processamento; a aceitação real fica em campanhas_enviadas_canais.
     */
    protected function registarEEnfileirar(Cliente $cliente, string $tipo, string $referencia, string $assunto, string $mensagem): bool
    {
        $email = filter_var(trim((string) $cliente->email), FILTER_VALIDATE_EMAIL) ? trim((string) $cliente->email) : null;
        $telefone = NumeroTelefone::internacional($cliente->telefone);
        if ($telefone !== null
            && ! TransferenciaInternacional::permitida(app(CanalWhatsAppInterface::class))
            && ! TransferenciaInternacional::permitida(app(CanalSmsInterface::class))) {
            $telefone = null;
        }

        if ($email === null && $telefone === null) {
            return false;
        }

        return DB::transaction(function () use ($cliente, $tipo, $referencia, $assunto, $mensagem, $email, $telefone): bool {
            $campanha = CampanhaEnviada::query()->firstOrCreate(
                [
                    'empresa_id' => $cliente->empresa_id,
                    'cliente_id' => $cliente->id,
                    'tipo' => $tipo,
                    'referencia' => $referencia,
                ],
                [
                    'enviada_em' => now(),
                    'estado' => 'pendente',
                ],
            );

            if (! $campanha->wasRecentlyCreated && $campanha->canais()->exists()) {
                return false;
            }

            $dispatcher = app(NotificationDispatcher::class);
            $destinos = array_filter([
                'estudio.email' => $email,
                'estudio.telefone' => $telefone,
            ]);

            foreach ($destinos as $canal => $destinatario) {
                $registo = CampanhaEnviadaCanal::query()->firstOrCreate(
                    ['campanha_enviada_id' => $campanha->id, 'canal' => $canal],
                    ['estado' => CampanhaEnviadaCanal::ESTADO_PENDENTE],
                );

                if ($registo->notification_outbox_id !== null) {
                    continue;
                }

                $payload = [
                    'subject' => $assunto,
                    'message' => $mensagem,
                    'finalidade' => 'marketing',
                    'cliente_id' => (int) $cliente->id,
                ];

                if ($canal === 'estudio.telefone') {
                    unset($payload['subject']);
                }

                $outbox = $dispatcher->dispatch(
                    channel: $canal,
                    recipient: $destinatario,
                    payload: $payload,
                    idempotencyKey: 'estudio-marketing-'.$campanha->id.'-'.($canal === 'estudio.email' ? 'email' : 'telefone'),
                    empresaId: (int) $cliente->empresa_id,
                );

                $registo->update(['notification_outbox_id' => $outbox->id]);
            }

            return true;
        }, 3);
    }
}
