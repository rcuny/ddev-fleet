<?php

declare(strict_types=1);

namespace App\Fleet\Host\Docker;

use App\Domain\Job\Job;
use App\Domain\Job\JobRepository;
use App\Domain\Job\JobTrigger;
use App\Fleet\Audit\AuditLog;
use App\Fleet\Jobs\JobService;
use App\Fleet\Projects\Refused;
use Psr\Clock\ClockInterface;

/** FLE-396: queues "purge the Docker build cache" as a job (a request never runs docker), one at a time. */
final readonly class BuildCachePurge
{
    public const string JOB_TYPE = 'prune-build-cache';

    public function __construct(
        private JobService $jobs,
        private JobRepository $repository,
        private AuditLog $audit,
        private ClockInterface $clock,
    ) {
    }

    public function activeJob(): ?Job
    {
        return $this->repository->activeOfType(self::JOB_TYPE);
    }

    public function latestJob(): ?Job
    {
        return $this->repository->latestOfType(self::JOB_TYPE);
    }

    /**
     * @throws Refused when a purge is already queued or running
     */
    public function queue(string $actor): Job
    {
        if (null !== $this->activeJob()) {
            throw new Refused('A build cache purge is already queued or running. Wait for it to finish.');
        }
        $job = new Job(self::JOB_TYPE, null, null, JobTrigger::Ui, $actor, [], now: $this->clock->now());
        $this->jobs->enqueue($job);
        $this->audit->record($actor, AuditLog::HOST_PRUNE_BUILD_CACHE, 'build cache purge queued');

        return $job;
    }
}
