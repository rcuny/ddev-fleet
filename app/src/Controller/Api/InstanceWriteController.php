<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Api\Http\ApiProblem;
use App\Api\Read\CapacityVerdict;
use App\Api\Write\DestroyGuard;
use App\Api\Write\IdempotencyClaim;
use App\Api\Write\JsonBody;
use App\Api\Write\WriteSupport;
use App\Domain\ApiToken\ApiScope;
use App\Domain\Instance\InstanceRepository;
use App\Domain\Job\Job;
use App\Domain\Job\JobTrigger;
use App\Domain\Project\ProjectRepository;
use App\Fleet\Host\Capacity\HostCapacity;
use App\Fleet\Instances\DeployInput;
use App\Fleet\Instances\InstanceService;
use App\Fleet\Instances\OperationOptions;
use App\Fleet\Instances\Selector;
use App\Security\Api\ApiAuthorizer;
use App\Security\Api\ApiTokenUser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The instance write endpoints (design section 6.1): deploy and redeploy need `deploy`; start and stop need
 * `lifecycle`; destroy needs `lifecycle` and the `lifecycle:destroy` flag. Every one is limited to the token's
 * projects, answers `202` with the job to poll, and is audited. Destroy refuses the protected `*--main` instances and
 * requires `If-Match` (428 when missing) on the instance's `created_at`, so a stale id never destroys a newer instance that reused it.
 * There is no dispatch endpoint: dispatch stays the Jira webhook. Every write but the batch takes an optional
 * `Idempotency-Key` (FLE-385): a repeat answers `202` with the first job and `Idempotent-Replayed: true`.
 */
