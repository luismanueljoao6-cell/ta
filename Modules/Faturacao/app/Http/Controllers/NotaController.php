<?php

namespace Modules\Faturacao\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Exceptions\AssinaturaFiscalException;
use Modules\Faturacao\Exceptions\EmissaoNaoPermitidaException;
use Modules\Faturacao\Http\Requests\GuardarNotaRequest;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\NotaCreditoDebito;
use Modules\Faturacao\Models\NotaCreditoEvidenciaAdquirente;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Services\NotaCreditoDebitoService;
use Modules\Faturacao\Services\NotaCreditoEvidenciaAdquirenteService;
use Modules\Faturacao\Support\ConfiguracaoFiscalEmpresa;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Notas de crédito e de débito. {nota} chega como int (sem route model binding): o binding
 * corre antes do middleware 'tenant' e a TenantScope fail-closed devolveria sempre 404.
 */
class NotaController extends Controller
{
    public function __construct(protected NotaCreditoDebitoService $notas) {}

    public function index(Request $request): View
    {
        $dados = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'tipo' => ['nullable', 'in:credito,debito'],
            'estado' => ['nullable', 'string', 'max:30'],
        ]);

        $notas = NotaCreditoDebito::query()
            ->with('cliente', 'agtSubmissao')
            ->when($dados['q'] ?? null, function ($query, string $termo): void {
                $termo = trim($termo);
                $query->where(function ($subquery) use ($termo): void {
                    $subquery->where('numero_documento', 'like', "%{$termo}%")
                        ->orWhere('motivo', 'like', "%{$termo}%")
                        ->orWhereHas('cliente', fn ($cliente) => $cliente->where('nome', 'like', "%{$termo}%"));
                });
            })
            ->when($dados['tipo'] ?? null, fn ($query, string $tipo) => $query->where('tipo', $tipo))
            ->when($dados['estado'] ?? null, fn ($query, string $estado) => $query->where('estado', $estado))
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('faturacao::notas.index', compact('notas'));
    }

    public function criar(Request $request): View|RedirectResponse
    {
        $tipo = $request->query('tipo') === 'debito' ? 'debito' : 'credito';
        $fatura = null;

        if ($request->filled('fatura')) {
            $fatura = Fatura::with('linhas')->find($request->integer('fatura'));

            if (! $fatura || ! $fatura->estaEmitido()) {
                return redirect()->route('faturacao.faturas.index')->with('erro', 'A fatura de origem tem de existir e estar emitida.');
            }
        } elseif ($tipo === 'credito') {
            return redirect()->route('faturacao.faturas.index')
                ->with('erro', 'Uma nota de crédito parte de uma fatura emitida: abre a fatura e escolhe a nota de crédito.');
        }

        // Depois de um erro, o formulário volta com o que o utilizador tinha escrito.
        $linhasAntigas = collect((array) old('linhas', []))->map(fn ($linha) => [
            'fatura_linha_id' => $linha['fatura_linha_id'] ?? null,
            'tipo_ajuste' => $linha['tipo_ajuste'] ?? 'quantidade',
            'valor_ajuste' => $linha['valor_ajuste'] ?? null,
            'produto_id' => $linha['produto_id'] ?? null,
            'descricao' => (string) ($linha['descricao'] ?? ''),
            'quantidade' => $linha['quantidade'] ?? 1,
            'preco_unitario' => $linha['preco_unitario'] ?? 0,
            'taxa_iva' => $linha['taxa_iva'] ?? 0,
            'motivo_isencao' => $linha['motivo_isencao'] ?? '',
            'tax_point_date' => $linha['tax_point_date'] ?? '',
        ])->values()->all();

        // Nota de crédito: parte das linhas da fatura (reduz as quantidades para creditar só uma parte).
        $linhasDaFatura = $tipo === 'credito' && $fatura
            ? $fatura->linhas->map(fn ($linha) => [
                'fatura_linha_id' => $linha->id,
                'tipo_ajuste' => 'quantidade',
                'valor_ajuste' => null,
                'produto_id' => $linha->produto_id,
                'descricao' => $linha->descricao,
                // Preservar os decimais como texto até ao formulário e serviço.
                // Float pode introduzir erros binários antes do cálculo monetário.
                'quantidade' => (string) $linha->quantidade,
                'preco_unitario' => (string) $linha->preco_unitario,
                'taxa_iva' => (string) $linha->taxa_iva,
                'motivo_isencao' => $linha->motivo_isencao ?? '',
                'tax_point_date' => $linha->tax_point_date?->format('Y-m-d') ?? '',
            ])->values()->all()
            : [];

        return view('faturacao::notas.criar', [
            'tipo' => $tipo,
            'fatura' => $fatura,
            'clientes' => $fatura ? collect() : Cliente::orderBy('nome')->get(['id', 'nome', 'nif']),
            'linhasIniciais' => $linhasAntigas !== [] ? $linhasAntigas : $linhasDaFatura,
            'taxaNaInterface' => $tipo === 'credito' || (bool) config('faturacao.nota_debito_liquida_iva', false),
            'produtos' => Produto::ativos()->whereNotNull('saft_product_type')->whereNotNull('saft_product_number_code')->orderBy('nome')->get(),
            'motivosIsencao' => collect(ConfiguracaoFiscalEmpresa::motivosDisponiveis((int) $request->user()->empresa_id))
                ->map(fn (array $motivo, string $codigo) => "{$codigo} — {$motivo['mencao']}")
                ->all(),
        ]);
    }

    public function guardar(GuardarNotaRequest $request): RedirectResponse
    {
        $empresa = $request->user()->empresa;
        abort_if($empresa === null, 403, 'Utilizador sem empresa associada.');

        $tipo = $request->validated('tipo');
        $faturaId = $request->validated('fatura_id');
        $linhas = $request->validated('linhas');

        // Nota de débito sem IVA: a taxa não vem do formulário, é sempre 0.
        if ($tipo === 'debito' && ! config('faturacao.nota_debito_liquida_iva', false)) {
            $linhas = array_map(fn (array $linha) => [...$linha, 'taxa_iva' => 0, 'motivo_isencao' => null], $linhas);
        }

        // O cliente da nota é sempre o da fatura de origem.
        $clienteId = $faturaId !== null
            ? (int) Fatura::findOrFail($faturaId)->cliente_id
            : (int) $request->validated('cliente_id');

        try {
            $nota = $this->notas->criarRascunho(
                (int) $empresa->id,
                $clienteId,
                $tipo,
                $request->validated('motivo'),
                $linhas,
                $faturaId !== null ? (int) $faturaId : null,
                $tipo === 'credito' ? ($request->validated('tipo_correcao') ?: 'rectificacao') : 'rectificacao',
            );
        } catch (\DomainException|\InvalidArgumentException $e) {
            // Regras de negócio: mensagens seguras para o utilizador.
            return back()->withInput()->withErrors(['nota' => $e->getMessage()]);
        }

        return redirect()->route('faturacao.notas.mostrar', $nota->id)
            ->with('sucesso', 'Rascunho criado. Revê os valores antes de emitir.');
    }

    public function mostrar(int $nota): View
    {
        return view('faturacao::notas.mostrar', [
            'nota' => NotaCreditoDebito::with('linhas', 'cliente', 'fatura', 'agtSubmissao', 'evidenciasAdquirente.registadoPor')->findOrFail($nota),
        ]);
    }

    public function registarEvidenciaAdquirente(
        Request $request,
        int $nota,
        NotaCreditoEvidenciaAdquirenteService $evidencias,
    ): RedirectResponse {
        $modelo = NotaCreditoDebito::findOrFail($nota);

        $dados = $request->validate([
            'tipo_evento' => ['required', 'in:conhecimento_eletronico,prova_alternativa'],
            'estado_conhecimento' => ['nullable', 'required_if:tipo_evento,conhecimento_eletronico', 'in:V,N,R'],
            'metodo' => ['required', 'string', 'max:40'],
            'ocorrido_em' => ['required', 'date'],
            'adquirente_nome' => ['nullable', 'string', 'max:180'],
            'adquirente_nif' => ['nullable', 'string', 'max:30'],
            'referencia_externa' => ['nullable', 'string', 'max:180'],
            'observacao' => ['nullable', 'string', 'max:4000'],
            'ficheiro' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        if (
            $dados['tipo_evento'] === 'prova_alternativa'
            && ! $request->hasFile('ficheiro')
            && blank($dados['referencia_externa'] ?? null)
            && blank($dados['observacao'] ?? null)
        ) {
            return back()->withErrors([
                'ficheiro' => 'A prova alternativa exige um anexo, uma referência ou uma descrição verificável.',
            ])->withInput();
        }

        try {
            $evidencias->registar(
                $modelo,
                $dados,
                $request->file('ficheiro'),
                (int) $request->user()->id,
            );
        } catch (\DomainException $e) {
            return back()->with('erro', $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return back()->with('erro', 'Não foi possível registar a evidência. Tenta novamente.');
        }

        return redirect()->route('faturacao.notas.mostrar', $modelo->id)
            ->with('sucesso', 'Evento do adquirente registado. O registo é permanente.');
    }

    public function descarregarEvidenciaAdquirente(int $nota, int $evidencia): Response|StreamedResponse
    {
        $modelo = NotaCreditoDebito::findOrFail($nota);
        $evento = NotaCreditoEvidenciaAdquirente::query()
            ->where('empresa_id', $modelo->empresa_id)
            ->where('nota_credito_debito_id', $modelo->id)
            ->findOrFail($evidencia);

        abort_unless($evento->ficheiro_caminho, 404);
        abort_unless(Storage::disk('local')->exists($evento->ficheiro_caminho), 404, 'O anexo já não está disponível.');

        return Storage::disk('local')->download(
            $evento->ficheiro_caminho,
            $evento->ficheiro_nome ?: 'evidencia-adquirente',
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    public function emitir(int $nota): RedirectResponse
    {
        $modelo = NotaCreditoDebito::findOrFail($nota);

        $this->garantirQuePodeEmitir($modelo->empresa);

        try {
            $this->notas->emitir($modelo);
        } catch (\DomainException|\InvalidArgumentException|EmissaoNaoPermitidaException $e) {
            // Mensagens de regra de negócio (ex.: crédito acima do faturado): seguras para o utilizador.
            return back()->with('erro', $e->getMessage());
        } catch (AssinaturaFiscalException) {
            return back()->with('erro', 'Não foi possível assinar o documento. A equipa técnica foi notificada.');
        } catch (Throwable $e) {
            report($e);

            return back()->with('erro', 'Ocorreu um erro ao emitir a nota. Tenta novamente.');
        }

        return redirect()->route('faturacao.notas.mostrar', $modelo->id)
            ->with('sucesso', 'Nota emitida com sucesso.');
    }

    public function eliminar(int $nota): RedirectResponse
    {
        $modelo = NotaCreditoDebito::findOrFail($nota);

        try {
            $this->notas->eliminarRascunho($modelo);
        } catch (\DomainException $e) {
            return back()->with('erro', $e->getMessage());
        }

        return redirect()->route('faturacao.notas.index')->with('sucesso', 'Rascunho eliminado.');
    }

    protected function garantirQuePodeEmitir(Empresa $empresa): void
    {
        abort_unless(
            $empresa->podeEmitirFaturas(),
            402,
            'A tua empresa está no período de tolerância — podes consultar documentos antigos, mas não emitir novos até regularizares a subscrição.'
        );
    }
}
