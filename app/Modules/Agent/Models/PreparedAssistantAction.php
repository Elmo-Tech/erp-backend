<?php

namespace App\Modules\Agent\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PreparedAssistantAction extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id', 'conversation_id', 'type', 'status', 'payload', 'source_fingerprint',
        'summary', 'fields', 'expires_at', 'executed_at', 'result',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'fields' => 'array',
            'result' => 'array',
            'expires_at' => 'immutable_datetime',
            'executed_at' => 'immutable_datetime',
        ];
    }
}
