<?php

declare(strict_types=1);

namespace App\Fleet\Jobs\Type;

use App\Domain\Instance\InstanceRepository;
use App\Domain\Instance\InstanceState;
use App\Domain\Job\Job;
use App\Fleet\Ddev\Ddev;
use App\Fleet\Ddev\DdevUnavailable;
use App\Fleet\FleetPaths;
use App\Fleet\Isolation\PreStartGate;
use App\Fleet\Jobs\JobFailed;
use App\Fleet\Jobs\JobFeed;
use App\Fleet\Jobs\JobLog;
use App\Fleet\Jobs\JobType;
use App\Fleet\Shell\CommandResult;
use App\Fleet\Shell\CommandRunnerException;
use App\Fleet\Ssh\InstanceSshAgent;
use Psr\Clock\ClockInterface;

/**
 * Starts a stopped instance. Params: `timeout` (seconds, optional) and `retryPortConflict`: when ddev fails because a
 * port or the container network could not be set up, or a container of the project exited during its entrypoint
 * (FLE-400: a re-created `~/.claude` symlink makes DDEV's homeadditions copy fail on a restart; `ddev stop` removes the
 * containers, so the next start gets fresh ones), stop and start once more. A failed start leaves the state alone;
 * the status watcher reports what ddev says.
 */
final readonly class StartJob implements JobType
{
    public function __construct(
        private InstanceRepository $instances,
        private Ddev $ddev,
        private FleetPaths $paths,
        private JobFeed $feed,
        private ClockInterface $clock,
        private InstanceSshAgent $agent,
        private PreStartGate $preStart,
    ) {
    }

    public function name(): string
    {
        return 'start';
    }

    public function execute(Job $job, JobLog $log): void
    {
        $instance = null === $job->instanceId() ? null : $this->instances->find($job->instanceId());
        if (null === $instance) {
            throw new JobFailed('instance no longer exists');
        }
        $dir = $this->paths->instanceDir($instance->id());
        if (!is_dir($dir)) {
            throw new JobFailed('instance directory not found');
        }

        $params = $job->params();
        $timeout = \is_int($params['timeout'] ?? null) || \is_float($params['timeout'] ?? null) ? (float) $params['timeout'] : null;

        // A project that opted in to git over SSH in the container gets its own agent back (FLE-145): it does not survive
        // a reboot. Ruling: a failure is only logged here so a stopped instance can still start; deploy is the strict place.
        if (!$instance->project()->containerSsh()) {
            // Opted out (FLE-167): no agent, and no override that would mount its socket directory.
            if ($this->agent->cleanUp($instance->id(), $dir)) {
                $log->line('removed the ssh-agent and its compose override: this project no longer uses container_ssh');
            }
        } else {
            if (!$this->agent->hasKeyFor($instance)) {
                $log->line('warning: the host has no push key; no ssh-agent for this instance');
            } else {
                try {
                    $this->agent->startFor($instance);
                } catch (\RuntimeException $e) {
                    $log->line('warning: '.$e->getMessage().' Git over SSH in the container will fail.');
                }
            }
        }

        $this->preStart->enforce($instance, $dir, $log);
        try {
            $result = $this->ddev->start($dir, $log->output(...), $timeout);
            if (!$result->isSuccess() && true === ($params['retryPortConflict'] ?? false)) {
                $reason = Ddev::isPortConflict(self::output($result)) ? 'port conflict on start' : $this->exitedContainerReason($instance->id(), $log);
                if (null !== $reason) {
                    $log->line($reason.' - retrying with stop+start');
                    $this->ddev->stop($dir, $log->output(...), $timeout);
                    $result = $this->ddev->start($dir, $log->output(...), $timeout);
                }
            }
        } catch (CommandRunnerException $e) {
            throw new JobFailed('ddev start did not finish: '.$e->getMessage());
        }
        if (!$result->isSuccess()) {
            throw new JobFailed(\sprintf('ddev start failed with exit code %d', $result->exitCode).(true === ($params['retryPortConflict'] ?? false) ? $this->exitedContainerDetail($instance->id()) : ''), $result->exitCode);
        }

        $instance->changeState(InstanceState::Running, $this->clock->now());
        $this->instances->save($instance);
        $this->feed->instanceChanged($instance->id());
        $this->preStart->verifyStarted($instance, $dir, $log);
    }

    /**
     * @return list<string> the names of the project's containers that are not running
     */
    private function exitedContainers(string $project): array
    {
        try {
            $rows = $this->ddev->projectContainerHealth($project);
        } catch (DdevUnavailable) {
            return [];
        }

        return array_values(array_map(static fn (array $r): string => $r['name'], array_filter($rows, static fn (array $r): bool => !$r['running'])));
    }

    /**
     * A container that exited during a failed start (its entrypoint died) is worth one stop+start; the reason names it
     * and its last log line, so the cause shows in the job log without ssh (FLE-400).
     */
    private function exitedContainerReason(string $project, JobLog $log): ?string
    {
        $exited = $this->exitedContainers($project);
        if ([] === $exited) {
            return null;
        }
        $line = $this->ddev->lastContainerLogLine($exited[0]);
        $log->line(\sprintf('container %s exited%s', $exited[0], null === $line ? '' : ': '.$line));

        return 'container exited during start';
    }

    private function exitedContainerDetail(string $project): string
    {
        $exited = $this->exitedContainers($project);
        if ([] === $exited) {
            return '';
        }
        $line = $this->ddev->lastContainerLogLine($exited[0]);

        return \sprintf('; container %s exited%s', $exited[0], null === $line ? '' : ': '.$line);
    }

    private static function output(CommandResult $result): string
    {
        return $result->stdout."\n".$result->stderr;
    }
}
