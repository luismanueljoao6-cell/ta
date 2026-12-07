<?php

namespace Modules\Atelier\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Support\Acesso;

class AtualizarPedidoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Acesso::pode($this->user(), 'atelier.pedidos.gerir');
    }

    public function rules(): array
    {
        return [
            'responsavel_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('empresa_id', $this->user()->empresa_id)],
            'produto_faturacao_id' => ['nullable', 'integer', Rule::exists('produtos', 'id')->where('empresa_id', $this->user()->empresa_id)->where('ativo', true)->where('saft_product_type', 'S')->whereNotNull('saft_product_number_code')],
            'tecido_cor' => ['nullable', 'string', 'max:255'],
            'aviamentos_necessarios' => ['nullable', 'string', 'max:2000'],
            'data_prevista_entrega' => ['nullable', 'date'],
            'servico_concluido_em' => ['nullable', 'date', 'before_or_equal:today'],
            'prazo_interno' => ['nullable', 'date'],
        ];
    }
}
