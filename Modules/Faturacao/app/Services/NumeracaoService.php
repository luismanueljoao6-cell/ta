<?php

namespace Modules\Faturacao\Services;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Services\TenantManager;
use Modules\Faturacao\Exceptions\AgtException;
use Modules\Faturacao\Exceptions\CadeiaFiscalInterrompidaException;
use Modules\Faturacao\Models\Serie;

/**
 * A lei exige numeração SEM LACUNAS por série/tipo/ano — dois pedidos de
 * emissão em simultâneo nunca podem "saltar" um número nem repeti-lo. A
 * garantia vem de `lockForUpdate()` dentro de uma transação: a segunda
 * transação fica bloqueada na leitura da linha da Serie até a primeira
 * terminar (commit ou rollback), nunca lê um valor desatualizado.
 *
 * IMPORTANTE: todos os métodos aqui recebem $empresaId explicitamente e
 * filtram por ele em cada query — por isso operam sempre dentro de
 * TenantManager::semTenant(). Depender também do tenant "ambiente"
 * (definido pelo middleware IdentificarTenant) seria redundante e frágil:
 * este serviço é chamado a partir de testes, jobs e, no futuro, possíveis
 * comandos artisan, nenhum dos quais passa necessariamente pelo
 * middleware — e a TenantScope do Core é fail-closed (bloqueia tudo sem
 * tenant definido), o que faria estas queries falharem em silêncio.
 */
class NumeracaoService
{
    public function __construct(protected TenantManager $tenantManager) {}

    /**
     * @return array{serie: Serie, numero_sequencial: int, numero_documento: string}
     */
    public function proximoNumero(int $empresaId, string $tipoDocumento, string $prefixo = 'A', ?string $estabelecimento = null): array
    {
        return $this->tenantManager->semTenant(function () use ($empresaId, $tipoDocumento, $prefixo, $estabelecimento) {
            return DB::transaction(function () use ($empresaId, $tipoDocumento, $prefixo, $estabelecimento) {
                $serie = config('faturacao.agt.ativo')
                    ? $this->serieAgtParaEmissao($empresaId, $tipoDocumento, $estabelecimento)
                    : $this->obterOuCriarSerie($empresaId, $tipoDocumento, $prefixo, comLock: true, estabelecimento: $estabelecimento);

                $novoNumero = $serie->ultimo_numero + 1;

                if ($serie->agt_codigo !== null
                    && $serie->ultimo_numero_autorizado !== null
                    && $novoNumero > $serie->ultimo_numero_autorizado) {
                    throw AgtException::serieEsgotada($serie->agt_codigo, (int) $serie->ultimo_numero_autorizado);
                }

                $serie->update(['ultimo_numero' => $novoNumero]);

                return [
                    'serie' => $serie,
                    'numero_sequencial' => $novoNumero,
                    'numero_documento' => $serie->agt_codigo !== null
                        ? "{$tipoDocumento} {$serie->agt_codigo}/{$novoNumero}"
                        : "{$tipoDocumento} {$prefixo}{$serie->ano}/{$novoNumero}",
                ];
            });
        });
    }

    /**
     * Encontra (ou cria, com segurança sob concorrência) a série do ano
     * corrente para este tipo de documento — usado tanto por
     * proximoNumero() como por quem só precisa de saber qual É a série
     * atual sem consumir um número (ex.: FaturaService ao criar um
     * rascunho). $comLock só interessa dentro de uma transação que vai a
     * seguir incrementar ultimo_numero; para leitura isolada, false chega.
     */
    public function obterOuCriarSerie(int $empresaId, string $tipoDocumento, string $prefixo = 'A', bool $comLock = false, ?string $estabelecimento = null): Serie
    {
        return $this->tenantManager->semTenant(function () use ($empresaId, $tipoDocumento, $prefixo, $comLock, $estabelecimento) {
            $ano = now()->year;

            // Com a comunicação à AGT ativa, só se numera em séries autorizadas por ela.
            if (config('faturacao.agt.ativo')) {
                return $this->serieAgtAtual($empresaId, $tipoDocumento, $ano, $comLock, $estabelecimento);
            }

            $query = Serie::query()
                ->where('empresa_id', $empresaId)
                ->where('tipo_documento', $tipoDocumento)
                ->where('ano', $ano)
                ->where('prefixo', $prefixo);

            $serie = $comLock ? $query->lockForUpdate()->first() : $query->first();

            return $serie ?? $this->criarSerieComSeguranca($empresaId, $tipoDocumento, $ano, $prefixo);
        });
    }

