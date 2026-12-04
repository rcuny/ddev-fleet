<?php

declare(strict_types=1);

namespace App\Tests\Integration\Fleet\Host\Docker;

use App\Domain\Job\Job;
use App\Domain\Job\JobTrigger;
use App\Fleet\Host\Docker\BuildCachePurge;
use App\Fleet\Projects\Refused;
use App\Tests\Support\FleetDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** FLE-396: one purge at a time. */
final class BuildCachePurgeTest extends KernelTestCase
{
    use FleetDatabase;

    protected function setUp(): void
    {
        $this->setUpFleetDatabase();
    }

    protected function tearDown(): void
    {
        $this->tearDownFleetDatabase();
        parent::tearDown();
    }

    public function testASecondPurgeIsRefusedWhileOneIsQueued(): void
    {
        $em = self::getContainer()->get('doctrine.orm.default_entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->persist(new Job(BuildCachePurge::JOB_TYPE, null, null, JobTrigger::Ui, 'someone', [], now: new \DateTimeImmutable()));
        $em->flush();
        $purge = self::getContainer()->get(BuildCachePurge::class);
        self::assertInstanceOf(BuildCachePurge::class, $purge);

        self::assertNotNull($purge->activeJob());
        $this->expectException(Refused::class);
        $purge->queue('admin');
    }
}
