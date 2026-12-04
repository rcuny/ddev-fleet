<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * FLE-394: `instance.deployed_branch` (the branch of the last deploy; `branch` now follows the live checkout) and
 * `instance.detached` (the checkout is on a detached HEAD).
 */
final class Version20261204120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add instance.deployed_branch and instance.detached.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE instance ADD COLUMN deployed_branch VARCHAR(200) DEFAULT NULL');
        $this->addSql('ALTER TABLE instance ADD COLUMN detached BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE instance DROP COLUMN detached');
        $this->addSql('ALTER TABLE instance DROP COLUMN deployed_branch');
    }
}
