<?php

namespace Modules\Faturacao\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Core\Models\Empresa;
use Modules\Core\Services\TenantManager;
use Modules\Faturacao\Exceptions\AgtException;
use Modules\Faturacao\Models\Serie;
use Modules\Faturacao\Support\Jws;

/**
 * Pede à AGT a criação (ou extensão) de uma série de numeração de facturas
 * electrónicas e guarda o código e o intervalo autorizados. O documentNo
 * passa a ser "{tipo} {seriesCode}/{n}", dentro do intervalo autorizado.
 */
class AgtSerieService
{
    public function __construct(
        protected AgtClient $cliente,
        protected AgtAssinaturaService $assinaturas,
        protected TenantManager $tenantManager,
    ) {}

    public function solicitar(
        Empresa $empresa,
        string $tipoDocumento,
        ?int $ano = null,
        ?string $estabelecimento = null,
        string $contingencia = 'N',
    ): Serie {
        $this->tenantManager->garantirEmpresa((int) $empresa->id);

        if (! array_key_exists($tipoDocumento, (array) config('faturacao.tipos_documento'))) {
            throw new InvalidArgumentException("Tipo de documento '{$tipoDocumento}' não suportado.");
        }

        if (! in_array($contingencia, ['N', 'C'], true)) {
            throw new InvalidArgumentException("Indicador de contingência '{$contingencia}' inválido (N ou C).");
        }

        $nif = trim((string) $empresa->nif);

        if ($nif === '') {
            throw new InvalidArgumentException('A empresa não tem NIF configurado.');
        }

        $ano ??= now()->year;
        $estabelecimento = trim((string) $estabelecimento) !== ''
            ? trim((string) $estabelecimento)
            : (string) config('faturacao.agt.estabelecimento_padrao', 'SEDE');

        // Objecto assinado em jwsSignature, na ordem indicada pela AGT.
        $assinado = [
            'taxRegistrationNumber' => $nif,
            'seriesYear' => $ano,
            'documentType' => $tipoDocumento,
            'establishmentNumber' => $estabelecimento,
            'seriesContingencyIndicator' => $contingencia,
        ];

        $corpo = Jws::canonico([
            'schemaVersion' => '2.0',
            'submissionUUID' => (string) Str::uuid(),
            'taxRegistrationNumber' => $nif,
            'submissionTimeStamp' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'softwareInfo' => $this->assinaturas->softwareInfo(incluirVersaoAssinatura: false),
            'seriesYear' => $ano,
            'documentType' => $tipoDocumento,
            'establishmentNumber' => $estabelecimento,
            'jwsSignature' => $this->assinaturas->assinarRequisicao((int) $empresa->id, $assinado),
            'seriesContingencyIndicator' => $contingencia,
        ]);

        $resposta = $this->cliente->solicitarSerie($corpo);
        $resultado = $resposta['corpo']['seriesFEResult'] ?? null;

        if ($resposta['http'] !== 200 || ! is_array($resultado) || empty($resultado['seriesCode'])) {
            $erros = AgtClient::normalizarErros($resposta['corpo']['errorList'] ?? []);

            throw $erros !== []
                ? AgtException::rejeitado($erros)
                : AgtException::respostaInesperada($resposta['http']);
        }

        return $this->guardar($empresa, $tipoDocumento, $ano, $estabelecimento, $contingencia, $resultado);
    }

