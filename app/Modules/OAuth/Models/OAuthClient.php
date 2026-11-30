<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * OAuth-клиент. client_id может быть HTTPS URL (CIMD) — тогда Identity
 * привязан к самому документу, а не к секрету. Секрет (для
 * registered-клиентов) хранится только хэшем: открытого значения в БД нет.
 */
final class OAuthClient extends Model
{
    protected $table = 'oauth_clients';

    public $timestamps = true;

    protected $fillable = [
        'public_id', 'client_id', 'client_id_hash', 'client_secret_hash', 'name', 'type',
        'redirect_uris', 'grant_types', 'response_types',
        'token_endpoint_auth_method', 'jwks_uri', 'owner_user_id',
        'metadata', 'last_used_at',
    ];

    protected $hidden = [];

    protected function casts(): array
    {
        return [
            'redirect_uris' => 'array',
            'grant_types' => 'array',
            'response_types' => 'array',
            'metadata' => 'array',
            'last_used_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function isCimd(): bool
    {
        return $this->type === 'cimd';
    }
}
