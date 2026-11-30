<?php

declare(strict_types=1);

namespace App\Api\Write;

use App\Api\Http\ApiProblem;
use Symfony\Component\HttpFoundation\Request;

/**
 * Parses the optional `Idempotency-Key` request header (draft-ietf-httpapi-idempotency-key-header): a Structured Field
 * String in double quotes, or the bare value Stripe-style. One pair of quotes is stripped, then 1 to 128 characters of
 * `[A-Za-z0-9._:-]` remain. Anything else is `400 invalid_idempotency_key`; no header is null.
 */
final class IdempotencyHeader
{
    public const string NAME = 'Idempotency-Key';
    private const string PATTERN = '/^[A-Za-z0-9._:-]{1,128}$/';

    public static function parse(Request $request): ?string
    {
        if (!$request->headers->has(self::NAME)) {
            return null;
        }

        return self::validate($request->headers->get(self::NAME));
    }

    public static function validate(?string $raw): string
    {
        $value = trim((string) $raw);
        if (\strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
            $value = substr($value, 1, -1);
        }
        if (1 !== preg_match(self::PATTERN, $value)) {
            throw ApiProblem::invalid('invalid_idempotency_key', 'The Idempotency-Key header must be 1 to 128 characters of letters, digits and . _ : - (a UUID is recommended).');
        }

        return $value;
    }
}