    /**
     * Consulta as séries oficiais do contribuinte e reconcilia apenas códigos
     * que já existem localmente. Nunca cria séries a partir de uma listagem.
     *
     * @param  array{seriesCode?: string, seriesYear?: int, seriesStatus?: string, documentType?: string, establishmentNumber?: string}  $filtros
     * @return array{consultadas: int, reconciliadas: int, desconhecidas: int, obsoletas: int}
     */
    public function listar(Empresa $empresa, array $filtros = []): array
    {
        $this->tenantManager->garantirEmpresa((int) $empresa->id);

        $nif = trim((string) $empresa->nif);

        if ($nif === '') {
            throw new InvalidArgumentException('A empresa não tem NIF configurado.');
        }

        $permitidos = ['seriesCode', 'seriesYear', 'seriesStatus', 'documentType', 'establishmentNumber'];
        foreach ($filtros as $campo => $valor) {
            if (! in_array($campo, $permitidos, true)) {
                throw new InvalidArgumentException("Filtro AGT '{$campo}' não suportado.");
            }
            if (! is_string($valor) && ! is_int($valor)) {
                throw new InvalidArgumentException("Filtro AGT '{$campo}' tem tipo inválido.");
            }
        }

        if (isset($filtros['seriesStatus']) && ! in_array($filtros['seriesStatus'], ['A', 'U', 'F'], true)) {
            throw new InvalidArgumentException('O filtro seriesStatus deve ser A, U ou F.');
        }
        if (isset($filtros['documentType']) && (! is_string($filtros['documentType']) || strlen($filtros['documentType']) !== 2)) {
            throw new InvalidArgumentException('O filtro documentType deve conter dois caracteres.');
        }
        if (isset($filtros['seriesCode']) && (! is_string($filtros['seriesCode']) || strlen($filtros['seriesCode']) < 3 || strlen($filtros['seriesCode']) > 60)) {
            throw new InvalidArgumentException('O filtro seriesCode deve conter entre 3 e 60 caracteres.');
        }
        if (isset($filtros['seriesYear'])) {
            if ((! is_int($filtros['seriesYear']) && (! is_string($filtros['seriesYear']) || ! ctype_digit($filtros['seriesYear'])))
                || (int) $filtros['seriesYear'] < 1) {
                throw new InvalidArgumentException('O filtro seriesYear deve ser um ano positivo.');
            }
            $filtros['seriesYear'] = (int) $filtros['seriesYear'];
        }

        $estabelecimento = $filtros['establishmentNumber'] ?? config('faturacao.agt.estabelecimento_padrao', 'SEDE');
        if (! is_string($estabelecimento) || trim($estabelecimento) === '' || strlen(trim($estabelecimento)) > 200) {
            throw new InvalidArgumentException('O estabelecimento AGT é obrigatório e deve ter no máximo 200 caracteres.');
        }
        $filtros['establishmentNumber'] = trim($estabelecimento);
        $instanteConsulta = now();

        $pedido = [
            'schemaVersion' => '2.0',
            'taxRegistrationNumber' => $nif,
            'submissionTimeStamp' => $instanteConsulta->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'softwareInfo' => $this->assinaturas->softwareInfo(incluirVersaoAssinatura: false),
            'jwsSignature' => $this->assinaturas->assinarRequisicao((int) $empresa->id, [
                'taxRegistrationNumber' => $nif,
            ]),
        ];

        foreach ($permitidos as $campo) {
            if (array_key_exists($campo, $filtros)) {
                $pedido[$campo] = $filtros[$campo];
            }
        }

        $resposta = $this->cliente->listarSeries(Jws::canonico($pedido));
        $dados = $resposta['corpo'];

        if ($resposta['http'] !== 200) {
            $erros = AgtClient::normalizarErros($dados['errorList'] ?? $dados['requestErrorList'] ?? []);
            throw $erros !== []
                ? AgtException::rejeitado($erros)
                : AgtException::respostaInesperada($resposta['http']);
        }

        if (isset($dados['resultCode']) && (string) $dados['resultCode'] !== '1') {
            $erros = AgtClient::normalizarErros($dados['errorList'] ?? []);
            throw $erros !== []
                ? AgtException::rejeitado($erros)
                : AgtException::configuracaoInvalida('a AGT devolveu um resultCode inesperado ao listar séries.');
        }

        $quantidade = $dados['seriesResultCount'] ?? null;
        $lista = $dados['seriesInfo'] ?? null;

        // A documentação formal exige seriesInfo. O typo "seriresInfo" surge
        // num exemplo ilustrativo e não é aceite como resposta válida.
        if (! is_int($quantidade)
            || ! is_array($lista)
            || ! array_is_list($lista)
            || $quantidade !== count($lista)) {
            throw AgtException::configuracaoInvalida('resposta listarSeries malformada: seriesResultCount e seriesInfo têm de existir e corresponder.');
        }

        $normalizadas = [];
        $codigos = [];

        foreach ($lista as $item) {
            if (! is_array($item)) {
                throw AgtException::configuracaoInvalida('resposta listarSeries contém uma entrada que não é objecto.');
            }

            $codigo = $item['seriesCode'] ?? null;
            $ano = $item['seriesYear'] ?? null;
            $tipo = $item['documentType'] ?? null;
            $estado = $item['seriesStatus'] ?? null;
            $dataCriacao = $item['seriesCreationDate'] ?? null;
            $primeiroAprovado = $item['firstDocumentApproved'] ?? null;
            $ultimoAprovado = $item['lastDocumentApproved'] ?? null;
            $metodo = $item['invoicingMethod'] ?? null;
            $contingencia = $item['seriesContingencyIndicator'] ?? null;

            if (! is_string($codigo) || strlen(trim($codigo)) < 3 || strlen(trim($codigo)) > 60
                || ! is_int($ano)
                || ! is_string($tipo) || strlen($tipo) !== 2
                || ! in_array($estado, ['A', 'U', 'F'], true)
                || ! is_string($dataCriacao) || ! preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $dataCriacao)
                || ! checkdate((int) substr($dataCriacao, 5, 2), (int) substr($dataCriacao, 8, 2), (int) substr($dataCriacao, 0, 4))
                || ! is_string($primeiroAprovado) || trim($primeiroAprovado) === ''
                || ! is_string($ultimoAprovado) || trim($ultimoAprovado) === ''
                || ! in_array($metodo, ['FEPC', 'FESF', 'SF'], true)
                || ! in_array($contingencia, ['N', 'C'], true)) {
                throw AgtException::configuracaoInvalida('resposta listarSeries contém uma série incompleta ou com valores fora do contrato oficial.');
            }

            $codigo = trim($codigo);
            $primeiroAprovadoNumero = $this->numeroDe($primeiroAprovado);
            $ultimoAprovadoNumero = $this->numeroDe($ultimoAprovado);
            if ($primeiroAprovadoNumero < 1 || $ultimoAprovadoNumero < $primeiroAprovadoNumero) {
                throw AgtException::configuracaoInvalida('resposta listarSeries contém um intervalo de documentos aprovados inválido.');
            }

            if (isset($codigos[$codigo])) {
                throw AgtException::configuracaoInvalida('resposta listarSeries contém códigos de série duplicados.');
            }
            $codigos[$codigo] = true;

            foreach (['firstDocumentCreated', 'lastDocumentCreated'] as $opcional) {
                if (array_key_exists($opcional, $item) && $item[$opcional] !== null && ! is_string($item[$opcional])) {
                    throw AgtException::configuracaoInvalida("resposta listarSeries contém {$opcional} com tipo inválido.");
                }
            }

            $normalizadas[] = [
                'seriesCode' => trim($codigo),
                'seriesYear' => $ano,
                'documentType' => $tipo,
                'seriesStatus' => $estado,
                'seriesCreationDate' => $dataCriacao,
                'firstDocumentApproved' => $primeiroAprovado,
                'lastDocumentApproved' => $ultimoAprovado,
                'firstDocumentApprovedNumber' => $primeiroAprovadoNumero,
                'lastDocumentApprovedNumber' => $ultimoAprovadoNumero,
                'firstDocumentCreated' => $item['firstDocumentCreated'] ?? null,
                'lastDocumentCreated' => $item['lastDocumentCreated'] ?? null,
                'invoicingMethod' => $metodo,
                'seriesContingencyIndicator' => $contingencia,
            ];
        }

