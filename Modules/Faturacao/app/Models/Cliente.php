<?php

namespace Modules\Faturacao\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\BelongsToTenant;

class Cliente extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $fillable = [
        'empresa_id',
        'nome',
        'nif',
        'pais',
        'morada',
        'saft_account_id',
        'morada_detalhe',
        'morada_cidade',
        'morada_codigo_postal',
        'morada_provincia',
        'saft_self_billing_indicator',
        'email',
        'telefone',
    ];

    public function ehConsumidorFinal(): bool
    {
        return empty($this->nif);
    }
}
