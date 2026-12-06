<?php

namespace Modules\Faturacao\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Modules\Armazem\Models\ArmazemStockMovimento;
use Modules\Armazem\Support\QuantidadeDecimal;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Services\StockService;
use Modules\Faturacao\Support\PapeisFaturacao;

class StockController extends Controller
{
    public function index(Request $request): View
    {
        $empresaId = (int) $request->user()->empresa_id;
        $dados = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'tipo' => ['nullable', 'in:entrada,saida,ajuste'],
            'data_inicio' => ['nullable', 'date'],
            'data_fim' => ['nullable', 'date', 'after_or_equal:data_inicio'],
        ]);

        $produtos = Produto::query()
            ->where('empresa_id', $empresaId)
            ->with('stockSaldo')
            ->where('controla_stock', true)
            ->orderBy('nome')
            ->get();

        // O ledger por armazém é a fonte de verdade desde a unificação do stock.
        // Consultar stock_movimentos aqui omitia inventários e transferências.
        $movimentos = ArmazemStockMovimento::query()
            ->where('empresa_id', $empresaId)
            ->with(['produto', 'armazem'])
            ->when($dados['q'] ?? null, function ($query, string $termo): void {
                $termo = trim($termo);
                $query->where(function ($subquery) use ($termo): void {
                    $subquery->where('motivo', 'like', "%{$termo}%")
                        ->orWhereHas('produto', fn ($produto) => $produto->where('nome', 'like', "%{$termo}%"));
                });
            })
            ->when($dados['tipo'] ?? null, fn ($query, string $tipo) => $query->where('tipo', $tipo))
            ->when($dados['data_inicio'] ?? null, fn ($query, string $data) => $query->whereDate('created_at', '>=', $data))
            ->when($dados['data_fim'] ?? null, fn ($query, string $data) => $query->whereDate('created_at', '<=', $data))
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        $stockBaixo = $produtos->filter(
            fn (Produto $produto): bool => QuantidadeDecimal::comparar(
                (string) ($produto->stockSaldo?->quantidade ?? '0.000'),
                (string) ($produto->stock_minimo ?? '0.000'),
            ) <= 0
        );

        $semStock = $produtos->filter(
            fn (Produto $produto): bool => QuantidadeDecimal::comparar(
                (string) ($produto->stockSaldo?->quantidade ?? '0.000'),
                '0.000',
            ) <= 0
        )->count();

        return view('faturacao::stock.index', [
            'chaveIdempotencia' => (string) Str::uuid(),
            'produtos' => $produtos,
            'movimentos' => $movimentos,
            'indicadores' => [
                'produtos' => $produtos->count(),
                'stock_baixo' => $stockBaixo->count(),
                'sem_stock' => $semStock,
                'movimentos_hoje' => ArmazemStockMovimento::query()
                    ->where('empresa_id', $empresaId)
                    ->whereDate('created_at', today())
                    ->count(),
            ],
            'filtros' => $dados,
        ]);
    }

    public function store(Request $request, StockService $stock): RedirectResponse
    {
        $empresa = Empresa::query()->findOrFail($request->user()->empresa_id);
        $regrasQuantidade = ['required', 'numeric', 'min:0', 'max:99999999999.999', 'decimal:0,3'];
        if ($request->input('tipo') !== 'ajuste') {
            $regrasQuantidade[] = 'gt:0';
        }

        $dados = $request->validate([
            'produto_id' => ['required', 'integer', 'exists:produtos,id'],
            'tipo' => ['required', 'in:entrada,saida,ajuste'],
            'quantidade' => $regrasQuantidade,
            'motivo' => ['required', 'string', 'min:2', 'max:255'],
            'chave_idempotencia' => ['required', 'uuid', 'max:100'],
        ]);

        // Ajustes diretos alteram o saldo sem uma entrada/saída normal e ficam reservados ao Gestor/Admin.
        abort_if($dados['tipo'] === 'ajuste' && ! $request->user()->can(PapeisFaturacao::STOCK_GERIR), 403);

        $produto = Produto::query()
            ->where('empresa_id', $empresa->id)
            ->where('controla_stock', true)
            ->findOrFail($dados['produto_id']);

        $quantidade = (string) $dados['quantidade'];
        $motivo = $dados['motivo'];
        $utilizadorId = (int) $request->user()->id;

        match ($dados['tipo']) {
            'entrada' => $stock->entrada($empresa, $produto, $quantidade, $motivo, $utilizadorId, $dados['chave_idempotencia']),
            'saida' => $stock->saida($empresa, $produto, $quantidade, $motivo, $utilizadorId, $dados['chave_idempotencia']),
            'ajuste' => $stock->ajustar($empresa, $produto, $quantidade, $motivo, $utilizadorId, $dados['chave_idempotencia']),
        };

        return to_route('faturacao.stock.index')->with('sucesso', 'Movimento de stock registado.');
    }
}
