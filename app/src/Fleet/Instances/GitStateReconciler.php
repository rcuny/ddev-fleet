<?php

declare(strict_types=1);

namespace App\Fleet\Instances;

use App\Domain\Instance\Instance;
use App\Domain\Instance\InstanceRepository;
use App\Domain\Instance\InstanceState;
use App\Domain\Job\JobRepository;
use App\Fleet\FleetPaths;
use App\Fleet\Git\GitClient;
use Psr\Log\LoggerInterface;

/**
 * FLE-394: keeps `Instance::branch` and `headSha` true to the live checkout, which people move with `git checkout`
 * inside the instance, outside Fleet. `branch` always holds the live branch; `deployedBranch` keeps the branch of the
 * last deploy, so the UI can say "changed outside Fleet". A redeploy without `--branch` therefore deploys what is
 * checked out now. A detached HEAD keeps the stored branch, records the head and sets `detached`. Writes happen only
 * when something differs; git errors are logged and never reach the caller.
 */
final readonly class GitStateReconciler
{
    public function __construct(
        private InstanceRepository $instances,
        private JobRepository $jobs,
        private GitClient $git,
        private FleetPaths $paths,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Reconciles every instance whose checkout can be read; returns the ids that were updated.
     *
     * @return list<string>
     */
    public function reconcileAll(): array
    {
        $all = array_values(array_filter($this->instances->all(), self::reconcilable(...)));
        $busy = [] === $all ? [] : $this->jobs->activeInstanceIds(array_map(static fn (Instance $i): string => $i->id(), $all));
        $changed = [];
        foreach ($all as $instance) {
            if (!\in_array($instance->id(), $busy, true) && $this->apply($instance)) {
                $changed[] = $instance->id();
            }
        }

        return $changed;
    }

    /**
     * Reconciles one instance; true when something was written. An instance mid-deploy or mid-destroy is left alone.
     */
    public function reconcile(Instance $instance): bool
    {
        if (!self::reconcilable($instance) || [] !== $this->jobs->activeInstanceIds([$instance->id()])) {
            return false;
        }

        return $this->apply($instance);
    }

    private static function reconcilable(Instance $instance): bool
    {
        return !\in_array($instance->state(), [InstanceState::Deploying, InstanceState::Destroying], true);
    }

    private function apply(Instance $instance): bool
    {
        try {
            $dir = $this->paths->instanceDir($instance->id());
            if (!is_dir($dir.'/.git') && !is_file($dir.'/.git')) {
                return false;
            }
            $live = $this->git->currentBranch($dir);
            if (null === $live) {
                $this->logger->warning('Git state of instance {id} could not be read.', ['id' => $instance->id()]);

                return false;
            }
            $head = $this->git->head($dir);
            $detached = '' === $live;

            $dirty = false;
            // An instance deployed before FLE-394 has no deploy-time branch: the stored one is it.
            if (null === $instance->deployedBranch()) {
                $instance->recordDeployedBranch($instance->branch());
                $dirty = true;
            }
            if (!$detached && $live !== $instance->branch()) {
                $instance->changeBranch($live);
                $dirty = true;
            }
            if ($detached !== $instance->isDetached()) {
                $instance->markDetached($detached);
                $dirty = true;
            }
            if ('' !== $head && $head !== $instance->headSha()) {
                $instance->recordHead($head);
                $dirty = true;
            }
            if ($dirty) {
                $this->instances->save($instance);
            }

            return $dirty;
        } catch (\Throwable $e) {
            $this->logger->error('Git state reconciliation of instance {id} failed.', ['id' => $instance->id(), 'exception' => $e]);

            return false;
        }
    }
}
