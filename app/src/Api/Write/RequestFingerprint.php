<?php

declare(strict_types=1);

namespace App\Api\Write;

/**
 * SHA-256 of what makes two write requests "the same" for an idempotency key: the operation, the path id, the body
 * fields the endpoint reads (as sent, before defaults are applied) and `If-Match`.
 */
final class RequestFingerprint
{
    /**
     * @param array<string, mixed> $fields the body fields as sent
     */
    public static function of(string $operation, string $target, array $fields, ?string $ifMatch): string
    {
        ksort($fields);

        return hash('sha256', json_encode([$operation, $target, $fields, $ifMatch], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
    }
}
