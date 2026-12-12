<?php

namespace Modules\Atelier\Http\Controllers\Admin;

use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Modules\Atelier\Exceptions\PedidoException;
use Modules\Atelier\Http\Requests\AtualizarPedidoRequest;
use Modules\Atelier\Http\Requests\AvancarEstadoPedidoRequest;
use Modules\Atelier\Http\Requests\GerarFaturaFinalRequest;
use Modules\Atelier\Http\Requests\GuardarPedidoRequest;
use Modules\Atelier\Http\Requests\RegistarPagamentoFinalRequest;
use Modules\Atelier\Http\Requests\RegistarSinalRequest;
use Modules\Atelier\Models\Pedido;
use Modules\Atelier\Models\PedidoFoto;
use Modules\Atelier\Models\PedidoMaterial;
use Modules\Atelier\Services\PedidoFaturacaoService;
use Modules\Atelier\Services\PedidoStatusService;
use Modules\Atelier\Services\PortalLinkService;
use Modules\Core\Models\Empresa;
use Modules\Core\Support\Acesso;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Produto;
use Throwable;

class PedidoController extends Controller
{
    public function __construct(
        protected PedidoStatusService $statusService,
        protected PedidoFaturacaoService $faturacaoService,
        protected PortalLinkService $portalLinkService,
    ) {}

    public function index(Request $request): View
    {
        $dados = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $query = Pedido::with(['cliente', 'responsavel'])
            ->when($dados['q'] ?? null, function ($subquery, string $termo): void {
                $termo = trim($termo);
                $subquery->where(function ($filtro) use ($termo): void {
                    $filtro->where('descricao', 'like', "%{$termo}%")
                        ->orWhere('status', 'like', "%{$termo}%")
                        ->orWhereHas('cliente', fn ($cliente) => $cliente->where('nome', 'like', "%{$termo}%"));
                });
            })
            ->latest('id');

        // A Costureira só vê os pedidos que lhe estão atribuídos.
        if (! $this->podeGerir()) {
            $query->where('responsavel_id', $request->user()->id);
        }

        return view('atelier::pedidos.index', [
            'pedidos' => $query->paginate(20)->withQueryString(),
            'podeGerir' => $this->podeGerir(),
        ]);
    }

    public function criar(): View
    {
        abort_unless($this->podeGerir(), 403);

        return view('atelier::pedidos.criar', [
            'clientes' => Cliente::orderBy('nome')->get(),
            'costureiras' => request()->user()->empresa->utilizadores()->orderBy('name')->get(),
            'tiposServico' => config('atelier.tipos_servico'),
            'produtosServico' => Produto::query()->where('empresa_id', request()->user()->empresa_id)->where('ativo', true)->where('saft_product_type', 'S')->whereNotNull('saft_product_number_code')->orderBy('nome')->get(),
            'produtosMaterial' => Produto::query()->where('empresa_id', request()->user()->empresa_id)->where('ativo', true)->where('saft_product_type', 'P')->whereNotNull('saft_product_number_code')->orderBy('nome')->get(),
        ]);
    }

    public function guardar(GuardarPedidoRequest $request): RedirectResponse
    {
        $pedido = DB::transaction(function () use ($request) {
            $pedido = Pedido::create([
                'cliente_id' => $request->validated('cliente_id'),
                'produto_faturacao_id' => $request->validated('produto_faturacao_id'),
                'medida_id' => $request->validated('medida_id'),
                'responsavel_id' => $request->validated('responsavel_id'),
                'tipo_servico' => $request->validated('tipo_servico'),
                'descricao' => $request->validated('descricao'),
                'tecido_cor' => $request->validated('tecido_cor'),
                'aviamentos_necessarios' => $request->validated('aviamentos_necessarios'),
                'data_prevista_entrega' => $request->validated('data_prevista_entrega'),
                'prazo_interno' => $request->validated('prazo_interno'),
                'valor_orcamento' => $request->validated('valor_orcamento'),
                'percentual_sinal' => $request->validated('percentual_sinal'),
                'taxa_iva_aplicada' => (string) config('faturacao.taxa_iva_geral'),
            ]);

            foreach ($request->validated('materiais', []) as $indice => $dadosMaterial) {
                $material = new PedidoMaterial([
                    'pedido_id' => $pedido->id,
                    'produto_faturacao_id' => $dadosMaterial['produto_faturacao_id'],
                    'descricao' => $dadosMaterial['descricao'],
                    'quantidade' => $dadosMaterial['quantidade'],
                    'valor_unitario' => $dadosMaterial['valor_unitario'],
                    'ordem' => $indice,
                ]);
                $material->calcularValores()->save();
            }

            // Fotos de clientes são dados pessoais: disco PRIVADO, servidas
            // só por rota autenticada (Admin\FotoController).
            foreach ($request->file('fotos', []) as $ficheiro) {
                $caminho = $ficheiro->store('atelier/empresas/'.$pedido->empresa_id.'/pedidos', PedidoFoto::DISCO);
                $pedido->fotos()->create(['caminho' => $caminho]);
            }

            return $pedido;
        });

        return redirect()->route('atelier.pedidos.mostrar', $pedido)
            ->with('sucesso', 'Pedido criado.');
    }

