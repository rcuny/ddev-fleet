<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * FLE-424: api_token.origin_at, the first approval of a token lineage (the start of the 90-day self-renewal limit).
 */
final class Version20261221100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add api_token.origin_at.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_token ADD COLUMN origin_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_token DROP COLUMN origin_at');
    }
}
