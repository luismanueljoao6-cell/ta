<?php

namespace Modules\Faturacao\Support;

use DomainException;
use Modules\Core\Contracts\LimitesDaEmpresa;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Modules\Faturacao\Exceptions\EmissaoNaoPermitidaException;
use Modules\Faturacao\Models\AgtSubmissao;
use Modules\Faturacao\Models\Fatura;

/**
 * Regra de negócio única: só se emitem faturas e recibos com subscrição
 * ativa. Vive aqui (e não nos controllers) para nenhum chamador a contornar.
 */
final class GuardaEmissao
{
    public static function garantir(int $empresaId): void
    {
        self::garantirTenant($empresaId);

        $empresa = Empresa::query()->find($empresaId);

        if (! $empresa) {
            throw new DomainException('Empresa inexistente.');
        }

        if (! $empresa->podeEmitirFaturas()) {
            throw EmissaoNaoPermitidaException::subscricaoInativa();
        }

        self::garantirComunicacaoAgtEmDia($empresaId);
    }

    /**
     * Art. 17.º n.º 5 do Regime Jurídico das Facturas (DP 71/25): falha de comunicação
     * superior a 60 dias bloqueia a emissão de novos documentos.
     *
     * Conta documentos ainda pendentes há mais de N dias e falhas de transporte
     * explicitamente classificadas como REDE, usando updated_at (última tentativa).
     * Erros locais, respostas de validação da AGT e divergências de payload que
     * aguardam intervenção humana não provam falha de comunicação e não entram no prazo.
     */
    public static function garantirComunicacaoAgtEmDia(int $empresaId): void
    {
        if (! config('faturacao.agt.ativo')) {
            return;
        }

        $dias = (int) config('faturacao.agt.bloqueio_dias_sem_comunicacao', 60);

        if ($dias <= 0) {
            return;
        }

        $limite = now()->subDays($dias);

        $pendenteAntigo = AgtSubmissao::query()
            ->where('empresa_id', $empresaId)
            ->where('estado', AgtSubmissao::PENDENTE)
            ->where('updated_at', '<', $limite)
            ->exists();

        // A coluna erros é um array JSON. A leitura pelo cast evita diferenças
        // de sintaxe de índices JSON entre MySQL e SQLite e considera todos os erros.
        // lazyById limita a memória a blocos e permite parar assim que encontra REDE.
        $falhaRedeAntiga = AgtSubmissao::query()
            ->where('empresa_id', $empresaId)
            ->where('estado', AgtSubmissao::ERRO)
            ->where('updated_at', '<', $limite)
            ->select(['id', 'erros'])
            ->lazyById(500, 'id')
            ->contains(static function (AgtSubmissao $submissao): bool {
                foreach ((array) $submissao->erros as $erro) {
                    if (is_array($erro) && ($erro['codigo'] ?? null) === 'REDE') {
                        return true;
                    }
                }

                return false;
            });

        if ($pendenteAntigo || $falhaRedeAntiga) {
            throw EmissaoNaoPermitidaException::comunicacaoAgtEmFalta($dias);
        }
    }

    /** Impede que um serviço opere sobre outra empresa quando existe tenant HTTP ativo. */
    public static function garantirTenant(int $empresaId): void
    {
        app(TenantManager::class)->garantirEmpresa($empresaId);
    }

    /**
     * Limite comercial 'max_faturas_mes' do plano (null = sem limite).
     *
     * Chamar DENTRO da transação de emissão: o lock da linha da empresa
     * serializa emissões simultâneas, por isso duas faturas não consomem a
     * mesma última vaga do mês. Reemitir uma fatura já emitida não passa por
     * aqui (FaturaService::emitir devolve-a antes).
     */
    public static function garantirLimiteMensalFaturas(int $empresaId): void
    {
        $empresa = Empresa::query()->lockForUpdate()->find($empresaId);

        if (! $empresa) {
            throw new DomainException('Empresa inexistente.');
        }

        $limite = app(LimitesDaEmpresa::class)->limite($empresa, 'max_faturas_mes');

        if ($limite === null) {
            return;
        }

        $emitidas = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $empresaId)
            ->where('estado', 'emitida')
            ->whereBetween('data_hora_sistema', [now()->startOfMonth(), now()->endOfMonth()])
            ->count();

        if ($emitidas >= $limite) {
            throw EmissaoNaoPermitidaException::limiteMensalAtingido($limite);
        }
    }
}