    public function mostrar(int $pedido): View
    {
        $pedido = Pedido::findOrFail($pedido);
        $this->garantirAcessoAoPedido($pedido);

        $pedido->load(['cliente', 'produtoFaturacao', 'medida', 'responsavel', 'fotos', 'materiais.produtoFaturacao', 'provas', 'fatura', 'reciboSinal', 'reciboSaldoFinal']);

        return view('atelier::pedidos.mostrar', [
            'pedido' => $pedido,
            'podeGerirPedido' => $this->podeGerir(),
            'produtosServico' => Produto::query()->where('empresa_id', $pedido->empresa_id)->where('ativo', true)->where('saft_product_type', 'S')->whereNotNull('saft_product_number_code')->orderBy('nome')->get(),
            'produtosMaterial' => Produto::query()->where('empresa_id', $pedido->empresa_id)->where('ativo', true)->where('saft_product_type', 'P')->whereNotNull('saft_product_number_code')->orderBy('nome')->get(),
            'proximosEstados' => $this->statusService->proximosEstadosPossiveis($pedido),
            'podeEmitirFaturas' => $pedido->empresa->podeEmitirFaturas(),
            'linkPortal' => $pedido->cliente ? $this->portalLinkService->gerarLinkAcesso($pedido->cliente) : null,
            // Requisito G.3: a Costureira vê o painel de tarefas mas não
            // dados financeiros — a view usa isto para esconder valores,
            // sinal, fatura e recibos, não só os formulários de ação.
            'podeVerFinancas' => Acesso::pode(request()->user(), 'atelier.pedidos.financeiro'),
        ]);
    }

    public function atualizar(AtualizarPedidoRequest $request, int $pedido): RedirectResponse
    {
        $pedido = Pedido::findOrFail($pedido);
        $pedido->update($request->validated());

        return back()->with('sucesso', 'Pedido atualizado.');
    }

    public function atualizarProdutoMaterial(Request $request, int $pedido, int $material): RedirectResponse
    {
        abort_unless(Acesso::pode($request->user(), 'atelier.pedidos.financeiro'), 403);

        $pedidoModel = Pedido::findOrFail($pedido);
        $dados = $request->validate([
            'produto_faturacao_id' => [
                'required',
                'integer',
                Rule::exists('produtos', 'id')
                    ->where('empresa_id', $pedidoModel->empresa_id)
                    ->where('ativo', true)
                    ->where('saft_product_type', 'P')
                    ->whereNotNull('saft_product_number_code'),
            ],
        ]);

        $pedidoModel->materiais()->findOrFail($material)->update($dados);

        return back()->with('sucesso', 'Produto fiscal do material actualizado.');
    }

