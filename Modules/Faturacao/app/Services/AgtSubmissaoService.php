<?php

namespace Modules\Faturacao\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Exceptions\AgtException;
use Modules\Faturacao\Models\AgtSubmissao;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Support\Jws;

/**
 * Envia à AGT (registarFactura) os documentos emitidos e acompanha a
 * validação diferida (obterEstado). O envio é por empresa e em lotes de, no
 * máximo, `agt.lote_maximo` documentos.
 */
class AgtSubmissaoService
{
    public function __construct(
        protected AgtClient $cliente,
        protected AgtAssinaturaService $assinaturas,
        protected AgtDocumentoBuilder $builder,
    ) {}

    /** @return array{enviados: int, rejeitados: int, erros: int} */
    public function enviarPendentes(?int $empresaId = null): array
    {
        $total = ['enviados' => 0, 'rejeitados' => 0, 'erros' => 0];

        $empresas = AgtSubmissao::query()
            ->where('estado', AgtSubmissao::PENDENTE)
            ->when($empresaId, fn ($q) => $q->where('empresa_id', $empresaId))
            ->distinct()
            ->pluck('empresa_id');

        foreach ($empresas as $id) {
            $this->garantirCacheComLocksPartilhados();
            $duracaoLock = max(120, (int) config('faturacao.agt.timeout', 20) + 30);
            $parcial = Cache::lock("agt-enviar-{$id}", $duracaoLock)->get(fn () => $this->enviarEmpresa((int) $id));

            foreach (is_array($parcial) ? $parcial : [] as $chave => $valor) {
                $total[$chave] += $valor;
            }
        }

        return $total;
    }

    /** @return array{validos: int, invalidos: int, erros: int, pendentes: int} */
    public function consultarEstados(?int $empresaId = null): array
    {
        $total = ['validos' => 0, 'invalidos' => 0, 'erros' => 0, 'pendentes' => 0];
        $intervalo = (int) config('faturacao.agt.consulta_intervalo', 60);

        $this->marcarSemResposta($empresaId);

        $pedidos = AgtSubmissao::query()
            ->whereIn('estado', [AgtSubmissao::ENVIADO, AgtSubmissao::AGUARDA_INTERVENCAO])
            ->whereNotNull('request_id')
            ->when($empresaId, fn ($q) => $q->where('empresa_id', $empresaId))
            ->where(fn ($q) => $q->whereNull('ultima_consulta_em')->orWhere('ultima_consulta_em', '<=', now()->subSeconds($intervalo)))
            ->orderBy('id')
            ->get()
            ->groupBy(fn (AgtSubmissao $s) => $s->empresa_id.'|'.$s->request_id);

        foreach ($pedidos as $grupo) {
            // Uma falha de rede num pedido não pode impedir a consulta dos restantes.
            try {
                $parcial = $this->consultarPedido($grupo->all());
            } catch (AgtException $e) {
                if ($e->getCode() !== AgtException::TRANSPORTE) {
                    throw $e;
                }

                $parcial = $this->aguardar($grupo->all(), ['validos' => 0, 'invalidos' => 0, 'erros' => 0, 'pendentes' => 0]);
            }

            foreach ($parcial as $chave => $valor) {
                $total[$chave] += $valor;
            }
        }

        return $total;
    }

