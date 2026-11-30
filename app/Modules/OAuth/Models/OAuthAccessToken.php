<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * OAuth-токен. token_hash/refresh_token_hash — единственное, что лежит в БД.
 * Повторная выдача refresh-токена всегда отзывает предыдущий (rotation).
 */
final class OAuthAccessToken extends Model
{
    protected $table = 'oauth_access_tokens';

    public $timestamps = true;

    protected $fillable = [
        'token_hash', 'refresh_token_hash', 'client_id_hash', 'user_id',
        'scopes', 'audience', 'expires_at', 'refresh_expires_at',
        'revoked_at', 'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
