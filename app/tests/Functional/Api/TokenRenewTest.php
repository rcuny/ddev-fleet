<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Api\Token\ApiTokenIssuer;
use App\Api\Token\InvalidApiTokenRequest;
use App\Api\Token\IssuedToken;
use App\Domain\ApiToken\ApiScope;
use App\Tests\Support\AdminTestCase;

/**
 * FLE-424: self-renewal with an absolute limit, the expiry header, and terminal:write kept to administrators.
 */
final class TokenRenewTest extends AdminTestCase
{
    private const string RENEW = '/api/v1/tokens/self/renew';

    /**
     * @param list<ApiScope> $scopes
     * @param list<string>   $ipAllow
     */
    private function issue(array $scopes = [ApiScope::Read, ApiScope::Lifecycle], array $ipAllow = [], ?string $owner = null, ?\DateTimeImmutable $origin = null): IssuedToken
    {
        $issuer = self::getContainer()->get(ApiTokenIssuer::class);
        self::assertInstanceOf(ApiTokenIssuer::class, $issuer);

        return $issuer->issue('orchestrator', 'test', $scopes, ['blog'], [] === $ipAllow ? [] : ['dev-*'], $ipAllow, new \DateTimeImmutable('+5 days'), 'cli', null, $owner, null, '', $origin);
    }

    /**
     * @return array<string, mixed>
     */
    private function call(string $method, string $uri, string $bearer): array
    {
        $this->client->request($method, $uri, server: ['HTTP_X_FLEET_STAND_IN_ROLE' => 'none', 'REMOTE_ADDR' => $this->clientIp, 'HTTP_AUTHORIZATION' => 'Bearer '.$bearer]);
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($decoded) ? $decoded : [];
    }

    public function testEveryApiResponseCarriesTheExpiryInSeconds(): void
    {
        $issued = $this->issue();

        $this->call('GET', '/api/v1/tokens/self', $issued->secret);

        $seconds = (int) $this->client->getResponse()->headers->get('X-Fleet-Token-Expires-In');
        self::assertGreaterThan(4 * 86400, $seconds);
        self::assertLessThanOrEqual(5 * 86400, $seconds);
    }

    public function testNoHeaderWithoutAValidToken(): void
    {
        $this->client->request('GET', '/api/v1/tokens/self', server: ['HTTP_X_FLEET_STAND_IN_ROLE' => 'none', 'REMOTE_ADDR' => $this->clientIp]);

        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->client->getResponse()->headers->get('X-Fleet-Token-Expires-In'));
    }

    public function testATokenRenewsItselfAndTheOldOneDies(): void
    {
        $old = $this->issue();

        $body = $this->call('POST', self::RENEW, $old->secret);

        self::assertResponseStatusCodeSame(201);
        self::assertStringStartsWith('flt_svc_', $body['token']);
        self::assertNotSame($old->secret, $body['token']);
        self::assertSame('orchestrator', $body['name']);
        self::assertSame(['read', 'lifecycle'], $body['scopes']);
        self::assertSame(['blog'], $body['projects']);
        self::assertSame($old->token->id(), $body['rotated_from']);
        self::assertGreaterThan(29 * 86400, $body['expires_in_seconds']);
        self::assertSame((string) $body['expires_in_seconds'], $this->client->getResponse()->headers->get('X-Fleet-Token-Expires-In'));

        $this->call('GET', '/api/v1/tokens/self', $old->secret);
        self::assertResponseStatusCodeSame(401);
        $this->call('GET', '/api/v1/tokens/self', $body['token']);
        self::assertResponseStatusCodeSame(200);
    }

    public function testTheLimitIsMeasuredFromTheFirstApprovalAndSurvivesRenewals(): void
    {
        $old = $this->issue(origin: new \DateTimeImmutable('-80 days'));

        $first = $this->call('POST', self::RENEW, $old->secret);

        self::assertResponseStatusCodeSame(201);
        // 10 days left of the 90: the successor is capped at the limit, not the 30-day default.
        self::assertLessThanOrEqual(10 * 86400, $first['expires_in_seconds']);
        self::assertGreaterThan(9 * 86400, $first['expires_in_seconds']);
        self::assertEqualsWithDelta(
            new \DateTimeImmutable('-80 days')->modify('+90 days')->getTimestamp(),
            new \DateTimeImmutable($first['renewal_limit_at'])->getTimestamp(),
            5,
        );
    }

    public function testAfterTheLimitAPersonMustApproveAgain(): void
    {
        $old = $this->issue(origin: new \DateTimeImmutable('-91 days'));

        $body = $this->call('POST', self::RENEW, $old->secret);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('renewal_limit_reached', $body['code']);
        // The token itself keeps working until it expires.
        $this->call('GET', '/api/v1/tokens/self', $old->secret);
        self::assertResponseStatusCodeSame(200);
    }

    public function testATerminalWriteTokenNeverRenewsItself(): void
    {
        $old = $this->issue([ApiScope::Read, ApiScope::TerminalWrite], [$this->clientIp]);

        $body = $this->call('POST', self::RENEW, $old->secret);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('renewal_refused', $body['code']);
    }

    public function testAMemberOwnedTokenCannotHoldTerminalWrite(): void
    {
        $this->expectException(InvalidApiTokenRequest::class);

        $this->issue([ApiScope::Read, ApiScope::TerminalWrite], ['10.0.0.1'], 'alice');
    }

    public function testRenewalNeedsPost(): void
    {
        $issued = $this->issue();

        $this->call('GET', self::RENEW, $issued->secret);

        self::assertResponseStatusCodeSame(405);
    }
}
