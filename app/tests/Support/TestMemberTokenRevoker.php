<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Api\Token\ApiTokenIssuer;
use App\Api\Token\MemberTokenRevoker;
use App\Domain\ApiToken\ApiTokenRepository;
use App\Domain\Audit\AuditEntryRepository;
use App\Fleet\Audit\AuditLog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** A real MemberTokenRevoker on the test's entity manager (FLE-434: the services no longer accept a null revoker). */
final class TestMemberTokenRevoker
{
    public static function make(EntityManagerInterface $em, ClockInterface $clock): MemberTokenRevoker
    {
        $tokens = new ApiTokenRepository($em);

        return new MemberTokenRevoker($tokens, new ApiTokenIssuer($tokens, new AuditLog(new AuditEntryRepository($em), $clock), $clock));
    }
}
