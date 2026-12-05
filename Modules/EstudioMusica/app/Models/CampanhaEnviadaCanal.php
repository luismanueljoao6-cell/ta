<?php

namespace Modules\EstudioMusica\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Models\NotificationOutbox;

class CampanhaEnviadaCanal extends Model
{
    public const ESTADO_PENDENTE = 'pendente';

    public const ESTADO_ACEITE = 'aceite';

    public const ESTADO_FALHOU = 'falhou';

    public const ESTADO_INCERTO = 'incerto';

    public const ESTADO_CANCELADO = 'cancelado';

    protected $table = 'campanhas_enviadas_canais';

    protected $fillable = [
        'campanha_enviada_id',
        'canal',
        'estado',
        'notification_outbox_id',
        'erro',
        'concluida_em',
    ];

    protected function casts(): array
    {
        return ['concluida_em' => 'datetime'];
    }

    public function campanhaEnviada(): BelongsTo
    {
        return $this->belongsTo(CampanhaEnviada::class, 'campanha_enviada_id');
    }

    public function notificationOutbox(): BelongsTo
    {
        return $this->belongsTo(NotificationOutbox::class, 'notification_outbox_id');
    }
}
