<?php

namespace Modules\EstudioMusica\Http\Controllers;

use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Modules\Core\Models\User;
use Modules\EstudioMusica\Http\Requests\AtualizarPortfolioRequest;
use Modules\EstudioMusica\Http\Requests\GuardarProjetoMusicalRequest;
use Modules\EstudioMusica\Models\ProjetoMusical;
use Modules\EstudioMusica\Services\FaturacaoEstudioService;
use Modules\EstudioMusica\Services\NotificacaoEstudioService;
use Modules\EstudioMusica\Services\PerfilArtistaService;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Produto;

/**
 * Nota sobre os parâmetros de rota: recebem sempre o id (int), nunca o
 * model por binding implícito — ver o comentário em
 * SalaEstudioController::update() para o porquê. findOrFail() dentro do
 * método corre sempre depois de 'tenant' já ter identificado a empresa.
 */
class ProjetoMusicalController extends Controller
{
    public function __construct(protected FaturacaoEstudioService $faturacaoEstudio) {}

    public function index(Request $request): View
    {
        $dados = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $projetos = ProjetoMusical::query()
            ->with('cliente')
            ->when($dados['q'] ?? null, function ($query, string $termo): void {
                $termo = trim($termo);
                $query->where(function ($filtro) use ($termo): void {
                    $filtro->where('nome', 'like', "%{$termo}%")
                        ->orWhereHas('cliente', fn ($cliente) => $cliente
                            ->where('nome', 'like', "%{$termo}%")
                            ->orWhere('nome_artistico', 'like', "%{$termo}%"));
                });
            })
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('estudiomusica::projetos.index', compact('projetos'));
    }

