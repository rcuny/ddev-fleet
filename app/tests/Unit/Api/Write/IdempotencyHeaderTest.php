<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Write;

use App\Api\Http\ApiProblem;
use App\Api\Write\IdempotencyHeader;
use App\Api\Write\RequestFingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class IdempotencyHeaderTest extends TestCase
{
    public function testNoHeaderIsNull(): void
    {
        self::assertNull(IdempotencyHeader::parse(new Request()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function valid(): iterable
    {
        yield 'bare uuid' => ['3f1c9a52-8f0e-4b8e-9d0a-2f0d6b6a1c11', '3f1c9a52-8f0e-4b8e-9d0a-2f0d6b6a1c11'];
        yield 'structured string' => ['"ci-build_42:retry.1"', 'ci-build_42:retry.1'];
        yield 'one char' => ['a', 'a'];
        yield 'longest' => [str_repeat('k', 128), str_repeat('k', 128)];
        yield 'padded' => ['  abc ', 'abc'];
    }

    #[DataProvider('valid')]
    public function testAcceptsBareAndQuotedKeys(string $header, string $expected): void
    {
        $request = new Request();
        $request->headers->set('Idempotency-Key', $header);

        self::assertSame($expected, IdempotencyHeader::parse($request));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'only quotes' => ['""'];
        yield 'too long' => [str_repeat('k', 129)];
        yield 'space inside' => ['a b'];
        yield 'slash' => ['a/b'];
        yield 'unicode' => ['clé'];
        yield 'double quoted' => ['""abc""'];
        yield 'one quote' => ['"abc'];
    }

    #[DataProvider('invalid')]
    public function testRefusesAMalformedKey(string $header): void
    {
        $request = new Request();
        $request->headers->set('Idempotency-Key', $header);

        try {
            IdempotencyHeader::parse($request);
            self::fail('expected a 400');
        } catch (ApiProblem $problem) {
            self::assertSame(400, $problem->getStatusCode());
            self::assertSame('invalid_idempotency_key', $problem->problemCode());
        }
    }

    public function testFingerprintIsStableAndSensitive(): void
    {
        $a = RequestFingerprint::of('deploy', 'acme', ['label' => 'x', 'branch' => null], null);

        self::assertSame($a, RequestFingerprint::of('deploy', 'acme', ['branch' => null, 'label' => 'x'], null), 'field order does not matter');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $a);
        self::assertNotSame($a, RequestFingerprint::of('deploy', 'acme', ['label' => 'y', 'branch' => null], null));
        self::assertNotSame($a, RequestFingerprint::of('redeploy', 'acme', ['label' => 'x', 'branch' => null], null));
        self::assertNotSame($a, RequestFingerprint::of('deploy', 'demo', ['label' => 'x', 'branch' => null], null));
        self::assertNotSame($a, RequestFingerprint::of('deploy', 'acme', ['label' => 'x', 'branch' => null], '2026-01-01'));
    }
}
