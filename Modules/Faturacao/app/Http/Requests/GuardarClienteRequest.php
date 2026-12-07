<?php

namespace Modules\Faturacao\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GuardarClienteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $empresaId = $this->user()->empresa_id;

        return [
            'nome' => ['required', 'string', 'max:255'],
            // NIF opcional (consumidor final); confirma o formato exato
            // junto da AGT antes de o tornares mais restritivo — ver
            // README do módulo Core sobre a mesma cautela.
            'nif' => ['nullable', 'string', 'max:20', Rule::unique('clientes', 'nif')->where('empresa_id', $empresaId)],
            'morada' => ['nullable', 'string', 'max:255'],
            'saft_account_id' => ['nullable', 'string', 'max:30', 'regex:/^(?:[0-9A-Za-z\\-\\/._+*]*|Desconhecido)$/'],
            'morada_detalhe' => ['nullable', 'string', 'max:200'],
            'morada_cidade' => ['nullable', 'string', 'max:50'],
            'morada_codigo_postal' => ['nullable', 'string', 'max:20'],
            'morada_provincia' => ['nullable', 'string', 'max:50'],
            'pais' => ['nullable', 'string', 'size:2', 'regex:/^[A-Za-z]{2}$/'],
            'saft_self_billing_indicator' => ['sometimes', 'boolean'],
            'email' => ['nullable', 'email', 'max:255'],
            'telefone' => ['nullable', 'string', 'max:30'],
        ];
    }
}
