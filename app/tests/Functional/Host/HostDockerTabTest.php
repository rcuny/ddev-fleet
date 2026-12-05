<?php

declare(strict_types=1);

namespace App\Tests\Functional\Host;

use App\Domain\Audit\AuditEntryRepository;
use App\Domain\Job\Job;
use App\Fleet\Shell\CommandResult;
use App\Fleet\Shell\RecordingCommandRunner;
use App\Tests\Support\HostPageTestCase;
use App\Tests\Support\ReauthLogin;

/** FLE-396: the Docker tab purges the build cache as a job, behind CSRF, the admin role and a recent password. */
final class HostDockerTabTest extends HostPageTestCase
{
    use ReauthLogin;

    private function lastJob(): ?Job
    {
        $job = $this->em()->createQuery(\sprintf('SELECT j FROM %s j ORDER BY j.id DESC', Job::class))->setMaxResults(1)->getOneOrNullResult();

        return $job instanceof Job ? $job : null;
    }

    private function post(): void
    {
        $this->openWindowIfWanted();
        $this->open('/admin/host?tab=docker');
        $this->client->submitForm('Purge Docker build cache');
    }

    private bool $window = false;

    private function openWindowIfWanted(): void
    {
        if ($this->window) {
            $this->confirmPasswordOnHostPage();
        }
    }

    public function testTheTabShowsTheButtonAndLoadsTheSizeLazily(): void
    {
        $crawler = $this->open('/admin/host?tab=docker');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Purge Docker build cache', trim($crawler->filter('[data-testid=docker-prune-form] button[type=submit]')->text()));
        self::assertSame('/admin/host/docker/usage', $crawler->filter('turbo-frame#docker-usage')->attr('src'));
        self::assertSame('lazy', $crawler->filter('turbo-frame#docker-usage')->attr('loading'));
        $runner = self::getContainer()->get('fleet.test_alias.recording_command_runner');
        self::assertInstanceOf(RecordingCommandRunner::class, $runner);
        self::assertCount(0, $runner->callsMatching(['docker', 'system', 'df']), 'the page request must not call docker system df');
    }

    public function testTheUsageFrameShowsTheBuildCacheAndTheFreeSpace(): void
    {
        $runner = self::getContainer()->get('fleet.test_alias.recording_command_runner');
        self::assertInstanceOf(RecordingCommandRunner::class, $runner);
        $runner->expect(['docker', 'system', 'df'], new CommandResult(0, '{"Type":"Build Cache","Size":"296GB","Reclaimable":"296GB (100%)"}'));

        $crawler = $this->open('/admin/host/docker/usage');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('296GB', trim($crawler->filter('[data-testid=docker-cache-size] strong')->text()));
        self::assertStringContainsString('296GB (100%)', $crawler->filter('[data-testid=docker-cache-reclaimable]')->text());
        self::assertCount(1, $crawler->filter('[data-testid=docker-disk-free]'));
    }

    public function testTheTabAndTheButtonAreHiddenFromNonAdmins(): void
    {
        foreach (['member', 'none'] as $role) {
            $this->as($role);
            $this->client->request('GET', '/admin/host?tab=docker');
            self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403], $role);
            self::assertStringNotContainsString('Purge Docker build cache', (string) $this->client->getResponse()->getContent());
            $this->client->request('POST', '/admin/host/docker/prune-build-cache', ['_token' => 'x']);
            self::assertContains($this->client->getResponse()->getStatusCode(), [401, 403], $role);
        }
        self::assertNull($this->lastJob());
    }

    public function testWithoutARecentPasswordItRedirectsToTheChallengeAndQueuesNothing(): void
    {
        $this->post();

        self::assertResponseRedirects('/admin/reauth?next=/admin/host?tab%3Ddocker', 303);
        self::assertNull($this->lastJob());
        $actions = array_map(static fn ($e): string => $e->action(), new AuditEntryRepository($this->em())->latest(20));
        self::assertContains('reauth.required', $actions);
    }

    public function testWithARecentPasswordItQueuesTheJobAuditsItAndClosesTheWindow(): void
    {
        $this->window = true;

        $this->post();

        $job = $this->lastJob();
        self::assertNotNull($job);
        self::assertSame('prune-build-cache', $job->type());
        self::assertSame([], $job->params());
        self::assertResponseRedirects('/jobs/'.$job->id(), 303);
        $entries = new AuditEntryRepository($this->em())->latest(20);
        self::assertContains('host.prune-build-cache', array_map(static fn ($e): string => $e->action(), $entries));
        $this->open('/admin/host?tab=docker');
        self::assertCount(1, $this->client->getCrawler()->filter('[data-testid=docker-reauth-note]'));
    }

    public function testThePostWithoutTheTokenIsRefused(): void
    {
        $this->client->request('POST', '/admin/host/docker/prune-build-cache');

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->lastJob());
    }
}
