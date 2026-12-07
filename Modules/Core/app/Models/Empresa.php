<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Servico;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Representa uma empresa/inquilino (tenant) da plataforma.
 *
 * Nota: este model NÃO usa BelongsToTenant — seria circular (a empresa não
 * pertence a si própria). É o "topo" da hierarquia de tenancy.
 */
class Empresa extends Model
{
    use HasFactory;
    use LogsActivity;
    use SoftDeletes;

    protected $fillable = [
        'nome_comercial',
        'nome_legal',
        'nif',
        'numero_registo_comercial',
        'regime_fiscal',
        'morada',
        'municipio',
        'provincia',
        'telefone',
        'email',
        'logotipo_path',
        'estado_subscricao',
        'subscricao_expira_em',
        'periodo_tolerancia_ate',
        'configuracoes',
    ];

    /**
     * Espelha o default da migration — ver Plano::$attributes no módulo
     * Subscrições para a explicação completa de por que isto importa.
     */
    protected $attributes = [
        'estado_subscricao' => 'trial',
    ];

    protected function casts(): array
    {
        return [
            'subscricao_expira_em' => 'datetime',
            'periodo_tolerancia_ate' => 'datetime',
            'configuracoes' => 'array',
        ];
    }

    public function servicos(): HasMany
    {
        return $this->hasMany(EmpresaServico::class);
    }

    /**
     * Serviços a que a empresa aderiu e que continuam ativos.
     *
     * @return Collection<int, Servico>
     */
    public function servicosAderidos(): Collection
    {
        return $this->servicos
            ->where('ativo', true)
            ->map(fn (EmpresaServico $adesao) => Servico::tryFrom($adesao->servico))
            ->filter()
            ->values();
    }

    public function temServico(Servico|string $servico): bool
    {
        $servico = $servico instanceof Servico ? $servico : Servico::tryFrom($servico);

        return $servico !== null && $this->servicosAderidos()->contains($servico);
    }

    /**
     * Regista a adesão a um ou vários serviços (idempotente). Os serviços
     * de que estes dependem (ex.: Faturação, para Atelier e Estúdio) entram
     * automaticamente — ver Servico::comDependencias().
     *
     * @param  array<int, Servico|string>  $servicos
     */
    public function aderirServicos(array $servicos): void
    {
        foreach (Servico::comDependencias($servicos) as $servico) {
            $this->servicos()->updateOrCreate(['servico' => $servico->value], ['ativo' => true]);
        }

        // Evita servir uma lista antiga se a relação já tinha sido carregada.
        $this->unsetRelation('servicos');
    }

    /**
     * Define EXATAMENTE os serviços ativos da empresa. Os que ficam de fora
     * são desativados, nunca apagados (os dados mantêm-se e voltar a aderir
     * restaura o acesso). A Faturação entra sempre, porque todos os
     * serviços dependem dela.
     *
     * @param  array<int, Servico|string>  $servicos
     *
     * @throws \InvalidArgumentException se a lista final ficar vazia
     */
    public function definirServicos(array $servicos): void
    {
        $desejados = array_map(fn (Servico $servico) => $servico->value, Servico::comDependencias($servicos));

        if ($desejados === []) {
            throw new \InvalidArgumentException('Uma empresa tem de ter pelo menos um serviço.');
        }

        DB::transaction(function () use ($desejados) {
            foreach (Servico::cases() as $servico) {
                if (in_array($servico->value, $desejados, true)) {
                    $this->servicos()->updateOrCreate(['servico' => $servico->value], ['ativo' => true]);
                } else {
                    $this->servicos()->where('servico', $servico->value)->update(['ativo' => false]);
                }
            }
        });

        $this->unsetRelation('servicos');
    }

    public function utilizadores(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * Acesso normal (fora do grace period). Avaliado EM TEMPO REAL: uma
     * subscrição/trial com data de fim já passada deixa de contar como ativa
     * no próprio instante, mesmo que o job diário ainda não tenha corrido.
     * `subscricao_expira_em` nulo = sem data de fim (trial sem limite).
     */
    public function subscricaoAtiva(): bool
    {
        if (! in_array($this->estado_subscricao, ['trial', 'ativa'], true)) {
            return false;
        }

        return $this->subscricao_expira_em === null
            || $this->subscricao_expira_em->isFuture();
    }

    /**
     * Dentro do período de tolerância (leitura sim, emissão não)?
     */
    public function emPeriodoDeTolerancia(): bool
    {
        if ($this->subscricaoAtiva()) {
            return false;
        }

        // Vencida, mas o job diário ainda não a suspendeu: a tolerância
        // conta a partir da data de fim.
        if (in_array($this->estado_subscricao, ['trial', 'ativa'], true) && $this->subscricao_expira_em !== null) {
            $dias = (int) config('core.periodo_tolerancia_dias', 5);

            return $this->subscricao_expira_em->copy()->addDays($dias)->isFuture();
        }

        // Só uma empresa 'suspensa' tem tolerância; 'pendente'/'expirada' não.
        return $this->estado_subscricao === 'suspensa'
            && $this->periodo_tolerancia_ate !== null
            && $this->periodo_tolerancia_ate->isFuture();
    }

    /**
     * Tem, neste momento, qualquer tipo de acesso (ativa ou em tolerância)?
     */
    public function temAcesso(): bool
    {
        return $this->subscricaoAtiva() || $this->emPeriodoDeTolerancia();
    }

    /**
     * Pode emitir novas faturas, recibos, notas de crédito/débito, etc.?
     * Durante o grace period isto é false mesmo que temAcesso() seja true.
     */
    public function podeEmitirFaturas(): bool
    {
        return $this->subscricaoAtiva();
    }

    /**
     * A empresa exige autenticação em dois fatores para todos os utilizadores.
     * A opção fica nas configurações JSON existentes; por omissão está desligada.
     */
    public function exigeDoisFatores(): bool
    {
        return filter_var(data_get($this->configuracoes, 'seguranca.exigir_2fa', false), FILTER_VALIDATE_BOOLEAN);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['nome_comercial', 'estado_subscricao', 'subscricao_expira_em'])
            ->logOnlyDirty()
            ->useLogName('empresas');
    }
}
