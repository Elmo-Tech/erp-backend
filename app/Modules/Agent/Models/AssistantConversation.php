<?php

namespace App\Modules\Agent\Models;

use App\Modules\Settings\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AssistantConversation extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'title', 'messages'];

    protected function casts(): array
    {
        return [
            'messages' => 'array',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
