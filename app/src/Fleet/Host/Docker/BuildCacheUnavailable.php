<?php

declare(strict_types=1);

namespace App\Fleet\Host\Docker;

/** FLE-396: Docker did not answer, or answered something that is not the build cache line. The message is user-safe. */
final class BuildCacheUnavailable extends \RuntimeException
{
}