final readonly class InstanceWriteController
{
    private const int BATCH_MAX = 20;

    public function __construct(
        private ApiAuthorizer $authorizer,
        private InstanceService $service,
        private InstanceRepository $instances,
        private ProjectRepository $projects,
        private HostCapacity $capacity,
        private WriteSupport $support,
    ) {
    }

    #[Route('/api/v1/instances', name: 'api_v1_instance_deploy', methods: ['POST'])]
    public function deploy(Request $request): Response
    {
        $this->authorizer->require(ApiScope::Deploy);
        $body = JsonBody::of($request);
        $project = $body->string('project', true) ?? '';
        $token = $this->authorizer->require(ApiScope::Deploy, $project);
        $template = $body->string('template');
        $branch = $body->string('branch');
        $label = $body->string('label');

        // A repeat of an accepted key answers from its job before the capacity gate: its own instance may fill the slot.
        $claim = $this->support->claim($request, $token, 'deploy', $project, ['project' => $body->raw('project'), 'template' => $body->raw('template'), 'branch' => $body->raw('branch'), 'label' => $body->raw('label')]);
        if (null !== ($replay = $this->support->replayIfAny($token, $claim))) {
            return $replay;
        }

        $found = $this->projects->findByName($project) ?? throw ApiProblem::notFound(\sprintf('No project "%s".', $project));
        $gate = CapacityVerdict::evaluate($this->capacity->report(), $project, $template ?? $found->defaultTemplate() ?? '');
        // No CPU allotment known (a host that reports no threads) means nothing to gate on.
        if (null !== $gate && !$gate['ok'] && $gate['cores']['effective_threads'] > 0) {
            throw ApiProblem::capacityFull($gate);
        }

        return $this->support->submit($token, $claim, 'deploy', null, fn (): Job => $this->service->requestDeploy(new DeployInput($project, $template, $branch, $label), JobTrigger::Api, $token->getUserIdentifier(), $claim)[0]);
    }

    #[Route('/api/v1/instances/{id}/redeploy', name: 'api_v1_instance_redeploy', methods: ['POST'], requirements: ['id' => '[^/:]+'])]
    public function redeploy(string $id, Request $request): Response
    {
        $token = $this->authorizeInstance(ApiScope::Deploy, $id);
        $body = JsonBody::of($request);
        $fields = ['template' => $body->raw('template'), 'force' => $body->raw('force'), 'branch' => $body->raw('branch')];
        $claim = $this->support->claim($request, $token, 'redeploy', $id, $fields);
        $options = new OperationOptions(template: $body->string('template'), force: $body->bool('force'), branch: $body->string('branch'));

        return $this->operate('redeploy', $token, $id, $options, $claim);
    }

    #[Route('/api/v1/instances/{id}/start', name: 'api_v1_instance_start', methods: ['POST'], requirements: ['id' => '[^/:]+'])]
    public function start(string $id, Request $request): Response
    {
        $token = $this->authorizeInstance(ApiScope::Lifecycle, $id);

        return $this->operate('start', $token, $id, new OperationOptions(), $this->support->claim($request, $token, 'start', $id));
    }

    #[Route('/api/v1/instances/{id}/stop', name: 'api_v1_instance_stop', methods: ['POST'], requirements: ['id' => '[^/:]+'])]
    public function stop(string $id, Request $request): Response
    {
        $token = $this->authorizeInstance(ApiScope::Lifecycle, $id);

        return $this->operate('stop', $token, $id, new OperationOptions(), $this->support->claim($request, $token, 'stop', $id));
    }

    #[Route('/api/v1/instances/{id}', name: 'api_v1_instance_destroy', methods: ['DELETE'], requirements: ['id' => '[^/:]+'])]
    public function destroy(string $id, Request $request): Response
    {
        $ifMatch = $request->headers->get('If-Match');
        try {
            $token = $this->authorizeInstance(ApiScope::LifecycleDestroy, $id, ApiScope::Lifecycle);
        } catch (ApiProblem $problem) {
            // A repeated destroy whose instance is already gone is still a replay, not a 404 (the scopes were checked).
            $caller = 404 === $problem->getStatusCode() ? $this->authorizer->token() : null;
            $replay = null === $caller ? null : $this->support->replayIfAny($caller, $this->support->claim($request, $caller, 'destroy', $id, [], $ifMatch));

            return $replay ?? throw $problem;
        }
        $claim = $this->support->claim($request, $token, 'destroy', $id, [], $ifMatch);
        if (null !== ($replay = $this->support->replayIfAny($token, $claim))) {
            return $replay;
        }
        $instance = $this->instances->find($id) ?? throw ApiProblem::notFound('No such instance.');
        DestroyGuard::check($instance, $ifMatch);

        return $this->operate('destroy', $token, $id, new OperationOptions(), $claim);
    }

    /**
     * `POST /api/v1/instances:destroy-batch` with `{"ids": [...], "if_match": {"<id>": "<created_at>"}}`: one job per
     * instance and a result per id (`207`). A refused id does not stop the others.
     */
    #[Route('/api/v1/instances:destroy-batch', name: 'api_v1_instance_destroy_batch', methods: ['POST'])]
    public function destroyBatch(Request $request): Response
    {
        $token = $this->authorizer->require(ApiScope::Lifecycle);
        $this->authorizer->require(ApiScope::LifecycleDestroy);
        $body = JsonBody::of($request);
        $ids = $body->array('ids');
        if (null === $ids || [] === $ids || !array_is_list($ids) || [] !== array_filter($ids, static fn (mixed $v): bool => !\is_string($v) || '' === $v)) {
            throw ApiProblem::validation(['ids' => 'Must be a non-empty list of instance ids.']);
        }
        if (\count($ids) > self::BATCH_MAX) {
            throw ApiProblem::validation(['ids' => \sprintf('At most %d ids per call.', self::BATCH_MAX)]);
        }
        /** @var list<string> $ids */
        $ids = array_values(array_unique($ids));
        $match = $body->array('if_match') ?? [];

        $results = [];
        foreach ($ids as $id) {
            $ifMatch = $match[$id] ?? null;
            try {
                $instance = $this->instances->find($id);
                if (null === $instance) {
                    throw ApiProblem::notFound('No such instance.');
                }
                $this->authorizer->require(ApiScope::Lifecycle, $instance->project()->name());
                $this->authorizer->require(ApiScope::LifecycleDestroy, $instance->project()->name());
                DestroyGuard::check($instance, \is_string($ifMatch) ? $ifMatch : null);
                $job = $this->support->run(fn (): array => $this->service->request('destroy', new Selector([$id]), new OperationOptions(), JobTrigger::Api, $token->getUserIdentifier()))[0];
                $this->support->audit($token, 'destroy', $id, $job);
                $results[] = ['id' => $id, 'accepted' => true, 'job' => WriteSupport::jobRef($job)];
            } catch (ApiProblem $problem) {
                $results[] = ['id' => $id, 'accepted' => false, 'status' => $problem->getStatusCode(), 'code' => $problem->problemCode(), 'detail' => $problem->getMessage()];
            }
        }

        return new JsonResponse(['results' => $results], Response::HTTP_MULTI_STATUS);
    }

    /**
     * Scope(s) and project check for an existing instance; 404 for a missing one (after the scope check).
     * $also is a second scope required together with $scope.
     */
    private function authorizeInstance(ApiScope $scope, string $id, ?ApiScope $also = null): ApiTokenUser
    {
        $instance = $this->instances->find($id);
        if (null === $instance) {
            $this->authorizer->require($also ?? $scope);
            $this->authorizer->require($scope);

            throw ApiProblem::notFound('No such instance.');
        }
        $project = $instance->project()->name();
        if (null !== $also) {
            $this->authorizer->require($also, $project);
        }

        return $this->authorizer->require($scope, $project);
    }

    private function operate(string $op, ApiTokenUser $token, string $id, OperationOptions $options, ?IdempotencyClaim $claim): Response
    {
        // Before the busy check: a repeat of a running start answers 202 with its own job, not 409.
        if (null !== ($replay = $this->support->replayIfAny($token, $claim))) {
            return $replay;
        }

        return $this->support->submit($token, $claim, $op, $id, fn (): Job => $this->service->request($op, new Selector([$id]), $options, JobTrigger::Api, $token->getUserIdentifier(), $claim)[0]);
    }
}
