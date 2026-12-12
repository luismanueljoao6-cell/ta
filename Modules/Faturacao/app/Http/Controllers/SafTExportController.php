<?php

namespace Modules\Faturacao\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Modules\Faturacao\Jobs\GerarSafTJob;
use Modules\Faturacao\Services\SafTExportService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SafTExportController extends Controller
{
    protected function empresaId(Request $request): int
    {
        $id = $request->user()?->empresa_id;
        abort_if($id === null, 403, 'Utilizador sem empresa associada.');

        return (int) $id;
    }

    public function criar(Request $request): View
    {
        $empresaId = $this->empresaId($request);
        $disco = Storage::disk('local');

        $ficheiros = collect($disco->files("faturacao/saft/{$empresaId}"))
            ->filter(function (string $c) use ($disco, $empresaId): bool {
                if (! preg_match('/^faturacao\\/saft\\/'.$empresaId.'\\/SAFT_\\d{4}-\\d{2}-\\d{2}_\\d{4}-\\d{2}-\\d{2}\\.xml$/', $c)) {
                    return false;
                }

                $base = pathinfo($c, PATHINFO_FILENAME);
                $meta = "faturacao/saft/{$empresaId}/meta/{$base}.json";

                if (! $disco->exists($meta)) {
                    return false;
                }

                $dados = json_decode((string) $disco->get($meta), true);

                return is_array($dados)
                    && ($dados['estado'] ?? null) === GerarSafTJob::ESTADO_VALIDADO
                    && ($dados['xsd_referencia_1_01_01_verificada'] ?? false) === true;
            })
            ->map(fn (string $c) => [
                'nome' => basename($c),
                'tamanho' => $disco->size($c),
                'modificado_em' => Carbon::createFromTimestamp($disco->lastModified($c)),
            ])
            ->sortByDesc('modificado_em')
            ->values();

        return view('faturacao::saft.exportar', ['ficheiros' => $ficheiros]);
    }

    public function despachar(Request $request): RedirectResponse
    {
        $empresa = $request->user()->empresa;
        abort_if($empresa === null, 403, 'Utilizador sem empresa associada.');

        $dados = $request->validate([
            'data_inicio' => ['required', 'date_format:Y-m-d'],
            'data_fim' => ['required', 'date_format:Y-m-d', 'after_or_equal:data_inicio', 'before_or_equal:today'],
        ]);

        $saft = app(SafTExportService::class);

        if ($saft->exportacaoBloqueada()) {
            return back()->withErrors([
                'data_fim' => 'Exportação SAF-T indisponível em produção: o software ainda não tem número de certificação AGT configurado.',
            ])->withInput();
        }

        $erroPeriodo = $saft->validarPeriodo(
            Carbon::parse($dados['data_inicio']),
            Carbon::parse($dados['data_fim']),
        );

        if ($erroPeriodo !== null) {
            return back()->withErrors(['data_fim' => $erroPeriodo])->withInput();
        }

        GerarSafTJob::dispatch($empresa, $dados['data_inicio'], $dados['data_fim']);

        return back()->with('sucesso', 'Exportação iniciada. Atualiza esta página dentro de instantes — o ficheiro aparece na lista abaixo.');
    }

    public function descarregar(Request $request, string $ficheiro): StreamedResponse
    {
        abort_unless(preg_match('/^SAFT_\d{4}-\d{2}-\d{2}_\d{4}-\d{2}-\d{2}\.xml$/', $ficheiro) === 1, 404);

        $empresaId = $this->empresaId($request);
        $disco = Storage::disk('local');
        $caminho = "faturacao/saft/{$empresaId}/{$ficheiro}";
        abort_unless($disco->exists($caminho), 404);

        $base = pathinfo($ficheiro, PATHINFO_FILENAME);
        $meta = "faturacao/saft/{$empresaId}/meta/{$base}.json";
        abort_unless($disco->exists($meta), 404);

        $dados = json_decode((string) $disco->get($meta), true);
        abort_unless(
            is_array($dados)
            && ($dados['estado'] ?? null) === GerarSafTJob::ESTADO_VALIDADO
            && ($dados['xsd_referencia_1_01_01_verificada'] ?? false) === true,
            404,
        );

        return $disco->download($caminho, $ficheiro, ['Content-Type' => 'application/xml']);
    }
}
