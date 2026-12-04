<?php

declare(strict_types=1);

namespace App\Tests\Integration\Command;

use App\Fleet\Shell\CommandResult;
use App\Fleet\Shell\RecordingCommandRunner;
use App\Tests\Support\FleetDatabase;
use App\Tests\Support\RunsFleetCommands;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** FLE-396: fleet:host:prune-build-cache shares the service of the job; --dry-run only reads `docker system df`. */
final class HostPruneBuildCacheCommandTest extends KernelTestCase
{
    use FleetDatabase;
    use RunsFleetCommands;

    protected function setUp(): void
    {
        $this->setUpFleetDatabase();
    }

    protected function tearDown(): void
    {
        $this->tearDownFleetDatabase();
        parent::tearDown();
    }

    private function runner(): RecordingCommandRunner
    {
        $runner = self::getContainer()->get('fleet.test_alias.recording_command_runner');
        self::assertInstanceOf(RecordingCommandRunner::class, $runner);

        return $runner;
    }

    /**
     * @return list<string>
     */
    private function commands(): array
    {
        return array_map(static fn ($call): string => implode(' ', $call->argv), $this->runner()->callsMatching(['docker']));
    }

    public function testDryRunOnlyReadsSystemDf(): void
    {
        $this->runner()->expect(['docker', 'system', 'df'], new CommandResult(0, '{"Type":"Build Cache","Size":"158GB","Reclaimable":"150GB (95%)"}'));

        $run = $this->cli('fleet:host:prune-build-cache', ['--dry-run' => true]);

        self::assertSame(0, $run->getStatusCode());
        self::assertStringContainsString('reclaimable: 150GB (95%)', $run->getDisplay());
        self::assertSame(['docker system df --format json'], $this->commands());
    }

    public function testItPrunesTheBuildCacheOnly(): void
    {
        $this->runner()->expect(['docker', 'builder', 'prune'], new CommandResult(0, "Total:\t296GB\n"));

        $run = $this->cli('fleet:host:prune-build-cache');

        self::assertSame(0, $run->getStatusCode());
        self::assertStringContainsString('Total reclaimed: 296GB', $run->getDisplay());
        self::assertSame(['docker builder prune -a -f'], $this->commands());
    }
}
