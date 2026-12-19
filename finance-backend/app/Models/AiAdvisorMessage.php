<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiAdvisorMessage extends Model
{
    public function getConnectionName()
    {
        return config('database_domains.finance', parent::getConnectionName());
    }

    use HasFactory;

    protected $fillable = [
        'conversation_id',
        'role',
        'content',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiAdvisorConversation::class, 'conversation_id');
    }
}