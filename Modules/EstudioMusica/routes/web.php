<?php

use Illuminate\Support\Facades\Route;
use Modules\EstudioMusica\Http\Controllers\EquipaEstudioController;
use Modules\EstudioMusica\Http\Controllers\FaixaMusicalController;
use Modules\EstudioMusica\Http\Controllers\LandingController;
use Modules\EstudioMusica\Http\Controllers\PerfilArtistaController;
use Modules\EstudioMusica\Http\Controllers\PortalClienteController;
use Modules\EstudioMusica\Http\Controllers\ProjetoMusicalController;
use Modules\EstudioMusica\Http\Controllers\ReclamacaoController;
use Modules\EstudioMusica\Http\Controllers\SalaEstudioController;
use Modules\EstudioMusica\Http\Controllers\SessaoEstudioController;
use Modules\EstudioMusica\Http\Controllers\SolicitacaoOrcamentoController;
use Modules\EstudioMusica\Http\Controllers\TermosEstudioController;
use Modules\EstudioMusica\Http\Controllers\VersaoAudioController;
use Modules\EstudioMusica\Support\PapeisEstudio;

/*
|--------------------------------------------------------------------------
| Landing page institucional pública (secção G) — sem autenticação.
|--------------------------------------------------------------------------
| A empresa vai na própria URL: Empresa não usa BelongsToTenant (é o topo
| da hierarquia de tenancy, ver o model), por isso o binding implícito
| aqui é seguro mesmo sem nenhum middleware de tenant já ter corrido.
*/
Route::prefix('estudio/{empresa}')->middleware('servico.empresa:estudio')->name('estudiomusica.landing.')->group(function () {
    Route::get('/', [LandingController::class, 'mostrar'])->name('mostrar');
    Route::post('/orcamento', [LandingController::class, 'solicitarOrcamento'])->middleware('throttle:10,1')->name('orcamento');
    Route::get('/privacidade', [LandingController::class, 'privacidade'])->name('privacidade');
    Route::post('/reclamacoes', [LandingController::class, 'registrarReclamacao'])->middleware('throttle:5,1')->name('reclamacao');
});

// Saída do marketing: ligação assinada enviada no rodapé das mensagens promocionais.
// FORA do grupo 'servico.empresa': o direito de oposição tem de funcionar sempre,
// mesmo que o estúdio entretanto tenha deixado de ter o serviço ativo.
Route::get('estudio/{empresa}/marketing/sair/{cliente}', [LandingController::class, 'cancelarMarketing'])
    ->middleware(['signed', 'throttle:30,1'])
    ->whereNumber('cliente')
    ->name('estudiomusica.landing.marketing-sair');

/*
|--------------------------------------------------------------------------
| Portal do Cliente (secção C) — autenticado por token, nunca por 'auth'.
|--------------------------------------------------------------------------
*/
Route::prefix('portal/{token}')
    ->middleware(['throttle:estudiomusica-portal', 'portal.cliente'])
    ->where(['versao' => '[0-9]+'])
    ->name('estudiomusica.portal.')
    ->group(function () {
        Route::get('/', [PortalClienteController::class, 'mostrar'])->name('mostrar');
        Route::get('/versoes/{versao}/reproduzir', [PortalClienteController::class, 'reproduzir'])->name('versoes.reproduzir');
        Route::get('/versoes/{versao}/descarregar', [PortalClienteController::class, 'descarregar'])->name('versoes.descarregar');
        Route::post('/versoes/{versao}/comentar', [PortalClienteController::class, 'comentar'])->name('versoes.comentar');
        Route::post('/versoes/{versao}/aprovar', [PortalClienteController::class, 'aprovar'])->name('versoes.aprovar');
        Route::post('/versoes/{versao}/ajustes', [PortalClienteController::class, 'solicitarAjustes'])->name('versoes.ajustes');
        Route::post('/termos/aceitar', [PortalClienteController::class, 'aceitarTermos'])->name('termos.aceitar');
    });

