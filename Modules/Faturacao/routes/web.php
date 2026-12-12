<?php

use Illuminate\Support\Facades\Route;
use Modules\Faturacao\Http\Controllers\ClienteController;
use Modules\Faturacao\Http\Controllers\CompraController;
use Modules\Faturacao\Http\Controllers\FaturaController;
use Modules\Faturacao\Http\Controllers\FornecedorController;
use Modules\Faturacao\Http\Controllers\NotaController;
use Modules\Faturacao\Http\Controllers\OrcamentoController;
use Modules\Faturacao\Http\Controllers\PainelFaturacaoController;
use Modules\Faturacao\Http\Controllers\ProdutoController;
use Modules\Faturacao\Http\Controllers\ReciboController;
use Modules\Faturacao\Http\Controllers\SafTExportController;
use Modules\Faturacao\Http\Controllers\StockController;

/*
| Acesso autenticado, tenant, subscrição e serviço ativo. A autorização da
| Faturação é feita por permissões explícitas provisionadas pelo Core.
| Durante o grace period, a emissão continua bloqueada no serviço fiscal.
*/
Route::middleware(['auth', 'tenant', 'papel.nao:Costureira,Engenheiro', 'subscricao.ativa', 'servico:faturacao', 'permission:faturacao.acesso'])
    ->prefix('faturacao')
    ->name('faturacao.')
    ->group(function () {
        Route::get('/', PainelFaturacaoController::class)->name('painel');
        Route::get('/orcamentos', [OrcamentoController::class, 'index'])->name('orcamentos.index');
        Route::get('/orcamentos/criar', [OrcamentoController::class, 'criar'])->name('orcamentos.criar');
        Route::get('/orcamentos/{orcamento}/editar', [OrcamentoController::class, 'editar'])->whereNumber('orcamento')->name('orcamentos.editar');
        Route::put('/orcamentos/{orcamento}', [OrcamentoController::class, 'atualizar'])->whereNumber('orcamento')->middleware('throttle:30,1')->name('orcamentos.atualizar');
        Route::get('/orcamentos/{orcamento}', [OrcamentoController::class, 'mostrar'])->whereNumber('orcamento')->name('orcamentos.mostrar');
        Route::post('/orcamentos', [OrcamentoController::class, 'guardar'])->middleware('throttle:30,1')->name('orcamentos.guardar');
        Route::post('/orcamentos/{orcamento}/duplicar', [OrcamentoController::class, 'duplicar'])->whereNumber('orcamento')->middleware('throttle:20,1')->name('orcamentos.duplicar');
        Route::patch('/orcamentos/{orcamento}/estado', [OrcamentoController::class, 'estado'])->whereNumber('orcamento')->middleware(['permission:faturacao.orcamentos.supervisionar', 'throttle:30,1'])->name('orcamentos.estado');
        Route::post('/orcamentos/{orcamento}/converter', [OrcamentoController::class, 'converter'])->whereNumber('orcamento')->middleware(['permission:faturacao.orcamentos.supervisionar', 'throttle:10,1'])->name('orcamentos.converter');

        // Operador pode consultar fornecedores e preparar compras em rascunho.
        Route::middleware('permission:faturacao.compras.preparar')->group(function () {
            Route::get('/fornecedores', [FornecedorController::class, 'index'])->name('fornecedores.index');
            Route::get('/compras', [CompraController::class, 'index'])->name('compras.index');
            Route::get('/compras/criar', [CompraController::class, 'criar'])->name('compras.criar');
            Route::post('/compras', [CompraController::class, 'guardar'])->middleware('throttle:20,1')->name('compras.guardar');
            Route::get('/compras/{compra}', [CompraController::class, 'mostrar'])->whereNumber('compra')->name('compras.mostrar');
        });

        // Gestão de fornecedores, receção, cancelamento e pagamentos são do Gestor/Admin.
        Route::middleware('permission:faturacao.compras.gerir')->group(function () {
            Route::post('/fornecedores', [FornecedorController::class, 'guardar'])->middleware('throttle:20,1')->name('fornecedores.store');
            Route::put('/fornecedores/{fornecedor}', [FornecedorController::class, 'atualizar'])->whereNumber('fornecedor')->middleware('throttle:20,1')->name('fornecedores.update');
            Route::patch('/fornecedores/{fornecedor}/estado', [FornecedorController::class, 'alternarEstado'])->whereNumber('fornecedor')->middleware('throttle:20,1')->name('fornecedores.estado');
            Route::post('/compras/{compra}/receber', [CompraController::class, 'receber'])->whereNumber('compra')->middleware('throttle:10,1')->name('compras.receber');
            Route::post('/compras/{compra}/cancelar', [CompraController::class, 'cancelar'])->whereNumber('compra')->middleware('throttle:10,1')->name('compras.cancelar');
            Route::post('/compras/{compra}/pagamentos', [CompraController::class, 'pagar'])->whereNumber('compra')->middleware('throttle:20,1')->name('compras.pagamentos.store');
        });

        Route::get('/clientes', [ClienteController::class, 'index'])->name('clientes.index');
        Route::get('/clientes/{cliente}/conta-corrente', [ClienteController::class, 'contaCorrente'])->whereNumber('cliente')->middleware('permission:faturacao.documentos.ver')->name('clientes.conta-corrente');
        Route::post('/clientes', [ClienteController::class, 'store'])->name('clientes.store');
        Route::put('/clientes/{cliente}/saft', [ClienteController::class, 'atualizarDadosSafT'])->whereNumber('cliente')->middleware('permission:faturacao.catalogo.gerir')->name('clientes.saft.update');

        Route::get('/produtos', [ProdutoController::class, 'index'])->name('produtos.index');

        Route::middleware('permission:faturacao.stock.movimentar')->group(function () {
            Route::get('/stock', [StockController::class, 'index'])->name('stock.index');
            Route::post('/stock/movimentos', [StockController::class, 'store'])->middleware('throttle:30,1')->name('stock.store');
        });
        Route::middleware('permission:faturacao.catalogo.gerir')->group(function () {
            Route::post('/produtos', [ProdutoController::class, 'store'])->name('produtos.store');
            Route::put('/produtos/{produto}/saft', [ProdutoController::class, 'atualizarDadosSafT'])->whereNumber('produto')->name('produtos.saft.update');
            Route::post('/produtos/categorias', [ProdutoController::class, 'storeCategoria'])->name('produtos.categorias.store');
        });

        Route::get('/faturas', [FaturaController::class, 'index'])->name('faturas.index');
        Route::get('/faturas/criar', [FaturaController::class, 'criar'])->name('faturas.criar');
        Route::post('/faturas', [FaturaController::class, 'guardar'])->name('faturas.guardar');
        Route::get('/faturas/{fatura}', [FaturaController::class, 'mostrar'])->whereNumber('fatura')->name('faturas.mostrar');
        Route::get('/faturas/{fatura}/editar', [FaturaController::class, 'editar'])->whereNumber('fatura')->name('faturas.editar');
        Route::put('/faturas/{fatura}', [FaturaController::class, 'atualizar'])->whereNumber('fatura')->name('faturas.atualizar');
        Route::delete('/faturas/{fatura}', [FaturaController::class, 'eliminar'])
            ->whereNumber('fatura')->middleware('throttle:20,1')->name('faturas.eliminar');

        // Notas de crédito/débito: o rascunho é livre (como nas faturas); emitir é de Administrador.
        Route::get('/notas', [NotaController::class, 'index'])->middleware('permission:faturacao.fiscal.gerir')->name('notas.index');
        Route::get('/notas/criar', [NotaController::class, 'criar'])->middleware('permission:faturacao.fiscal.gerir')->name('notas.criar');
        Route::post('/notas', [NotaController::class, 'guardar'])->middleware(['permission:faturacao.fiscal.gerir', 'throttle:30,1'])->name('notas.guardar');
        Route::get('/notas/{nota}', [NotaController::class, 'mostrar'])->whereNumber('nota')->middleware('permission:faturacao.fiscal.gerir')->name('notas.mostrar');
        Route::delete('/notas/{nota}', [NotaController::class, 'eliminar'])
            ->whereNumber('nota')->middleware(['permission:faturacao.fiscal.gerir', 'throttle:20,1'])->name('notas.eliminar');

        Route::middleware('permission:faturacao.documentos.ver')->group(function () {
            Route::get('/recibos', [ReciboController::class, 'index'])->name('recibos.index');
            Route::get('/recibos/{recibo}', [ReciboController::class, 'mostrar'])->whereNumber('recibo')->name('recibos.mostrar');
        });

        Route::middleware('permission:faturacao.documentos.emitir')->group(function () {
            Route::post('/faturas/{fatura}/emitir', [FaturaController::class, 'emitir'])
                ->whereNumber('fatura')->middleware('throttle:20,1')->name('faturas.emitir');
            Route::get('/recibos/criar', [ReciboController::class, 'criar'])->name('recibos.criar');
            Route::post('/recibos', [ReciboController::class, 'guardar'])->middleware('throttle:20,1')->name('recibos.guardar');
        });

        Route::middleware('permission:faturacao.fiscal.gerir')->group(function () {
            Route::post('/faturas/{fatura}/anular', [FaturaController::class, 'anular'])
                ->whereNumber('fatura')->middleware('throttle:10,1')->name('faturas.anular');

            Route::post('/faturas/{fatura}/corrigir', [FaturaController::class, 'corrigir'])
                ->whereNumber('fatura')->middleware('throttle:10,1')->name('faturas.corrigir');

            Route::post('/notas/{nota}/emitir', [NotaController::class, 'emitir'])
                ->whereNumber('nota')->middleware('throttle:20,1')->name('notas.emitir');

            Route::post('/notas/{nota}/evidencias-adquirente', [NotaController::class, 'registarEvidenciaAdquirente'])
                ->whereNumber('nota')->middleware('throttle:20,1')->name('notas.evidencias-adquirente.store');
            Route::get('/notas/{nota}/evidencias-adquirente/{evidencia}/ficheiro', [NotaController::class, 'descarregarEvidenciaAdquirente'])
                ->whereNumber('nota')->whereNumber('evidencia')->name('notas.evidencias-adquirente.ficheiro');

            Route::get('/saft', [SafTExportController::class, 'criar'])->name('saft.criar');
            Route::post('/saft', [SafTExportController::class, 'despachar'])->middleware('throttle:3,1')->name('saft.despachar');
            Route::get('/saft/{ficheiro}', [SafTExportController::class, 'descarregar'])
                ->where('ficheiro', '[A-Za-z0-9_\-\.]+')->name('saft.descarregar');
        });
    });
