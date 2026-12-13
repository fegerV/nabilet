<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Models;

use Illuminate\Database\Eloquent\Model;

/** Одноразовый authorization code: в БД только sha256(code). */
final class OAuthAuthorizationCode extends Model
{
    protected $table = 'oauth_authorization_codes';

    public $timestamps = false;

    protected $fillable = [
        'code_hash', 'client_id_hash', 'client_id', 'user_id', 'scopes',
        'code_challenge', 'code_challenge_method', 'redirect_uri',
        'resource', 'state', 'request_nonce_hash', 'expires_at', 'used_at', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
