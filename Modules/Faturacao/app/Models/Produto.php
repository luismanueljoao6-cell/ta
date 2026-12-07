<?php

namespace Modules\Faturacao\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\BelongsToTenant;

class Produto extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $fillable = [
        'empresa_id',
        'categoria_id',
        'codigo',
        'codigo_barras',
        'saft_product_type',
        'saft_product_number_code',
        'nome',
        'unidade',
        'preco_unitario',
        'taxa_iva',
        'ativo',
        'controla_stock',
        'stock_minimo',
    ];

    protected function casts(): array
    {
        return [
            'preco_unitario' => 'decimal:2',
            'taxa_iva' => 'decimal:2',
            'ativo' => 'boolean',
            'controla_stock' => 'boolean',
            'stock_minimo' => 'decimal:3',
        ];
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaProduto::class, 'categoria_id');
    }

    public function stockSaldo(): HasOne
    {
        return $this->hasOne(StockSaldo::class, 'produto_id');
    }

    public function taxaIvaEfetiva(): float
    {
        return $this->taxa_iva !== null
            ? (float) $this->taxa_iva
            : (float) config('faturacao.taxa_iva_geral');
    }

    public function scopeAtivos($query)
    {
        return $query->where('ativo', true);
    }
}
