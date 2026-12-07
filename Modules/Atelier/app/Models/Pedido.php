<?php

namespace Modules\Atelier\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\User;
use Modules\Core\Traits\BelongsToTenant;
use Modules\Faturacao\Contracts\FaturacaoGateway;
use Modules\Faturacao\Models\Cliente;
use Modules\Faturacao\Models\Fatura;
use Modules\Faturacao\Models\Produto;
use Modules\Faturacao\Models\Recibo;
use Modules\Faturacao\Support\Dinheiro;

/**
 * O Pedido de Costura/Peça. Ao contrário de Fatura/Recibo, este model NÃO
 * usa a trait Imutavel — é um registo operacional que precisa de ser
 * editável ao longo do fluxo (mudar de estado, reatribuir responsável,
 * ajustar prazos). A única imutabilidade real que importa aqui é a dos
 * DOCUMENTOS FISCAIS que este pedido gera (fatura_id, recibo_sinal_id,
 * recibo_saldo_final_id) — esses sim, protegidos pela Imutavel dentro do
 * próprio módulo Faturacao; o Pedido só guarda a referência.
 *
 * Transições de estado são validadas em PedidoStatusService, não aqui —
 * mantém o model simples e a regra de negócio num único sítio testável.
 */
class Pedido extends Model
{
    use BelongsToTenant;

    protected $table = 'atelier_pedidos';

    protected $fillable = [
        'empresa_id',
        'cliente_id',
        'produto_faturacao_id',
        'medida_id',
        'responsavel_id',
        'tipo_servico',
        'descricao',
        'tecido_cor',
        'aviamentos_necessarios',
        'status',
        'motivo_cancelamento',
        'data_prevista_entrega',
        'servico_concluido_em',
        'prazo_interno',
        'valor_orcamento',
        'taxa_iva_aplicada',
        'percentual_sinal',
        'valor_sinal',
        'recibo_sinal_id',
        'fatura_id',
        'recibo_saldo_final_id',
    ];

    protected $attributes = [
        'status' => 'pendente',
    ];

    protected function casts(): array
    {
        return [
            'data_prevista_entrega' => 'date',
            'servico_concluido_em' => 'datetime',
            'prazo_interno' => 'date',
            'valor_orcamento' => 'decimal:2',
            'taxa_iva_aplicada' => 'decimal:2',
            'percentual_sinal' => 'decimal:2',
            'valor_sinal' => 'decimal:2',
        ];
    }

    public function produtoFaturacao(): BelongsTo
    {
        return $this->belongsTo(Produto::class, 'produto_faturacao_id');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function medida(): BelongsTo
    {
        return $this->belongsTo(Medida::class);
    }

    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsavel_id');
    }

    public function fotos(): HasMany
    {
        return $this->hasMany(PedidoFoto::class);
    }

    public function materiais(): HasMany
    {
        return $this->hasMany(PedidoMaterial::class)->orderBy('ordem');
    }

    public function provas(): HasMany
    {
        return $this->hasMany(Prova::class);
    }

    public function fatura(): BelongsTo
    {
        return $this->belongsTo(Fatura::class);
    }

    public function reciboSinal(): BelongsTo
    {
        return $this->belongsTo(Recibo::class, 'recibo_sinal_id');
    }

    public function reciboSaldoFinal(): BelongsTo
    {
        return $this->belongsTo(Recibo::class, 'recibo_saldo_final_id');
    }

    public function estaFinalizado(): bool
    {
        return in_array($this->status, config('atelier.estados_finais'), true);
    }

    public function jaTemSinalRegistado(): bool
    {
        return $this->recibo_sinal_id !== null;
    }

    public function jaTemFaturaFinal(): bool
    {
        return $this->fatura_id !== null;
    }

    /**
     * Total do pedido com IVA, em cêntimos, calculado LINHA A LINHA com a
     * mesma regra de arredondamento (Dinheiro::calcularLinha) que o
     * PedidoFaturacaoService usa ao montar a fatura — assim o total do
     * pedido, o limite do sinal e o saldo coincidem ao cêntimo com a
     * fatura final. (Antes somava tudo em float e arredondava no fim, o
     * que podia divergir da fatura em cêntimos.)
     */
    public function totalComIvaEmCentimos(): int
    {
        $taxa = (string) ($this->produtoFaturacao?->taxa_iva ?? $this->taxa_iva_aplicada);

        $total = Dinheiro::centimos(
            Dinheiro::calcularLinha(1, (string) $this->valor_orcamento, $taxa)['total']
        );

        foreach ($this->materiais as $material) {
            $total += Dinheiro::centimos(
                Dinheiro::calcularLinha((string) $material->quantidade, (string) $material->valor_unitario, (string) ($material->produtoFaturacao?->taxa_iva ?? $taxa))['total']
            );
        }

        return $total;
    }

    public function valorTotalComIva(): float
    {
        return $this->totalComIvaEmCentimos() / 100;
    }

    /**
     * Saldo fiscal em falta. Um recibo legado sem FA associada não pode ser
     * abatido manualmente ao total do pedido; quando existe FT, a Faturação
     * é a única fonte de verdade para recibos, notas e abatimentos.
     */
    public function saldoEmFaltaEmCentimos(): int
    {
        if ($this->fatura_id === null) {
            return $this->totalComIvaEmCentimos();
        }

        $fatura = Fatura::withoutGlobalScopes()
            ->where('empresa_id', $this->empresa_id)
            ->findOrFail($this->fatura_id);

        return max(0, app(FaturacaoGateway::class)->saldoEmCentimos($fatura));
    }

    public function saldoEmFalta(): float
    {
        return $this->saldoEmFaltaEmCentimos() / 100;
    }

    public function tipoServicoRotulo(): string
    {
        return config("atelier.tipos_servico.{$this->tipo_servico}", $this->tipo_servico);
    }

    public function statusRotulo(): string
    {
        return self::rotuloParaStatus($this->status);
    }

    public static function rotuloParaStatus(string $status): string
    {
        return match ($status) {
            'pendente' => 'Pendente',
            'em_corte' => 'Em Corte',
            'em_costura' => 'Em Costura',
            'primeira_prova' => 'Primeira Prova',
            'ajustes' => 'Ajustes',
            'pronto_para_retirada' => 'Pronto para Retirada',
            'entregue' => 'Entregue',
            'cancelado' => 'Cancelado',
            default => $status,
        };
    }
}
