<?php

declare(strict_types=1);

namespace Nabilet\Modules\OAuth\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Серверная OAuth-транзакция согласия (pending/authenticated/approved/...).
 *
 * В БД — только sha256(nonce): сам nonce передаётся браузеру в URL и служит
 * идентификатором транзакции. Коды, токены и state в этой таблице не хранятся.
 */
final class OAuthAuthorizationRequest extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_AUTHENTICATED = 'authenticated';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_CODE_ISSUED = 'code_issued';
    public const STATUS_EXCHANGED = 'exchanged';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_DENIED = 'denied';

    protected $table = 'oauth_authorization_requests';

    public $timestamps = false;

    protected $fillable = [
        'nonce_hash', 'client_id_hash', 'user_id', 'status', 'redirect_uri',
        'code_challenge', 'code_challenge_method', 'resource', 'scopes', 'state',
        'session_id', 'authenticated_at', 'approved_at', 'code_issued_at',
        'exchanged_at', 'expires_at', 'created_at', 'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'authenticated_at' => 'datetime',
            'approved_at' => 'datetime',
            'code_issued_at' => 'datetime',
            'exchanged_at' => 'datetime',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
