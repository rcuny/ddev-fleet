<?php

declare(strict_types=1);

namespace App\Fleet\Host\Docker;

/** FLE-396: what `docker system df` says about the build cache, plus the root filesystem's free space. Sizes are Docker's own strings ("296GB"). */
final readonly class BuildCacheUsage
{
    public function __construct(
        public string $size,
        public string $reclaimable,
        public ?int $freeBytes,
        public ?int $totalBytes,
    ) {
    }
}
