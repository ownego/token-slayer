<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The highest usage a hook has reported for one API message. It is a ledger of what was already
 * counted, not a usage record: aggregates still derive from `events`.
 */
class UsageMessage extends Model
{
    /**
     * Columns the ledger writes.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'provider',
        'message_id',
        'model',
        'output_tokens',
        'input_tokens',
        'cache_creation_input_tokens',
        'cache_read_input_tokens',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'output_tokens' => 'integer',
            'input_tokens' => 'integer',
            'cache_creation_input_tokens' => 'integer',
            'cache_read_input_tokens' => 'integer',
        ];
    }

    /**
     * The user whose hook reported the message.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
