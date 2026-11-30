<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * FLE-385: `api_idempotency_key`, the accepted `Idempotency-Key` headers of the API's single-job writes. One row per
 * (token, key), written in the same flush as its job; the job's deletion removes it. Rows older than 24 hours are
 * ignored and purged by `JobPruner`.
 */
final class Version20261130210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add api_idempotency_key.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE api_idempotency_key (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, token_id INTEGER NOT NULL, idem_key VARCHAR(128) NOT NULL, operation VARCHAR(32) NOT NULL, fingerprint CHAR(64) NOT NULL, created_at DATETIME NOT NULL, job_id INTEGER NOT NULL, CONSTRAINT FK_53ECF96EBE04EA9 FOREIGN KEY (job_id) REFERENCES job (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE UNIQUE INDEX uniq_api_idempotency_token_key ON api_idempotency_key (token_id, idem_key)');
        $this->addSql('CREATE INDEX idx_api_idempotency_created ON api_idempotency_key (created_at)');
        $this->addSql('CREATE INDEX IDX_53ECF96EBE04EA9 ON api_idempotency_key (job_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE api_idempotency_key');
    }
}
