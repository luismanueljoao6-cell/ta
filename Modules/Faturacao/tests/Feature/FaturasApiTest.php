<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Empresa;
use Modules\Core\Models\User;
use Modules\Core\Support\Servico;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Services\FaturaService;
use Modules\Faturacao\Support\PapeisFaturacao;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FaturasApiTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresaA;

    private Empresa $empresaB;

    private Cliente $clienteA;

    private Cliente $clienteB;

    private User $adminA;

    private User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        $recurso = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($recurso, $pem);
        $caminho = sys_get_temp_dir().'/faturacao-api-teste-'.uniqid().'.pem';
        file_put_contents($caminho, $pem);
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));
        config(['faturacao.chave_privada_path' => $caminho, 'faturacao.agt.ativo' => false]);

        $this->empresaA = $this->criarEmpresa('Empresa API A', '5001636801');
        $this->empresaB = $this->criarEmpresa('Empresa API B', '5001636802');
        $this->clienteA = Cliente::create([
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Cliente API A',
        ]);
        $this->clienteB = Cliente::create([
            'empresa_id' => $this->empresaB->id,
            'nome' => 'Cliente API B',
        ]);
        $this->adminA = $this->criarUtilizador($this->empresaA, 'api-admin-a@example.test', true);
        $this->adminB = $this->criarUtilizador($this->empresaB, 'api-admin-b@example.test', true);
    }

    private function criarEmpresa(string $nome, string $nif): Empresa
    {
        $empresa = Empresa::create([
            'nome_comercial' => $nome,
            'nif' => $nif,
        ]);
        $empresa->aderirServicos([Servico::Faturacao]);

        return $empresa;
    }

    private function criarUtilizador(Empresa $empresa, string $email, bool $administrador): User
    {
        $user = User::create([
            'empresa_id' => $empresa->id,
            'name' => $email,
            'email' => $email,
            'password' => 'Senha-Forte-123!',
            'ativo' => true,
        ]);

        if ($administrador) {
            $registrar = app(PermissionRegistrar::class);
            $registrar->setPermissionsTeamId($empresa->id);
            $papel = Role::firstOrCreate([
                'name' => 'Administrador',
                'guard_name' => 'web',
                'empresa_id' => $empresa->id,
            ]);
            $user->assignRole($papel);
            $registrar->setPermissionsTeamId(null);
            $registrar->forgetCachedPermissions();
            PapeisFaturacao::provisionar((int) $empresa->id);
        }

        return $user;
    }

    private function criarRascunho(Empresa $empresa, Cliente $cliente): Fatura
    {
        return app(FaturaService::class)->criarRascunho($empresa, $cliente, [
            [
                'descricao' => 'Serviço de teste',
                'quantidade' => 1,
                'preco_unitario' => '1250.00',
                'taxa_iva' => 14, 'tax_point_date' => now()->toDateString(),
            ],
        ]);
    }

    public function test_api_exige_token_bearer(): void
    {
        $this->getJson('/api/v1/faturacao/faturas')->assertUnauthorized();
    }

    public function test_lista_faturas_com_campos_explicitos_e_sem_dados_fiscais_internos(): void
    {
        $fatura = $this->criarRascunho($this->empresaA, $this->clienteA);
        $token = $this->adminA->createToken('integracao-leitura', [PapeisFaturacao::ACESSO])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/faturacao/faturas')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $fatura->id)
            ->assertJsonPath('data.0.cliente.nome', 'Cliente API A')
            ->assertJsonStructure([
                'data' => [[
                    'id',
                    'tipo_documento',
                    'numero_documento',
                    'data_emissao',
                    'estado',
                    'valor_total',
                    'moeda',
                    'cliente' => ['nome'],
                ]],
                'links',
                'meta',
            ])
            ->assertJsonMissingPath('data.0.empresa_id')
            ->assertJsonMissingPath('data.0.hash')
            ->assertJsonMissingPath('data.0.snapshot_fiscal')
            ->assertJsonMissingPath('data.0.observacoes')
            ->assertJsonMissingPath('data.0.cliente.nif');
    }

    public function test_api_nao_aceita_token_sem_ability_explicita(): void
    {
        $token = $this->adminA->createToken('sem-ability', ['outra.permissao'])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/faturacao/faturas')
            ->assertForbidden();
    }

    public function test_api_nao_aceita_ability_quando_utilizador_perdeu_permissao_atual(): void
    {
        $semPapel = $this->criarUtilizador($this->empresaA, 'api-sem-permissao@example.test', false);
        $token = $semPapel->createToken('permissao-revogada', [PapeisFaturacao::ACESSO])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/faturacao/faturas')
            ->assertForbidden();
    }

    public function test_api_devolve_apenas_faturas_da_empresa_do_token(): void
    {
        $faturaA = $this->criarRascunho($this->empresaA, $this->clienteA);
        $this->criarRascunho($this->empresaB, $this->clienteB);
        $token = $this->adminA->createToken('tenant-a', [PapeisFaturacao::ACESSO])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/faturacao/faturas')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $faturaA->id)
            ->assertJsonPath('data.0.cliente.nome', 'Cliente API A')
            ->assertJsonMissing(['nome' => 'Cliente API B']);
    }

    public function test_api_reutiliza_filtros_de_consulta_da_lista_web(): void
    {
        $fatura = $this->criarRascunho($this->empresaA, $this->clienteA);
        $clienteExtra = Cliente::create([
            'empresa_id' => $this->empresaA->id,
            'nome' => 'Outro Cliente',
        ]);
        $this->criarRascunho($this->empresaA, $clienteExtra);
        $token = $this->adminA->createToken('filtro', [PapeisFaturacao::ACESSO])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/faturacao/faturas?q='.urlencode('Cliente API A'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $fatura->id);
    }

    public function test_api_bloqueia_papeis_especializados_mesmo_com_acesso_de_operador(): void
    {
        $utilizador = $this->criarUtilizador($this->empresaA, 'api-operador-costureira@example.test', false);
        PapeisFaturacao::provisionar((int) $this->empresaA->id);

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($this->empresaA->id);
        $utilizador->assignRole(Role::query()->where('name', 'Operador')->firstOrFail());
        $utilizador->assignRole(Role::firstOrCreate([
            'name' => 'Costureira',
            'guard_name' => 'web',
            'empresa_id' => $this->empresaA->id,
        ]));
        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();

        $token = $utilizador->createToken('papel-especializado', [PapeisFaturacao::ACESSO])->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/v1/faturacao/faturas')
            ->assertForbidden();
    }
}
