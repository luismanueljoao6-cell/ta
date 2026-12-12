<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Core\Models\Empresa;

class AtualizarEmpresaRequest extends FormRequest
{
    public function authorize(): bool
    {
        $utilizador = $this->user();
        $empresa = $this->route('empresa');

        return $utilizador !== null
            && $empresa instanceof Empresa
            && $utilizador->can('update', $empresa);
    }

    public function rules(): array
    {
        $empresaId = $this->route('empresa')?->id;

        return [
            'nome_comercial' => ['required', 'string', 'max:255'],
            'nome_legal' => ['nullable', 'string', 'max:255'],
            'nif' => ['required', 'string', 'min:9', 'max:20', 'regex:/^[0-9A-Za-z]+$/', Rule::unique('empresas', 'nif')->ignore($empresaId)],
            'numero_registo_comercial' => ['nullable', 'string', 'max:50'],
            'regime_fiscal' => ['nullable', 'string', 'max:100'],
            'morada' => ['nullable', 'string', 'max:255'],
            'municipio' => ['nullable', 'string', 'max:100'],
            'provincia' => ['nullable', 'string', 'max:100'],
            'telefone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'seguranca.exigir_2fa' => ['sometimes', 'boolean'],
            'configuracoes_fiscais.regime_iva' => ['nullable', 'string', Rule::in(['geral', 'simplificado', 'exclusao', 'transitorio'])],
            'configuracoes_fiscais.saft_tax_entity' => ['nullable', 'string', 'max:20'],
            'configuracoes_fiscais.saft_autofaturacao' => ['sometimes', 'boolean'],
            'configuracoes_fiscais.saft_iva_caixa' => ['sometimes', 'boolean'],
            'configuracoes_fiscais.saft_faturacao_terceiros' => ['sometimes', 'boolean'],
            'configuracoes_fiscais.saft_retencao_iva_terceiros' => ['sometimes', 'boolean'],
            'configuracoes_fiscais.taxa_iva_padrao' => ['nullable', 'numeric', Rule::in(array_map(fn ($taxa) => (string) $taxa, (array) config('faturacao.taxas_iva_permitidas', [])))],
            'configuracoes_fiscais.motivos_isencao_ativos' => ['sometimes', 'array', 'max:50'],
            'configuracoes_fiscais.motivos_isencao_ativos.*' => ['required', 'string', Rule::in(array_keys(array_filter((array) config('faturacao.motivos_isencao', []), fn (array $m) => in_array($m['tipo'] ?? null, ['ISE', 'NS'], true))))],
        ];
    }

    /**
     * Depois de emitir um documento fiscal, a identificação do emitente
     * (NIF e nome legal) passa a fazer parte do histórico fiscal — alterá-la
     * mudaria retroativamente o cabeçalho do SAF-T de documentos já assinados.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $utilizador = $this->user();

            if (filter_var($this->input('seguranca.exigir_2fa', false), FILTER_VALIDATE_BOOLEAN)
                && ($utilizador === null || ! $utilizador->temDoisFatoresAtivos())) {
                $validator->errors()->add(
                    'seguranca.exigir_2fa',
                    'Ativa primeiro a tua verificação em dois passos (Conta › Segurança) antes de a exigir à empresa.',
                );
            }

            $empresa = $this->route('empresa');

            if ($empresa === null || ! $this->temDocumentosFiscaisEmitidos((int) $empresa->id)) {
                return;
            }

            if ((string) $this->input('nif') !== (string) $empresa->nif) {
                $validator->errors()->add('nif', 'O NIF não pode ser alterado depois de emitidos documentos fiscais.');
            }

            if ((string) $this->input('numero_registo_comercial') !== (string) $empresa->numero_registo_comercial) {
                $validator->errors()->add('numero_registo_comercial', 'O número de registo comercial não pode ser alterado depois de emitidos documentos fiscais.');
            }

            if ((string) $this->input('nome_legal') !== (string) $empresa->nome_legal) {
                $validator->errors()->add('nome_legal', 'O nome legal não pode ser alterado depois de emitidos documentos fiscais.');
            }
        }];
    }

    /**
     * O Core não conhece o módulo de Faturação: consulta a tabela só se
     * existir. (Evolução futura: um contrato no Core que a Faturação implementa.)
     */
    protected function temDocumentosFiscaisEmitidos(int $empresaId): bool
    {
        return Schema::hasTable('faturas')
            && DB::table('faturas')->where('empresa_id', $empresaId)->where('estado', 'emitida')->exists();
    }
}
