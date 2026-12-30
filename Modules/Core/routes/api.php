<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Controllers\Api\EmpresaApiController;
use Modules\Core\Http\Controllers\Api\TokenApiController;

/*
|--------------------------------------------------------------------------
| API do módulo Core
|--------------------------------------------------------------------------
| A emissão de tokens exige uma sessão Sanctum autenticada, palavra-passe
| atual e TOTP válido. O endpoint não é um login público nem aceita abilities.
*/
Route::middleware(['auth:sanctum', 'tenant', 'throttle:api'])->group(function () {
    Route::get('/v1/core/empresa', [EmpresaApiController::class, 'show'])
        ->name('api.v1.core.empresa');

    Route::get('/core/empresa', function (Request $request) {
        return $request->user()->empresa()->select([
            'id', 'nome_comercial', 'nif', 'estado_subscricao', 'subscricao_expira_em',
        ])->first();
    })->name('api.core.empresa');

    Route::get('/core/tokens', [TokenApiController::class, 'index'])->name('api.core.tokens.index');
    Route::post('/core/tokens', [TokenApiController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('api.core.tokens.store');
    Route::delete('/core/tokens', [TokenApiController::class, 'destroyAll'])
        ->name('api.core.tokens.destroy-all');
    Route::delete('/core/tokens/{token}', [TokenApiController::class, 'destroy'])
        ->whereNumber('token')
        ->name('api.core.tokens.destroy');
});

/*
 * Relatórios CSP enviados sem autenticação: limitar tamanho e guardar apenas
 * campos de diagnóstico seleccionados, nunca amostras de código ou URLs privadas.
 */
Route::post('/csp-report', function (Request $request) {
    if (strlen($request->getContent()) > 16_384) {
        return response()->noContent(413);
    }

    $relatorio = json_decode($request->getContent(), true);
    $violacao = is_array($relatorio) ? ($relatorio['csp-report'] ?? null) : null;

    if (! is_array($violacao)) {
        return response()->noContent();
    }

    $campos = [];
    foreach ([
        'violated-directive',
        'effective-directive',
        'blocked-uri',
        'source-file',
        'document-uri',
        'disposition',
    ] as $campo) {
        $valor = $violacao[$campo] ?? null;

        if (is_string($valor) && $valor !== '') {
            // Remover query e fragmentos para não registar tokens ou dados privados.
            $valor = preg_replace('/[?#].*$/', '', $valor);
            $campos[$campo] = mb_substr($valor, 0, 500);
        }
    }

    foreach (['line-number', 'column-number', 'status-code'] as $campo) {
        $valor = $violacao[$campo] ?? null;

        if (is_int($valor) && $valor >= 0) {
            $campos[$campo] = $valor;
        }
    }

    // script-sample é deliberadamente excluído: pode conter código e dados sensíveis.
    if ($campos !== []) {
        Log::notice('Violação de Content Security Policy reportada pelo browser.', [
            'violacao' => $campos,
        ]);
    }

    return response()->noContent();
})->middleware('throttle:30,1')->name('api.core.csp-report');
