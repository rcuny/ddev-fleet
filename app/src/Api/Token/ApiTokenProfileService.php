<?php

declare(strict_types=1);

namespace App\Api\Token;

use App\Domain\ApiToken\ApiScope;
use App\Domain\ApiToken\ApiToken;
use App\Domain\ApiToken\ApiTokenProfile;
use App\Domain\ApiToken\ApiTokenProfileRepository;
use App\Domain\ApiToken\ApiTokenRepository;
use App\Domain\Project\ProjectRepository;
use App\Fleet\Audit\AuditLog;
use Psr\Clock\ClockInterface;

/**
 * Token profiles and member minting (FLE-422, FLE-420 report). A profile is an administrator's pre-approval for one
 * project: the scopes, the instance patterns and the lifetime. A member mints a token from it and nothing else:
 * `terminal:write` and `lifecycle:destroy` are never grantable by a profile, the project is the profile's, and the
 * token is issued through ApiTokenIssuer, so ApiTokenPolicy applies as for any token.
 */
final readonly class ApiTokenProfileService
{
    /** Active tokens one member may hold from one profile. */
    public const int MAX_ACTIVE_PER_PROFILE = 5;

    /** Never part of a profile: a person with an administrator's OK mints them on the tokens page. */
    private const array FORBIDDEN = [ApiScope::TerminalWrite, ApiScope::LifecycleDestroy];

    private const string NAME_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,31}$/D';
    private const string GLOB_PATTERN = '/^[A-Za-z0-9._*?-]{1,64}$/D';

    public function __construct(
        private ApiTokenProfileRepository $profiles,
        private ApiTokenRepository $tokens,
        private ProjectRepository $projects,
        private ApiTokenIssuer $issuer,
        private AuditLog $audit,
        private ClockInterface $clock,
        private MemberTokenRevoker $revoker,
    ) {
    }

    /**
     * @param list<ApiScope> $scopes
     * @param list<string>   $instanceGlobs
     *
     * @throws InvalidApiTokenRequest
     */
    public function define(string $name, string $project, string $description, array $scopes, array $instanceGlobs, int $lifetimeDays, string $actor): ApiTokenProfile
    {
        if (1 !== preg_match(self::NAME_PATTERN, $name)) {
            throw new InvalidApiTokenRequest('The profile name is 1 to 32 characters: lower-case letters, digits, ".", "_" and "-".');
        }
        if (null === $this->projects->findByName($project)) {
            throw new InvalidApiTokenRequest('Unknown project.');
        }
        $unique = [];
        foreach ($scopes as $scope) {
            if (\in_array($scope, self::FORBIDDEN, true)) {
                throw new InvalidApiTokenRequest(\sprintf('%s cannot be part of a profile; an administrator mints it on the API tokens page.', $scope->value));
            }
            $unique[$scope->value] = $scope;
        }
        $scopes = array_values($unique);
        $instanceGlobs = array_values(array_unique($instanceGlobs));
        foreach ($instanceGlobs as $glob) {
            if (1 !== preg_match(self::GLOB_PATTERN, $glob)) {
                throw new InvalidApiTokenRequest('Invalid instance pattern in the profile.');
            }
        }
        if ($lifetimeDays < 1 || $lifetimeDays > ApiTokenProfile::MAX_DAYS) {
            throw new InvalidApiTokenRequest(\sprintf('The lifetime is 1 to %d days.', ApiTokenProfile::MAX_DAYS));
        }
        $now = $this->clock->now();
        // The same rules as any token: a profile that could never be issued is refused now, not at the member's first try.
        ApiTokenPolicy::validate($scopes, [$project], [], $now, $now->modify('+'.$lifetimeDays.' days'));
        if (null !== $this->profiles->findByProjectAndName($project, $name)) {
            throw new InvalidApiTokenRequest('This project already has a profile with that name.');
        }

        $profile = new ApiTokenProfile(
            $name,
            $project,
            mb_strcut($description, 0, ApiTokenProfile::DESCRIPTION_MAX),
            array_map(static fn (ApiScope $s): string => $s->value, $scopes),
            $instanceGlobs,
            $lifetimeDays,
            mb_strcut($actor, 0, 64),
            $now,
        );
        $this->profiles->save($profile);
        $this->audit->record($actor, AuditLog::API_TOKEN_PROFILE_CREATE, \sprintf('profile:%d:%s project:%s scopes:%s days:%d', $profile->id(), $name, $project, implode(',', $profile->scopes()), $lifetimeDays));

        return $profile;
    }

    /** Removes the profile and revokes the tokens minted from it (FLE-431). */
    public function delete(ApiTokenProfile $profile, string $actor): void
    {
        $subject = \sprintf('profile:%d:%s project:%s', $profile->id(), $profile->name(), $profile->project());
        $id = $profile->id();
        $this->profiles->remove($profile);
        if (null !== $id) {
            $this->revoker->revokeForProfile($id);
        }
        $this->audit->record($actor, AuditLog::API_TOKEN_PROFILE_DELETE, $subject);
    }

    /**
     * Mints a token for $owner inside the profile. The caller has checked that $owner is a member of the profile's
     * project and has just confirmed their password.
     *
     * @throws InvalidApiTokenRequest
     */
    public function mint(ApiTokenProfile $profile, string $owner, string $label, string $via = ''): IssuedToken
    {
        // One transaction (BEGIN IMMEDIATE): the count and the insert cannot interleave with a parallel mint (FLE-434).
        return $this->tokens->transactional(fn (): IssuedToken => $this->mintLocked($profile, $owner, $label, $via));
    }

    /** @throws InvalidApiTokenRequest */
    private function mintLocked(ApiTokenProfile $profile, string $owner, string $label, string $via): IssuedToken
    {
        $now = $this->clock->now();
        $active = 0;
        foreach ($this->tokens->ownedBy($owner) as $token) {
            if ($token->profileId() === $profile->id() && $token->isUsable($now)) {
                ++$active;
            }
        }
        if ($active >= self::MAX_ACTIVE_PER_PROFILE) {
            throw new InvalidApiTokenRequest(\sprintf('You already hold %d active tokens from this profile; revoke one first.', self::MAX_ACTIVE_PER_PROFILE));
        }
        $name = '' === $label ? $profile->name() : $label;
        $scopes = array_values(array_filter(array_map(ApiScope::tryFrom(...), $profile->scopes())));
        // Defence in depth (FLE-431): the stored row may have been edited since define().
        foreach ($scopes as $scope) {
            if (\in_array($scope, self::FORBIDDEN, true)) {
                throw new InvalidApiTokenRequest(\sprintf('%s cannot be minted from a profile.', $scope->value));
            }
        }
        $expiresAt = $now->modify('+'.$profile->lifetimeDays().' days');
        ApiTokenPolicy::validate($scopes, [$profile->project()], [], $now, $expiresAt);

        return $this->issuer->issue(
            $name,
            mb_strcut(\sprintf('Minted by %s from profile %s', $owner, $profile->name()), 0, ApiToken::DESCRIPTION_MAX),
            $scopes,
            [$profile->project()],
            $profile->instanceGlobs(),
            [],
            $expiresAt,
            $owner,
            null,
            $owner,
            $profile->id(),
            \sprintf('(profile:%d:%s, minted by %s%s)', $profile->id(), $profile->name(), $owner, '' === $via ? '' : ', '.$via),
        );
    }
}
