<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Api\Token\ApiTokenIssuer;
use App\Api\Token\IssuedToken;
use App\Doctrine\UtcDateTimeImmutableType;
use App\Domain\ApiIdempotency\ApiIdempotencyKey;
use App\Domain\ApiToken\ApiScope;
use App\Domain\Audit\AuditEntry;
use App\Domain\Host\HostSettingsRepository;
use App\Domain\Instance\Instance;
use App\Domain\Instance\InstanceRepository;
use App\Domain\Instance\InstanceState;
use App\Domain\Job\Job;
use App\Domain\Job\JobRepository;
use App\Domain\Job\JobStatus;
use App\Domain\Job\JobTrigger;
use App\Domain\Project\Project;
use App\Domain\Project\ProjectRepository;
use App\Domain\Template\Template;
use App\Domain\Template\TemplateRepository;
use App\Fleet\Audit\AuditLog;
use App\Fleet\Jobs\JobPruner;
use App\Tests\Support\AdminTestCase;

/**
 * FLE-385: the `Idempotency-Key` header on deploy, redeploy, start, stop, destroy and retry (acceptance criteria 1 to 7).
 */
final class ApiIdempotencyTest extends AdminTestCase
{
    private const string KEY = 'b0c1d2e3-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        new HostSettingsRepository($em)->getOrCreate('fleet.example.com', new \DateTimeImmutable());
        $project = new Project('acme', 'https://git.example.com/acme/blog.git');
        $project->changeDefaults('develop', 'full');
        new ProjectRepository($em)->save($project);
        new TemplateRepository($em)->save(new Template($project, 'full'));
        $instance = new Instance($project, 'i1', 'full', 'develop', 'admin');
        $instance->changeState(InstanceState::Stopped);
        new InstanceRepository($em)->createMany([$instance]);
    }

    /**
     * @param list<ApiScope> $scopes
     */
    private function issue(array $scopes = [ApiScope::Deploy, ApiScope::Lifecycle, ApiScope::LifecycleDestroy]): IssuedToken
    {
        $issuer = self::getContainer()->get(ApiTokenIssuer::class);
        self::assertInstanceOf(ApiTokenIssuer::class, $issuer);

        return $issuer->issue('orchestrator', 'test', $scopes, ['acme'], [], [], new \DateTimeImmutable('+30 days'), 'cli');
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $uri, IssuedToken $token, string $body = '', ?string $key = self::KEY, array $headers = []): array
    {
        if (null !== $key) {
            $headers['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        $this->client->request($method, $uri, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token->secret, 'REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FLEET_STAND_IN_ROLE' => 'none', 'CONTENT_TYPE' => 'application/json'] + $headers, content: $body);
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($decoded) ? $decoded : [];
    }

    private function replayed(): ?string
    {
        return $this->client->getResponse()->headers->get('Idempotent-Replayed');
    }

    /**
     * @param class-string $class
     */
    private function rows(string $class): int
    {
        return $this->em()->getRepository($class)->count([]);
    }

    private function audits(string $action): int
    {
        return $this->em()->getRepository(AuditEntry::class)->count(['action' => $action]);
    }

    public function testDeployTwiceGivesOneJobOneInstanceAndOneReplayAuditRow(): void
    {
        $token = $this->issue();
        $body = '{"project":"acme","label":"feature-x","branch":"develop"}';

        $first = $this->call('POST', '/api/v1/instances', $token, $body);
        self::assertResponseStatusCodeSame(202);
        self::assertNull($this->replayed());
        $second = $this->call('POST', '/api/v1/instances', $token, $body);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('true', $this->replayed());
        self::assertSame($first['job']['id'], $second['job']['id']);
        self::assertSame('/api/v1/jobs/'.$first['job']['id'], $this->client->getResponse()->headers->get('Location'));
        self::assertSame(2, $this->rows(Instance::class), 'i1 and one deployed instance');
        self::assertSame(1, $this->rows(ApiIdempotencyKey::class));
        self::assertSame(1, $this->audits(AuditLog::API_WRITE));
        self::assertSame(1, $this->audits(AuditLog::API_REPLAY));
    }

    public function testWithoutTheHeaderBehaviourIsUnchanged(): void
    {
        $token = $this->issue();
        $this->call('POST', '/api/v1/instances', $token, '{"project":"acme","label":"x"}', null);
        $this->call('POST', '/api/v1/instances', $token, '{"project":"acme","label":"x"}', null);

        self::assertNull($this->replayed());
        self::assertSame(3, $this->rows(Instance::class), 'a repeated deploy still allocates x-1');
        self::assertSame(0, $this->rows(ApiIdempotencyKey::class));
    }

    public function testBareAndQuotedKeysAreTheSameKey(): void
    {
        $token = $this->issue();
        $first = $this->call('POST', '/api/v1/instances/acme--i1/start', $token, '', self::KEY);
        $second = $this->call('POST', '/api/v1/instances/acme--i1/start', $token, '', '"'.self::KEY.'"');

        self::assertSame($first['job']['id'], $second['job']['id']);
        self::assertSame('true', $this->replayed());
    }

    public function testSameKeyWithAnotherBodyPathOrIfMatchIs422AndCreatesNothing(): void
    {
        $token = $this->issue();
        $this->call('POST', '/api/v1/instances', $token, '{"project":"acme","label":"a"}');
        $jobs = $this->rows(Job::class);

        $body = $this->call('POST', '/api/v1/instances', $token, '{"project":"acme","label":"b"}');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('idempotency_key_reused', $body['code']);

        $this->call('POST', '/api/v1/instances/acme--i1/start', $token);
        self::assertResponseStatusCodeSame(422, 'another path and operation');
        self::assertSame($jobs, $this->rows(Job::class));
        self::assertSame(2, $this->rows(Instance::class));
    }

    public function testSameKeyWithAnotherIfMatchIs422(): void
    {
        $token = $this->issue();
        $created = (string) $this->em()->getRepository(Instance::class)->find('acme--i1')?->createdAt()->format(\DATE_ATOM);
        $this->call('DELETE', '/api/v1/instances/acme--i1', $token, '', self::KEY, ['HTTP_IF_MATCH' => $created]);
        self::assertResponseStatusCodeSame(202);

        $body = $this->call('DELETE', '/api/v1/instances/acme--i1', $token, '', self::KEY, ['HTTP_IF_MATCH' => 'other']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('idempotency_key_reused', $body['code']);
    }

    public function testAnotherTokenWithTheSameKeyCreatesItsOwnJob(): void
    {
        $first = $this->call('POST', '/api/v1/instances', $this->issue(), '{"project":"acme","label":"a"}');
        $second = $this->call('POST', '/api/v1/instances', $this->issue(), '{"project":"acme","label":"a"}');

        self::assertResponseStatusCodeSame(202);
        self::assertNull($this->replayed());
        self::assertNotSame($first['job']['id'], $second['job']['id']);
        self::assertSame(2, $this->rows(ApiIdempotencyKey::class));
    }

    public function testReplayOfStartWhileItsJobIsActiveIs202NotAConflict(): void
    {
        $token = $this->issue();
        $first = $this->call('POST', '/api/v1/instances/acme--i1/start', $token);
        $this->em()->clear();
        self::assertContains($this->em()->getRepository(Job::class)->find($first['job']['id'])?->status(), [JobStatus::Queued, JobStatus::Running, JobStatus::Succeeded, JobStatus::Failed]);

        // Without the key a busy instance (or the repeat) is refused; with it the first job answers.
        $second = $this->call('POST', '/api/v1/instances/acme--i1/start', $token);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('true', $this->replayed());
        self::assertSame($first['job']['id'], $second['job']['id']);
    }

    public function testReplayOfDeployAnswers202WhileTheCapacityGateIsClosed(): void
    {
        $token = $this->issue();
        $first = $this->call('POST', '/api/v1/instances', $token, '{"project":"acme","label":"a"}');
        self::assertResponseStatusCodeSame(202);
        // The host may hold one instance only: the gate is closed for a new deploy.
        $acme = new ProjectRepository($this->em())->findByName('acme');
        self::assertNotNull($acme);
        $acme->changeCapacity(4, null);
        $this->em()->flush();
        $settings = new HostSettingsRepository($this->em());
        $host = $settings->get();
        self::assertNotNull($host);
        $host->changeCapacity(0, 1, new \DateTimeImmutable());
        $settings->save($host);

        $new = $this->call('POST', '/api/v1/instances', $token, '{"project":"acme","label":"other"}', 'another-key');
        self::assertResponseStatusCodeSame(429);
        $replay = $this->call('POST', '/api/v1/instances', $token, '{"project":"acme","label":"a"}');

        self::assertSame('capacity_full', $new['code'] ?? null);
        self::assertResponseStatusCodeSame(202);
        self::assertSame($first['job']['id'], $replay['job']['id']);
        self::assertSame('true', $this->replayed());
    }

    public function testARefusedRequestStoresNothingAndTheKeySucceedsOnceTheCauseIsGone(): void
    {
        $token = $this->issue();
        $body = $this->call('POST', '/api/v1/instances', $token, '{"project":"acme","template":"nope"}');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('validation_failed', $body['code']);
        self::assertSame(0, $this->rows(ApiIdempotencyKey::class));

        $this->call('POST', '/api/v1/instances', $token, '{"project":"acme","template":"full"}');

        self::assertResponseStatusCodeSame(202);
        self::assertNull($this->replayed());
        self::assertSame(1, $this->rows(ApiIdempotencyKey::class));
    }

    public function testAKeyOlderThan24HoursIsIgnoredAndPurged(): void
    {
        $token = $this->issue();
        $first = $this->call('POST', '/api/v1/instances/acme--i1/stop', $token);
        $this->em()->getConnection()->executeStatement('UPDATE api_idempotency_key SET created_at = :at', ['at' => new \DateTimeImmutable('-25 hours')], ['at' => UtcDateTimeImmutableType::NAME]);
        // Finish the first job so the same operation may run again.
        $job = $this->em()->getRepository(Job::class)->find($first['job']['id']);
        self::assertInstanceOf(Job::class, $job);
        if (JobStatus::Queued === $job->status()) {
            $job->markRunning(new \DateTimeImmutable());
            $job->finish(JobStatus::Succeeded, 0, null, new \DateTimeImmutable());
            new JobRepository($this->em())->save($job);
        }

        $pruner = self::getContainer()->get(JobPruner::class);
        self::assertInstanceOf(JobPruner::class, $pruner);
        $pruner->prune(90);

        self::assertSame(0, $this->rows(ApiIdempotencyKey::class));
        $second = $this->call('POST', '/api/v1/instances/acme--i1/stop', $token);
        self::assertResponseStatusCodeSame(202);
        self::assertNull($this->replayed());
        self::assertNotSame($first['job']['id'], $second['job']['id']);
    }

    public function testAnExpiredButUnpurgedKeyIsNotHonoured(): void
    {
        $token = $this->issue();
        $first = $this->call('POST', '/api/v1/instances/acme--i1/stop', $token);
        $job = $this->em()->getRepository(Job::class)->find($first['job']['id']);
        self::assertInstanceOf(Job::class, $job);
        $this->em()->getConnection()->executeStatement('UPDATE api_idempotency_key SET created_at = :at', ['at' => new \DateTimeImmutable('-25 hours')], ['at' => UtcDateTimeImmutableType::NAME]);

        // Finish the first job so the same operation may run again.
        $job->markRunning(new \DateTimeImmutable());
        $job->finish(JobStatus::Succeeded, 0, null, new \DateTimeImmutable());
        new JobRepository($this->em())->save($job);

        $second = $this->call('POST', '/api/v1/instances/acme--i1/stop', $token);

        self::assertResponseStatusCodeSame(202);
        self::assertNull($this->replayed());
        self::assertNotSame($first['job']['id'], $second['job']['id']);
        self::assertSame(1, $this->rows(ApiIdempotencyKey::class));
        $row = $this->em()->getRepository(ApiIdempotencyKey::class)->findOneBy([]);
        self::assertInstanceOf(ApiIdempotencyKey::class, $row);
        self::assertSame($second['job']['id'], $row->job()->id());
    }

    public function testAnExpiredButUnpurgedDeployKeyIsNotHonoured(): void
    {
        $token = $this->issue();
        $first = $this->call('POST', '/api/v1/instances', $token, '{"project":"acme"}', 'k-exp');
        $this->em()->getConnection()->executeStatement('UPDATE api_idempotency_key SET created_at = :at', ['at' => new \DateTimeImmutable('-25 hours')], ['at' => UtcDateTimeImmutableType::NAME]);

        $second = $this->call('POST', '/api/v1/instances', $token, '{"project":"acme"}', 'k-exp');

        self::assertResponseStatusCodeSame(202);
        self::assertNull($this->replayed());
        self::assertNotSame($first['job']['id'], $second['job']['id']);
        self::assertSame(1, $this->rows(ApiIdempotencyKey::class));
        $row = $this->em()->getRepository(ApiIdempotencyKey::class)->findOneBy([]);
        self::assertInstanceOf(ApiIdempotencyKey::class, $row);
        self::assertSame($second['job']['id'], $row->job()->id());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['a b'];
        yield 'too long' => [str_repeat('a', 129)];
        yield 'slash' => ['a/b'];
        yield 'unbalanced quote' => ['"abc'];
        yield 'empty quotes' => ['""'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedKeys')]
    public function testAMalformedKeyIs400(string $key): void
    {
        $body = $this->call('POST', '/api/v1/instances', $this->issue(), '{"project":"acme"}', $key);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_idempotency_key', $body['code']);
        self::assertSame(0, $this->rows(ApiIdempotencyKey::class));
        self::assertSame(1, $this->rows(Instance::class));
    }

    public function testRetryIsIdempotentToo(): void
    {
        $failed = new Job('start', 'acme--i1', 'acme', JobTrigger::Cli, 'admin', []);
        $failed->markRunning(new \DateTimeImmutable());
        $failed->finish(JobStatus::Failed, 1, 'boom', new \DateTimeImmutable());
        new JobRepository($this->em())->add($failed);
        $token = $this->issue();

        $first = $this->call('POST', '/api/v1/jobs/'.$failed->id().'/retry', $token);
        $second = $this->call('POST', '/api/v1/jobs/'.$failed->id().'/retry', $token);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('true', $this->replayed());
        self::assertSame($first['job']['id'], $second['job']['id']);
    }

    public function testDestroyBatchIgnoresTheHeader(): void
    {
        $created = $this->em()->getRepository(Instance::class)->find('acme--i1')?->createdAt()->format(\DATE_ATOM);
        $this->call('POST', '/api/v1/instances:destroy-batch', $this->issue(), json_encode(['ids' => ['acme--i1'], 'if_match' => ['acme--i1' => $created]], \JSON_THROW_ON_ERROR), 'not a valid key!');

        self::assertSame(0, $this->rows(ApiIdempotencyKey::class));
        self::assertNull($this->replayed());
    }

    public function testARepeatedDestroyAfterTheInstanceIsGoneIsAReplayNotA404(): void
    {
        $token = $this->issue();
        $created = (string) $this->em()->getRepository(Instance::class)->find('acme--i1')?->createdAt()->format(\DATE_ATOM);
        $first = $this->call('DELETE', '/api/v1/instances/acme--i1', $token, '', self::KEY, ['HTTP_IF_MATCH' => $created]);
        self::assertResponseStatusCodeSame(202);
        $this->em()->getConnection()->executeStatement('DELETE FROM instance WHERE id = :id', ['id' => 'acme--i1']);

        $second = $this->call('DELETE', '/api/v1/instances/acme--i1', $token, '', self::KEY, ['HTTP_IF_MATCH' => $created]);

        self::assertResponseStatusCodeSame(202);
        self::assertSame($first['job']['id'], $second['job']['id']);
    }
}
