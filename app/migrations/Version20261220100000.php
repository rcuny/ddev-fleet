<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * FLE-422: `api_token_profile` (what a project member may mint for themselves) and the owner and profile of a token.
 */
final class Version20261220100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add api_token_profile, api_token.owner and api_token.profile_id.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE api_token_profile (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(32) NOT NULL, project VARCHAR(64) NOT NULL, description VARCHAR(255) NOT NULL, scopes CLOB NOT NULL, instance_globs CLOB NOT NULL, lifetime_days INTEGER NOT NULL, created_by VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL)');
        $this->addSql('CREATE UNIQUE INDEX uniq_api_token_profile_project_name ON api_token_profile (project, name)');
        $this->addSql('ALTER TABLE api_token ADD COLUMN owner VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE api_token ADD COLUMN profile_id INTEGER DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE api_token DROP COLUMN profile_id');
        $this->addSql('ALTER TABLE api_token DROP COLUMN owner');
        $this->addSql('DROP TABLE api_token_profile');
    }
}
