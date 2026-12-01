<?php

declare(strict_types=1);

namespace App\Api\Write;

use App\Api\Http\ApiProblem;
use App\Api\Http\ClientAddress;
use App\Domain\ApiIdempotency\ApiIdempotencyKey;
use App\Domain\ApiIdempotency\ApiIdempotencyKeyRepository;
use App\Domain\Job\Job;
use App\Fleet\Audit\AuditLog;
use App\Fleet\Instances\IdempotentReplay;
use App\Fleet\Projects\NotFound;
use App\Fleet\Projects\Refused;
use App\Fleet\Projects\ValidationFailed;
use App\Security\Api\ApiTokenUser;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * What every write endpoint shares: domain errors become problems, an accepted job becomes `202` with a `Location`,
 * and each accepted write is audited with the token, the target and the client address.
 *
 * FLE-385: the optional `Idempotency-Key` lives here too. {@see claim()} reads it, {@see replayIfAny()} answers a repeat
 * before the capacity gate and the busy check, and {@see submit()} runs the write, audits it and answers a request
 * that lost the race for the key like any other replay.
 */
final readonly class WriteSupport
{
    public function __construct(
        private AuditLog $audit,
        private RequestStack $requests,
        private ApiIdempotencyKeyRepository $keys,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $action
     *
     * @return T
     */
    public function run(callable $action): mixed
    {
        try {
            return $action();
        } catch (ValidationFailed $e) {
            throw ApiProblem::validation($e->errors);
        } catch (NotFound) {
            throw ApiProblem::notFound();
        } catch (Refused $e) {
            throw ApiProblem::conflict(match ($e->reason) {
                Refused::BUSY => 'instance_busy', Refused::PROTECTED => 'instance_protected', default => 'refused',
            }, $e->getMessage());
        }
    }

    /**
     * The claim of this request, or null without the header (`400 invalid_idempotency_key` for a malformed one).
     *
     * @param array<string, mixed> $fields the body fields the endpoint reads, as sent
     */
    public function claim(Request $request, ApiTokenUser $token, string $operation, string $target, array $fields = [], ?string $ifMatch = null): ?IdempotencyClaim
    {
        $key = IdempotencyHeader::parse($request);

        return null === $key ? null : new IdempotencyClaim($token->tokenId(), $key, $operation, RequestFingerprint::of($operation, $target, $fields, $ifMatch));
    }

    /**
     * The `202` replay when this token already sent this key within 24 hours; `422 idempotency_key_reused` when the
     * earlier request differed; null when the write is new.
     */
    public function replayIfAny(ApiTokenUser $token, ?IdempotencyClaim $claim): ?Response
    {
        if (null === $claim) {
            return null;
        }
        $row = $this->keys->findFresh($claim->tokenId, $claim->key, $this->clock->now());

        return null === $row ? null : $this->replayed($token, $claim, $row);
    }

    /**
     * Runs a write that creates one job, audits it and answers `202`. $target is the audit target (null: the job's instance).
     *
     * @param callable(): Job $action
     */
    public function submit(ApiTokenUser $token, ?IdempotencyClaim $claim, string $what, ?string $target, callable $action): Response
    {
        try {
            $job = $this->run($action);
        } catch (IdempotentReplay $lost) {
            return $this->replayed($token, $claim ?? throw $lost, $lost->row);
        }
        $this->audit($token, $what, $target ?? (string) $job->instanceId(), $job, $claim);

        return $this->accepted($job);
    }

    private function replayed(ApiTokenUser $token, IdempotencyClaim $claim, ApiIdempotencyKey $row): Response
    {
        if ($row->operation() !== $claim->operation || !hash_equals($row->fingerprint(), $claim->fingerprint)) {
            throw ApiProblem::keyReused();
        }
        $job = $row->job();
        $request = $this->requests->getCurrentRequest();
        $this->audit->record(
            $token->getUserIdentifier(),
            AuditLog::API_REPLAY,
            \sprintf('%s job=%s key=%s ip=%s', $claim->operation, (string) $job->id(), self::keyHint($claim->key), $request instanceof Request ? ClientAddress::of($request) : 'unknown'),
        );
        $response = $this->accepted($job);
        $response->headers->set('Idempotent-Replayed', 'true');

        return $response;
    }

    private static function keyHint(string $key): string
    {
        return substr($key, 0, 8).(\strlen($key) > 8 ? '…' : '');
    }

    public function accepted(Job $job): JsonResponse
    {
        $url = '/api/v1/jobs/'.$job->id();

        return new JsonResponse(['job' => self::jobRef($job)], Response::HTTP_ACCEPTED, ['Location' => $url]);
    }

    /**
     * @return array{id: int|null, state: string, url: string}
     */
    public static function jobRef(Job $job): array
    {
        return ['id' => $job->id(), 'state' => $job->status()->value, 'url' => '/api/v1/jobs/'.$job->id()];
    }

    public function audit(ApiTokenUser $token, string $what, string $target, Job $job, ?IdempotencyClaim $claim = null): void
    {
        $request = $this->requests->getCurrentRequest();
        $this->audit->record(
            $token->getUserIdentifier(),
            AuditLog::API_WRITE,
            \sprintf('%s %s job=%s%s ip=%s', $what, $target, (string) $job->id(), null === $claim ? '' : ' key='.self::keyHint($claim->key), $request instanceof Request ? ClientAddress::of($request) : 'unknown'),
        );
    }
}