    public function adicionarFotos(Request $request, int $pedido): RedirectResponse
    {
        abort_unless(Acesso::pode($request->user(), 'atelier.pedidos.fotos.gerir'), 403);

        $dados = $request->validate([
            'fotos' => ['required', 'array', 'min:1', 'max:10'],
            'fotos.*' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        // Pedido::findOrFail aplica o TenantScope fail-closed: nunca aceitar
        // um identificador de pedido pertencente a outra empresa.
        $pedidoModel = Pedido::findOrFail($pedido);
        $caminhosGravados = [];

        try {
            DB::transaction(function () use ($pedidoModel, $dados, &$caminhosGravados): void {
                foreach ($dados['fotos'] as $ficheiro) {
                    $caminho = $ficheiro->store(
                        'atelier/empresas/'.(int) $pedidoModel->empresa_id.'/pedidos',
                        PedidoFoto::DISCO
                    );

                    if (! $caminho) {
                        throw new \RuntimeException('Não foi possível guardar uma das fotografias.');
                    }

                    $caminhosGravados[] = $caminho;
                    $pedidoModel->fotos()->create(['caminho' => $caminho]);
                }
            });
        } catch (Throwable $e) {
            // A transação reverte os registos; remover também os ficheiros
            // já escritos para não deixar fotografias privadas órfãs.
            foreach ($caminhosGravados as $caminho) {
                Storage::disk(PedidoFoto::DISCO)->delete($caminho);
            }

            throw $e;
        }

        return back()->with('sucesso', count($caminhosGravados).' fotografia(s) adicionada(s) ao pedido.');
    }

    public function avancarEstado(AvancarEstadoPedidoRequest $request, int $pedido): RedirectResponse
    {
        $pedido = Pedido::findOrFail($pedido);

        try {
            $this->statusService->avancarPara(
                $pedido,
                $request->validated('novo_estado'),
                $request->validated('motivo_cancelamento'),
            );
        } catch (PedidoException $e) {
            return back()->with('erro', $e->getMessage());
        }

        $mensagem = 'Estado do pedido atualizado.';

        if ($pedido->status === 'cancelado' && $pedido->jaTemSinalRegistado()) {
            $mensagem .= ' Atenção: este pedido tinha um sinal recebido — regulariza a devolução ou retenção desse valor com a contabilidade.';
        }

        return back()->with('sucesso', $mensagem);
    }

    public function registarSinal(RegistarSinalRequest $request, int $pedido): RedirectResponse
    {
        $pedido = Pedido::findOrFail($pedido);
        $this->garantirQuePodeEmitirFaturas($pedido->empresa);

        try {
            $this->faturacaoService->registarSinal($pedido, $request->validated('valor'), $request->validated('meio_pagamento'));
        } catch (PedidoException|DomainException|InvalidArgumentException $e) {
            if (! $e instanceof PedidoException && ! $e instanceof DomainException) {
                report($e);
            }

            // DomainException inclui o bloqueio deliberado de RC com AGT ativa:
            // a mensagem é para o utilizador, não um erro transitório.
            return back()->with('erro', $e->getMessage());
        } catch (Throwable $e) {
            Log::error('Falha ao registar sinal do Atelier', ['pedido_id' => $pedido->id, 'erro_tipo' => $e::class]);

            return back()->with('erro', 'Ocorreu um erro ao registar o sinal. Tenta novamente.');
        }

        return back()->with('sucesso', 'Sinal registado e recibo emitido.');
    }

    public function gerarFaturaFinal(GerarFaturaFinalRequest $request, int $pedido): RedirectResponse
    {
        $pedido = Pedido::findOrFail($pedido);
        $this->garantirQuePodeEmitirFaturas($pedido->empresa);

        try {
            $fatura = $this->faturacaoService->gerarFaturaFinalRascunho($pedido, $request->validated('observacoes'));
        } catch (PedidoException $e) {
            return back()->with('erro', $e->getMessage());
        }

        return redirect()->route('faturacao.faturas.mostrar', $fatura)
            ->with('sucesso', 'Rascunho da fatura final criado — revê os valores e emite-a aqui.');
    }

    public function registarPagamentoFinal(RegistarPagamentoFinalRequest $request, int $pedido): RedirectResponse
    {
        $pedido = Pedido::findOrFail($pedido);
        $this->garantirQuePodeEmitirFaturas($pedido->empresa);

        try {
            $this->faturacaoService->registarPagamentoFinal($pedido, $request->validated('meio_pagamento'), $request->validated('saft_payment_mechanism'));
        } catch (PedidoException|DomainException|InvalidArgumentException $e) {
            if (! $e instanceof PedidoException && ! $e instanceof DomainException) {
                report($e);
            }

            return back()->with('erro', $e->getMessage());
        } catch (Throwable $e) {
            Log::error('Falha ao registar pagamento final do Atelier', ['pedido_id' => $pedido->id, 'erro_tipo' => $e::class]);

            return back()->with('erro', 'Ocorreu um erro ao registar o pagamento. Tenta novamente.');
        }

        return back()->with('sucesso', 'Pagamento do saldo registado e recibo emitido.');
    }

    /** Administrador e Secretária gerem tudo; os restantes (Costureira) só os pedidos que lhes estão atribuídos. */
    protected function podeGerir(?Request $request = null): bool
    {
        $utilizador = ($request ?? request())->user();

        return Acesso::pode($utilizador, 'atelier.pedidos.gerir');
    }

    protected function garantirAcessoAoPedido(Pedido $pedido): void
    {
        abort_unless(
            $this->podeGerir() || (int) $pedido->responsavel_id === (int) request()->user()->id,
            403
        );
    }

    /** Mesma distinção que FaturaController já aplica: grace period dá acesso de leitura, mas não deixa emitir novos documentos fiscais. */
    protected function garantirQuePodeEmitirFaturas(Empresa $empresa): void
    {
        abort_unless(
            $empresa->podeEmitirFaturas(),
            402,
            'A tua empresa está no período de tolerância — não é possível gerar novos documentos fiscais até regularizares a subscrição.'
        );
    }
}
