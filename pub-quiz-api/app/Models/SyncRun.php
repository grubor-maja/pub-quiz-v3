<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One pass of the Instagram sync, see the scraper log tables migration. */
class SyncRun extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = [
        'trigger', 'started_at', 'finished_at', 'status',
        'orgs_total', 'orgs_ok', 'orgs_failed',
        'posts_fetched', 'quizzes_created', 'quizzes_updated', 'posts_skipped',
        'error_summary',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function calls(): HasMany
    {
        return $this->hasMany(ApifyCall::class);
    }
}
