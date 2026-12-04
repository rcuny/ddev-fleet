<?php

declare(strict_types=1);

namespace App\Command\Instance;

use App\Domain\Instance\InstanceRepository;
use App\Fleet\Instances\GitStateReconciler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'fleet:instance:sync-git', description: 'Record the live git branch and head of instances (after a checkout made outside Fleet)')]
final class SyncGitCommand extends Command
{
    public function __construct(private readonly GitStateReconciler $reconciler, private readonly InstanceRepository $instances)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::OPTIONAL, 'One instance id; every instance when omitted');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $input->getArgument('id');
        if (\is_string($id) && '' !== $id) {
            $instance = $this->instances->find($id);
            if (null === $instance) {
                $output->writeln(\sprintf('<error>No instance "%s".</error>', $id));

                return Command::FAILURE;
            }
            $output->writeln($this->reconciler->reconcile($instance) ? \sprintf('%s updated (%s).', $id, $instance->branch()) : \sprintf('%s unchanged.', $id));

            return Command::SUCCESS;
        }
        $changed = $this->reconciler->reconcileAll();
        $output->writeln(\sprintf('%d instance(s) updated%s', \count($changed), [] === $changed ? '.' : ': '.implode(', ', $changed)));

        return Command::SUCCESS;
    }
}
