<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GscConnection extends Model
{
    protected $table = 'gsc_connections';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'refresh_token' => 'encrypted',
            'access_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_tested_at' => 'datetime',
            'last_test_ok' => 'boolean',
        ];
    }

    public const STATUS_NOT_CONNECTED = 'not_connected';
    public const STATUS_CONNECTED = 'connected';
    public const STATUS_ERROR = 'error';
    public const STATUS_REVOKED = 'revoked';

    public const AUTH_SERVICE_ACCOUNT = 'service_account';
    public const AUTH_OAUTH = 'oauth';

    protected $hidden = ['refresh_token', 'access_token'];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function isConnected(): bool
    {
        return $this->status === self::STATUS_CONNECTED && filled($this->property_identifier);
    }
}
