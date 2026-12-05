<?php

namespace Modules\Core\Http\Controllers\Auth;

use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Modules\Core\Http\Requests\RegistarEmpresaRequest;
use Modules\Core\Models\User;
use Modules\Core\Services\RegistoEmpresaService;
use Throwable;

class RegisteredTenantController extends Controller
{
    public function __construct(protected RegistoEmpresaService $registoEmpresaService) {}

    public function create(): View
    {
        return view('core::auth.registo');
    }

    public function store(RegistarEmpresaRequest $request): RedirectResponse
    {
        try {
            $utilizador = $this->registoEmpresaService->registar(
                $request->dadosEmpresa(),
                $request->dadosAdministrador(),
                $request->servicosEscolhidos(),
            );
        } catch (Throwable $e) {
            Log::error('Erro no registo de empresa a partir do formulário público', [
                'excecao' => $e::class,
                'codigo' => $e instanceof QueryException ? 'SQLSTATE '.$e->getCode() : null,
            ]);

            return back()
                ->withInput($request->except('password', 'password_confirmation'))
                ->with('erro', 'Não foi possível concluir o registo. Tenta novamente em instantes.');
        }

        Auth::guard('web')->login($utilizador);
        $request->session()->regenerate();

        $this->enviarVerificacaoDeEmail($utilizador);

        return redirect()->route('core.empresa.editar', $utilizador->empresa_id)
            ->with('sucesso', 'Empresa registada com sucesso! Confirma os teus dados abaixo.');
    }

    /**
     * Falhar o envio não pode desfazer um registo já concluído: o utilizador
     * pode pedir novo envio em /verificar-email.
     */
    protected function enviarVerificacaoDeEmail(User $utilizador): void
    {
        if ($utilizador->hasVerifiedEmail()) {
            return;
        }

        try {
            $utilizador->sendEmailVerificationNotification();
        } catch (Throwable $e) {
            Log::warning('Não foi possível enviar o e-mail de verificação no registo.', [
                'utilizador_id' => $utilizador->id,
                'erro_tipo' => $e::class,
            ]);
        }
    }
}