    /**
     * Selecciona a única série AGT reconciliada e elegível para emissão.
     * Se houver zero ou várias candidatas, falha sem escolher uma série ao acaso.
     */
    protected function serieAgtParaEmissao(int $empresaId, string $tipoDocumento, ?string $estabelecimento): Serie
    {
        $ano = now()->year;
        $estabelecimento ??= (string) config('faturacao.agt.estabelecimento_padrao');

        $candidatas = Serie::query()
            ->where('empresa_id', $empresaId)
            ->where('tipo_documento', $tipoDocumento)
            ->where('ano', $ano)
            ->where('estabelecimento', $estabelecimento)
            ->whereNotNull('agt_codigo')
            ->where('contingencia', 'N')
            ->whereIn('estado_agt', ['A', 'U'])
            ->where('metodo_faturacao_agt', 'FESF')
            ->whereNotNull('agt_sincronizada_em')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($candidatas->count() !== 1) {
            throw AgtException::configuracaoInvalida(
                "é necessária exactamente uma série AGT reconciliada e elegível para {$tipoDocumento}/{$ano}/{$estabelecimento}; encontradas {$candidatas->count()}. Actualiza a listagem AGT ou resolve a ambiguidade antes de emitir.",
            );
        }

        return $candidatas->first();
    }

    /**
     * A associação de uma série a um rascunho não consome numeração e pode
     * ocorrer antes da reconciliação. A emissão, porém, exige confirmação
     * oficial recente o suficiente para existir no registo local, estado
     * aberto/em utilização e método de facturação via software (FESF).
     */
    protected function validarSerieAgtParaEmissao(Serie $serie): void
    {
        if (! in_array($serie->estado_agt, ['A', 'U'], true)
            || $serie->metodo_faturacao_agt !== 'FESF'
            || $serie->agt_sincronizada_em === null) {
            throw AgtException::configuracaoInvalida(
                "a série AGT {$serie->agt_codigo} ainda não foi reconciliada ou não está autorizada para emissão via software (estado A/U e método FESF). Executa a reconciliação listarSeries antes de emitir.",
            );
        }
    }

    /**
     * Série autorizada pela AGT para o ano corrente (regime normal). Já corre
     * dentro do semTenant() de quem chamou.
     */
    protected function serieAgtAtual(int $empresaId, string $tipoDocumento, int $ano, bool $comLock, ?string $estabelecimento = null): Serie
    {
        // O estabelecimento é parte da autorização da série na AGT.
        $estabelecimento ??= (string) config('faturacao.agt.estabelecimento_padrao');

        $query = Serie::query()
            ->where('empresa_id', $empresaId)
            ->where('tipo_documento', $tipoDocumento)
            ->where('ano', $ano)
            ->where('estabelecimento', $estabelecimento)
            ->whereNotNull('agt_codigo')
            ->where('contingencia', 'N')
            ->orderByDesc('id');

        $serie = $comLock ? $query->lockForUpdate()->first() : $query->first();

        return $serie ?? throw AgtException::serieIndisponivel($tipoDocumento, $ano);
    }

    /**
     * Duas transações podem chegar aqui em simultâneo para a primeira
     * emissão do ano de uma série — a unique constraint na tabela garante
     * que só uma consegue criar; a outra apanha a exceção e relê com lock.
     * Já corre dentro do semTenant() de quem chamou (obterOuCriarSerie).
     */
    protected function criarSerieComSeguranca(int $empresaId, string $tipoDocumento, int $ano, string $prefixo): Serie
    {
        try {
            return Serie::create([
                'empresa_id' => $empresaId,
                'tipo_documento' => $tipoDocumento,
                'ano' => $ano,
                'prefixo' => $prefixo,
                'ultimo_numero' => 0,
            ]);
        } catch (UniqueConstraintViolationException) {
            return Serie::query()
                ->where('empresa_id', $empresaId)
                ->where('tipo_documento', $tipoDocumento)
                ->where('ano', $ano)
                ->where('prefixo', $prefixo)
                ->lockForUpdate()
                ->firstOrFail();
        }
    }

    /**
     * Hash do documento anterior da série, lido com LOCKING READ.
     *
     * Em MySQL (REPEATABLE READ) um SELECT normal usa o snapshot criado no
     * primeiro SELECT da transação — que acontece ANTES de esperarmos pelo
     * lock da série. Se a emissão anterior fez commit entretanto, o snapshot
     * não a vê e o hash sairia NULL (os triggers tornam isso irreversível).
     * O lockForUpdate() lê sempre a versão mais recente. Chamar DENTRO da
     * transação de emissão, depois de proximoNumero().
     *
     * @param  class-string  $modelo
     *
     * @throws CadeiaFiscalInterrompidaException
     */
    public function hashDoDocumentoAnterior(string $modelo, int $serieId, int $numeroSequencial): ?string
    {
        if ($numeroSequencial <= 1) {
            return null;
        }

        $hash = $this->tenantManager->semTenant(fn () => $modelo::query()
            ->where('serie_id', $serieId)
            ->where('numero_sequencial', $numeroSequencial - 1)
            ->lockForUpdate()
            ->value('hash'));

        if ($hash === null || $hash === '') {
            throw CadeiaFiscalInterrompidaException::documentoAnteriorEmFalta($modelo, $serieId, $numeroSequencial - 1);
        }

        return $hash;
    }
}
