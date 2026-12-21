<?php

declare(strict_types=1);

namespace App\Api\Token;

use App\Domain\ApiToken\ApiTokenRepository;

/**
 * Ends the tokens a member minted from a profile (FLE-431) when what authorised them goes away: the member's access to
 * the project, the member's account, or the profile itself. Tokens an administrator minted (no owner, no profile) are
 * never touched here.
 */
final readonly class MemberTokenRevoker
{
    public const string ACTOR = 'system';

    public function __construct(
        private ApiTokenRepository $tokens,
        private ApiTokenIssuer $issuer,
    ) {
    }

    /** The member lost access to $project: their profile tokens for that project end. @return int tokens revoked */
    public function revokeForProjectAccess(string $owner, string $project): int
    {
        return $this->revokeWhere($this->tokens->ownedBy($owner), static fn ($t): bool => null !== $t->profileId() && \in_array($project, $t->projects(), true));
    }

    /** The account was disabled or deleted: every token it minted ends. @return int tokens revoked */
    public function revokeAllOwnedBy(string $owner): int
    {
        return $this->revokeWhere($this->tokens->ownedBy($owner), static fn (): bool => true);
    }

    /** The profile was deleted: the tokens minted from it end. @return int tokens revoked */
    public function revokeForProfile(int $profileId): int
    {
        return $this->revokeWhere($this->tokens->ofProfile($profileId), static fn (): bool => true);
    }

    /**
     * @param list<\App\Domain\ApiToken\ApiToken>           $candidates
     * @param callable(\App\Domain\ApiToken\ApiToken): bool $filter
     */
    private function revokeWhere(array $candidates, callable $filter): int
    {
        $count = 0;
        foreach ($candidates as $token) {
            if (!$token->isRevoked() && $filter($token)) {
                $this->issuer->revoke($token, self::ACTOR);
                ++$count;
            }
        }

        return $count;
    }
}