        return $this->tenantManager->semTenant(function () use ($empresa, $normalizadas, $instanteConsulta): array {
            $reconciliadas = 0;
            $desconhecidas = 0;
            $obsoletas = 0;

            DB::transaction(function () use ($empresa, $normalizadas, $instanteConsulta, &$reconciliadas, &$desconhecidas, &$obsoletas): void {
                foreach ($normalizadas as $item) {
                    $serie = Serie::query()
                        ->where('empresa_id', $empresa->id)
                        ->where('agt_codigo', $item['seriesCode'])
                        ->lockForUpdate()
                        ->first();

                    if (! $serie
                        || $serie->tipo_documento !== $item['documentType']
                        || (int) $serie->ano !== $item['seriesYear']
                        || $serie->contingencia !== $item['seriesContingencyIndicator']) {
                        $desconhecidas++;

                        continue;
                    }

                    // Uma consulta iniciada antes de uma reconciliação mais recente
                    // não pode substituir o estado confirmado por essa reconciliação.
                    if ($serie->agt_sincronizada_em !== null
                        && $serie->agt_sincronizada_em->greaterThanOrEqualTo($instanteConsulta)) {
                        $obsoletas++;

                        continue;
                    }

                    // A progressão é monotónica: A -> U -> F. Uma resposta antiga
                    // nunca reabre nem regride uma série já avançada.
                    $prioridade = ['A' => 1, 'U' => 2, 'F' => 3];
                    $estado = ($prioridade[$serie->estado_agt] ?? 0) > $prioridade[$item['seriesStatus']]
                        ? $serie->estado_agt
                        : $item['seriesStatus'];
                    $consultadoEm = $instanteConsulta;

                    $serie->update([
                        'estado_agt' => $estado,
                        'metodo_faturacao_agt' => $item['invoicingMethod'],
                        'agt_data_criacao' => $item['seriesCreationDate'],
                        'agt_primeiro_documento_aprovado' => $item['firstDocumentApproved'],
                        'agt_ultimo_documento_aprovado' => $item['lastDocumentApproved'],
                        'agt_primeiro_documento_criado' => $item['firstDocumentCreated'],
                        'agt_ultimo_documento_criado' => $item['lastDocumentCreated'],
                        // Mantém a posição consumida e salta qualquer intervalo anterior
                        // ao primeiro número que a AGT aprovou para esta série.
                        'ultimo_numero' => max((int) $serie->ultimo_numero, $item['firstDocumentApprovedNumber'] - 1),
                        'quantidade_autorizada' => $item['lastDocumentApprovedNumber'] - $item['firstDocumentApprovedNumber'] + 1,
                        'ultimo_numero_autorizado' => $item['lastDocumentApprovedNumber'],
                        'agt_sincronizada_em' => $consultadoEm,
                    ]);

                    $snapshot = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    DB::table('agt_series_reconciliacoes')->upsert(
                        [[
                            'empresa_id' => $empresa->id,
                            'serie_id' => $serie->id,
                            // Histórico guarda o estado observado na resposta AGT;
                            // o estado aplicado localmente pode ser mais restritivo.
                            'estado_agt' => $item['seriesStatus'],
                            'metodo_faturacao_agt' => $item['invoicingMethod'],
                            'resposta_hash' => hash('sha256', $snapshot),
                            'dados_resposta' => $snapshot,
                            'consultado_em' => $consultadoEm,
                            'created_at' => $consultadoEm,
                            'updated_at' => $consultadoEm,
                        ]],
                        ['serie_id', 'resposta_hash'],
                        ['empresa_id', 'estado_agt', 'metodo_faturacao_agt', 'dados_resposta', 'consultado_em', 'updated_at'],
                    );

                    $reconciliadas++;
                }
            });

            return [
                'consultadas' => count($normalizadas),
                'reconciliadas' => $reconciliadas,
                'desconhecidas' => $desconhecidas,
                'obsoletas' => $obsoletas,
            ];
        });
    }

    /** @param  array<string, mixed>  $resultado  seriesFEResult */
    protected function guardar(Empresa $empresa, string $tipoDocumento, int $ano, string $estabelecimento, string $contingencia, array $resultado): Serie
    {
        $codigo = trim((string) $resultado['seriesCode']);
        $primeiro = $this->numeroDe($resultado['firstDocumentNo'] ?? null);
        $ultimo = $this->numeroDe($resultado['lastDocumentNo'] ?? null);
        $quantidade = $this->numeroDe($resultado['authorizedQuantity'] ?? null, obrigatorio: false) ?? max(0, $ultimo - $primeiro + 1);

        if ($codigo === '' || $primeiro < 1 || $ultimo < $primeiro || $quantidade < 1) {
            throw AgtException::configuracaoInvalida('a AGT devolveu um código ou intervalo de numeração inválido para a série.');
        }

        return $this->tenantManager->semTenant(fn () => DB::transaction(function () use ($empresa, $tipoDocumento, $ano, $estabelecimento, $contingencia, $codigo, $primeiro, $ultimo, $quantidade) {
            $serie = Serie::query()
                ->where('empresa_id', $empresa->id)
                ->where('agt_codigo', $codigo)
                ->lockForUpdate()
                ->first();

            if ($serie) {
                // O código devolvido pela AGT não pode fazer uma solicitação de
                // outro tipo/ano/estabelecimento/regime reutilizar silenciosamente
                // uma série local já registada com identidade diferente.
                if ($serie->tipo_documento !== $tipoDocumento
                    || (int) $serie->ano !== $ano
                    || $serie->estabelecimento !== $estabelecimento
                    || $serie->contingencia !== $contingencia) {
                    throw AgtException::configuracaoInvalida(
                        'a AGT devolveu um código de série já associado a outro tipo, ano, estabelecimento ou regime de contingência.',
                    );
                }

                // Extensão de uma série existente: a numeração continua, só cresce o limite.
                $serie->update([
                    'quantidade_autorizada' => $quantidade,
                    'ultimo_numero_autorizado' => max((int) $serie->ultimo_numero_autorizado, $ultimo),
                ]);

                return $serie;
            }

            return Serie::create([
                'empresa_id' => $empresa->id,
                'tipo_documento' => $tipoDocumento,
                'ano' => $ano,
                'prefixo' => $codigo,
                'agt_codigo' => $codigo,
                'estabelecimento' => $estabelecimento,
                'contingencia' => $contingencia,
                'quantidade_autorizada' => $quantidade,
                // A primeira factura emitida terá o número "primeiro".
                'ultimo_numero' => max(0, $primeiro - 1),
                'ultimo_numero_autorizado' => $ultimo,
                'agt_criada_em' => now(),
            ]);
        }));
    }

    /** Aceita "1000" ou um identificador completo terminado em número ("FT X/1000"). */
    protected function numeroDe(mixed $valor, bool $obrigatorio = true): ?int
    {
        if (is_int($valor)) {
            return $valor;
        }

        if (is_string($valor) && preg_match('/(\d+)$/', trim($valor), $m) === 1) {
            return (int) $m[1];
        }

        if ($obrigatorio) {
            throw AgtException::configuracaoInvalida('a AGT devolveu um intervalo de numeração inválido para a série.');
        }

        return null;
    }
}
