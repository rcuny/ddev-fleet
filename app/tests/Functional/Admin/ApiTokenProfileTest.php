<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Domain\ApiToken\ApiTokenProfileRepository;
use App\Domain\ApiToken\ApiTokenRepository;
use App\Fleet\Audit\AuditLog;
use App\Fleet\Auth\UserService;
use App\Fleet\Projects\ProjectInput;
use App\Fleet\Projects\ProjectService;
use App\Tests\Support\AdminTestCase;

/** FLE-422: the profile admin page, the member mint page behind re-auth, the audit trail and the revoke. */
final class ApiTokenProfileTest extends AdminTestCase
{
    private const array PROFILE = ['name' => 'agent', 'project' => 'demo', 'description' => 'day to day', 'scopes' => ['read', 'lifecycle'], 'lifetime_days' => '30'];

    protected function setUp(): void
    {
        parent::setUp();
        $projects = $this->container()->get(ProjectService::class);
        self::assertInstanceOf(ProjectService::class, $projects);
        $projects->create(new ProjectInput('demo', 'https://git.example.com/acme/demo.git'));
        $projects->create(new ProjectInput('other', 'https://git.example.com/acme/other.git'));
        $users = $this->container()->get(UserService::class);
        self::assertInstanceOf(UserService::class, $users);
        $users->create('dev-member', 'Dev Member', 'member@example.com', self::REAUTH_PASSWORD);
    }

    private function profiles(): ApiTokenProfileRepository
    {
        $this->em();
        $repository = $this->container()->get(ApiTokenProfileRepository::class);
        self::assertInstanceOf(ApiTokenProfileRepository::class, $repository);

        return $repository;
    }

    private function tokens(): ApiTokenRepository
    {
        $this->em();
        $repository = $this->container()->get(ApiTokenRepository::class);
        self::assertInstanceOf(ApiTokenRepository::class, $repository);

        return $repository;
    }

    /**
     * @return list<string>
     */
    private function audit(): array
    {
        $audit = $this->container()->get(AuditLog::class);
        self::assertInstanceOf(AuditLog::class, $audit);
        $this->em();

        return array_map(static fn ($e): string => $e->actor().' '.$e->action().' '.$e->subject(), $audit->latest());
    }

    private function defineProfile(): void
    {
        $this->confirmPassword();
        $this->post('/admin/api-token-profiles/create', self::PROFILE);
        self::assertResponseRedirects('/admin/api-token-profiles', 303);
    }

    private function memberConfirms(): void
    {
        $this->as('member');
        $this->post('/account/reauth', ['password' => self::REAUTH_PASSWORD, 'next' => '/account/tokens']);
        self::assertResponseRedirects('/account/tokens', 303);
    }

