<?php

namespace App\Support\QuickBooks;

use App\Models\Project;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * A manual entry and a QuickBooks create compete for the same job.
 * The lease outlasts token renewal and both 30-second provider attempts.
 */
final class InvoiceLock
{
    /**
     * @template T
     *
     * @param  Closure(): T  $issue
     * @return T
     */
    public static function forProject(Project $project, Closure $issue): mixed
    {
        $lock = Cache::lock('quickbooks:issue:'.$project->id, 180);
        if (! $lock->get()) {
            throw new QuickBooksUnavailable(__('An invoice is being created for this job. Refresh to check its status.'));
        }

        try {
            return $issue();
        } finally {
            $lock->release();
        }
    }
}
