<?php

namespace Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Models\Convite;

class ConvidarUtilizadorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Convite::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => mb_strtolower(trim($email))]);
        }
    }

    public function rules(): array
    {
        return [
            // O nome é só uma sugestão: quem aceita o convite confirma-o.
            'name' => ['nullable', 'string', 'max:255'],
            // Único em toda a plataforma, não só na empresa (ver nota em
            // Modules\Core\Models\User sobre o model não usar BelongsToTenant).
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'administrador' => ['nullable', 'boolean'],
            'papel' => ['nullable', 'string', Rule::in(['Administrador', 'Gestor', 'Operador', 'Utilizador'])],
        ];
    }

    public function messages(): array
    {
        return [
            'email.unique' => 'Já existe uma conta registada com este e-mail.',
        ];
    }
}