    public function testProfilePageIsAdminOnlyAndCreatingNeedsReauth(): void
    {
        $this->open('/admin/api-token-profiles');
        self::assertResponseStatusCodeSame(200);

        $this->post('/admin/api-token-profiles/create', self::PROFILE);
        self::assertStringContainsString('/admin/reauth', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame([], $this->profiles()->all());

        $this->as('member');
        $this->open('/admin/api-token-profiles');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnAdminDefinesAndRemovesAProfileAndItIsAudited(): void
    {
        $this->defineProfile();
        $profiles = $this->profiles()->all();
        self::assertCount(1, $profiles);
        self::assertSame(30, $profiles[0]->lifetimeDays());
        self::assertSame(['read', 'lifecycle'], $profiles[0]->scopes());
        self::assertNotEmpty(array_filter($this->audit(), static fn (string $l): bool => str_contains($l, 'dev-admin api_token.profile.create profile:')));

        $this->open('/admin/api-token-profiles');
        self::assertStringContainsString('agent', $this->body());

        $this->confirmPassword();
        $this->post('/admin/api-token-profiles/'.$profiles[0]->id().'/delete', []);
        self::assertSame([], $this->profiles()->all());
        self::assertNotEmpty(array_filter($this->audit(), static fn (string $l): bool => str_contains($l, 'api_token.profile.delete')));
    }

    public function testAProfileNeverGrantsTerminalWriteOrDestroy(): void
    {
        $this->confirmPassword();
        foreach (['terminal:write', 'lifecycle:destroy'] as $scope) {
            $this->post('/admin/api-token-profiles/create', ['scopes' => ['lifecycle', $scope]] + self::PROFILE);
            $this->confirmPassword();
        }
        self::assertSame([], $this->profiles()->all());
    }

    public function testAMemberMintsInsideTheProfileBehindReauthAndTheMintIsAudited(): void
    {
        $this->defineProfile();

        $this->as('member');
        $this->open('/account/tokens');
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('demo / agent', $this->body());
        self::assertStringNotContainsString('other / ', $this->body());

        $profileId = (string) $this->profiles()->all()[0]->id();
        $this->post('/account/tokens/mint', ['profile' => $profileId]);
        self::assertStringContainsString('/account/reauth', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame([], $this->tokens()->all());

        $this->memberConfirms();
        $crawler = $this->post('/account/tokens/mint', ['profile' => $profileId]);
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringStartsWith('flt_svc_', (string) $crawler->filter('[data-testid=account-token-secret-value]')->attr('value'));

        $tokens = $this->tokens()->all();
        self::assertCount(1, $tokens);
        self::assertSame('dev-member', $tokens[0]->owner());
        self::assertSame(['demo'], $tokens[0]->projects());
        self::assertSame(['read', 'lifecycle'], $tokens[0]->scopes());
        self::assertSame([], $tokens[0]->ipAllow());
        self::assertEqualsWithDelta(30 * 86400, $tokens[0]->expiresAt()->getTimestamp() - $tokens[0]->createdAt()->getTimestamp(), 5);
        self::assertNotEmpty(array_filter($this->audit(), static fn (string $l): bool => str_starts_with($l, 'dev-member api_token.create ') && str_contains($l, 'profile:')));

        // The re-auth window was spent by the mint: a second mint asks again.
        $this->post('/account/tokens/mint', ['profile' => $profileId]);
        self::assertStringContainsString('/account/reauth', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testTheMintFormComesBackFilledAfterTheReauthDetour(): void
    {
        $this->defineProfile();
        $this->as('member');
        $this->open('/account/tokens');
        $profileId = (string) $this->profiles()->all()[0]->id();

        $this->post('/account/tokens/mint', ['profile' => $profileId, 'label' => 'ci-bot']);
        self::assertStringContainsString('/account/reauth', (string) $this->client->getResponse()->headers->get('Location'));
        $this->memberConfirms();
        $this->open('/account/tokens');
        self::assertStringContainsString('value="ci-bot"', $this->body());
        self::assertStringContainsString('value="'.$profileId.'" selected', $this->body());

        // Shown once: a later visit starts with an empty form.
        $this->open('/account/tokens');
        self::assertStringNotContainsString('value="ci-bot"', $this->body());
    }

    public function testAStaleMintFormDraftIsIgnored(): void
    {
        $this->defineProfile();
        $this->as('member');
        $this->open('/account/tokens');
        $profileId = (string) $this->profiles()->all()[0]->id();

        $this->post('/account/tokens/mint', ['profile' => $profileId, 'label' => 'ci-bot']);
        $session = $this->client->getRequest()->getSession();
        $draft = $session->get('account_token_draft');
        self::assertIsArray($draft);
        $draft['at'] -= 11 * 60;
        $session->set('account_token_draft', $draft);
        $session->save();

        $this->memberConfirms();
        $this->open('/account/tokens');
        self::assertStringNotContainsString('value="ci-bot"', $this->body(), 'a draft older than 10 minutes is dropped');
    }

    public function testTheRevokerIsWiredIntoEveryServiceThatMustCallIt(): void
    {
        // FLE-434: the three services take MemberTokenRevoker as a required argument, so a wiring slip fails the container build.
        // This resolves each from the real container and checks the revoker is the container's own instance.
        $this->em();
        $revoker = $this->container()->get(\App\Api\Token\MemberTokenRevoker::class);
        foreach ([UserService::class, \App\Fleet\Auth\ProjectAccessService::class, \App\Api\Token\ApiTokenProfileService::class] as $class) {
            $service = $this->container()->get($class);
            $property = new \ReflectionProperty($service, \App\Api\Token\ApiTokenProfileService::class === $class ? 'revoker' : 'tokens');
            self::assertSame($revoker, $property->getValue($service), $class);
        }
    }

    public function testAMemberCannotUseAProfileOfAnotherProject(): void
    {
        $this->confirmPassword();
        $this->post('/admin/api-token-profiles/create', ['project' => 'other', 'name' => 'theirs'] + self::PROFILE);
        $id = (string) $this->profiles()->all()[0]->id();

        $this->memberConfirms();
        $this->post('/account/tokens/mint', ['profile' => $id]);
        self::assertResponseRedirects('/account/tokens', 303);
        self::assertSame([], $this->tokens()->all());
    }

    public function testAMemberRevokesOwnTokensOnlyAndTheListShowsThem(): void
    {
        $this->defineProfile();
        $profileId = (string) $this->profiles()->all()[0]->id();
        $this->memberConfirms();
        $this->post('/account/tokens/mint', ['profile' => $profileId]);
        $token = $this->tokens()->all()[0];

        // An administrator's token is not the member's to revoke.
        $this->as('admin');
        $this->confirmPassword();
        $this->post('/admin/api-tokens/create', ['name' => 'adm', 'scopes' => ['read'], 'projects' => 'demo', 'expires_in' => '10']);
        $adminToken = $this->tokens()->all()[0];
        self::assertNull($adminToken->owner());

        $this->memberConfirms();
        $this->post('/account/tokens/'.$adminToken->id().'/revoke', []);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->tokens()->find((int) $adminToken->id())?->revokedAt());

        $this->memberConfirms();
        $this->post('/account/tokens/'.$token->id().'/revoke', []);
        self::assertResponseRedirects('/account/tokens', 303);
        self::assertNotNull($this->tokens()->find((int) $token->id())?->revokedAt());
        self::assertNotEmpty(array_filter($this->audit(), static fn (string $l): bool => str_starts_with($l, 'dev-member api_token.revoke ')));

        $this->as('admin');
        $this->open('/admin/api-tokens');
        self::assertStringContainsString('minted by dev-member', $this->body());
    }

    public function testNoOneBeyondMembersOpensTheMemberPage(): void
    {
        $this->as('none');
        $this->open('/account/tokens');
        self::assertResponseStatusCodeSame(401);
    }
}
