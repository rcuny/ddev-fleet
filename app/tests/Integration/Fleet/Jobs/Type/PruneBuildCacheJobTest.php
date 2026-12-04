<?php

declare(strict_types=1);

namespace App\Tests\Integration\Fleet\Jobs\Type;

use App\Domain\Job\Job;
use App\Domain\Job\JobTrigger;
use App\Fleet\Host\Docker\BuildCache;
use App\Fleet\Jobs\JobFailed;
use App\Fleet\Jobs\Type\PruneBuildCacheJob;
use App\Fleet\Shell\CommandResult;
use App\Tests\Support\InstanceJobTestCase;

/** FLE-396: the purge as a job: the fixed prune argv, the free space before and after and Docker's total in the log. */
final class PruneBuildCacheJobTest extends InstanceJobTestCase
{
    private function runJob(): Job
    {
        $job = new Job('prune-build-cache', null, null, JobTrigger::Ui, 'admin', [], null, false, null, $this->clock->now());
        $this->em->persist($job);
        $this->em->flush();
        new PruneBuildCacheJob(new BuildCache($this->runner, sys_get_temp_dir()))->execute($job, $this->logFor($job));

        return $job;
    }

    public function testItPrunesOnlyTheBuildCacheAndLogsTheTotalAndTheFreeSpace(): void
    {
        $this->runner->expect(['docker', 'builder', 'prune'], new CommandResult(0, "Total:\t63.2GB\n"));

        $job = $this->runJob();

        self::assertSame(['docker builder prune -a -f'], array_map(static fn (array $argv): string => implode(' ', $argv), $this->argvs()));
        $log = $this->logText($job);
        self::assertStringContainsString('Free space on / before:', $log);
        self::assertStringContainsString('Total reclaimed: 63.2GB', $log);
        self::assertStringContainsString('Free space on / after:', $log);
    }

    public function testAFailingDockerFailsTheJob(): void
    {
        $this->runner->expect(['docker', 'builder', 'prune'], new CommandResult(1, '', 'boom'));

        $this->expectException(JobFailed::class);
        $this->runJob();
    }
}
