<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * ADR-083 2026-12-29 addendum, decision 15: one piece of accounting work done
 * in the background. Written only by `AccountingTaskService`.
 */
class AccountingTask extends Model
{
    public const PREVIEW = 'preview';

    public const OVERVIEW = 'overview';

    public const CLOSE = 'close';

    public const EXPORT = 'export';

    public const STATEMENT = 'statement';

    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const READY = 'ready';

    public const FAILED = 'failed';

    protected $fillable = ['kind', 'active_key', 'params', 'status', 'result', 'path', 'filename', 'error', 'requested_by', 'started_at', 'finished_at'];

    protected $casts = [
        'params' => 'array',
        'result' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
