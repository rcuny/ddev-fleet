<?php

declare(strict_types=1);

namespace App\Api\Enrol;

use App\Api\Token\ApiTokenProfileService;
use App\Api\Token\InvalidApiTokenRequest;
use App\Api\Token\IssuedToken;
use App\Domain\ApiToken\ApiEnrolmentCode;
use App\Domain\ApiToken\ApiEnrolmentCodeRepository;
use App\Domain\ApiToken\ApiTokenProfile;
use App\Domain\ApiToken\ApiTokenProfileRepository;
use App\Domain\Project\ProjectAccessRepository;
use App\Domain\Project\ProjectRepository;
use App\Domain\User\UserRepository;
use App\Fleet\Audit\AuditLog;
use App\Fleet\Auth\AdminGroup;
use Psr\Clock\ClockInterface;

/**
 * One-time enrolment codes (FLE-423, owner decision 2026-12-18). A member mints a code for one token profile in the
 * web UI (single use, 10 minutes, for themselves); a client exchanges it once over HTTPS for a token from that profile.
 * 12 characters from a 32-letter alphabet (60 bits), stored as a sha256 digest, shown once as XXXX-XXXX-XXXX.
 */
final readonly class EnrolmentCodeService
{
    public const int TTL_SECONDS = 600;
    public const int MAX_PENDING_PER_OWNER = 5;
    public const int CODE_LENGTH = 12;

    private const string ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private ApiEnrolmentCodeRepository $codes,
        private ApiTokenProfileRepository $profiles,
        private ApiTokenProfileService $profileService,
        private ProjectRepository $projects,
        private AuditLog $audit,
        private ClockInterface $clock,
        private UserRepository $users,
        private ProjectAccessRepository $access,
        private AdminGroup $adminGroup,
    ) {
    }

    /**
     * The caller has checked that $owner is a member of the profile's project and has just confirmed their password.
     * The code is returned here and nowhere else.
     *
     * @throws InvalidApiTokenRequest
     */
    public function mint(ApiTokenProfile $profile, string $owner): string
    {
        $now = $this->clock->now();
        $this->codes->purge($now);
        if ($this->codes->pendingCount($owner, $now) >= self::MAX_PENDING_PER_OWNER) {
            throw new InvalidApiTokenRequest(\sprintf('You already hold %d unused codes; use one or wait 10 minutes.', self::MAX_PENDING_PER_OWNER));
        }
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; ++$i) {
            $code .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
        }
        $this->codes->save(new ApiEnrolmentCode(self::digest($code), (int) $profile->id(), mb_strcut($owner, 0, 64), $now, $now->modify('+'.self::TTL_SECONDS.' seconds')));
        $this->audit->record($owner, AuditLog::API_ENROL_MINT, \sprintf('profile:%d:%s project:%s ttl:%ds', $profile->id(), $profile->name(), $profile->project(), self::TTL_SECONDS));

        return implode('-', str_split($code, 4));
    }

    /**
     * Exchanges a code for a token, once. Any failure (unknown, expired, used, profile gone, no room) is the same
     * `null` to the caller, so nothing is learnt about the code or the profile; the audit entry says why.
     */
    public function exchange(#[\SensitiveParameter] string $code, string $clientAddress): ?IssuedToken
    {
        $normalised = self::normalise($code);
        $now = $this->clock->now();
        if (null === $normalised) {
            $this->audit->record('enrol:'.$clientAddress, AuditLog::API_ENROL_DENIED, 'malformed code');

            return null;
        }
        $hash = self::digest($normalised);
        $stored = $this->codes->findByHash($hash);
        if (null === $stored || !$this->codes->consume($hash, $now)) {
            $this->audit->record('enrol:'.$clientAddress, AuditLog::API_ENROL_DENIED, null === $stored ? 'unknown code' : 'code expired or already used');

            return null;
        }
        $profile = $this->profiles->find($stored->profileId());
        if (null === $profile) {
            $this->audit->record('enrol:'.$clientAddress, AuditLog::API_ENROL_DENIED, 'profile removed, minted by '.$stored->owner());

            return null;
        }
        if (!$this->ownerMayStillMint($stored->owner(), $profile->project())) {
            $this->audit->record('enrol:'.$clientAddress, AuditLog::API_ENROL_DENIED, \sprintf('owner %s no longer a member of project %s', $stored->owner(), $profile->project()));

            return null;
        }
        try {
            $issued = $this->profileService->mint($profile, $stored->owner(), '', \sprintf('via enrolment code from %s', $clientAddress));
        } catch (InvalidApiTokenRequest $e) {
            $this->audit->record('enrol:'.$clientAddress, AuditLog::API_ENROL_DENIED, 'not issued for '.$stored->owner().': '.$e->getMessage());

            return null;
        }
        $this->audit->record('enrol:'.$clientAddress, AuditLog::API_ENROL_EXCHANGE, \sprintf('token:%d profile:%d:%s owner:%s', $issued->token->id(), $profile->id(), $profile->name(), $stored->owner()));

        return $issued;
    }

    /** The minting owner must still be an enabled, non-site-only member (or administrator) of the profile's project. */
    private function ownerMayStillMint(string $owner, string $project): bool
    {
        $user = $this->users->findByUsername($owner);
        if (null === $user || !$user->isEnabled() || $user->isSiteOnly()) {
            return false;
        }
        if ($this->adminGroup->includes($user)) {
            return true;
        }
        $row = $this->projects->findByName($project);

        return null !== $row && ($this->access->isMember($owner, $row) || $user->isInGroup($project));
    }

    public static function normalise(string $code): ?string
    {
        $clean = strtoupper(str_replace(['-', ' '], '', trim($code)));

        return 1 === preg_match('/^['.self::ALPHABET.']{'.self::CODE_LENGTH.'}$/D', $clean) ? $clean : null;
    }

    private static function digest(string $code): string
    {
        return hash('sha256', $code);
    }
}
