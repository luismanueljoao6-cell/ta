<?php

namespace Modules\Faturacao\Http\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Support\PapeisFaturacao;

class PainelFaturacaoController extends Controller
{
    public function __invoke(): View
    {
        $podeVerDocumentos = auth()->user()?->can(PapeisFaturacao::DOCUMENTOS_VER) ?? false;

        $inicioMes = now()->startOfMonth();
        $fimMes = now()->endOfMonth();
        $inicioMesData = $inicioMes->toDateString();
        $fimMesExclusivo = $fimMes->copy()->addDay()->toDateString();

        $faturasEmitidas = Fatura::query()
            ->where('estado', 'emitida')
            ->where('data_emissao', '>=', $inicioMesData)
            ->where('data_emissao', '<', $fimMesExclusivo);

        $recibosEmitidos = Recibo::query()
            ->where('estado', 'emitido')
            ->where('data_emissao', '>=', $inicioMesData)
            ->where('data_emissao', '<', $fimMesExclusivo);

        return view('faturacao::painel.index', [
            'resumo' => [
                'documentos_emitidos_mes' => $podeVerDocumentos ? (clone $faturasEmitidas)->count() : 0,
                'total_faturado_mes' => $podeVerDocumentos ? (clone $faturasEmitidas)->sum('valor_total') : 0,
                'recebido_mes' => $podeVerDocumentos ? (clone $recibosEmitidos)->sum('valor') : 0,
                'rascunhos' => Fatura::query()->where('estado', 'rascunho')->count(),
            ],
            'faturasRecentes' => Fatura::query()
                ->with('cliente')
                ->when(! $podeVerDocumentos, fn ($query) => $query->where('estado', 'rascunho'))
                ->latest('id')
                ->limit(8)
                ->get(),
            'recibosRecentes' => $podeVerDocumentos
                ? Recibo::query()->with('cliente', 'fatura')->latest('id')->limit(8)->get()
                : collect(),
            'podeVerDocumentos' => $podeVerDocumentos,
        ]);
    }
}
