<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * FLE-425: terminal input over the API is no longer gated by a per-project switch (the `terminal:write` scope, the token's
 * project and instance limits, the rate limits and the audit log are the controls), so the stored setting goes.
 */
final class Version20261220120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop project.allow_api_terminal.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE project DROP COLUMN allow_api_terminal');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE project ADD COLUMN allow_api_terminal BOOLEAN DEFAULT 0 NOT NULL');
    }
}
