<?php

declare(strict_types=1);

namespace App\Controller;

use App\Api\Enrol\EnrolmentCodeService;
use App\Api\Token\ApiTokenIssuer;
use App\Api\Token\ApiTokenProfileService;
use App\Api\Token\InvalidApiTokenRequest;
use App\Domain\ApiToken\ApiTokenProfileRepository;
use App\Domain\ApiToken\ApiTokenRepository;
use App\Domain\Project\ProjectMembership;
use App\Domain\Project\ProjectRepository;
use App\Security\CurrentActor;
use App\Security\FleetUser;
use App\Security\Reauth\ReauthGuard;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "My API tokens" (FLE-422): a project member mints a token from a profile an administrator defined for their project,
 * behind a password re-auth, and revokes the tokens they minted. Nothing beyond the profile is reachable here.
 */
final class AccountTokenController extends AbstractController
{
    private const string BACK = '/account/tokens';
    private const string DRAFT = 'account_token_draft';
    /** A prefill draft older than this is ignored (FLE-434). */
    private const int DRAFT_TTL = 600;

    public function __construct(
        private readonly ApiTokenProfileRepository $profiles,
        private readonly ApiTokenRepository $tokens,
        private readonly ApiTokenProfileService $service,
        private readonly ApiTokenIssuer $issuer,
        private readonly EnrolmentCodeService $enrol,
        private readonly ProjectRepository $projects,
        private readonly ProjectMembership $membership,
        private readonly ReauthGuard $reauth,
        private readonly CurrentActor $actor,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/account/tokens', name: 'account_tokens', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_MEMBER');
        // FLE-434: the form the password re-auth interrupted comes back filled in (profile and label, never a secret).
        $session = $request->hasSession() ? $request->getSession() : null;
        $draft = $session?->get(self::DRAFT);
        $session?->remove(self::DRAFT);
        $fresh = \is_array($draft) && \is_int($draft['at'] ?? null) && $this->clock->now()->getTimestamp() - $draft['at'] <= self::DRAFT_TTL;

        return $this->page(draft: $fresh ? $draft : []);
    }

    #[Route('/account/tokens/mint', name: 'account_token_mint', methods: ['POST'])]
    public function mint(Request $request): Response
    {
        if (null !== $stop = $this->gate($request, 'account-token-mint', 'new')) {
            return $stop;
        }
        $profileId = $request->request->getString('profile');
        $profile = 1 === preg_match('/^\d{1,9}$/D', $profileId) ? $this->profiles->find((int) $profileId) : null;
        $project = null === $profile ? null : $this->projects->findByName($profile->project());
        $user = $this->getUser();
        if (null === $profile || null === $project || !$user instanceof FleetUser || !$this->mayMint($user, $profile->project())) {
            $this->addFlash('warning', 'Not minted: that profile is not available to you.');

            return $this->redirect(self::BACK, Response::HTTP_SEE_OTHER);
        }

        try {
            $issued = $this->service->mint($profile, $this->actor->name(), trim($request->request->getString('label')));
        } catch (InvalidApiTokenRequest $e) {
            $this->addFlash('warning', 'Not minted: '.$e->getMessage());

            return $this->redirect(self::BACK, Response::HTTP_SEE_OTHER);
        }
        $this->reauth->close();

        return $this->page($issued);
    }

    #[Route('/account/tokens/code', name: 'account_token_code', methods: ['POST'])]
    public function code(Request $request): Response
    {
        if (null !== $stop = $this->gate($request, 'account-token-code', 'new')) {
            return $stop;
        }
        $profileId = $request->request->getString('profile');
        $profile = 1 === preg_match('/^\d{1,9}$/D', $profileId) ? $this->profiles->find((int) $profileId) : null;
        $user = $this->getUser();
        if (null === $profile || !$user instanceof FleetUser || !$this->mayMint($user, $profile->project())) {
            $this->addFlash('warning', 'No code: that profile is not available to you.');

            return $this->redirect(self::BACK, Response::HTTP_SEE_OTHER);
        }
        try {
            $code = $this->enrol->mint($profile, $this->actor->name());
        } catch (InvalidApiTokenRequest $e) {
            $this->addFlash('warning', 'No code: '.$e->getMessage());

            return $this->redirect(self::BACK, Response::HTTP_SEE_OTHER);
        }
        $this->reauth->close();

        return $this->page(null, $code, $profile->project().' / '.$profile->name());
    }

    #[Route('/account/tokens/{id}/revoke', name: 'account_token_revoke', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function revoke(Request $request, int $id): Response
    {
        if (null !== $stop = $this->gate($request, 'account-token-revoke', (string) $id)) {
            return $stop;
        }
        $token = $this->tokens->find($id);
        if (null === $token || $token->owner() !== $this->actor->name()) {
            throw $this->createNotFoundException();
        }
        $this->issuer->revoke($token, $this->actor->name());
        $this->reauth->close();
        $this->addFlash('success', \sprintf('Token "%s" revoked. It stops working at once.', $token->name()));

        return $this->redirect(self::BACK, Response::HTTP_SEE_OTHER);
    }

    /** @param array<mixed> $draft */
    private function page(?\App\Api\Token\IssuedToken $issued = null, ?string $code = null, string $codeProfile = '', array $draft = []): Response
    {
        $actor = $this->actor->name();
        $now = $this->clock->now();
        $user = $this->getUser();
        $projectNames = [];
        if ($user instanceof FleetUser) {
            foreach ($this->projects->all() as $project) {
                if ($this->mayMint($user, $project->name())) {
                    $projectNames[] = $project->name();
                }
            }
        }
        $response = $this->render('account/tokens.html.twig', [
            'profiles' => $this->profiles->forProjects($projectNames),
            'tokens' => $this->tokens->ownedBy($actor),
            'now' => $now,
            'issued' => $issued,
            'code' => $code,
            'code_profile' => $codeProfile,
            'draft_profile' => \is_string($draft['profile'] ?? null) ? $draft['profile'] : '',
            'draft_label' => \is_string($draft['label'] ?? null) ? $draft['label'] : '',
            'code_minutes' => EnrolmentCodeService::TTL_SECONDS / 60,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function mayMint(FleetUser $user, string $projectName): bool
    {
        $project = $this->projects->findByName($projectName);
        if (null === $project) {
            return false;
        }

        return $this->isGranted('ROLE_ADMIN') || $this->membership->isMember($user, $project);
    }

    private function gate(Request $request, string $action, string $subject): ?Response
    {
        $this->denyAccessUnlessGranted('ROLE_MEMBER');
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        if (!$this->reauth->requireRecentAuth()) {
            // Only the mint form is replayed: the one-time-code route (account_token_code) and revoke keep no draft on purpose,
            // their forms hold nothing worth restoring. The draft only prefills the GET form; the real submit checks CSRF again.
            if ('account-token-mint' === $action && $request->hasSession()) {
                $request->getSession()->set(self::DRAFT, [
                    'at' => $this->clock->now()->getTimestamp(),
                    'profile' => mb_strcut($request->request->getString('profile'), 0, 9),
                    'label' => mb_strcut($request->request->getString('label'), 0, 32),
                ]);
            }

            return $this->reauth->challenge($action, $subject, self::BACK, 'account_reauth');
        }

        return null;
    }
}
