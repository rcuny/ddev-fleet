<?php

declare(strict_types=1);

namespace App\Command\Instance;

use App\Command\Support\FieldErrors;
use App\Command\Support\JsonOutput;
use App\Domain\Instance\Instance;
use App\Domain\Instance\InstanceRepository;
use App\Domain\Instance\InstanceState;
use App\Domain\Project\ProjectRepository;
use App\Fleet\Instances\InstanceNaming;
use App\Fleet\Projects\NotFound;
use App\Fleet\Projects\ValidationFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'fleet:instance:list', description: 'List the instances')]
final class ListCommand extends Command
{
    public function __construct(private readonly InstanceRepository $instances, private readonly ProjectRepository $projects)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('project', null, InputOption::VALUE_REQUIRED, 'Only the instances of this project')
            ->addOption('state', null, InputOption::VALUE_REQUIRED, 'Only the instances in this state')
        ;
        JsonOutput::addOptions($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $out = JsonOutput::of($input, $output, FieldErrors::instance());

        return $out->run(function () use ($input, $out): void {
            $project = $input->getOption('project');
            $state = $input->getOption('state');
            if (\is_string($state) && null === InstanceState::tryFrom($state)) {
                throw new ValidationFailed(['state' => 'Unknown state.']);
            }
            if (\is_string($project)) {
                $found = $this->instances->byProject($this->projects->findByName($project) ?? throw NotFound::project($project));
            } else {
                $found = $this->instances->all();
            }
            $rows = [];
            foreach ($found as $instance) {
                if (\is_string($state) && $instance->state()->value !== $state) {
                    continue;
                }
                $rows[] = self::row($instance);
            }

            $long = [];
            foreach ($found as $instance) {
                if ($instance->project()->typesense() && [] !== InstanceNaming::overlongContainers($instance->id(), [InstanceNaming::longestServiceName()])) {
                    $long[] = $instance->id();
                }
            }
            $payload = $out->withWarning(['instances' => $rows], self::overlongWarning($long));

            $out->emit($payload, static function (JsonOutput $out) use ($rows): void {
                if ([] === $rows) {
                    $out->success('No instances.');

                    return;
                }
                $out->table(
                    ['Id', 'State', 'Branch', 'Template', 'Head', 'RAM MiB', 'Created', 'Deployed', 'Protected'],
                    array_map(static fn (array $r): array => [$r['id'], $r['state'], $r['branch'], $r['template'], substr((string) $r['head'], 0, 8), $r['ramMib'] ?? '-', $r['createdAt'], $r['deployedAt'] ?? '-', $r['protected'] ? 'yes' : ''], $rows),
                );
            });
        });
    }

    /**
     * @param list<string> $ids ids of instances whose add-on container names exceed 63 characters
     */
    public static function overlongWarning(array $ids): ?string
    {
        if ([] === $ids) {
            return null;
        }

        return \sprintf(
            '%d instance id(s) are too long for add-on services such as typesense-dashboard (container name over 63 characters, the router answers 502 for them): %s. Redeploy them under a shorter label.',
            \count($ids),
            implode(', ', $ids),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(Instance $i): array
    {
        return [
            'id' => $i->id(),
            'project' => $i->project()->name(),
            'state' => $i->state()->value,
            'branch' => $i->branch(),
            'deployedBranch' => $i->deployedBranch(),
            'detached' => $i->isDetached(),
            'template' => $i->templateName(),
            'head' => $i->headSha(),
            'ramMib' => $i->ramMib(),
            'createdAt' => $i->createdAt()->format(\DATE_ATOM),
            'deployedAt' => $i->deployedAt()?->format(\DATE_ATOM),
            'protected' => $i->isProtected(),
        ];
    }
}
