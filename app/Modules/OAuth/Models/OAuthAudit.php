<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Журнал OAuth-решений. details ТОЛЬКО обезличенные факты: client_id_hash,
 * имена scopes, коды ошибок. Ни кодов, ни токенов, ни секретов.
 */
final class OAuthAudit extends Model
{
    protected $table = 'oauth_audit';

    public $timestamps = false;

    protected $fillable = [
        'user_id', 'client_id_hash', 'event', 'details', 'ip', 'user_agent', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
