<?php

declare(strict_types=1);

namespace App\Fleet\Jobs\Type;

use App\Domain\Job\Job;
use App\Fleet\Host\Docker\BuildCache;
use App\Fleet\Host\Docker\BuildCachePurge;
use App\Fleet\Host\Docker\BuildCacheUnavailable;
use App\Fleet\Jobs\JobFailed;
use App\Fleet\Jobs\JobLog;
use App\Fleet\Jobs\JobType;
use App\Health\HostHealthReport;

/**
 * FLE-396: `docker builder prune -a -f` as a job. The log reports the free space before and after and Docker's own
 * "Total" line. Only the build cache is touched (see BuildCache).
 */
final readonly class PruneBuildCacheJob implements JobType
{
    public function __construct(private BuildCache $cache)
    {
    }

    public function name(): string
    {
        return BuildCachePurge::JOB_TYPE;
    }

    public function execute(Job $job, JobLog $log): void
    {
        $log->line('Free space on / before: '.HostHealthReport::bytes($this->cache->freeBytes()));
        $log->line('Purging the Docker build cache (docker builder prune -a -f). Images, containers and volumes are not touched.');
        try {
            $reclaimed = $this->cache->prune($log->line(...));
        } catch (BuildCacheUnavailable $e) {
            throw new JobFailed($e->getMessage());
        }
        $log->line('Total reclaimed: '.('' === $reclaimed ? 'unknown' : $reclaimed));
        $log->line('Free space on / after: '.HostHealthReport::bytes($this->cache->freeBytes()));
    }
}
