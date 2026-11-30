<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Models;

use Illuminate\Database\Eloquent\Model;

/** Согласие владельца: один клиент × один пользователь = одна запись. */
final class OAuthConsent extends Model
{
    protected $table = 'oauth_consents';

    public $timestamps = true;

    protected $fillable = [
        'user_id', 'client_id_hash', 'client_id', 'scopes', 'resource', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
