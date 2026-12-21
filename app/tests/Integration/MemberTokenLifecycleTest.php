<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Api\Token\ApiTokenIssuer;
use App\Api\Token\ApiTokenProfileService;
use App\Api\Token\InvalidApiTokenRequest;
use App\Domain\ApiToken\ApiScope;
use App\Domain\ApiToken\ApiTokenProfile;
use App\Domain\ApiToken\ApiTokenProfileRepository;
use App\Fleet\Auth\ProjectAccessService;
use App\Fleet\Auth\UserService;
use App\Fleet\Projects\ProjectInput;
use App\Fleet\Projects\ProjectService;
use App\Tests\Support\FleetDatabase;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** FLE-431: member-minted tokens end with the access, the account or the profile that authorised them. */
final class MemberTokenLifecycleTest extends KernelTestCase
{
    use FleetDatabase;

    private ApiTokenProfileService $service;
    private ApiTokenProfile $profile;

    protected function setUp(): void
    {
        $this->setUpFleetDatabase();
        $c = self::getContainer();
        $accounts = $c->get(UserService::class);
        $accounts->upsertAdmin('root', 'Root', 'root@example.com', 'correct horse battery staple');
        $accounts->create('mia', 'Mia', 'mia@example.com', 'correct horse battery staple');
        $projects = $c->get(ProjectService::class);
        foreach (['blog', 'demo'] as $name) {
            $projects->create(new ProjectInput(name: $name, git: 'https://git.example.com/acme/'.$name.'.git'));
        }
        $c->get(ProjectAccessService::class)->setProjects('mia', ['blog', 'demo']);
        $this->service = $c->get(ApiTokenProfileService::class);
        $this->profile = $this->service->define('reader', 'blog', '', [ApiScope::Read], [], 7, 'root');
    }

    protected function tearDown(): void
    {
        $this->tearDownFleetDatabase();
        parent::tearDown();
    }

    public function testLosingTheProjectRevokesOnlyThatProjectsTokens(): void
    {
        $minted = $this->service->mint($this->profile, 'mia', 'one');
        $other = self::getContainer()->get(ApiTokenIssuer::class)->issue('adm', '', [ApiScope::Read], ['blog'], [], [], new \DateTimeImmutable('+1 day'), 'root');

        self::getContainer()->get(ProjectAccessService::class)->revoke('mia', 'demo');
        self::assertFalse($minted->token->isRevoked(), 'another project');

        self::getContainer()->get(ProjectAccessService::class)->setProjects('mia', []);
        self::assertTrue($minted->token->isRevoked());
        self::assertFalse($other->token->isRevoked(), 'an administrator token has no owner');
    }

    public function testDisablingOrDeletingTheAccountRevokesItsTokens(): void
    {
        $minted = $this->service->mint($this->profile, 'mia', 'one');
        self::getContainer()->get(UserService::class)->setEnabled('mia', false);
        self::assertTrue($minted->token->isRevoked());

        $again = $this->service->mint($this->profile, 'mia', 'two');
        self::getContainer()->get(UserService::class)->delete('mia');
        self::assertTrue($again->token->isRevoked());
    }

    public function testDeletingTheProfileRevokesItsTokens(): void
    {
        $minted = $this->service->mint($this->profile, 'mia', 'one');

        $this->service->delete($this->profile, 'root');

        self::assertTrue($minted->token->isRevoked());
    }

    public function testMintRechecksAStoredProfileThatWasEditedAfterwards(): void
    {
        $this->entityManager()->getConnection()->executeStatement('UPDATE api_token_profile SET scopes = ?', ['["read","terminal:write"]']);
        $this->entityManager()->clear();
        $profile = self::getContainer()->get(ApiTokenProfileRepository::class)->find((int) $this->profile->id());
        \assert(null !== $profile);

        $this->expectException(InvalidApiTokenRequest::class);
        $this->service->mint($profile, 'mia', 'x');
    }

    public function testAnAdminRotationOfAMemberTokenKeepsScopesOwnerAndProfile(): void
    {
        $old = $this->service->mint($this->profile, 'mia', 'one')->token;

        $new = self::getContainer()->get(ApiTokenIssuer::class)->rotate($old, 'root')->token;

        self::assertSame($old->scopes(), $new->scopes());
        self::assertSame('mia', $new->owner());
        self::assertSame($old->profileId(), $new->profileId());
    }
}
