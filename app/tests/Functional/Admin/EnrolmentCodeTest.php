<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Domain\ApiToken\ApiEnrolmentCodeRepository;
use App\Domain\ApiToken\ApiTokenProfileRepository;
use App\Domain\ApiToken\ApiTokenRepository;
use App\Fleet\Audit\AuditLog;
use App\Fleet\Auth\ProjectAccessService;
use App\Fleet\Auth\UserService;
use App\Fleet\Projects\ProjectInput;
use App\Fleet\Projects\ProjectService;
use App\Tests\Support\AdminTestCase;

/** FLE-423: a member mints a one-time code (behind re-auth), a client exchanges it once over the public endpoint. */
final class EnrolmentCodeTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $projects = $this->container()->get(ProjectService::class);
        self::assertInstanceOf(ProjectService::class, $projects);
        $projects->create(new ProjectInput('demo', 'https://git.example.com/acme/demo.git'));
        $users = $this->container()->get(UserService::class);
        self::assertInstanceOf(UserService::class, $users);
        $users->create('dev-member', 'Dev Member', 'member@example.com', self::REAUTH_PASSWORD);
        $access = $this->container()->get(ProjectAccessService::class);
        self::assertInstanceOf(ProjectAccessService::class, $access);
        $access->grant('dev-member', 'demo');
        $this->confirmPassword();
        $this->post('/admin/api-token-profiles/create', ['name' => 'agent', 'project' => 'demo', 'description' => 'd', 'scopes' => ['read', 'lifecycle'], 'lifetime_days' => '30']);
    }

    private function mintCode(): string
    {
        $this->as('member');
        $this->post('/account/reauth', ['password' => self::REAUTH_PASSWORD, 'next' => '/account/tokens']);
        $this->em();
        $profiles = $this->container()->get(ApiTokenProfileRepository::class);
        self::assertInstanceOf(ApiTokenProfileRepository::class, $profiles);
        $crawler = $this->post('/account/tokens/code', ['profile' => (string) $profiles->all()[0]->id()]);
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        return (string) $crawler->filter('[data-testid=account-token-code-value]')->attr('value');
    }

    /** @return array<string, mixed> */
    private function exchange(string $code): array
    {
        $this->client->request('POST', '/api/v1/auth/enrol', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['code' => $code], \JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    public function testACodeNeedsReauthAndIsExchangedOnceForAProfileToken(): void
    {
        $this->as('member');
        $this->post('/account/tokens/code', ['profile' => '1']);
        self::assertStringContainsString('/account/reauth', (string) $this->client->getResponse()->headers->get('Location'));

        $code = $this->mintCode();
        self::assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/D', $code);

        $doc = $this->exchange(strtolower($code));
        self::assertResponseStatusCodeSame(201);
        self::assertStringStartsWith('flt_svc_', $doc['token']);
        self::assertSame(['demo'], $doc['projects']);
        self::assertSame(['read', 'lifecycle'], $doc['scopes']);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->em();
        $tokens = $this->container()->get(ApiTokenRepository::class);
        self::assertInstanceOf(ApiTokenRepository::class, $tokens);
        self::assertCount(1, $tokens->ownedBy('dev-member'));
        $audit = $this->container()->get(AuditLog::class);
        self::assertInstanceOf(AuditLog::class, $audit);
        $lines = implode("\n", array_map(static fn ($e): string => $e->action().' '.$e->subject(), $audit->latest()));
        self::assertStringContainsString('api_token.enrol.mint', $lines);
        self::assertStringContainsString('api_token.enrol.exchange', $lines);
        self::assertStringNotContainsString(str_replace('-', '', $code), $lines);

        $again = $this->exchange($code);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_code', $again['code']);
        self::assertCount(1, $tokens->ownedBy('dev-member'));
    }

    public function testAnExpiredOrUnknownCodeIsRefusedAlike(): void
    {
        $code = $this->mintCode();
        $this->em()->getConnection()->executeStatement("UPDATE api_enrolment_code SET expires_at = '2000-01-01 00:00:00'");
        $expired = $this->exchange($code);
        self::assertResponseStatusCodeSame(400);
        $unknown = $this->exchange('AAAA-AAAA-AAAA');
        self::assertResponseStatusCodeSame(400);
        $garbage = $this->exchange('nope');
        self::assertResponseStatusCodeSame(400);
        self::assertSame($expired['detail'], $unknown['detail']);
        self::assertSame($unknown['detail'], $garbage['detail']);
    }

    public function testTheExchangeIsRateLimitedPerAddressAndTheRestOfTheApiStaysClosed(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->exchange('AAAA-AAAA-AAAA');
            self::assertResponseStatusCodeSame(400);
        }
        $this->exchange('AAAA-AAAA-AAAA');
        self::assertResponseStatusCodeSame(429);

        $this->client->request('GET', '/api/v1/tokens/self');
        self::assertResponseStatusCodeSame(401);
        $this->client->request('POST', '/api/v1/auth/other');
        self::assertResponseStatusCodeSame(401);
    }

    public function testACodeIsMintedOnlyForAProfileOfTheMembersProject(): void
    {
        $this->as('member');
        $this->post('/account/reauth', ['password' => self::REAUTH_PASSWORD, 'next' => '/account/tokens']);
        $this->post('/account/tokens/code', ['profile' => '999']);
        self::assertResponseRedirects('/account/tokens', 303);
        $count = $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_enrolment_code');
        self::assertSame(0, (int) $count);
    }

    public function testAMemberRemovedBeforeTheExchangeGetsNoToken(): void
    {
        $code = $this->mintCode();
        $this->em();
        $access = $this->container()->get(ProjectAccessService::class);
        self::assertInstanceOf(ProjectAccessService::class, $access);
        self::assertTrue($access->revoke('dev-member', 'demo'));

        $doc = $this->exchange($code);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_code', $doc['code']);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM api_token'));
        $audit = $this->container()->get(AuditLog::class);
        self::assertInstanceOf(AuditLog::class, $audit);
        $lines = implode("\n", array_map(static fn ($e): string => $e->action().' '.$e->subject(), $audit->latest()));
        self::assertStringContainsString('no longer a member', $lines);
        self::assertStringNotContainsString(str_replace('-', '', $code), $lines);
    }

    public function testASecondConsumeOfTheSameCodeFails(): void
    {
        $code = $this->mintCode();
        $this->em();
        $codes = $this->container()->get(ApiEnrolmentCodeRepository::class);
        self::assertInstanceOf(ApiEnrolmentCodeRepository::class, $codes);
        $hash = hash('sha256', str_replace('-', '', $code));
        $now = new \DateTimeImmutable();
        self::assertTrue($codes->consume($hash, $now));
        self::assertFalse($codes->consume($hash, $now));
        $this->exchange($code);
        self::assertResponseStatusCodeSame(400);
    }

    public function testAnIpv6ClientIsThrottledPerSlash64(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->clientIp = \sprintf('2001:db8:1:2:%x::1', $i + 1);
            $this->as('admin');
            $this->exchange('AAAA-AAAA-AAAA');
            self::assertResponseStatusCodeSame(400);
        }
        $this->clientIp = '2001:db8:1:2:ffff::9';
        $this->as('admin');
        $this->exchange('AAAA-AAAA-AAAA');
        self::assertResponseStatusCodeSame(429);

        $this->clientIp = '2001:db8:1:3::1';
        $this->as('admin');
        $this->exchange('AAAA-AAAA-AAAA');
        self::assertResponseStatusCodeSame(400);
    }
}
