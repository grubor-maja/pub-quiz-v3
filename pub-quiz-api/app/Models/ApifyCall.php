<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One request to Apify and how it ended, see the scraper log tables migration. */
class ApifyCall extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const OK = 'ok';
    /** The account answered with no posts: nothing new, or nothing public. */
    public const EMPTY = 'empty';
    /** Age gated account: Instagram serves the profile but not the posts. */
    public const RESTRICTED = 'restricted';
    /** 401: the token is wrong or its account is gone. Every call will fail alike. */
    public const AUTH_FAILED = 'auth_failed';
    /** 402: the month's credit is spent. Every call will fail alike. */
    public const NO_CREDIT = 'no_credit';
    public const RATE_LIMITED = 'rate_limited';
    public const HTTP_ERROR = 'http_error';
    public const TIMEOUT = 'timeout';
    public const EXCEPTION = 'exception';

    /** Outcomes that say nothing about one account and everything about the setup. */
    public const FATAL = [self::AUTH_FAILED, self::NO_CREDIT];

    /** Outcomes where Apify did its job, whatever the account had to show. */
    public const ANSWERED = [self::OK, self::EMPTY, self::RESTRICTED];

    protected $fillable = [
        'sync_run_id', 'organization_id', 'handle', 'actor_id', 'purpose',
        'requested_limit', 'started_at', 'finished_at', 'duration_ms',
        'http_status', 'outcome', 'items_returned', 'posts_kept', 'error_message',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function syncRun(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
