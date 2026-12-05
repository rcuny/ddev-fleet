<?php

declare(strict_types=1);

namespace App\Tests\Unit\Fleet\Host\Docker;

use App\Fleet\Host\Docker\BuildCache;
use App\Fleet\Host\Docker\BuildCacheUnavailable;
use App\Fleet\Shell\CommandResult;
use App\Fleet\Shell\RecordingCommandRunner;
use PHPUnit\Framework\TestCase;

/** FLE-396: the build cache is read with `docker system df` and purged with exactly `docker builder prune -a -f`. */
final class BuildCacheTest extends TestCase
{
    private const string DF = <<<'JSON'
        {"Active":"3","Reclaimable":"1.2GB (80%)","Size":"1.5GB","TotalCount":"9","Type":"Images"}
        {"Active":"0","Reclaimable":"296GB (100%)","Size":"296GB","TotalCount":"410","Type":"Build Cache"}
        JSON;

    public function testUsageReadsTheBuildCacheLineFromSystemDf(): void
    {
        $runner = new RecordingCommandRunner();
        $runner->expect(['docker', 'system', 'df'], new CommandResult(0, self::DF));

        $usage = new BuildCache($runner, sys_get_temp_dir())->usage();

        self::assertSame('296GB', $usage->size);
        self::assertSame('296GB (100%)', $usage->reclaimable);
        self::assertNotNull($usage->freeBytes);
        self::assertSame([['docker', 'system', 'df', '--format', 'json']], array_map(static fn ($c): array => $c->argv, $runner->calls()));
    }

    public function testAJsonArrayAnswerIsReadToo(): void
    {
        $row = BuildCache::buildCacheRow('[{"Type":"Images","Size":"1GB"},{"Type":"Build Cache","Size":"2GB","Reclaimable":"2GB"}]');

        self::assertSame('2GB', $row['Size'] ?? null);
    }

    public function testNoBuildCacheLineOrADockerErrorIsUnavailable(): void
    {
        $runner = new RecordingCommandRunner();
        $runner->expect(['docker', 'system', 'df'], new CommandResult(0, '{"Type":"Images"}'));
        $runner->expect(['docker', 'system', 'df'], new CommandResult(1, '', 'permission denied'));
        $cache = new BuildCache($runner, sys_get_temp_dir());

        foreach ([1, 2] as $_) {
            try {
                $cache->usage();
                self::fail('expected BuildCacheUnavailable');
            } catch (BuildCacheUnavailable) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPruneRunsExactlyTheBuildCachePruneAndNothingElse(): void
    {
        $runner = new RecordingCommandRunner();
        $runner->expect(['docker', 'builder', 'prune'], new CommandResult(0, "Deleted build cache objects:\nabc\nTotal:\t296GB\n"));
        $lines = [];

        $reclaimed = new BuildCache($runner, sys_get_temp_dir())->prune(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame('296GB', $reclaimed);
        self::assertSame([['docker', 'builder', 'prune', '-a', '-f']], array_map(static fn ($c): array => $c->argv, $runner->calls()));
        self::assertContains('Total:	296GB', $lines);
    }

    public function testAFailedPruneIsReported(): void
    {
        $runner = new RecordingCommandRunner();
        $runner->expect(['docker', 'builder', 'prune'], new CommandResult(1, '', 'daemon error'));

        $this->expectException(BuildCacheUnavailable::class);
        new BuildCache($runner, sys_get_temp_dir())->prune();
    }

    public function testReclaimedUnderstandsBothDockerWordings(): void
    {
        self::assertSame('1.2GB', BuildCache::reclaimed("x\nTotal reclaimed space: 1.2GB\n"));
        self::assertSame('', BuildCache::reclaimed('nothing'));
    }
}