/*
|--------------------------------------------------------------------------
| Área autenticada da equipa — mesmo padrão de middleware que os outros
| módulos de negócio (ver Core\routes\web.php e Faturacao\routes\web.php).
|--------------------------------------------------------------------------
| Os grupos 'permission:' seguem os 3 papéis de staff da secção H do
| requisito (o 4º, Artista/Cliente, nunca aqui — vive só no Portal acima).
| Ver database/seeders/EstudioMusicaPermissoesSeeder para quem tem cada
| permissão.
*/
Route::middleware(['auth', 'tenant', 'subscricao.ativa', 'servico:estudio'])
    ->prefix('estudiomusica')
    ->name('estudiomusica.')
    // ids sempre numéricos: um {id} não numérico dava erro 500 (TypeError nos
    // controllers que recebem `int`) em vez de 404.
    ->where(['projeto' => '[0-9]+', 'versao' => '[0-9]+', 'sessao' => '[0-9]+', 'faixa' => '[0-9]+', 'sala' => '[0-9]+', 'cliente' => '[0-9]+', 'solicitacao' => '[0-9]+', 'reclamacao' => '[0-9]+'])
    ->group(function () {
        // Gestão administrativa protegida por permissões explícitas, provisionadas ao Administrador.
        Route::middleware('permission:'.PapeisEstudio::TERMOS_PUBLICAR)->prefix('termos')->name('termos.')->group(function () {
            Route::get('/', [TermosEstudioController::class, 'index'])->name('index');
            Route::post('/', [TermosEstudioController::class, 'publicar'])->name('publicar');
        });

        Route::middleware('permission:'.PapeisEstudio::EQUIPA_GERIR)->prefix('equipa')->name('equipa.')->group(function () {
            Route::get('/', [EquipaEstudioController::class, 'index'])->name('index');
            Route::post('/atribuir', [EquipaEstudioController::class, 'atribuir'])->name('atribuir');
            Route::post('/remover', [EquipaEstudioController::class, 'remover'])->name('remover');
        });

        // Leitura: qualquer membro da equipa DO ESTÚDIO (tem pelo menos uma
        // permissão do módulo — os 3 papéis de staff precisam todos de ver
        // isto). Antes bastava estar autenticado na empresa, o que expunha
        // clientes, projetos e masters de áudio a utilizadores de outros
        // serviços (ex.: um caixa do Faturação) — princípio da necessidade
        // de acesso (Lei n.º 22/11, medidas de segurança).
        // (whereNumber em projetos.show: sem isto '/projetos/criar', declarada mais
        // abaixo, seria apanhada por este wildcard com {projeto} = 'criar'.)
        Route::middleware('permission:'.implode('|', PapeisEstudio::PERMISSOES))->group(function () {
            Route::get('/salas', [SalaEstudioController::class, 'index'])->name('salas.index');
            Route::get('/projetos', [ProjetoMusicalController::class, 'index'])->name('projetos.index');
            Route::get('/projetos/{projeto}', [ProjetoMusicalController::class, 'show'])->whereNumber('projeto')->name('projetos.show');
            Route::get('/sessoes', [SessaoEstudioController::class, 'index'])->name('sessoes.index');
            Route::get('/versoes/{versao}/reproduzir', [VersaoAudioController::class, 'reproduzir'])->name('versoes.reproduzir');
            Route::get('/reclamacoes', [ReclamacaoController::class, 'index'])->name('reclamacoes.index');
        });

        // Salas e preços: Administrador e Gestor, conforme a matriz operacional.
        Route::middleware('permission:estudiomusica.gerir-salas')->group(function () {
            Route::post('/salas', [SalaEstudioController::class, 'store'])->name('salas.store');
            Route::put('/salas/{sala}', [SalaEstudioController::class, 'update'])->name('salas.update');
        });

        // Projetos e ficha do artista: Administrador, Gestor e Receção.
        Route::middleware('permission:estudiomusica.gerir-projetos')->group(function () {
            Route::get('/projetos/criar', [ProjetoMusicalController::class, 'create'])->name('projetos.criar');
            Route::post('/projetos', [ProjetoMusicalController::class, 'store'])->name('projetos.store');
            Route::put('/projetos/{projeto}/produto-fiscal', [ProjetoMusicalController::class, 'atualizarProdutoFiscal'])->whereNumber('projeto')->name('projetos.produto-fiscal');
            Route::post('/projetos/{projeto}/link-portal', [ProjetoMusicalController::class, 'gerarLinkPortal'])->name('projetos.link-portal');
            Route::put('/clientes/{cliente}/perfil-artista', [PerfilArtistaController::class, 'update'])->name('clientes.perfil-artista');
            Route::post('/versoes/{versao}/lembrete-aprovacao', [VersaoAudioController::class, 'lembrarAprovacao'])->name('versoes.lembrete-aprovacao');
            Route::post('/projetos/{projeto}/faixas', [FaixaMusicalController::class, 'store'])->name('projetos.faixas.store');
        });

        // Portfólio da landing pública: Administrador e Gestor com a permissão de marketing.
        Route::middleware('permission:estudiomusica.gerir-marketing')->group(function () {
            Route::put('/projetos/{projeto}/portfolio', [ProjetoMusicalController::class, 'atualizarPortfolio'])->whereNumber('projeto')->name('projetos.portfolio');
        });

        // Estado do projeto/faixa: Administrador, Gestor e Engenheiro (supervisão
        // operacional e acompanhamento técnico da produção).
        Route::middleware('permission:estudiomusica.atualizar-estado-projeto')->group(function () {
            Route::put('/projetos/{projeto}/estado', [ProjetoMusicalController::class, 'atualizarEstado'])->name('projetos.estado');
            Route::put('/faixas/{faixa}/estado', [FaixaMusicalController::class, 'atualizarEstado'])->name('faixas.estado');
        });

        // Faturação do projeto: Administrador, Gestor e Receção (emissão de cobranças).
        Route::middleware('permission:estudiomusica.emitir-cobranca')->group(function () {
            Route::post('/projetos/{projeto}/sinal', [ProjetoMusicalController::class, 'gerarSinal'])->name('projetos.sinal');
            Route::post('/projetos/{projeto}/saldo-final', [ProjetoMusicalController::class, 'gerarSaldoFinal'])->name('projetos.saldo-final');
            Route::post('/projetos/{projeto}/recibos', [ProjetoMusicalController::class, 'registrarPagamento'])->name('projetos.recibos');
        });

        // Sessões e pedidos de orçamento recebidos: Administrador, Gestor e Receção.
        Route::middleware('permission:estudiomusica.gerir-sessoes')->group(function () {
            Route::post('/sessoes', [SessaoEstudioController::class, 'store'])->name('sessoes.store');
            Route::put('/sessoes/{sessao}/reagendar', [SessaoEstudioController::class, 'reagendar'])->name('sessoes.reagendar');
            Route::delete('/sessoes/{sessao}', [SessaoEstudioController::class, 'cancelar'])->name('sessoes.cancelar');
            Route::get('/solicitacoes', [SolicitacaoOrcamentoController::class, 'index'])->name('solicitacoes.index');
            Route::put('/solicitacoes/{solicitacao}/estado', [SolicitacaoOrcamentoController::class, 'atualizarEstado'])->name('solicitacoes.estado');
            Route::post('/solicitacoes/{solicitacao}/converter', [SolicitacaoOrcamentoController::class, 'converter'])->name('solicitacoes.converter');
            Route::put('/reclamacoes/{reclamacao}', [ReclamacaoController::class, 'atualizar'])->name('reclamacoes.atualizar');
        });

        // Check-in/out: Administrador, Gestor e Receção.
        Route::middleware('permission:estudiomusica.checkin-checkout')->group(function () {
            Route::post('/sessoes/{sessao}/check-in', [SessaoEstudioController::class, 'checkIn'])->name('sessoes.check-in');
            Route::post('/sessoes/{sessao}/check-out', [SessaoEstudioController::class, 'checkOut'])->name('sessoes.check-out');
            // Repete a fatura por hora de uma sessão já concluída (quando o check-out não a pôde emitir).
            Route::post('/sessoes/{sessao}/faturar', [SessaoEstudioController::class, 'faturar'])->name('sessoes.faturar');
        });

        // Upload de áudio: Administrador + Engenheiro.
        Route::middleware('permission:estudiomusica.upload-audio')->group(function () {
            Route::post('/faixas/{faixa}/versoes', [VersaoAudioController::class, 'store'])->name('faixas.versoes.store');
        });
    });
