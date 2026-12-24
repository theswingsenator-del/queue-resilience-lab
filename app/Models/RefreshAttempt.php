<?php

namespace App\Models;

use Database\Factories\RefreshAttemptFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RefreshAttempt extends Model
{
    /** @use HasFactory<RefreshAttemptFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'eligible_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'applied' => 'boolean',
            'http_status' => 'integer',
            'revision_received' => 'integer',
            'revision_stored_before' => 'integer',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
