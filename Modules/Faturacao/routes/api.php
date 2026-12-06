<?php

use Illuminate\Support\Facades\Route;
use Modules\Faturacao\Http\Controllers\FaturaController;

/*
|--------------------------------------------------------------------------
| API versionada da Faturação
|--------------------------------------------------------------------------
| Apenas leitura nesta primeira entrega. A empresa é sempre determinada pelo
| token autenticado e pelo middleware tenant, nunca por parâmetros do cliente.
*/
Route::middleware([
    'auth:sanctum',
    'tenant',
    'papel.nao:Costureira,Engenheiro',
    'subscricao.ativa',
    'servico:faturacao',
    'throttle:api',
    'api.permissao:faturacao.acesso',
])
    ->prefix('v1/faturacao')
    ->name('api.v1.faturacao.')
    ->group(function (): void {
        Route::get('/faturas', [FaturaController::class, 'apiIndex'])
            ->name('faturas.index');
    });
