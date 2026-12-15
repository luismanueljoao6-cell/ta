<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Vite;
use Tests\TestCase;

class CabecalhosDeSegurancaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_as_paginas_web_levam_os_cabecalhos_basicos(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()')
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_csp_esta_ativa_em_report_only_por_omissao_sem_permitir_inline_scripts(): void
    {
        $resposta = $this->get('/login')->assertOk();

        $politica = $resposta->headers->get('Content-Security-Policy-Report-Only');

        $this->assertNotNull($politica);
        $this->assertStringContainsString('private', (string) $resposta->headers->get('Cache-Control'));
        $this->assertStringContainsString("default-src 'self'", $politica);
        $this->assertStringContainsString("object-src 'none'", $politica);
        $this->assertStringContainsString("frame-src 'self' https://www.youtube.com https://open.spotify.com", $politica);
        $this->assertStringContainsString("script-src 'nonce-", $politica);
        $this->assertStringContainsString("'strict-dynamic'", $politica);
        $this->assertStringContainsString("script-src-attr 'none'", $politica);
        $this->assertStringContainsString("style-src-attr 'none'", $politica);
        $this->assertStringContainsString("style-src 'self' 'nonce-", $politica);
        preg_match("/script-src 'nonce-([^']+)' 'strict-dynamic'/", $politica, $correspondenciaNonce);
        $this->assertSame(Vite::cspNonce(), $correspondenciaNonce[1] ?? null);
        $this->assertStringNotContainsString('cdn.jsdelivr.net', $politica);
        $this->assertStringNotContainsString("'unsafe-inline'", $politica);
        $this->assertStringNotContainsString("'unsafe-eval'", $politica);
        $this->assertStringContainsString('report-uri /api/csp-report', $politica);
        $this->assertFalse($resposta->headers->has('Content-Security-Policy'));
    }

    public function test_nonce_csp_e_novo_em_cada_resposta(): void
    {
        $this->get('/login')->assertOk();
        $primeiroNonce = Vite::cspNonce();

        $this->get('/login')->assertOk();
        $segundoNonce = Vite::cspNonce();

        $this->assertNotNull($primeiroNonce);
        $this->assertNotNull($segundoNonce);
        $this->assertNotSame($primeiroNonce, $segundoNonce);
    }

    public function test_pagina_publica_inicial_recebe_csp_report_only(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertHeader('Content-Security-Policy-Report-Only')
            ->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_endpoint_de_relatorios_csp_aceita_e_regista_violacoes_sem_expor_payload_completo(): void
    {
        Log::shouldReceive('notice')
            ->once()
            ->withArgs(fn ($mensagem, $contexto) => $mensagem === 'Violação de Content Security Policy reportada pelo browser.'
                && $contexto['violacao']['violated-directive'] === 'script-src'
                && $contexto['violacao']['blocked-uri'] === 'https://exemplo.test/recurso');

        $this->postJson('/api/csp-report', [
            'csp-report' => [
                'violated-directive' => 'script-src',
                'blocked-uri' => 'https://exemplo.test/recurso?token=nao-registar#fragmento',
                'document-uri' => 'https://app.test/pagina?informacao=privada',
                'script-sample' => 'conteudo que nao deve ser registado',
            ],
        ])->assertNoContent();
    }

    public function test_endpoint_csp_aceita_o_content_type_enviado_pelo_navegador(): void
    {
        Log::shouldReceive('notice')
            ->once()
            ->withArgs(fn ($mensagem, $contexto) => $mensagem === 'Violação de Content Security Policy reportada pelo browser.'
                && $contexto['violacao']['violated-directive'] === 'style-src'
                && $contexto['violacao']['blocked-uri'] === 'https://cdn.exemplo.test/estilo.css');

        $corpo = json_encode([
            'csp-report' => [
                'violated-directive' => 'style-src',
                'blocked-uri' => 'https://cdn.exemplo.test/estilo.css?segredo=nao-registar',
            ],
        ], JSON_THROW_ON_ERROR);

        $this->call('POST', '/api/csp-report', [], [], [], [
            'CONTENT_TYPE' => 'application/csp-report',
        ], $corpo)->assertNoContent();
    }

    public function test_endpoint_csp_ignora_payloads_invalidos_e_limita_tamanho(): void
    {
        $this->postJson('/api/csp-report', ['outro-formato' => []])->assertNoContent();

        $this->call('POST', '/api/csp-report', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], str_repeat('x', 16_385))->assertStatus(413);
    }

    public function test_endpoint_csp_nao_regista_json_malformado_ou_estrutura_desconhecida(): void
    {
        Log::shouldReceive('notice')->never();

        $this->call('POST', '/api/csp-report', [], [], [], [
            'CONTENT_TYPE' => 'application/csp-report',
        ], '{json-invalido')->assertNoContent();

        $this->call('POST', '/api/csp-report', [], [], [], [
            'CONTENT_TYPE' => 'application/csp-report',
        ], json_encode(['formato-desconhecido' => []], JSON_THROW_ON_ERROR))
            ->assertNoContent();
    }

    public function test_layout_core_nao_emite_script_inline_para_inicializar_tema(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertSame(
            0,
            preg_match('/<script(?![^>]*\\bsrc\\s*=)[^>]*>/i', $html),
            'O layout Core não deve emitir blocos script inline.'
        );
    }

    public function test_tema_e_inicializado_por_script_externo_antes_dos_estilos(): void
    {
        $layout = File::get(base_path('Modules/Core/resources/views/layouts/app.blade.php'));
        $script = base_path('public/js/core-theme.js');

        $posicaoScript = strpos($layout, 'js/core-theme.js');
        $posicaoEstilos = strpos($layout, "@vite(['Modules/Core/resources/css/app.css'");

        $this->assertFileExists($script);
        $this->assertNotFalse($posicaoScript);
        $this->assertNotFalse($posicaoEstilos);
        $this->assertLessThan($posicaoEstilos, $posicaoScript);
        $this->assertStringNotContainsString('aplicarTemaInicial', File::get(base_path('resources/js/app.js')));

        $html = $this->get('/login')->assertOk()->getContent();
        $this->assertStringNotContainsString('cdn.jsdelivr.net', $html);
        $this->assertStringContainsString('js/core-theme.js', $html);
        preg_match('/<script\\b[^>]*core-theme\\.js[^>]*nonce="([^"]+)"/i', $html, $scriptComNonce);
        $this->assertSame(Vite::cspNonce(), $scriptComNonce[1] ?? null);

        $javascript = File::get(base_path('resources/js/app.js'));
        $this->assertStringContainsString("const chaveTema = 'tema';", $javascript);
        $this->assertStringContainsString('setItem(chaveTema,', $javascript);

        $this->assertStringContainsString('@if (! $rotaSemAlpine)', $layout);
        $this->assertStringNotContainsString('x-data=', $layout);
        $this->assertStringContainsString('data-core-menu', $layout);
        $this->assertStringContainsString('data-core-menu-open', File::get(base_path('Modules/Core/resources/views/partials/header.blade.php')));
        $this->assertStringContainsString('inicializarMenuCore', $javascript);
        $this->assertStringContainsString('inicializarSelecaoServicos', $javascript);
        $this->assertStringContainsString('inicializarConvitesCore', $javascript);
    }

    public function test_registo_preserva_a_selecao_dinamica_dos_servicos(): void
    {
        $registo = File::get(base_path('Modules/Core/resources/views/auth/registo.blade.php'));

        $this->assertStringContainsString('data-core-servicos', $registo);
        $this->assertStringContainsString('data-core-servico=', $registo);
        $this->assertStringNotContainsString('x-effect=', $registo);
        $this->assertStringNotContainsString('x-model=', $registo);
        $this->assertStringContainsString('caixaFaturacao.checked = true', File::get(base_path('resources/js/app.js')));
    }

    public function test_views_core_nao_usam_scripts_handlers_ou_estilos_inline(): void
    {
        $diretorio = base_path('Modules/Core/resources/views');

        foreach (File::allFiles($diretorio) as $ficheiro) {
            $conteudo = File::get($ficheiro->getPathname());
            $origem = $ficheiro->getRelativePathname();

            $this->assertSame(
                0,
                preg_match('/<script\\b(?![^>]*\\bsrc\\s*=)[^>]*>/i', $conteudo),
                "Foi encontrado um script inline em {$origem}."
            );

            $this->assertSame(
                0,
                preg_match('/\\sstyle\\s*=/i', $conteudo),
                "Foi encontrado um atributo style inline em {$origem}."
            );

            $this->assertSame(
                0,
                preg_match('/\\son[a-z]+\\s*=/i', $conteudo),
                "Foi encontrado um handler HTML inline em {$origem}."
            );

            $this->assertSame(
                0,
                preg_match('/\\s(?:x-[a-z-]+|@[a-z]+|:[a-z-]+)\\s*=/i', $conteudo),
                "Foi encontrada uma diretiva Alpine ou expressão dinâmica inline em {$origem}."
            );

            $this->assertSame(
                0,
                preg_match('~(?:href|src)\\s*=\\s*(?:"|\\x27)\\s*javascript:~i', $conteudo),
                "Foi encontrada uma URL javascript: em {$origem}."
            );
        }
    }

    public function test_views_armazem_nao_usam_codigo_inline_nem_diretivas_alpine(): void
    {
        $diretorio = base_path('Modules/Armazem/resources/views');

        foreach (File::allFiles($diretorio) as $ficheiro) {
            $conteudo = File::get($ficheiro->getPathname());
            $origem = $ficheiro->getRelativePathname();

            $this->assertSame(
                0,
                preg_match('/<script\\b(?![^>]*\\bsrc\\s*=)[^>]*>/i', $conteudo),
                "Foi encontrado um script inline em Armazem/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\sstyle\\s*=/i', $conteudo),
                "Foi encontrado um atributo style inline em Armazem/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\son[a-z]+\\s*=/i', $conteudo),
                "Foi encontrado um handler HTML inline em Armazem/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\s(?:x-[a-z-]+|@[a-z]+|:[a-z-]+)\\s*=/i', $conteudo),
                "Foi encontrada uma diretiva Alpine em Armazem/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('~(?:href|src)\\s*=\\s*(?:"|\\x27)\\s*javascript:~i', $conteudo),
                "Foi encontrada uma URL javascript: em Armazem/{$origem}."
            );
        }

        $vista = File::get(base_path('Modules/Armazem/resources/views/transferencias/index.blade.php'));
        $javascript = File::get(base_path('resources/js/app.js'));

        $this->assertStringContainsString('data-armazem-linha-template', $vista);
        $this->assertStringContainsString('data-armazem-adicionar-linha', $vista);
        $this->assertStringContainsString('dataset.confirmar', $javascript);
        $this->assertStringNotContainsString('@json($produtos', $vista);
        $this->assertStringContainsString('function inicializarLinhasTransferenciaArmazem()', $javascript);
    }

    public function test_views_atelier_nao_usam_codigo_inline_nem_diretivas_alpine(): void
    {
        $diretorio = base_path('Modules/Atelier/resources/views');

        foreach (File::allFiles($diretorio) as $ficheiro) {
            $conteudo = File::get($ficheiro->getPathname());
            $origem = $ficheiro->getRelativePathname();

            $this->assertSame(
                0,
                preg_match('/<script\\b(?![^>]*\\bsrc\\s*=)[^>]*>/i', $conteudo),
                "Script inline em Atelier/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\sstyle\\s*=/i', $conteudo),
                "Style inline em Atelier/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\son[a-z]+\\s*=/i', $conteudo),
                "Handler inline em Atelier/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\s(?:x-[a-z-]+|@[a-z]+|:[a-z-]+)\\s*=/i', $conteudo),
                "Directiva Alpine em Atelier/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('~(?:href|src)\\s*=\\s*(?:"|\\x27)\\s*javascript:~i', $conteudo),
                "URL javascript: em Atelier/{$origem}."
            );
        }

        $landing = File::get(base_path('Modules/Atelier/resources/views/landing/mostrar.blade.php'));
        $pedido = File::get(base_path('Modules/Atelier/resources/views/pedidos/criar.blade.php'));
        $perfil = File::get(base_path('Modules/Atelier/resources/views/perfil/editar.blade.php'));
        $javascript = File::get(base_path('resources/js/app.js'));

        $this->assertStringNotContainsString('alpinejs@', $landing);
        $this->assertStringContainsString('data-atelier-template', $pedido);
        $this->assertStringContainsString('data-atelier-template', $perfil);
        $this->assertStringContainsString('inicializarColecoesAtelier();', $javascript);
        $this->assertStringContainsString('inicializarFiltroPortfolioAtelier();', $javascript);
    }

    public function test_layout_partilhado_nao_carrega_alpine_nas_rotas_do_atelier(): void
    {
        Route::middleware('web')
            ->get('/_teste/atelier-sem-alpine', fn () => response()->view('core::layouts.app'))
            ->name('atelier.teste');

        $html = $this->get('/_teste/atelier-sem-alpine')->assertOk()->getContent();

        $this->assertStringNotContainsString('cdn.jsdelivr.net/npm/alpinejs@3.14.9/dist/cdn.min.js', $html);
    }

    public function test_layout_partilhado_nao_carrega_alpine_nas_rotas_do_armazem(): void
    {
        Route::middleware('web')
            ->get('/_teste/armazem-sem-alpine', fn () => response()->view('core::layouts.app'))
            ->name('armazem.teste');

        $html = $this->get('/_teste/armazem-sem-alpine')->assertOk()->getContent();

        $this->assertStringNotContainsString('cdn.jsdelivr.net/npm/alpinejs@3.14.9/dist/cdn.min.js', $html);
    }

    public function test_rotas_core_com_nomes_reservados_do_laravel_recebem_csp_enforce(): void
    {
        $this->get('/esqueci-palavra-passe')
            ->assertOk()
            ->assertHeader('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_modo_report_only_continua_disponivel_para_diagnostico(): void
    {
        config(['core.seguranca.csp_modo' => 'report-only']);

        $this->get('/login')
            ->assertOk()
            ->assertHeader('Content-Security-Policy-Report-Only')
            ->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_csp_cobre_rotas_web_sem_prefixo_de_modulo(): void
    {
        config(['core.seguranca.csp_modo' => 'enforce']);

        Route::middleware('web')
            ->get('/_teste/atelier', fn () => response('ok'))
            ->name('outro.painel');

        $this->get('/_teste/atelier')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_rotas_atelier_e_armazem_recebem_csp_enforce(): void
    {
        config(['core.seguranca.csp_modo' => 'enforce']);

        Route::middleware('web')
            ->get('/_teste/atelier-csp', fn () => response('ok'))
            ->name('atelier.painel');
        Route::middleware('web')
            ->get('/_teste/armazem-csp', fn () => response('ok'))
            ->name('armazem.painel');

        foreach (['atelier', 'armazem'] as $modulo) {
            $this->get("/_teste/{$modulo}-csp")
                ->assertOk()
                ->assertHeader('Content-Security-Policy')
                ->assertHeaderMissing('Content-Security-Policy-Report-Only');
        }
    }

    public function test_modo_off_continua_a_desligar_csp_nos_modulos_migrados(): void
    {
        config(['core.seguranca.csp_modo' => 'off']);

        Route::middleware('web')
            ->get('/_teste/armazem-csp-off', fn () => response('ok'))
            ->name('armazem.painel-off');

        $this->get('/_teste/armazem-csp-off')
            ->assertOk()
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_views_faturacao_nao_usam_codigo_inline_nem_diretivas_alpine(): void
    {
        $diretorio = base_path('Modules/Faturacao/resources/views');

        foreach (File::allFiles($diretorio) as $ficheiro) {
            $conteudo = File::get($ficheiro->getPathname());
            $origem = $ficheiro->getRelativePathname();

            $this->assertSame(
                0,
                preg_match('/<script\\b(?![^>]*\\bsrc\\s*=)[^>]*>/i', $conteudo),
                "Script inline em Faturacao/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/<style\\b/i', $conteudo),
                "Bloco style inline em Faturacao/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\sstyle\\s*=/i', $conteudo),
                "Atributo style inline em Faturacao/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\son[a-z]+\\s*=/i', $conteudo),
                "Handler HTML inline em Faturacao/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\s(?:x-[a-z-]+|@[a-z]+|:[a-z-]+)\\s*=/i', $conteudo),
                "Directiva Alpine em Faturacao/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('~(?:href|src)\s*=\s*["\x27]\s*javascript:~i', $conteudo),
                "URL javascript: em Faturacao/{$origem}."
            );
        }
    }

    public function test_layout_partilhado_nao_carrega_alpine_nas_rotas_faturacao(): void
    {
        Route::middleware('web')
            ->get('/_teste/faturacao-sem-alpine', fn () => response()->view('core::layouts.app'))
            ->name('faturacao.teste');

        $html = $this->get('/_teste/faturacao-sem-alpine')->assertOk()->getContent();

        $this->assertStringNotContainsString('cdn.jsdelivr.net/npm/alpinejs@3.14.9/dist/cdn.min.js', $html);
    }

    public function test_rotas_faturacao_recebem_csp_enforce(): void
    {
        config(['core.seguranca.csp_modo' => 'enforce']);

        Route::middleware('web')
            ->get('/_teste/faturacao-csp', fn () => response('ok'))
            ->name('faturacao.painel');

        $resposta = $this->get('/_teste/faturacao-csp')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');

        $this->assertStringContainsString(
            "script-src 'nonce-",
            $resposta->headers->get('Content-Security-Policy')
        );
    }

    public function test_modo_csp_invalido_recua_para_report_only(): void
    {
        config(['core.seguranca.csp_modo' => 'valor-invalido']);

        $this->get('/login')
            ->assertOk()
            ->assertHeader('Content-Security-Policy-Report-Only');
    }

    public function test_csp_pode_ser_desligada_explicitamente(): void
    {
        config(['core.seguranca.csp_modo' => 'off']);

        $this->get('/login')
            ->assertOk()
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_csp_pode_ser_promovida_para_enforce_por_configuracao(): void
    {
        config(['core.seguranca.csp_modo' => 'enforce']);

        $resposta = $this->get('/login')->assertOk();

        $this->assertTrue($resposta->headers->has('Content-Security-Policy'));
        $this->assertFalse($resposta->headers->has('Content-Security-Policy-Report-Only'));
    }

    public function test_hsts_so_aparece_sobre_https(): void
    {
        $this->get('https://localhost/login')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_nao_substitui_um_cabecalho_que_a_resposta_ja_tem(): void
    {
        Route::middleware('web')->get('/_teste/referrer', fn () => response('ok', 200, [
            'Referrer-Policy' => 'no-referrer',
        ]));

        $this->get('/_teste/referrer')
            ->assertOk()
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_nao_substitui_uma_csp_ja_definida_pela_resposta(): void
    {
        Route::middleware('web')->get('/_teste/csp', fn () => response('ok', 200, [
            'Content-Security-Policy-Report-Only' => "default-src 'none'",
        ]));

        $this->get('/_teste/csp')
            ->assertOk()
            ->assertHeader('Content-Security-Policy-Report-Only', "default-src 'none'");
    }

    public function test_pode_ser_desligado_por_configuracao(): void
    {
        config(['core.seguranca.cabecalhos' => false]);

        $this->get('/login')
            ->assertOk()
            ->assertHeaderMissing('X-Frame-Options')
            ->assertHeaderMissing('X-Content-Type-Options')
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_views_estudiomusica_nao_usam_codigo_inline_nem_diretivas_alpine(): void
    {
        $diretorio = base_path('Modules/EstudioMusica/resources/views');

        foreach (File::allFiles($diretorio) as $ficheiro) {
            $conteudo = File::get($ficheiro->getPathname());
            $origem = $ficheiro->getRelativePathname();

            $this->assertSame(
                0,
                preg_match('/<script\\b(?![^>]*\\bsrc\\s*=)[^>]*>/i', $conteudo),
                "Script inline em EstudioMusica/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/<style\\b/i', $conteudo),
                "Bloco style inline em EstudioMusica/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\sstyle\\s*=/i', $conteudo),
                "Atributo style inline em EstudioMusica/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\son[a-z]+\\s*=/i', $conteudo),
                "Handler HTML inline em EstudioMusica/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\s(?:x-[a-z-]+|@[a-z]+|:[a-z-]+)\\s*=/i', $conteudo),
                "Directiva Alpine em EstudioMusica/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('~(?:href|src)\\s*=\\s*(?:"|\\x27)\\s*javascript:~i', $conteudo),
                "URL javascript: em EstudioMusica/{$origem}."
            );
        }

        $portal = File::get(base_path('Modules/EstudioMusica/resources/views/portal/mostrar.blade.php'));
        $projeto = File::get(base_path('Modules/EstudioMusica/resources/views/projetos/criar.blade.php'));
        $salas = File::get(base_path('Modules/EstudioMusica/resources/views/salas/index.blade.php'));
        $sessoes = File::get(base_path('Modules/EstudioMusica/resources/views/sessoes/index.blade.php'));
        $layoutPublico = File::get(base_path('Modules/EstudioMusica/resources/views/layouts/publico.blade.php'));
        $javascript = File::get(base_path('resources/js/app.js'));

        $this->assertStringContainsString('data-estudio-audio', $portal);
        $this->assertStringContainsString('data-estudio-tempo', $portal);
        $this->assertStringContainsString('data-estudio-tipo-cobranca', $projeto);
        $this->assertStringContainsString('data-estudio-formulario', $salas);
        $this->assertStringContainsString('data-estudio-formulario', $sessoes);
        $this->assertStringNotContainsString('alpinejs@', $layoutPublico);
        $this->assertStringContainsString('resources/js/app.js', $layoutPublico);
        $this->assertStringContainsString('inicializarInteracoesEstudioMusica();', $javascript);
    }

    public function test_layout_partilhado_nao_carrega_alpine_nas_rotas_estudiomusica(): void
    {
        Route::middleware('web')
            ->get('/_teste/estudiomusica-sem-alpine', fn () => response()->view('core::layouts.app'))
            ->name('estudiomusica.teste');

        $html = $this->get('/_teste/estudiomusica-sem-alpine')->assertOk()->getContent();

        $this->assertStringNotContainsString('cdn.jsdelivr.net/npm/alpinejs@3.14.9/dist/cdn.min.js', $html);
    }

    public function test_rotas_estudiomusica_recebem_csp_enforce(): void
    {
        config(['core.seguranca.csp_modo' => 'enforce']);

        Route::middleware('web')
            ->get('/_teste/estudiomusica-csp', fn () => response('ok'))
            ->name('estudiomusica.painel');

        $this->get('/_teste/estudiomusica-csp')
            ->assertOk()
            ->assertHeader('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_views_subscricoes_nao_usam_codigo_inline_nem_diretivas_alpine(): void
    {
        $diretorio = base_path('Modules/Subscricoes/resources/views');

        foreach (File::allFiles($diretorio) as $ficheiro) {
            $conteudo = File::get($ficheiro->getPathname());
            $origem = $ficheiro->getRelativePathname();

            $this->assertSame(
                0,
                preg_match('/<script\b(?![^>]*\bsrc\s*=)[^>]*>/i', $conteudo),
                "Script inline em Subscricoes/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/<style\b/i', $conteudo),
                "Bloco style inline em Subscricoes/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\sstyle\s*=/i', $conteudo),
                "Atributo style inline em Subscricoes/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\son[a-z]+\s*=/i', $conteudo),
                "Handler HTML inline em Subscricoes/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\s(?:x-[a-z-]+|@[a-z]+|:[a-z-]+)\s*=/i', $conteudo),
                "Directiva Alpine em Subscricoes/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match("~(?:href|src)\\s*=\\s*[\"']\\s*javascript:~i", $conteudo),
                "URL javascript: em Subscricoes/{$origem}."
            );
        }

        $pendente = File::get(base_path('Modules/Subscricoes/resources/views/subscricao/pendente.blade.php'));
        $javascript = File::get(base_path('resources/js/app.js'));

        $this->assertStringContainsString('data-subscricao-pagamento', $pendente);
        $this->assertStringContainsString('data-subscricao-copiar', $pendente);
        $this->assertStringNotContainsString('@js(', $pendente);
        $this->assertStringContainsString('inicializarInteracoesSubscricoes();', $javascript);
    }

    public function test_layout_partilhado_nao_carrega_alpine_nas_rotas_subscricoes(): void
    {
        Route::middleware('web')
            ->get('/_teste/subscricoes-sem-alpine', fn () => response()->view('core::layouts.app'))
            ->name('subscricoes.teste');

        $html = $this->get('/_teste/subscricoes-sem-alpine')->assertOk()->getContent();

        $this->assertStringNotContainsString('cdn.jsdelivr.net/npm/alpinejs@3.14.9/dist/cdn.min.js', $html);
    }

    public function test_rotas_subscricoes_recebem_csp_enforce(): void
    {
        config(['core.seguranca.csp_modo' => 'enforce']);

        Route::middleware('web')
            ->get('/_teste/subscricoes-csp', fn () => response('ok'))
            ->name('subscricoes.painel');

        $this->get('/_teste/subscricoes-csp')
            ->assertOk()
            ->assertHeader('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_todas_as_tags_script_manualmente_emitidas_tem_nonce(): void
    {
        $diretorios = [
            base_path('resources/views'),
            base_path('Modules/Core/resources/views'),
            base_path('Modules/Faturacao/resources/views'),
            base_path('Modules/Atelier/resources/views'),
            base_path('Modules/EstudioMusica/resources/views'),
            base_path('Modules/Armazem/resources/views'),
            base_path('Modules/Subscricoes/resources/views'),
        ];

        foreach ($diretorios as $diretorio) {
            foreach (File::allFiles($diretorio) as $ficheiro) {
                $conteudo = File::get($ficheiro->getPathname());
                preg_match_all('/<script\\b[^>]*>/i', $conteudo, $scripts);

                foreach ($scripts[0] as $script) {
                    $this->assertMatchesRegularExpression(
                        '/\\bnonce\\s*=/i',
                        $script,
                        "Tag script sem nonce em {$ficheiro->getRelativePathname()}."
                    );
                }
            }
        }
    }

    public function test_vistas_da_aplicacao_nao_usam_codigo_inline_incompativel_com_csp(): void
    {
        $diretorio = base_path('resources/views');

        foreach (File::allFiles($diretorio) as $ficheiro) {
            $conteudo = File::get($ficheiro->getPathname());
            $origem = $ficheiro->getRelativePathname();

            $this->assertSame(
                0,
                preg_match('/<script\\b(?![^>]*\\bsrc\\s*=)[^>]*>/i', $conteudo),
                "Script inline em resources/views/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/<style\\b/i', $conteudo),
                "Bloco style inline em resources/views/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\sstyle\\s*=/i', $conteudo),
                "Atributo style inline em resources/views/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('/\\son[a-z]+\\s*=/i', $conteudo),
                "Handler HTML inline em resources/views/{$origem}."
            );
            $this->assertSame(
                0,
                preg_match('~(?:href|src)\\s*=\\s*(?:"|\\x27)\\s*javascript:~i', $conteudo),
                "URL javascript: em resources/views/{$origem}."
            );
        }
    }
    public function test_views_estudio_musica_nao_usam_codigo_inline_nem_diretivas_alpine(): void
    {
        $diretorio = base_path('Modules/EstudioMusica/resources/views');

        foreach (File::allFiles($diretorio) as $ficheiro) {
            $conteudo = File::get($ficheiro->getPathname());
            $origem = $ficheiro->getRelativePathname();

            $this->assertSame(0, preg_match('/<script\\b(?![^>]*\\bsrc\\s*=)[^>]*>/i', $conteudo), "Script inline em EstudioMusica/{$origem}.");
            $this->assertSame(0, preg_match('/<style\\b/i', $conteudo), "Bloco style inline em EstudioMusica/{$origem}.");
            $this->assertSame(0, preg_match('/\\sstyle\\s*=/i', $conteudo), "Atributo style inline em EstudioMusica/{$origem}.");
            $this->assertSame(0, preg_match('/\\son[a-z]+\\s*=/i', $conteudo), "Handler inline em EstudioMusica/{$origem}.");
            $this->assertSame(0, preg_match('/\\s(?:x-[a-z-]+|@[a-z]+|:[a-z-]+)\\s*=/i', $conteudo), "Directiva Alpine em EstudioMusica/{$origem}.");
            $this->assertSame(0, preg_match('~(?:href|src)\\s*=\\s*(?:"|\\x27)\\s*javascript:~i', $conteudo), "URL javascript: em EstudioMusica/{$origem}.");
        }
    }

    public function test_views_subscricoes_nao_usam_codigo_inline_nem_diretivas_alpine(): void
    {
        $diretorio = base_path('Modules/Subscricoes/resources/views');

        foreach (File::allFiles($diretorio) as $ficheiro) {
            $conteudo = File::get($ficheiro->getPathname());
            $origem = $ficheiro->getRelativePathname();

            $this->assertSame(0, preg_match('/<script\\b(?![^>]*\\bsrc\\s*=)[^>]*>/i', $conteudo), "Script inline em Subscricoes/{$origem}.");
            $this->assertSame(0, preg_match('/<style\\b/i', $conteudo), "Bloco style inline em Subscricoes/{$origem}.");
            $this->assertSame(0, preg_match('/\\sstyle\\s*=/i', $conteudo), "Atributo style inline em Subscricoes/{$origem}.");
            $this->assertSame(0, preg_match('/\\son[a-z]+\\s*=/i', $conteudo), "Handler inline em Subscricoes/{$origem}.");
            $this->assertSame(0, preg_match('/\\s(?:x-[a-z-]+|@[a-z]+|:[a-z-]+)\\s*=/i', $conteudo), "Directiva Alpine em Subscricoes/{$origem}.");
            $this->assertSame(0, preg_match('~(?:href|src)\\s*=\\s*(?:"|\\x27)\\s*javascript:~i', $conteudo), "URL javascript: em Subscricoes/{$origem}.");
        }
    }

    public function test_views_publicas_da_aplicacao_nao_usam_codigo_inline_nem_diretivas_alpine(): void
    {
        $diretorio = base_path('resources/views');

        foreach (File::allFiles($diretorio) as $ficheiro) {
            $conteudo = File::get($ficheiro->getPathname());
            $origem = $ficheiro->getRelativePathname();

            $this->assertSame(0, preg_match('/<script\\b(?![^>]*\\bsrc\\s*=)[^>]*>/i', $conteudo), "Script inline em resources/views/{$origem}.");
            $this->assertSame(0, preg_match('/<style\\b/i', $conteudo), "Bloco style inline em resources/views/{$origem}.");
            $this->assertSame(0, preg_match('/\\sstyle\\s*=/i', $conteudo), "Atributo style inline em resources/views/{$origem}.");
            $this->assertSame(0, preg_match('/\\son[a-z]+\\s*=/i', $conteudo), "Handler inline em resources/views/{$origem}.");
            $this->assertSame(0, preg_match('/\\s(?:x-[a-z-]+|@[a-z]+|:[a-z-]+)\\s*=/i', $conteudo), "Directiva Alpine em resources/views/{$origem}.");
            $this->assertSame(0, preg_match('~(?:href|src)\\s*=\\s*(?:"|\\x27)\\s*javascript:~i', $conteudo), "URL javascript: em resources/views/{$origem}.");
        }
    }

}
