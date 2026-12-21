<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Api\Token\ApiTokenIssuer;
use App\Api\Token\InvalidApiTokenRequest;
use App\Api\Token\IssuedToken;
use App\Domain\ApiToken\ApiScope;
use App\Domain\ApiToken\ApiTokenRepository;
use App\Fleet\Audit\AuditLog;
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
        // Never longer than the old token's own 5 days.
        self::assertLessThanOrEqual(5 * 86400, $body['expires_in_seconds']);
        self::assertGreaterThan(4 * 86400, $body['expires_in_seconds']);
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
        // 10 days left of the 90: the successor is capped at the limit, not the old token's 5 days either way.
        self::assertLessThanOrEqual(5 * 86400, $first['expires_in_seconds']);
        self::assertGreaterThan(4 * 86400, $first['expires_in_seconds']);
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

    public function testARenewalNeverLengthensAToken(): void
    {
        $issuer = self::getContainer()->get(ApiTokenIssuer::class);
        self::assertInstanceOf(ApiTokenIssuer::class, $issuer);
        $old = $issuer->issue('short', 'test', [ApiScope::Read], ['blog'], [], [], new \DateTimeImmutable('+1 day'), 'cli');

        $body = $this->call('POST', self::RENEW, $old->secret);

        self::assertResponseStatusCodeSame(201);
        self::assertLessThanOrEqual(86400, $body['expires_in_seconds']);
    }

    public function testASecondRenewalOfTheSameTokenIsRefusedAndForksNothing(): void
    {
        $old = $this->issue();
        $this->call('POST', self::RENEW, $old->secret);
        self::assertResponseStatusCodeSame(201);

        $this->call('POST', self::RENEW, $old->secret);

        self::assertResponseStatusCodeSame(401);
        $live = array_filter($this->tokens()->all(), static fn ($t): bool => !$t->isRevoked());
        self::assertCount(1, $live);
    }

    public function testAStaleCopyLosesTheConditionalRevokeAndNoSuccessorIsMinted(): void
    {
        $issuer = self::getContainer()->get(ApiTokenIssuer::class);
        self::assertInstanceOf(ApiTokenIssuer::class, $issuer);
        $old = $this->issue();
        // Another request revokes the row behind this process's back: the in-memory entity still looks active.
        $this->em()->getConnection()->executeStatement('UPDATE api_token SET revoked_at = :now WHERE id = :id', ['now' => '2026-01-01 00:00:00', 'id' => $old->token->id()]);
        self::assertFalse($old->token->isRevoked());

        try {
            $issuer->renew($old->token, 'token:x');
            self::fail('The stale renewal must be refused.');
        } catch (InvalidApiTokenRequest) {
        }

        self::assertCount(1, $this->tokens()->all());
    }

    public function testRenewingAnExpiredOrRevokedTokenIsRefusedAndAudited(): void
    {
        $issuer = self::getContainer()->get(ApiTokenIssuer::class);
        self::assertInstanceOf(ApiTokenIssuer::class, $issuer);
        $revoked = $this->issue();
        $issuer->revoke($revoked->token, 'cli');
        $expired = $issuer->issue('old', 'test', [ApiScope::Read], ['blog'], [], [], new \DateTimeImmutable('+1 day'), 'cli');
        $this->em()->getConnection()->executeStatement('UPDATE api_token SET expires_at = :t WHERE id = :id', ['t' => '2020-01-01 00:00:00', 'id' => $expired->token->id()]);
        $this->em()->clear();

        foreach ([$revoked->token->id(), $expired->token->id()] as $id) {
            $token = $this->tokens()->find((int) $id);
            self::assertNotNull($token);
            try {
                $issuer->renew($token, 'token:'.$id);
                self::fail('Refused expected.');
            } catch (InvalidApiTokenRequest) {
            }
        }

        $subjects = array_map(static fn ($e): string => $e->subject(), self::getContainer()->get(AuditLog::class)->latest(20, AuditLog::API_DENIED));
        self::assertCount(1, array_filter($subjects, static fn (string $s): bool => str_contains($s, 'revoked')));
        self::assertCount(1, array_filter($subjects, static fn (string $s): bool => str_contains($s, 'expired')));
    }

    public function testTheGraceRefusalAndTheDeniedAuditForTheLimitAndTerminalWrite(): void
    {
        $issuer = self::getContainer()->get(ApiTokenIssuer::class);
        self::assertInstanceOf(ApiTokenIssuer::class, $issuer);
        $old = $this->issue();
        $issuer->rotate($old->token, 'cli', 600);

        try {
            $issuer->renew($old->token, 'token:y');
            self::fail('A token already in its grace period cannot renew.');
        } catch (InvalidApiTokenRequest) {
        }
        $limit = $this->issue(origin: new \DateTimeImmutable('-91 days'));
        $this->call('POST', self::RENEW, $limit->secret);
        $terminal = $this->issue([ApiScope::Read, ApiScope::TerminalWrite], [$this->clientIp]);
        $this->call('POST', self::RENEW, $terminal->secret);

        $subjects = implode("\n", array_map(static fn ($e): string => $e->subject(), self::getContainer()->get(AuditLog::class)->latest(20, AuditLog::API_DENIED)));
        self::assertStringContainsString('already_renewed', $subjects);
        self::assertStringContainsString('renewal_limit_reached', $subjects);
        self::assertStringContainsString('terminal_write', $subjects);
    }

    public function testARenewalNeverWidensTheScopesOrProjects(): void
    {
        $old = $this->issue([ApiScope::Read]);

        $body = $this->call('POST', self::RENEW, $old->secret);

        self::assertSame(['read'], $body['scopes']);
        self::assertSame(['blog'], $body['projects']);
    }

    public function testTheExpiryHeaderAlsoComesOnErrorResponses(): void
    {
        $limit = $this->issue(origin: new \DateTimeImmutable('-91 days'));

        $this->call('POST', self::RENEW, $limit->secret);
        self::assertResponseStatusCodeSame(409);
        self::assertNotNull($this->client->getResponse()->headers->get('X-Fleet-Token-Expires-In'));

        $this->call('GET', '/api/v1/no-such-endpoint', $limit->secret);
        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        self::assertNotNull($this->client->getResponse()->headers->get('X-Fleet-Token-Expires-In'));
    }

    private function tokens(): ApiTokenRepository
    {
        $repository = self::getContainer()->get(ApiTokenRepository::class);
        self::assertInstanceOf(ApiTokenRepository::class, $repository);

        return $repository;
    }
}
