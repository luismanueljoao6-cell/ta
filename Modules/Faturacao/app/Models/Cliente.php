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
        'email',
        'telefone',
        // Consentimento promocional gerido pelo módulo Estúdio de Música.
        'aceita_marketing',
        'aceita_marketing_em',
    ];

    public function ehConsumidorFinal(): bool
    {
        return empty($this->nif);
    }
}
