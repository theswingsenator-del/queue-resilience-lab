<?php

namespace App\Models;

use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory, Searchable;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'likes' => 'integer',
            'revision' => 'integer',
            'data' => 'array',
            'consecutive_failures' => 'integer',
            'last_attempt_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'next_refresh_at' => 'datetime',
            'refresh_queued_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
    }

    /** Only the text fields are searchable; likes and revision are not. */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->getKey(),
            'username' => $this->username,
            'display_name' => $this->display_name,
        ];
    }

    /**
     * A refresh updates likes through the query builder, which fires no model events, so a routine
     * refresh never reindexes. On the Eloquent save paths (a new profile, or an edit) reindex only
     * when a searchable field actually changed, so routine saves never churn the index.
     */
    public function searchIndexShouldBeUpdated(): bool
    {
        return $this->wasRecentlyCreated || $this->wasChanged(['username', 'display_name']);
    }
}
