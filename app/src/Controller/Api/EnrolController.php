<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Api\Enrol\EnrolmentCodeService;
use App\Api\Http\ApiProblem;
use App\Api\Http\ClientAddress;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `POST /api/v1/auth/enrol` (FLE-423): the one public API endpoint. A client sends `{"code": "XXXX-XXXX-XXXX"}` and gets
 * a token from the profile the code was minted for, once. Own firewall without authentication (the code is the
 * credential), a per-address rate limit that counts every attempt, and one answer for every failure: it never says
 * whether the code, its profile or its project exists.
 */
final readonly class EnrolController
{
    public function __construct(
        private EnrolmentCodeService $service,
        #[Autowire(service: 'limiter.enrol_exchange')]
        private RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/api/v1/auth/enrol', name: 'api_v1_auth_enrol', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        $address = ClientAddress::of($request);
        $limit = $this->limiter->create(self::limiterKey($address))->consume();
        if (!$limit->isAccepted()) {
            throw ApiProblem::rateLimited($limit->getRetryAfter()->getTimestamp() - time());
        }
        $raw = $request->getContent();
        $body = \strlen($raw) <= 1024 ? json_decode($raw, true) : null;
        $code = \is_array($body) && \is_string($body['code'] ?? null) ? $body['code'] : '';

        $issued = $this->service->exchange($code, $address);
        if (null === $issued) {
            throw ApiProblem::invalid('invalid_code', 'This code is not valid: it is unknown, expired or already used.');
        }
        $token = $issued->token;

        $response = new JsonResponse([
            'token' => $issued->secret,
            'id' => $token->id(),
            'name' => $token->name(),
            'scopes' => $token->scopes(),
            'projects' => $token->projects(),
            'expires_at' => $token->expiresAt()->format(\DATE_ATOM),
        ], 201);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** An IPv6 client owns a whole /64, so it is throttled as that prefix, not as the one address it can rotate. */
    private static function limiterKey(string $address): string
    {
        $packed = filter_var($address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6) ? inet_pton($address) : false;
        if (false === $packed) {
            return $address;
        }

        return bin2hex(substr($packed, 0, 8)).'/64';
    }
}
