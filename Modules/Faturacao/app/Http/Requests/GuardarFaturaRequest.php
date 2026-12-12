<?php

namespace Modules\Faturacao\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Faturacao\Support\ConfiguracaoFiscalEmpresa;
use Modules\Faturacao\Support\ValidacaoLinhas;

class GuardarFaturaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && $this->user()->empresa_id !== null;
    }

    public function rules(): array
    {
        $empresaId = $this->user()->empresa_id;

        return [
            'cliente_id' => ['required', 'integer', Rule::exists('clientes', 'id')->where('empresa_id', $empresaId)],
            'observacoes' => ['nullable', 'string', 'max:1000'],

            'linhas' => ['required', 'array', 'min:1', 'max:100'],
            'linhas.*.produto_id' => ['required', 'integer', Rule::exists('produtos', 'id')->where('empresa_id', $empresaId)->whereIn('saft_product_type', ['P', 'S', 'O', 'E', 'I'])->whereNotNull('saft_product_number_code')],
            'linhas.*.descricao' => ['required', 'string', 'max:255'],
            'linhas.*.tax_point_date' => ['required', 'date', 'before_or_equal:today'],
            'linhas.*.quantidade' => ['required', 'numeric', 'decimal:0,3', 'min:0.001', 'max:10000'],
            'linhas.*.preco_unitario' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999.99'],
            'linhas.*.preco_unitario_base' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999.99'],
            // Só linhas a 0% levam motivo de isenção (a regra completa está em ValidacaoLinhas, nos serviços).
            'linhas.*.motivo_isencao' => ['nullable', 'string', Rule::in(array_keys(ConfiguracaoFiscalEmpresa::motivosDisponiveis((int) $empresaId)))],
            'linhas.*.operation_type' => ['nullable', 'string', Rule::in(ValidacaoLinhas::TIPOS_OPERACAO_AGT)],
            'linhas.*.taxa_iva' => [
                'required',
                'numeric',
                function (string $atributo, mixed $valor, \Closure $falhar): void {
                    if (! in_array((float) $valor, config('faturacao.taxas_iva_permitidas'), true)) {
                        $falhar('A taxa de IVA indicada não é permitida.');
                    }
                },
            ],
        ];
    }
}
