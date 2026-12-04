<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Fleet\Instances\GitStateReconciler;
use App\Message\SyncInstanceGit;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SyncInstanceGitHandler
{
    public function __construct(private GitStateReconciler $reconciler, private LoggerInterface $logger)
    {
    }

    public function __invoke(SyncInstanceGit $message): void
    {
        try {
            $this->reconciler->reconcileAll();
        } catch (\Throwable $e) {
            $this->logger->error('The instance git sync failed.', ['exception' => $e]);
        }
    }
}
