<?php

namespace Modules\Core\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\Core\Contracts\AuditLoggerInterface;
use Modules\Core\Http\Requests\AtualizarEmpresaRequest;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Repositories\Contracts\EmpresaRepositoryInterface;
use Modules\Core\Support\Acesso;
use Modules\Core\Support\PapeisCore;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class EmpresaController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        protected EmpresaRepositoryInterface $empresaRepository,
        protected AuditLoggerInterface $auditoria,
    ) {}

    public function editar(Empresa $empresa): View
    {
        $this->authorize('view', $empresa);

        return view('core::empresas.definicoes', ['empresa' => $empresa]);
    }

    public function atualizar(AtualizarEmpresaRequest $request, Empresa $empresa): RedirectResponse
    {
        $this->authorize('update', $empresa);

        try {
            $dados = $request->validated();
            $configuracoesFiscais = $dados['configuracoes_fiscais'] ?? [];
            $seguranca = $dados['seguranca'] ?? [];
            unset($dados['configuracoes_fiscais'], $dados['seguranca']);

            DB::transaction(function () use ($request, $empresa, $dados, $configuracoesFiscais, $seguranca): void {
                // Todas as alterações à configuração partem do estado atual bloqueado.
                // Assim, uma gravação fiscal não apaga uma alteração de segurança concorrente
                // (nem o inverso).
                $empresaBloqueada = Empresa::query()->lockForUpdate()->findOrFail($empresa->id);
                $utilizador = User::query()
                    ->lockForUpdate()
                    ->findOrFail($request->user()->id);

                // Revalida a autorização dentro do mesmo bloqueio usado para gravar.
                abort_unless(
                    $utilizador->ativo
                        && (int) $utilizador->empresa_id === (int) $empresaBloqueada->id
                        && Acesso::pode($utilizador, PapeisCore::EMPRESA_GERIR),
                    403,
                );

                $configuracoes = (array) ($empresaBloqueada->configuracoes ?? []);
                $alteracaoFiscal = [];
                $alteracaoSeguranca = [];

                if ($configuracoesFiscais !== []) {
                    $fiscalAnterior = (array) ($configuracoes['faturacao'] ?? []);
                    $fiscalNovo = array_replace(
                        $fiscalAnterior,
                        [
                            'regime_iva' => $configuracoesFiscais['regime_iva'] ?? ($fiscalAnterior['regime_iva'] ?? 'geral'),
                            'taxa_iva_padrao' => isset($configuracoesFiscais['taxa_iva_padrao'])
                                ? number_format((float) $configuracoesFiscais['taxa_iva_padrao'], 2, '.', '')
                                : ($fiscalAnterior['taxa_iva_padrao'] ?? config('faturacao.taxa_iva_geral')),
                            'motivos_isencao_ativos' => array_key_exists('motivos_isencao_ativos', $configuracoesFiscais)
                                ? array_values(array_unique($configuracoesFiscais['motivos_isencao_ativos']))
                                : array_values((array) ($fiscalAnterior['motivos_isencao_ativos'] ?? [])),
                            'saft_tax_entity' => trim((string) ($configuracoesFiscais['saft_tax_entity'] ?? $fiscalAnterior['saft_tax_entity'] ?? '')) ?: null,
                            'saft_autofaturacao' => array_key_exists('saft_autofaturacao', $configuracoesFiscais) ? (bool) $configuracoesFiscais['saft_autofaturacao'] : ($fiscalAnterior['saft_autofaturacao'] ?? null),
                            'saft_iva_caixa' => array_key_exists('saft_iva_caixa', $configuracoesFiscais) ? (bool) $configuracoesFiscais['saft_iva_caixa'] : ($fiscalAnterior['saft_iva_caixa'] ?? null),
                            'saft_faturacao_terceiros' => array_key_exists('saft_faturacao_terceiros', $configuracoesFiscais) ? (bool) $configuracoesFiscais['saft_faturacao_terceiros'] : ($fiscalAnterior['saft_faturacao_terceiros'] ?? null),
                            'saft_retencao_iva_terceiros' => array_key_exists('saft_retencao_iva_terceiros', $configuracoesFiscais) ? (bool) $configuracoesFiscais['saft_retencao_iva_terceiros'] : ($fiscalAnterior['saft_retencao_iva_terceiros'] ?? null),
                        ],
                    );
                    $configuracoes['faturacao'] = $fiscalNovo;
                    $alteracaoFiscal = $this->alteracaoFiscal($fiscalAnterior, $fiscalNovo);
                }

                if (array_key_exists('exigir_2fa', $seguranca)) {
                    $segurancaAnterior = (array) ($configuracoes['seguranca'] ?? []);
                    $exigirAntes = filter_var($segurancaAnterior['exigir_2fa'] ?? false, FILTER_VALIDATE_BOOLEAN);
                    $exigirNovo = filter_var($seguranca['exigir_2fa'], FILTER_VALIDATE_BOOLEAN);

                    if ($exigirNovo && ! $utilizador->temDoisFatoresAtivos()) {
                        throw ValidationException::withMessages([
                            'seguranca.exigir_2fa' => 'Ativa primeiro a tua verificação em dois passos antes de a exigir à empresa.',
                        ]);
                    }

                    if ($exigirAntes !== $exigirNovo) {
                        $configuracoes['seguranca'] = array_replace(
                            $segurancaAnterior,
                            ['exigir_2fa' => $exigirNovo],
                        );
                        $alteracaoSeguranca = [
                            'exigir_2fa_anterior' => $exigirAntes,
                            'exigir_2fa_novo' => $exigirNovo,
                        ];
                    }
                }

                if ($configuracoesFiscais !== [] || array_key_exists('exigir_2fa', $seguranca)) {
                    $dados['configuracoes'] = $configuracoes;
                }

                $this->empresaRepository->atualizar($empresaBloqueada, $dados);

                if ($alteracaoFiscal !== []) {
                    $this->auditoria->record('empresa.configuracao_fiscal.alterada', $alteracaoFiscal, $empresaBloqueada, $utilizador);
                }

                if ($alteracaoSeguranca !== []) {
                    $this->auditoria->record('empresa.seguranca.alterada', $alteracaoSeguranca, $empresaBloqueada, $utilizador);
                }
            });
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('Falha ao atualizar definições da empresa', [
                'empresa_id' => $empresa->id,
                'excecao' => $e::class,
                'codigo' => $e->getCode(),
            ]);

            return back()->withInput()->with('erro', 'Não foi possível guardar as alterações. Tenta novamente.');
        }

        return back()->with('sucesso', 'Dados da empresa atualizados.');
    }

    /**
     * Compara apenas definições fiscais não pessoais. Vazio quando nada mudou.
     *
     * @param  array<string, mixed>  $anterior
     * @param  array<string, mixed>  $novo
     * @return array<string, mixed>
     */
    protected function alteracaoFiscal(array $anterior, array $novo): array
    {
        $taxa = static fn (mixed $valor): ?string => $valor === null || $valor === ''
            ? null
            : number_format((float) $valor, 2, '.', '');

        $motivosAntes = array_values((array) ($anterior['motivos_isencao_ativos'] ?? []));
        $motivosDepois = array_values((array) ($novo['motivos_isencao_ativos'] ?? []));
        sort($motivosAntes);
        sort($motivosDepois);

        // Comparar os valores efectivos por omissão evita auditar como alteração
        // a primeira gravação explícita do regime/taxa que já eram aplicados.
        $regimeAntes = $anterior['regime_iva'] ?? 'geral';
        $regimeDepois = $novo['regime_iva'] ?? 'geral';
        $taxaAntes = $taxa($anterior['taxa_iva_padrao'] ?? config('faturacao.taxa_iva_geral'));
        $taxaDepois = $taxa($novo['taxa_iva_padrao'] ?? config('faturacao.taxa_iva_geral'));

        if ($regimeAntes === $regimeDepois
            && $taxaAntes === $taxaDepois
            && $motivosAntes === $motivosDepois) {
            return [];
        }

        return [
            'regime_iva_anterior' => $regimeAntes,
            'regime_iva_novo' => $regimeDepois,
            'taxa_iva_anterior' => $taxaAntes,
            'taxa_iva_nova' => $taxaDepois,
            'motivos_isencao_anteriores' => $motivosAntes,
            'motivos_isencao_novos' => $motivosDepois,
        ];
    }
}
