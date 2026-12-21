<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Api\Http\ApiProblem;
use App\Api\Token\ApiTokenIssuer;
use App\Api\Token\InvalidApiTokenRequest;
use App\Api\Token\RenewalLimitReached;
use App\Security\Api\ApiAuthorizer;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `POST /api/v1/tokens/self/renew` (FLE-424): a valid token swaps itself for a fresh one with the same name, scopes and
 * restrictions; the old one is revoked at once. Allowed until 90 days after the first approval, then a person approves
 * again. The secret is returned once. terminal:write tokens never renew themselves.
 */
final readonly class TokenRenewController
{
    public function __construct(private ApiAuthorizer $authorizer, private ApiTokenIssuer $issuer, private ClockInterface $clock)
    {
    }

    #[Route('/api/v1/tokens/self/renew', name: 'api_v1_tokens_self_renew', methods: ['POST'])]
    public function __invoke(): JsonResponse
    {
        $user = $this->authorizer->token();

        try {
            $issued = $this->issuer->renew($user->token(), $user->getUserIdentifier());
        } catch (RenewalLimitReached $e) {
            throw ApiProblem::conflict('renewal_limit_reached', \sprintf('This token reached its renewal limit (%s). A person must approve a new one.', $e->limit->format(\DATE_ATOM)));
        } catch (InvalidApiTokenRequest $e) {
            throw ApiProblem::conflict('renewal_refused', $e->getMessage());
        }
        $token = $issued->token;

        return new JsonResponse([
            'token' => $issued->secret,
            'id' => $token->id(),
            'name' => $token->name(),
            'scopes' => $token->scopes(),
            'projects' => $token->projects(),
            'expires_at' => $token->expiresAt()->format(\DATE_ATOM),
            'expires_in_seconds' => max(0, $token->expiresAt()->getTimestamp() - $this->clock->now()->getTimestamp()),
            'renewal_limit_at' => $token->originAt()->modify('+'.ApiTokenIssuer::RENEWAL_LIMIT_DAYS.' days')->format(\DATE_ATOM),
            'rotated_from' => $token->rotatedFrom(),
        ], 201, ['X-Fleet-Token-Expires-In' => (string) max(0, $token->expiresAt()->getTimestamp() - $this->clock->now()->getTimestamp())]);
    }
}
