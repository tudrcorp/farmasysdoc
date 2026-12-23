<?php

namespace App\Models;

use App\Enums\WhatsappConversationEventType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Un registro de la bitácora de la bandeja WhatsApp. Solo se agrega: no se edita ni se borra
 * (lo escribe {@see \App\Services\WhatsappAgent\WhatsappConversationEventLogger}).
 *
 * @property int $id
 * @property int $whatsapp_conversation_id
 * @property int|null $user_id
 * @property int|null $target_user_id
 * @property WhatsappConversationEventType $event
 * @property string $source
 * @property string|null $reason
 * @property array<string, mixed>|null $meta
 * @property string|null $dedupe_key
 * @property \Illuminate\Support\Carbon $created_at
 */
class WhatsappConversationEvent extends Model
{
    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'whatsapp_conversation_id',
        'user_id',
        'target_user_id',
        'event',
        'source',
        'reason',
        'meta',
        'dedupe_key',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event' => WhatsappConversationEventType::class,
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('La bitácora de la bandeja WhatsApp no se edita.'));
        static::deleting(fn (): never => throw new LogicException('La bitácora de la bandeja WhatsApp no se borra.'));
    }

    /**
     * @return BelongsTo<WhatsappConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WhatsappConversation::class, 'whatsapp_conversation_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function targetUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    public function sourceLabel(): string
    {
        return match ($this->source) {
            'modal' => 'Aviso emergente',
            'bandeja' => 'Bandeja',
            'sol2' => 'Sol2 · Tu Dr. En Casa',
            'asistente' => 'Asistente',
            default => 'Sistema',
        };
    }
}
