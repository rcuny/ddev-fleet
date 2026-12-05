<?php

declare(strict_types=1);

namespace App\Fleet\Host\Docker;

use App\Fleet\Shell\CommandResult;
use App\Fleet\Shell\CommandRunner;
use App\Fleet\Shell\CommandRunnerException;
use App\Fleet\Shell\CommandTimedOut;

/**
 * FLE-396: reads and purges Docker's build cache, and nothing else. The argv are fixed here: `docker system df` to read,
 * `docker builder prune -a -f` to purge. Never `system prune`, `image prune`, `volume prune` or `container prune`: a
 * stopped DDEV project keeps its database in a volume no container is attached to.
 */
final readonly class BuildCache
{
    /** Seconds; a prune of several hundred GB can take a while. */
    public const float PRUNE_TIMEOUT = 1800.0;

    public const array READ_ARGV = ['docker', 'system', 'df', '--format', 'json'];
    public const array PRUNE_ARGV = ['docker', 'builder', 'prune', '-a', '-f'];

    public function __construct(private CommandRunner $runner, private string $rootPath)
    {
    }

    /**
     * @throws BuildCacheUnavailable
     */
    public function usage(): BuildCacheUsage
    {
        try {
            $result = $this->runner->run(self::READ_ARGV, timeout: 60.0);
        } catch (CommandTimedOut) {
            throw new BuildCacheUnavailable('Docker did not answer in time.');
        } catch (CommandRunnerException) {
            throw new BuildCacheUnavailable('Docker could not be started.');
        }
        if (!$result->isSuccess()) {
            throw new BuildCacheUnavailable('Docker could not report its disk usage.');
        }
        $row = self::buildCacheRow($result->stdout) ?? throw new BuildCacheUnavailable('Docker reported no build cache line.');

        return new BuildCacheUsage(
            \is_string($row['Size'] ?? null) ? $row['Size'] : '0B',
            \is_string($row['Reclaimable'] ?? null) ? $row['Reclaimable'] : '0B',
            $this->freeBytes(),
            $this->totalBytes(),
        );
    }

    /**
     * Runs the purge. Returns Docker's "Total" line (what it reclaimed), or "" when it printed none.
     *
     * @param (callable(string): void)|null $onLine receives each output line
     *
     * @throws BuildCacheUnavailable when the prune fails
     */
    public function prune(?callable $onLine = null): string
    {
        try {
            $result = $this->runner->run(self::PRUNE_ARGV, timeout: self::PRUNE_TIMEOUT);
        } catch (CommandTimedOut) {
            throw new BuildCacheUnavailable('The purge did not finish in time.');
        } catch (CommandRunnerException) {
            throw new BuildCacheUnavailable('Docker could not be started.');
        }
        if (null !== $onLine) {
            foreach (self::lines($result) as $line) {
                $onLine($line);
            }
        }
        if (!$result->isSuccess()) {
            throw new BuildCacheUnavailable('Docker refused the purge (exit '.$result->exitCode.').');
        }

        return self::reclaimed($result->stdout);
    }

    public function freeBytes(): ?int
    {
        $free = @disk_free_space($this->rootPath);

        return false === $free ? null : (int) $free;
    }

    public function totalBytes(): ?int
    {
        $total = @disk_total_space($this->rootPath);

        return false === $total ? null : (int) $total;
    }

    /** "Total: 1.2GB" or "Total reclaimed space: 1.2GB" -> "1.2GB". */
    public static function reclaimed(string $output): string
    {
        return 1 === preg_match('/^Total(?: reclaimed space)?:\s*(\S.*?)\s*$/mi', $output, $m) ? $m[1] : '';
    }

    /**
     * `docker system df --format json` prints one JSON object per line (or, on some versions, one array).
     *
     * @return array<string, mixed>|null
     */
    public static function buildCacheRow(string $output): ?array
    {
        $rows = [];
        $whole = json_decode($output, true);
        if (\is_array($whole)) {
            $rows = array_is_list($whole) ? $whole : [$whole];
        } else {
            foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
                $row = json_decode($line, true);
                if (\is_array($row)) {
                    $rows[] = $row;
                }
            }
        }
        foreach ($rows as $row) {
            if (\is_array($row) && 'Build Cache' === ($row['Type'] ?? null)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function lines(CommandResult $result): array
    {
        $lines = [];
        foreach (preg_split('/\R/', trim($result->stdout."\n".$result->stderr)) ?: [] as $line) {
            if ('' !== trim($line)) {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
