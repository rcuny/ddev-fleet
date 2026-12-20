<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Api\Token\ApiTokenProfileService;
use App\Api\Token\InvalidApiTokenRequest;
use App\Domain\ApiToken\ApiScope;
use App\Domain\ApiToken\ApiTokenProfile;
use App\Domain\ApiToken\ApiTokenProfileRepository;
use App\Domain\Project\ProjectRepository;
use App\Security\CurrentActor;
use App\Security\Reauth\ReauthGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Token profiles (FLE-422): what a member of a project may mint for themselves. Admins only; every change is a POST
 * with the CSRF token and a recent re-auth, and is audited.
 */
final class ApiTokenProfileController extends AbstractController
{
    private const string BACK = '/admin/api-token-profiles';

    public function __construct(
        private readonly ApiTokenProfileRepository $profiles,
        private readonly ApiTokenProfileService $service,
        private readonly ProjectRepository $projects,
        private readonly ReauthGuard $reauth,
        private readonly CurrentActor $actor,
    ) {
    }

    #[Route('/admin/api-token-profiles', name: 'api_token_profiles', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        $response = $this->render('admin/api_tokens/profiles.html.twig', [
            'profiles' => $this->profiles->all(),
            'projects' => array_map(static fn ($p): string => $p->name(), $this->projects->all()),
            'scopes' => array_values(array_filter(ApiScope::cases(), static fn (ApiScope $s): bool => !\in_array($s, [ApiScope::TerminalWrite, ApiScope::LifecycleDestroy], true))),
            'default_days' => ApiTokenProfile::DEFAULT_DAYS,
            'max_days' => ApiTokenProfile::MAX_DAYS,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/admin/api-token-profiles/create', name: 'api_token_profile_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        if (null !== $stop = $this->gate($request, 'api-token-profile-create', 'new')) {
            return $stop;
        }
        $scopes = [];
        foreach ($request->request->all('scopes') as $value) {
            $scope = \is_string($value) ? ApiScope::tryFrom($value) : null;
            if (null !== $scope) {
                $scopes[] = $scope;
            }
        }
        $days = $request->request->getString('lifetime_days', (string) ApiTokenProfile::DEFAULT_DAYS);
        if (1 !== preg_match('/^[1-9]\d{0,2}$/D', $days)) {
            $this->addFlash('warning', 'Not created: the lifetime is a whole number of days.');

            return $this->redirect(self::BACK, Response::HTTP_SEE_OTHER);
        }

        try {
            $profile = $this->service->define(
                $request->request->getString('name'),
                $request->request->getString('project'),
                $request->request->getString('description'),
                $scopes,
                array_values(array_filter(preg_split('/[\s,]+/', trim($request->request->getString('instance_globs'))) ?: [], static fn (string $w): bool => '' !== $w)),
                (int) $days,
                $this->actor->name(),
            );
        } catch (InvalidApiTokenRequest $e) {
            $this->addFlash('warning', 'Not created: '.$e->getMessage());

            return $this->redirect(self::BACK, Response::HTTP_SEE_OTHER);
        }
        $this->reauth->close();
        $this->addFlash('success', \sprintf('Profile "%s" defined for %s. Members of that project can now mint a token from it.', $profile->name(), $profile->project()));

        return $this->redirect(self::BACK, Response::HTTP_SEE_OTHER);
    }

    #[Route('/admin/api-token-profiles/{id}/delete', name: 'api_token_profile_delete', requirements: ['id' => '\d{1,9}'], methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        if (null !== $stop = $this->gate($request, 'api-token-profile-delete', (string) $id)) {
            return $stop;
        }
        $profile = $this->profiles->find($id) ?? throw $this->createNotFoundException();
        $this->service->delete($profile, $this->actor->name());
        $this->reauth->close();
        $this->addFlash('success', \sprintf('Profile "%s" removed. Tokens already minted from it stay valid until they expire; revoke them on the API tokens page.', $profile->name()));

        return $this->redirect(self::BACK, Response::HTTP_SEE_OTHER);
    }

    private function gate(Request $request, string $action, string $subject): ?Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }
        if (!$this->reauth->requireRecentAuth()) {
            return $this->reauth->challenge($action, $subject, self::BACK);
        }

        return null;
    }
}
