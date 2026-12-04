<?php

declare(strict_types=1);

namespace App\Tests\Integration\Fleet\Instances;

use App\Domain\Instance\Instance;
use App\Domain\Instance\InstanceRepository;
use App\Domain\Instance\InstanceState;
use App\Domain\Job\JobRepository;
use App\Fleet\FleetPaths;
use App\Fleet\Git\GitClient;
use App\Fleet\Instances\GitStateReconciler;
use App\Fleet\Shell\CommandResult;
use App\Fleet\Shell\RecordingCommandRunner;
use App\Tests\Support\FleetDatabase;
use App\Tests\Support\InstanceFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GitStateReconcilerTest extends KernelTestCase
{
    use FleetDatabase;
    use InstanceFixtures;

    private EntityManagerInterface $em;
    private InstanceRepository $instances;
    private RecordingCommandRunner $runner;
    private FleetPaths $paths;
    private GitStateReconciler $reconciler;

    protected function setUp(): void
    {
        $this->em = $this->setUpFleetDatabase();
        $this->instances = new InstanceRepository($this->em);
        $this->runner = new RecordingCommandRunner();
        $this->paths = new FleetPaths(sys_get_temp_dir().'/fle394-'.bin2hex(random_bytes(4)), '/etc/caddy/fleet');
        $this->reconciler = new GitStateReconciler($this->instances, new JobRepository($this->em), new GitClient($this->runner, $this->paths), $this->paths, new NullLogger());
    }

    protected function tearDown(): void
    {
        $this->tearDownFleetDatabase();
        parent::tearDown();
    }

    private function instance(): Instance
    {
        $instance = $this->instancesOf($this->projectNamed('blog'), [InstanceState::Running])[0];
        $instance->recordHead('aaaaaaa');
        $instance->recordDeployedBranch('develop');
        $this->instances->save($instance);
        mkdir($this->paths->instanceDir($instance->id()).'/.git', 0o775, true);

        return $instance;
    }

    private function git(string $branch, string $head, int $branchExit = 0): void
    {
        $this->runner->expect(['git', 'branch', '--show-current'], new CommandResult($branchExit, $branch."\n", ''));
        $this->runner->expect(['git', 'rev-parse', '--short', 'HEAD'], new CommandResult(0, $head."\n", ''));
    }

    private function reload(Instance $instance): Instance
    {
        $this->em->clear();

        return $this->instances->find($instance->id()) ?? self::fail();
    }

    public function testBranchChangedOutsideFleetIsRecordedAndDeployBranchKept(): void
    {
        $instance = $this->instance();
        $this->git('feature/other', 'bbbbbbb');

        self::assertTrue($this->reconciler->reconcile($instance));

        $found = $this->reload($instance);
        self::assertSame('feature/other', $found->branch());
        self::assertSame('develop', $found->deployedBranch());
        self::assertSame('bbbbbbb', $found->headSha());
        self::assertTrue($found->branchChangedOutsideFleet());
        self::assertFalse($found->isDetached());
    }

    public function testNothingIsWrittenWhenNothingChanged(): void
    {
        $instance = $this->instance();
        $this->em->clear();
        $before = $this->instances->find($instance->id()) ?? self::fail();
        $updated = $before->updatedAt();
        $this->git('develop', 'aaaaaaa');

        self::assertFalse($this->reconciler->reconcile($before));
        self::assertEquals($updated, $this->reload($before)->updatedAt());
    }

    public function testDetachedHeadKeepsTheBranchAndRecordsTheHead(): void
    {
        $instance = $this->instance();
        $this->git('', 'ccccccc');

        self::assertTrue($this->reconciler->reconcile($instance));

        $found = $this->reload($instance);
        self::assertSame('develop', $found->branch());
        self::assertTrue($found->isDetached());
        self::assertSame('ccccccc', $found->headSha());
    }

    public function testGitErrorChangesNothingAndDoesNotThrow(): void
    {
        $instance = $this->instance();
        $this->git('', 'ccccccc', 128);

        self::assertFalse($this->reconciler->reconcile($instance));

        $found = $this->reload($instance);
        self::assertSame('develop', $found->branch());
        self::assertSame('aaaaaaa', $found->headSha());
        self::assertFalse($found->isDetached());
    }

    public function testAnInstanceWithoutCheckoutIsSkipped(): void
    {
        $instance = $this->instancesOf($this->projectNamed('blog'), [InstanceState::Running])[0];

        self::assertSame([], $this->reconciler->reconcileAll());
        self::assertSame([], $this->runner->calls());
        self::assertSame('develop', $this->reload($instance)->branch());
    }

    public function testAnInstanceBeingDeployedIsSkipped(): void
    {
        $instance = $this->instancesOf($this->projectNamed('blog'), [InstanceState::Deploying])[0];
        mkdir($this->paths->instanceDir($instance->id()).'/.git', 0o775, true);

        self::assertSame([], $this->reconciler->reconcileAll());
        self::assertSame([], $this->runner->calls());
    }

    public function testAnInstanceDeployedBeforeTheFixGetsItsDeployBranchBackfilled(): void
    {
        $instance = $this->instancesOf($this->projectNamed('blog'), [InstanceState::Running])[0];
        mkdir($this->paths->instanceDir($instance->id()).'/.git', 0o775, true);
        $this->git('feature/other', 'bbbbbbb');

        self::assertSame([$instance->id()], $this->reconciler->reconcileAll());

        $found = $this->reload($instance);
        self::assertSame('develop', $found->deployedBranch());
        self::assertSame('feature/other', $found->branch());
    }
}
