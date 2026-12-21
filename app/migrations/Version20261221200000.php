<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * FLE-423: `api_enrolment_code`, the one-time codes a member exchanges for a token.
 */
final class Version20261221200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add api_enrolment_code.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE api_enrolment_code (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, code_hash VARCHAR(64) NOT NULL, profile_id INTEGER NOT NULL, owner VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL)');
        $this->addSql('CREATE UNIQUE INDEX uniq_api_enrolment_code_hash ON api_enrolment_code (code_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE api_enrolment_code');
    }
}