    public function create(Request $request): View
    {
        return view('estudiomusica::projetos.criar', [
            'clientes' => Cliente::orderBy('nome')->get(),
            'produtosServico' => Produto::query()->where('empresa_id', $request->user()->empresa_id)->where('ativo', true)->where('saft_product_type', 'S')->whereNotNull('saft_product_number_code')->orderBy('nome')->get(),
            'membrosEquipa' => User::query()
                ->where('empresa_id', $request->user()->empresa_id)
                ->where('ativo', true)
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(GuardarProjetoMusicalRequest $request): RedirectResponse
    {
        $projeto = ProjetoMusical::create($request->validated());

        return redirect()->route('estudiomusica.projetos.show', $projeto)->with('sucesso', 'Projeto criado.');
    }

    public function show(Request $request, int $projeto): View
    {
        $projeto = ProjetoMusical::with([
            'faixas.versoes.marcadores', 'sessoes.salaEstudio', 'sessoes.engenheiro', 'cliente', 'faturas', 'recibos',
        ])->findOrFail($projeto);

        $situacoesFaturas = $projeto->situacaoDasFaturas();
        $faturaAnterior = (int) $request->old('fatura_id', 0);
        $chaveAnterior = $request->old('chave_idempotencia');

        $chavesIdempotencia = $situacoesFaturas->mapWithKeys(function ($situacao) use ($faturaAnterior, $chaveAnterior): array {
            $faturaId = (int) $situacao->fatura->id;
            $chave = $faturaAnterior === $faturaId
                && is_string($chaveAnterior)
                && Str::isUuid($chaveAnterior)
                    ? $chaveAnterior
                    : (string) Str::uuid();

            return [$faturaId => $chave];
        });

        return view('estudiomusica::projetos.show', [
            'projeto' => $projeto,
            'situacoesFaturas' => $situacoesFaturas,
            'chavesIdempotencia' => $chavesIdempotencia,
            'estadosDisponiveis' => config('estudiomusica.estados_projeto'),
            'produtosServico' => Produto::query()->where('empresa_id', $projeto->empresa_id)->where('ativo', true)->where('saft_product_type', 'S')->whereNotNull('saft_product_number_code')->orderBy('nome')->get(),
        ]);
    }

    /** Destaque do projeto na landing pública (a landing só mostra projetos marcados aqui, com link). */
    public function atualizarPortfolio(AtualizarPortfolioRequest $request, int $projeto): RedirectResponse
    {
        $projeto = ProjetoMusical::findOrFail($projeto);

        $projeto->forceFill([
            'destaque_portfolio' => $request->boolean('destaque_portfolio'),
            'link_publico' => $request->validated('link_publico'),
        ])->save();

        return back()->with('sucesso', $projeto->destaque_portfolio
            ? 'Projeto marcado como destaque na página pública.'
            : 'Projeto retirado do portfólio público.');
    }

    public function atualizarProdutoFiscal(Request $request, int $projeto): RedirectResponse
    {
        $projeto = ProjetoMusical::findOrFail($projeto);

        if ($projeto->tipo_cobranca !== 'pacote') {
            return back()->with('erro', 'O produto fiscal do pacote só se aplica a projetos com cobrança por pacote.');
        }

        $dados = $request->validate([
            'produto_faturacao_id' => [
                'required',
                'integer',
                Rule::exists('produtos', 'id')
                    ->where('empresa_id', $projeto->empresa_id)
                    ->where('ativo', true)
                    ->where('saft_product_type', 'S')
                    ->whereNotNull('saft_product_number_code'),
            ],
        ]);

        $projeto->update($dados);

        return back()->with('sucesso', 'Produto fiscal do pacote actualizado.');
    }

    public function atualizarEstado(Request $request, int $projeto, NotificacaoEstudioService $notificacao): RedirectResponse
    {
        $request->validate([
            'estado' => ['required', Rule::in(array_keys(config('estudiomusica.estados_projeto')))],
        ]);

        $projeto = ProjetoMusical::findOrFail($projeto);
        $novoEstado = $request->input('estado');

        if ($novoEstado === 'concluido' && ! $projeto->todasAsFaixasAprovadas()) {
            return back()->with('erro', 'Ainda há faixas sem versão aprovada pelo cliente — o projeto não pode ser marcado como concluído.');
        }

        // Mesmo estado: nada a fazer (e nada a notificar — um duplo clique ou
        // reenvio do formulário reenviava "entrou em fase de X" ao artista).
        if ($projeto->estado === $novoEstado) {
            return back()->with('sucesso', 'O projeto já está neste estado.');
        }

        $projeto->atualizarEstado($novoEstado);

        if ($projeto->estado === 'concluido') {
            $notificacao->projetoConcluido($projeto);
        } else {
            $notificacao->atualizacaoEstadoProjeto($projeto);
        }

        return back()->with('sucesso', 'Estado do projeto atualizado.');
    }

    /**
     * Regista o recebimento de um pagamento contra uma fatura do projeto
     * (emite o Recibo). É o que faz o projeto passar a "quitado" e libertar
     * o download no portal — até aqui só era possível por código/tinker.
     */
    public function registrarPagamento(Request $request, int $projeto): RedirectResponse
    {
        $dados = $request->validate([
            'fatura_id' => ['required', 'integer'],
            'chave_idempotencia' => ['required', 'uuid'],
            'meio_pagamento' => ['required', Rule::in(['dinheiro', 'transferencia', 'multicaixa', 'outro'])],
            'saft_payment_mechanism' => ['nullable', 'required_if:meio_pagamento,multicaixa', 'string', Rule::in(['MB', 'CD', 'CC'])],
            'valor' => ['nullable', 'numeric', 'gt:0', 'max:999999999999'],
        ]);

        $projeto = ProjetoMusical::findOrFail($projeto);
        $fatura = Fatura::findOrFail($dados['fatura_id']);

        try {
            $recibo = $this->faturacaoEstudio->registrarRecibo(
                $projeto,
                $fatura,
                $dados['meio_pagamento'],
                $dados['chave_idempotencia'],
                $dados['valor'] ?? null,
                $dados['saft_payment_mechanism'] ?? null,
            );
        } catch (InvalidArgumentException|DomainException $e) {
            return back()
                ->withInput($request->only([
                    'fatura_id',
                    'chave_idempotencia',
                    'meio_pagamento',
                    'saft_payment_mechanism',
                    'valor',
                ]))
                ->with('erro', $e->getMessage());
        }

        return back()->with('sucesso', "Pagamento registado (recibo {$recibo->numero_documento}).");
    }

    public function gerarSinal(int $projeto): RedirectResponse
    {
        $projeto = ProjetoMusical::findOrFail($projeto);

        try {
            $this->faturacaoEstudio->gerarFaturaSinal($projeto);
        } catch (InvalidArgumentException|DomainException $e) {
            return back()->with('erro', $e->getMessage());
        }

        return back()->with('sucesso', 'Fatura de sinal emitida.');
    }

    public function gerarSaldoFinal(int $projeto): RedirectResponse
    {
        $projeto = ProjetoMusical::findOrFail($projeto);

        try {
            $this->faturacaoEstudio->gerarFaturaSaldoFinal($projeto);
        } catch (InvalidArgumentException|DomainException $e) {
            return back()->with('erro', $e->getMessage());
        }

        return back()->with('sucesso', 'Fatura de saldo final emitida.');
    }

    public function gerarLinkPortal(int $projeto, PerfilArtistaService $perfilArtista, NotificacaoEstudioService $notificacao): RedirectResponse
    {
        $projeto = ProjetoMusical::findOrFail($projeto);
        $token = $perfilArtista->gerarTokenPortal($projeto->cliente);
        $url = route('estudiomusica.portal.mostrar', ['token' => $token]);

        $notificacao->linkPortal($projeto->cliente, $url);

        return back()->with('sucesso', "Link do portal gerado (a mensagem ao cliente segue pelos canais autorizados). Link: {$url}");
    }
}
