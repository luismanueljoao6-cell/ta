<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Services\SessaoDispositivoService;
use Tests\TestCase;

class SessaoDispositivoServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function criarUtilizador(string $nif): User
    {
        $empresa = Empresa::create([
            'nome_comercial' => 'Empresa '.$nif,
            'nif' => $nif,
        ]);

        return User::create([
            'empresa_id' => $empresa->id,
            'name' => 'Utilizador '.$nif,
            'email' => 'u'.$nif.'@teste.ao',
            'password' => 'Senha-Forte-123!',
        ]);
    }

    protected function guardarSessao(string $id, User $user): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '192.0.2.10',
            'user_agent' => 'Mozilla/5.0 Test Browser',
            'payload' => '{}',
            'last_activity' => now()->timestamp,
        ]);
    }

    public function test_lista_apenas_sessoes_do_utilizador_e_oculta_os_ids_reais(): void
    {
        config(['session.driver' => 'database']);

        $user = $this->criarUtilizador('570000101');
        $outro = $this->criarUtilizador('570000102');
        $this->guardarSessao('sessao-atual-segura', $user);
        $this->guardarSessao('sessao-remota-segura', $user);
        $this->guardarSessao('sessao-outra-conta', $outro);
        $this->guardarSessao('sessao-expirada', $user);
        DB::table('sessions')->where('id', 'sessao-expirada')->update([
            'last_activity' => now()->subMinutes((int) config('session.lifetime', 120) + 1)->timestamp,
        ]);

        $sessoes = app(SessaoDispositivoService::class)->listar($user, 'sessao-atual-segura');

        $this->assertCount(2, $sessoes);
        $this->assertTrue($sessoes->firstWhere('atual', true)['atual']);
        $this->assertSame(64, strlen($sessoes->first()['id']));
        $this->assertNotSame('sessao-atual-segura', $sessoes->first()['id']);
    }

    public function test_revoga_sessao_escolhida_mas_recusa_a_sessao_atual(): void
    {
        config(['session.driver' => 'database']);

        $user = $this->criarUtilizador('570000103');
        $this->guardarSessao('sessao-atual-segura', $user);
        $this->guardarSessao('sessao-remota-segura', $user);

        $servico = app(SessaoDispositivoService::class);
        $sessoes = $servico->listar($user, 'sessao-atual-segura');
        $atual = $sessoes->firstWhere('atual', true);
        $remota = $sessoes->firstWhere('atual', false);

        $this->assertFalse($servico->revogar($user, $atual['id'], 'sessao-atual-segura'));
        $this->assertTrue($servico->revogar($user, $remota['id'], 'sessao-atual-segura'));
        $this->assertDatabaseHas('sessions', ['id' => 'sessao-atual-segura']);
        $this->assertDatabaseMissing('sessions', ['id' => 'sessao-remota-segura']);
    }

    public function test_revogar_todas_remove_sessoes_do_utilizador_sem_afetar_outra_conta(): void
    {
        config(['session.driver' => 'database']);

        $user = $this->criarUtilizador('570000104');
        $outro = $this->criarUtilizador('570000105');
        $this->guardarSessao('sessao-um', $user);
        $this->guardarSessao('sessao-dois', $user);
        $this->guardarSessao('sessao-outro', $outro);

        $this->assertSame(2, app(SessaoDispositivoService::class)->revogarTodas($user));
        $this->assertDatabaseMissing('sessions', ['id' => 'sessao-um']);
        $this->assertDatabaseMissing('sessions', ['id' => 'sessao-dois']);
        $this->assertDatabaseHas('sessions', ['id' => 'sessao-outro']);
    }

    public function test_revogar_todas_devolve_zero_quando_o_utilizador_nao_tem_sessoes(): void
    {
        config(['session.driver' => 'database']);

        $user = $this->criarUtilizador('570000107');

        $this->assertSame(0, app(SessaoDispositivoService::class)->revogarTodas($user));
    }

    public function test_nao_finge_gerir_sessoes_quando_o_driver_nao_e_database(): void
    {
        config(['session.driver' => 'file']);

        $user = $this->criarUtilizador('570000106');
        $servico = app(SessaoDispositivoService::class);

        $this->assertFalse($servico->disponivel());
        $this->assertCount(0, $servico->listar($user, 'sessao-atual'));
        $this->assertNull($servico->revogarTodas($user));
    }
}