    /**
     * Documentos "enviados" sem estado final há demasiado tempo não ficam
     * eternamente a aguardar: passam a exigir intervenção.
     */
    public function marcarSemResposta(?int $empresaId = null): int
    {
        $horas = (int) config('faturacao.agt.sem_resposta_horas', 24);

        // A condição do estado e do prazo faz parte da própria escrita.
        // Assim, uma resposta final concorrente da AGT nunca é substituída
        // por uma leitura antiga feita antes da transacção.
        return DB::transaction(function () use ($empresaId, $horas): int {
            return AgtSubmissao::query()
                ->where('estado', AgtSubmissao::ENVIADO)
                ->where('enviado_em', '<=', now()->subHours($horas))
                ->when($empresaId, fn ($q) => $q->where('empresa_id', $empresaId))
                ->update([
                    'estado' => AgtSubmissao::AGUARDA_INTERVENCAO,
                    'erros' => json_encode([[
                        'codigo' => 'SEM_RESPOSTA',
                        'descricao' => "A AGT não devolveu um estado final em {$horas} horas.",
                    ]], JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
        });
    }

    /**
     * Submissões sem requestID que só voltam a andar com uma decisão humana
     * (ver reenviar()): erro técnico ou PAYLOAD_DIVERGENTE.
     *
     * @return Collection<int, AgtSubmissao>
     */
    public function aguardamIntervencao(?int $empresaId = null): Collection
    {
        return AgtSubmissao::query()
            ->whereIn('estado', [AgtSubmissao::ERRO, AgtSubmissao::AGUARDA_INTERVENCAO])
            ->whereNull('request_id')
            ->when($empresaId, fn ($q) => $q->where('empresa_id', $empresaId))
            ->orderBy('id')
            ->get()
            ->filter(fn (AgtSubmissao $s) => $this->reenviavel($s))
            ->values();
    }

    /**
     * Reenvio controlado, só para submissões sem requestID: erro técnico ou
     * PAYLOAD_DIVERGENTE (o corpo reconstruído já não coincide com o pedido
     * original do UUID, que ficou parado a aguardar intervenção). Um documento
     * inválido ou rejeitado pela AGT nunca é reenviado — exige um documento de
     * correção. Ponto de entrada operacional: `php artisan faturacao:agt-reenviar`.
     */
    public function reenviar(AgtSubmissao $submissao, bool $confirmouAusenciaNaAgt = false): AgtSubmissao
    {
        return DB::transaction(function () use ($submissao, $confirmouAusenciaNaAgt) {
            // Re-leitura com lock: dois reenvios simultâneos não repõem a mesma submissão duas vezes.
            $atual = AgtSubmissao::query()->lockForUpdate()->findOrFail($submissao->id);

            if (! $this->reenviavel($atual)) {
                throw new \DomainException('Só se pode reenviar uma submissão em erro técnico ou parada por PAYLOAD_DIVERGENTE, sempre sem requestID. Se a AGT já devolveu um requestID, consulta o estado original; nunca cries uma segunda submissão para o mesmo documento.');
            }

            // O pedido original pode ter sido aceite pela AGT apesar de o corpo já não se reproduzir:
            // um UUID novo só avança com a confirmação explícita de que o documento não consta no portal.
            if (($atual->erros[0]['codigo'] ?? null) === 'PAYLOAD_DIVERGENTE' && ! $confirmouAusenciaNaAgt) {
                throw new \DomainException('O pedido original (UUID '.$atual->submission_uuid.') pode já ter sido aceite pela AGT. Confirma no portal da AGT que o documento não consta e repete com a confirmação explícita.');
            }

            Log::warning('Submissão AGT reenviada manualmente', [
                'submissao_id' => $atual->id,
                'documento_no' => $atual->documento_no,
                'estado_anterior' => $atual->estado,
                'confirmou_ausencia_na_agt' => $confirmouAusenciaNaAgt,
                'erros_anteriores' => $atual->erros,
            ]);

            $codigoErro = $atual->erros[0]['codigo'] ?? null;
            $dados = ['estado' => AgtSubmissao::PENDENTE, 'tentativas' => 0, 'erros' => null, 'request_id' => null];

            // Falha de transporte: a AGT pode ter aceite o pedido apesar do timeout.
            // Mantém UUID e timestamp para repetir exactamente a mesma submissão.
            // Erro local/estrutural ou PAYLOAD_DIVERGENTE: o corpo original já não
            // se reproduz, pelo que a nova tentativa usa um UUID novo.
            if ($codigoErro !== 'REDE') {
                $dados['submission_uuid'] = null;
                $dados['submission_timestamp'] = null;
                $dados['submission_payload_hash'] = null;
            }

            $atual->update($dados);

            return $atual->fresh();
        });
    }

    /** Sem requestID e parada por erro técnico ou por PAYLOAD_DIVERGENTE (o único "a aguardar intervenção" sem requestID). */
    protected function reenviavel(AgtSubmissao $submissao): bool
    {
        if ($submissao->request_id !== null) {
            return false;
        }

        return match ($submissao->estado) {
            AgtSubmissao::ERRO => ($submissao->erros[0]['codigo'] ?? null) === 'REDE',
            AgtSubmissao::AGUARDA_INTERVENCAO => ($submissao->erros[0]['codigo'] ?? null) === 'PAYLOAD_DIVERGENTE',
            default => false,
        };
    }

    /** @return array{enviados: int, rejeitados: int, erros: int} */
    protected function enviarEmpresa(int $empresaId): array
    {
        $res = ['enviados' => 0, 'rejeitados' => 0, 'erros' => 0];
        $empresa = Empresa::query()->find($empresaId);

        if (! $empresa) {
            return $res;
        }

        // Uma tentativa com timeout conserva o UUID e o timestamp. Recolhe
        // primeiro todo o lote desse UUID, sem misturar documentos novos.
        $comUuid = AgtSubmissao::query()
            ->where('empresa_id', $empresaId)
            ->where('estado', AgtSubmissao::PENDENTE)
            ->whereNotNull('submission_uuid')
            ->orderBy('id')
            ->first();

        $consultaLote = AgtSubmissao::query()
            ->where('empresa_id', $empresaId)
            ->where('estado', AgtSubmissao::PENDENTE);

        if ($comUuid) {
            $consultaLote->where('submission_uuid', $comUuid->submission_uuid);
        } else {
            $consultaLote->whereNull('submission_uuid');
        }

        $lote = $consultaLote
            ->orderBy('id')
            ->limit((int) config('faturacao.agt.lote_maximo', 30))
            ->get();

        $enviar = [];
        $documentos = [];

        foreach ($lote as $submissao) {
            try {
                $documentos[] = $this->builder->construir($this->carregarDocumento($submissao));
                $enviar[] = $submissao;
            } catch (AgtException $e) {
                // Documento que não consegue ser enviado (ex.: isento): não bloqueia o resto.
                $submissao->update(['estado' => AgtSubmissao::ERRO, 'erros' => [['codigo' => 'LOCAL', 'descricao' => $e->getMessage()]]]);
                $res['erros']++;
            }
        }

        if ($enviar === []) {
            return $res;
        }

        $uuid = (string) ($enviar[0]->submission_uuid ?: Str::uuid());
        $instanteSubmissao = $enviar[0]->submission_timestamp ?? now();

        DB::transaction(function () use ($enviar, $uuid, $instanteSubmissao): void {
            foreach ($enviar as $submissao) {
                if ($submissao->submission_uuid !== null && $submissao->submission_uuid !== $uuid) {
                    throw AgtException::configuracaoInvalida('o lote contém UUIDs de submissão diferentes; a operação foi interrompida para proteger a idempotência.');
                }

                $submissao->update([
                    'submission_uuid' => $uuid,
                    'submission_timestamp' => $instanteSubmissao,
                ]);
            }
        });

        $corpo = Jws::canonico([
            'schemaVersion' => '2.0',
            'submissionUUID' => $uuid,
            'taxRegistrationNumber' => (string) $empresa->nif,
            'submissionTimeStamp' => $instanteSubmissao->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'softwareInfo' => $this->assinaturas->softwareInfo(),
            'numberOfEntries' => count($documentos),
            'documents' => $documentos,
        ]);

        $hashPayload = hash('sha256', $corpo);
        $hashesExistentes = collect($enviar)
            ->pluck('submission_payload_hash')
            ->filter()
            ->unique()
            ->values();

        if ($hashesExistentes->isNotEmpty()
            && ($hashesExistentes->count() !== 1 || $hashesExistentes->first() !== $hashPayload)) {
            // O UUID já foi usado com outro corpo (por exemplo, código alterado
            // entre tentativas). Nunca reutilizar o UUID com conteúdo diferente.
            DB::transaction(function () use ($enviar, &$res): void {
                foreach ($enviar as $submissao) {
                    $submissao->update([
                        'estado' => AgtSubmissao::AGUARDA_INTERVENCAO,
                        'erros' => [['codigo' => 'PAYLOAD_DIVERGENTE', 'descricao' => 'O conteúdo reconstruído difere do pedido original associado ao UUID. Não foi reenviado para evitar duplicação fiscal.']],
                    ]);
                    $res['erros']++;
                }
            });

            Log::error('Submissões AGT paradas: o conteúdo reconstruído difere do pedido original do UUID. Decide com "php artisan faturacao:agt-reenviar".', [
                'empresa_id' => $empresaId,
                'submission_uuid' => $uuid,
                'documentos' => collect($enviar)->pluck('documento_no')->all(),
            ]);

            return $res;
        }

        DB::transaction(function () use ($enviar, $hashPayload): void {
            foreach ($enviar as $submissao) {
                $submissao->update(['submission_payload_hash' => $hashPayload]);
            }
        });

        try {
            $resposta = $this->cliente->enviar('registar_factura', $corpo);
        } catch (AgtException $e) {
            if ($e->getCode() !== AgtException::TRANSPORTE) {
                throw $e; // credenciais/configuração: não gasta tentativas
            }

            return $this->falhaTransitoria($enviar, $e->getMessage(), $res);
        }

        $http = $resposta['http'];
        $requestIdBruto = $resposta['corpo']['requestID'] ?? null;
        $requestId = is_string($requestIdBruto) ? trim($requestIdBruto) : '';
        $requestIdValido = is_string($requestIdBruto)
            && $requestId !== ''
            && $requestId === $requestIdBruto
            && strlen($requestId) <= 15;
        $erros = AgtClient::normalizarErros($resposta['corpo']['errorList'] ?? []);

        if ($http === 401 || $http === 403) {
            throw AgtException::configuracaoInvalida("a AGT recusou as credenciais (HTTP {$http}).");
        }

        // Aceite — ou pedido duplicado (E09), caso em que a AGT devolve o requestID original.
        if ($http === 200 && $requestIdValido) {
            // A AGT já aceitou o lote. Persistir o requestID e o estado de
            // todos os documentos numa única transacção evita deixar apenas
            // parte do lote marcado como enviado se uma gravação falhar.
            DB::transaction(function () use ($enviar, $uuid, $requestId, &$res): void {
                foreach ($enviar as $submissao) {
                    $submissao->update([
                        'estado' => AgtSubmissao::ENVIADO,
                        'submission_uuid' => $uuid,
                        'request_id' => $requestId,
                        'tentativas' => $submissao->tentativas + 1,
                        'enviado_em' => now(),
                        'erros' => null,
                    ]);
                    $res['enviados']++;
                }
            });

            return $res;
        }

        // Uma resposta HTTP foi recebida: ausência de requestID não é falha
        // de transporte. Só HTTP 400 com errorList normalizada é rejeição
        // confirmada; qualquer outra resposta ambígua exige intervenção e
        // preserva UUID/timestamp/hash para impedir um novo pedido cego.
        if ($http === 400 && $erros !== []) {
            $temErrosGerais = collect($erros)->contains(fn (array $erro): bool => ! isset($erro['documento']));
            $temErrosPorDocumento = collect($erros)->contains(fn (array $erro): bool => isset($erro['documento']));

            if ($temErrosGerais && $temErrosPorDocumento) {
                return $this->aguardarIntervencaoResposta(
                    $enviar,
                    'RESPOSTA_AGT_MISTA',
                    'A AGT devolveu erros gerais e erros por documento no mesmo lote. A decisão foi suspensa para evitar perda de erros ou reenvio indevido.',
                    $erros,
                    $res,
                );
            }

            return $this->rejeitarPorDocumento($enviar, $erros, $res);
        }

        return $this->aguardarIntervencaoResposta(
            $enviar,
            'RESPOSTA_AGT_INVALIDA',
            "Resposta HTTP {$http} sem confirmação inequívoca de aceitação ou rejeição pela AGT.",
            $erros,
            $res,
        );
    }

    /**
     * Resposta HTTP recebida mas sem resultado fiscal inequívoco.
     * Preserva a identidade do pedido e bloqueia reenvio automático.
     *
     * @param  array<int, AgtSubmissao>  $lote
     * @param  array<int, array<string, string>>  $erros
     * @param  array{enviados: int, rejeitados: int, erros: int}  $res
     * @return array{enviados: int, rejeitados: int, erros: int}
     */
    protected function aguardarIntervencaoResposta(array $lote, string $codigo, string $descricao, array $erros, array $res): array
    {
        $diagnostico = [['codigo' => $codigo, 'descricao' => $descricao]];
        $diagnostico = array_merge($diagnostico, $erros);

        DB::transaction(function () use ($lote, $diagnostico, &$res): void {
            foreach ($lote as $submissao) {
                $submissao->update([
                    'estado' => AgtSubmissao::AGUARDA_INTERVENCAO,
                    'erros' => $diagnostico,
                ]);
                $res['erros']++;
            }
        });

        return $res;
    }

    /**
     * @param  array<int, AgtSubmissao>  $lote
     * @param  array<int, array<string, string>>  $erros
     * @param  array{enviados: int, rejeitados: int, erros: int}  $res
     * @return array{enviados: int, rejeitados: int, erros: int}
     */
    protected function rejeitarPorDocumento(array $lote, array $erros, array $res): array
    {
        $porDocumento = [];
        $geral = [];

        foreach ($erros as $erro) {
            if (isset($erro['documento'])) {
                $porDocumento[$erro['documento']][] = $erro;
            } else {
                $geral[] = $erro;
            }
        }

        $documentosDoLote = collect($lote)->pluck('documento_no')->all();
        $documentosDesconhecidos = array_values(array_diff(array_keys($porDocumento), $documentosDoLote));

        if ($documentosDesconhecidos !== []) {
            return $this->aguardarIntervencaoResposta(
                $lote,
                'DOCUMENTO_AGT_DESCONHECIDO',
                'A AGT associou erros a números de documento que não pertencem ao lote enviado. O lote foi preservado para análise e não será reenviado automaticamente.',
                $erros,
                $res,
            );
        }

        DB::transaction(function () use ($lote, $porDocumento, $geral, &$res): void {
            foreach ($lote as $submissao) {
                if (isset($porDocumento[$submissao->documento_no])) {
                    $submissao->update(['estado' => AgtSubmissao::REJEITADO, 'erros' => $porDocumento[$submissao->documento_no], 'tentativas' => $submissao->tentativas + 1]);
                    $res['rejeitados']++;
                } elseif ($porDocumento === []) {
                    // Erro do pedido como um todo (estrutura): exige intervenção.
                    $submissao->update(['estado' => AgtSubmissao::ERRO, 'erros' => $geral, 'tentativas' => $submissao->tentativas + 1]);
                    $res['erros']++;
                } else {
                    // A AGT recusou o pedido/lote e identificou outros documentos;
                    // os restantes seguem num pedido novo, com UUID novo.
                    $submissao->update(['submission_uuid' => null, 'submission_timestamp' => null, 'submission_payload_hash' => null]);
                }
            }
        });

        return $res;
    }

    /**
     * @param  array<int, AgtSubmissao>  $lote
     * @param  array{enviados: int, rejeitados: int, erros: int}  $res
     * @return array{enviados: int, rejeitados: int, erros: int}
     */
    protected function falhaTransitoria(array $lote, string $motivo, array $res): array
    {
        $maximo = (int) config('faturacao.agt.max_tentativas', 5);

        DB::transaction(function () use ($lote, $motivo, $maximo, &$res): void {
            foreach ($lote as $submissao) {
                $tentativas = $submissao->tentativas + 1;
                $dados = ['tentativas' => $tentativas];

                if ($tentativas >= $maximo) {
                    $dados += ['estado' => AgtSubmissao::ERRO, 'erros' => [['codigo' => 'REDE', 'descricao' => $motivo]]];
                    $res['erros']++;
                }

                $submissao->update($dados);
            }
        });

        return $res;
    }

    /**
     * @param  array<int, AgtSubmissao>  $grupo  submissões do mesmo pedido (requestID)
     * @return array{validos: int, invalidos: int, erros: int, pendentes: int}
     */
    /**
     * Envio e consulta AGT dependem de locks atómicos partilhados entre workers.
     * Stores locais podem permitir que instâncias diferentes processem o mesmo pedido.
     */
    protected function garantirCacheComLocksPartilhados(): void
    {
        $store = (string) config('cache.default');

        if (! app()->environment('testing') && ! in_array($store, ['database', 'redis', 'memcached'], true)) {
            throw AgtException::configuracaoInvalida(
                "as operações concorrentes da AGT exigem cache partilhada com locks atómicos (database, redis ou memcached); store actual: {$store}.",
            );
        }
    }

    protected function consultarPedido(array $grupo): array
    {
        $pendente = ['validos' => 0, 'invalidos' => 0, 'erros' => 0, 'pendentes' => count($grupo)];

        if ($grupo === []) {
            return $pendente;
        }

        $empresaId = (int) $grupo[0]->empresa_id;
        $requestId = (string) $grupo[0]->request_id;

        if ($empresaId <= 0 || $requestId === '') {
            return $this->marcarGrupo($grupo, AgtSubmissao::AGUARDA_INTERVENCAO, [[
                'codigo' => 'IDENTIDADE_PEDIDO_DIVERGENTE',
                'descricao' => 'A submissão não tem empresa ou requestID válido; é necessária reconciliação manual.',
            ]], ['validos' => 0, 'invalidos' => 0, 'erros' => 0, 'pendentes' => 0], 'erros');
        }

        $this->garantirCacheComLocksPartilhados();

        // O lock é partilhado entre workers e limita-se à identidade do pedido AGT.
        // A lista é relida já dentro do lock para não aplicar respostas a modelos obsoletos.
        $duracaoLock = max(120, (int) config('faturacao.agt.timeout', 20) + 30);
        $resultado = Cache::lock('agt-consultar-'.$empresaId.'-'.hash('sha256', $requestId), $duracaoLock)
            ->get(function () use ($empresaId, $requestId): array {
                $atuais = AgtSubmissao::query()
                    ->where('empresa_id', $empresaId)
                    ->where('request_id', $requestId)
                    ->whereIn('estado', [AgtSubmissao::ENVIADO, AgtSubmissao::AGUARDA_INTERVENCAO])
                    ->orderBy('id')
                    ->get()
                    ->all();

                return $atuais === []
                    ? ['validos' => 0, 'invalidos' => 0, 'erros' => 0, 'pendentes' => 0]
                    : $this->consultarPedidoComLock($atuais);
            });

        // Outro worker já está a consultar este pedido. Não alterar estado nem timestamp.
        return is_array($resultado) ? $resultado : $pendente;
    }

    protected function consultarPedidoComLock(array $grupo): array
    {
        $res = ['validos' => 0, 'invalidos' => 0, 'erros' => 0, 'pendentes' => 0];

        // Um requestID identifica um único pedido/lote dentro do NIF. Se o
        // mesmo requestID aparecer associado a UUIDs diferentes, não misturar
        // documentos nem aplicar estados potencialmente pertencentes a outro lote.
        $uuids = collect($grupo)->pluck('submission_uuid')->filter()->unique()->values();
        $requestIds = collect($grupo)->pluck('request_id')->filter()->unique()->values();
        $empresas = collect($grupo)->pluck('empresa_id')->unique()->values();

        if ($grupo === [] || $uuids->count() !== 1 || $requestIds->count() !== 1 || $empresas->count() !== 1
            || collect($grupo)->contains(fn (AgtSubmissao $s) => $s->submission_uuid === null || $s->request_id === null)) {
            return $this->marcarGrupo($grupo, AgtSubmissao::AGUARDA_INTERVENCAO, [[
                'codigo' => 'IDENTIDADE_PEDIDO_DIVERGENTE',
                'descricao' => 'O mesmo requestID está associado a identidades de submissão diferentes ou incompletas. Nenhum estado fiscal foi aplicado; é necessária reconciliação manual.',
            ]], $res, 'erros');
        }

        $empresa = Empresa::query()->find($grupo[0]->empresa_id);
        $requestId = (string) $grupo[0]->request_id;

        if (! $empresa) {
            return $res;
        }

        $nif = (string) $empresa->nif;
        $corpo = Jws::canonico([
            'schemaVersion' => '2.0',
            'submissionUUID' => (string) Str::uuid(),
            'taxRegistrationNumber' => $nif,
            'submissionTimeStamp' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'softwareInfo' => $this->assinaturas->softwareInfo(incluirVersaoAssinatura: false),
            'jwsSignature' => $this->assinaturas->assinarRequisicao((int) $empresa->id, ['taxRegistrationNumber' => $nif, 'requestID' => $requestId]),
            'requestID' => $requestId,
        ]);

        $resposta = $this->cliente->enviar('obter_estado', $corpo);
        $http = $resposta['http'];
        $dados = $resposta['corpo'];

        if ($http === 400) {
            return $this->marcarGrupo($grupo, AgtSubmissao::AGUARDA_INTERVENCAO, AgtClient::normalizarErros($dados['errorList'] ?? $dados['requestErrorList'] ?? [['idError' => 'E96', 'descriptionError' => 'solicitação mal efectuada']]), $res, 'erros');
        }

        if ($http === 422 || $http === 429) {
            $codigo = (string) ($dados['errorCode'] ?? $dados['idError'] ?? ($dados['errorList'][0]['idError'] ?? ''));

            // E95: divergência de NIF na consulta. O requestID continua válido;
            // após corrigir a configuração, a operação deve consultar o mesmo pedido.
            if ($codigo === 'E95') {
                return $this->marcarGrupo($grupo, AgtSubmissao::AGUARDA_INTERVENCAO, [['codigo' => 'E95', 'descricao' => 'NIF do emissor diferente do do pedido original; corrigir a configuração e voltar a consultar o mesmo requestID']], $res, 'erros');
            }

            return $this->aguardar($grupo, $res);
        }

        if ($http !== 200) {
            return $this->aguardar($grupo, $res);
        }

        $codigoResultado = (int) ($dados['resultCode'] ?? -1);

        if ($codigoResultado === 9) {
            $resultado = $this->marcarGrupo($grupo, AgtSubmissao::CANCELADO_AGT, [['codigo' => 'E99', 'descricao' => 'A AGT informou que o processamento do pedido foi cancelado. O pedido não será reenviado automaticamente; é necessária reconciliação manual antes de qualquer nova emissão.']], $res, 'erros');

            Log::warning('Pedido de submissão cancelado pela AGT; exige reconciliação manual', [
                'empresa_id' => $grupo[0]->empresa_id,
                'request_id' => $grupo[0]->request_id,
                'submissoes' => collect($grupo)->map(fn (AgtSubmissao $submissao) => [
                    'id' => $submissao->id,
                    'documento_no' => $submissao->documento_no,
                ])->all(),
            ]);

            return $resultado;
        }

        if (! in_array($codigoResultado, [0, 1, 2], true)) {
            return $this->aguardar($grupo, $res); // 7 (prematuro), 8 (em curso) ou desconhecido
        }

        // A validação fiscal só pode ser aplicada se a identidade local de cada
        // documento continuar a corresponder ao snapshot enviado à AGT.
        foreach ($grupo as $submissao) {
            try {
                $this->carregarDocumento($submissao);
            } catch (AgtException $e) {
                return $this->marcarGrupo($grupo, AgtSubmissao::AGUARDA_INTERVENCAO, [[
                    'codigo' => 'IDENTIDADE_DOCUMENTAL_DIVERGENTE',
                    'descricao' => 'A identidade local de um documento do pedido já não corresponde à submissão enviada. O requestID foi preservado; é necessária reconciliação manual.',
                ]], $res, 'erros');
            }
        }

        $listaEstados = $dados['documentStatusList'] ?? null;

        if (! is_array($listaEstados) || $listaEstados === []) {
            return $this->marcarGrupo($grupo, AgtSubmissao::AGUARDA_INTERVENCAO, [[
                'codigo' => 'RESPOSTA_AGT_INCONSISTENTE',
                'descricao' => 'A AGT indicou processamento concluído, mas não devolveu uma lista de estados documentais utilizável. O requestID foi preservado para reconciliação.',
            ]], $res, 'erros');
        }

        $documentosDoPedido = collect($grupo)->keyBy('documento_no');
        $estados = [];

        foreach ($listaEstados as $item) {
            if (! is_array($item) || ! isset($item['documentNo'])) {
                continue;
            }

            $numero = (string) $item['documentNo'];

            if (! $documentosDoPedido->has($numero)) {
                continue;
            }

            if (isset($estados[$numero])) {
                return $this->marcarGrupo($grupo, AgtSubmissao::AGUARDA_INTERVENCAO, [[
                    'codigo' => 'RESPOSTA_AGT_INCONSISTENTE',
                    'descricao' => "A AGT devolveu mais de um estado para o documento {$numero}. O requestID foi preservado para reconciliação.",
                ]], $res, 'erros');
            }

            $estadoDocumento = $item['documentStatus'] ?? null;
            $errosDocumento = AgtClient::normalizarErros($item['errorList'] ?? []);

            if ($estadoDocumento === 'I' && $errosDocumento === []) {
                return $this->marcarGrupo($grupo, AgtSubmissao::AGUARDA_INTERVENCAO, [[
                    'codigo' => 'RESPOSTA_AGT_INCONSISTENTE',
                    'descricao' => "A AGT marcou o documento {$numero} como inválido sem fornecer a lista de erros obrigatória. O requestID foi preservado.",
                ]], $res, 'erros');
            }

            if (! in_array($estadoDocumento, ['V', 'I'], true)) {
                return $this->marcarGrupo($grupo, AgtSubmissao::AGUARDA_INTERVENCAO, [[
                    'codigo' => 'RESPOSTA_AGT_INCONSISTENTE',
                    'descricao' => "A AGT devolveu um estado documental desconhecido para {$numero}. Não foi inferida validade nem rejeição.",
                ]], $res, 'erros');
            }

            $estados[$numero] = $item;
        }

        DB::transaction(function () use ($grupo, $estados, &$res): void {
            foreach ($grupo as $submissao) {
                $item = $estados[$submissao->documento_no] ?? null;
                $actualizacao = ['ultima_consulta_em' => now(), 'updated_at' => now()];

                if ($item === null) {
                    $chave = 'pendentes';
                } elseif ($item['documentStatus'] === 'V') {
                    $actualizacao += [
                        'estado' => AgtSubmissao::VALIDO,
                        'validado_em' => now(),
                        'erros' => null,
                    ];
                    $chave = 'validos';
                } else {
                    $actualizacao += [
                        'estado' => AgtSubmissao::INVALIDO,
                        'erros' => json_encode(AgtClient::normalizarErros($item['errorList'] ?? []), JSON_THROW_ON_ERROR),
                    ];
                    $chave = 'invalidos';
                }

                // Só actualizar se o documento continuar num estado consultável.
                // Uma resposta tardia não reabre nem substitui um estado terminal.
                $alteradas = AgtSubmissao::query()
                    ->whereKey($submissao->id)
                    ->whereIn('estado', [AgtSubmissao::ENVIADO, AgtSubmissao::AGUARDA_INTERVENCAO])
                    ->update($actualizacao);

                $res[$chave] += $alteradas;
            }
        });

        return $res;
    }

    /**
     * @param  array<int, AgtSubmissao>  $grupo
     * @param  array{validos: int, invalidos: int, erros: int, pendentes: int}  $res
     * @return array{validos: int, invalidos: int, erros: int, pendentes: int}
     */
    protected function aguardar(array $grupo, array $res): array
    {
        DB::transaction(function () use ($grupo, &$res): void {
            foreach ($grupo as $submissao) {
                // Não tocar em timestamps de submissões que entretanto passaram
                // a estado terminal por outro worker ou por reconciliação manual.
                $alteradas = AgtSubmissao::query()
                    ->whereKey($submissao->id)
                    ->whereIn('estado', [AgtSubmissao::ENVIADO, AgtSubmissao::AGUARDA_INTERVENCAO])
                    ->update(['ultima_consulta_em' => now(), 'updated_at' => now()]);

                $res['pendentes'] += $alteradas;
            }
        });

        return $res;
    }

    /**
     * @param  array<int, AgtSubmissao>  $grupo
     * @param  array<int, array<string, string>>  $erros
     * @param  array{validos: int, invalidos: int, erros: int, pendentes: int}  $res
     * @return array{validos: int, invalidos: int, erros: int, pendentes: int}
     */
    protected function marcarGrupo(array $grupo, string $estado, array $erros, array $res, string $chave): array
    {
        DB::transaction(function () use ($grupo, $estado, $erros, &$res, $chave): void {
            foreach ($grupo as $submissao) {
                // Uma alteração externa/manual para estado terminal nunca pode ser
                // substituída por uma resposta baseada num snapshot anterior.
                $alteradas = AgtSubmissao::query()
                    ->whereKey($submissao->id)
                    ->whereIn('estado', [AgtSubmissao::ENVIADO, AgtSubmissao::AGUARDA_INTERVENCAO])
                    ->update([
                        'estado' => $estado,
                        'erros' => json_encode($erros, JSON_THROW_ON_ERROR),
                        'ultima_consulta_em' => now(),
                        'updated_at' => now(),
                    ]);

                $res[$chave] += $alteradas;
            }
        });

        return $res;
    }

    protected function carregarDocumento(AgtSubmissao $submissao): Fatura|NotaCreditoDebito|Recibo
    {
        $classe = $submissao->documento_type;

        if (! in_array($classe, [Fatura::class, NotaCreditoDebito::class, Recibo::class], true)) {
            throw AgtException::configuracaoInvalida("tipo de documento desconhecido '{$classe}'.");
        }

        $documento = $classe::withoutGlobalScopes()
            ->where('empresa_id', $submissao->empresa_id)
            ->whereKey($submissao->documento_id)
            ->first();

        if ($documento === null) {
            throw AgtException::configuracaoInvalida('a submissão AGT aponta para um documento inexistente ou pertencente a outra empresa.');
        }

        if ((string) $documento->numero_documento !== (string) $submissao->documento_no) {
            throw AgtException::configuracaoInvalida('o número documental da submissão AGT não corresponde ao número actual do documento fiscal; envio bloqueado para proteger a identidade fiscal.');
        }

        return $documento;
    }
}
