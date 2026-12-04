<?php

declare(strict_types=1);

namespace App\Command;

use App\Fleet\Host\Docker\BuildCache;
use App\Fleet\Host\Docker\BuildCachePurge;
use App\Fleet\Host\Docker\BuildCacheUnavailable;
use App\Health\HostHealthReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * FLE-396: `sudo fleet fleet:host:prune-build-cache [--dry-run]` purges Docker's build cache (`docker builder prune -a
 * -f`), the same service as the Docker tab of /admin/host. `--dry-run` only reads `docker system df` and prints the
 * reclaimable size. Nothing but the build cache is ever pruned. Refuses while a purge job is queued or running.
 */
#[AsCommand(name: 'fleet:host:prune-build-cache', description: 'Purge the Docker build cache (images, containers and volumes are not touched)')]
final class HostPruneBuildCacheCommand extends Command
{
    public function __construct(private readonly BuildCache $cache, private readonly BuildCachePurge $purge)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only print the build cache size and what a purge would reclaim');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $say = static fn (string $line) => $output->writeln(OutputFormatter::escape($line));
        try {
            if (true === $input->getOption('dry-run')) {
                $usage = $this->cache->usage();
                $say(\sprintf('Build cache: %s, reclaimable: %s. Free space on /: %s.', $usage->size, $usage->reclaimable, HostHealthReport::bytes($usage->freeBytes)));
                $say('Dry run: nothing was purged.');

                return Command::SUCCESS;
            }
            if (null !== $this->purge->activeJob()) {
                $output->writeln('<error>A build cache purge is already queued or running. Wait for it to finish.</error>');

                return Command::FAILURE;
            }
            $say('Free space on / before: '.HostHealthReport::bytes($this->cache->freeBytes()));
            $reclaimed = $this->cache->prune($say);
            $say('Total reclaimed: '.('' === $reclaimed ? 'unknown' : $reclaimed));
            $say('Free space on / after: '.HostHealthReport::bytes($this->cache->freeBytes()));
        } catch (BuildCacheUnavailable $e) {
            $output->writeln('<error>'.OutputFormatter::escape($e->getMessage()).'</error>');

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
