<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261027120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Лог обращений к провайдерам (статус, модель, тело ответа при ошибке)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE request_log (id BINARY(16) NOT NULL, key_preview VARCHAR(40) DEFAULT NULL, action VARCHAR(32) NOT NULL, model_name VARCHAR(100) DEFAULT NULL, status_code INT DEFAULT NULL, duration_ms INT NOT NULL, is_stream TINYINT NOT NULL, error LONGTEXT DEFAULT NULL, response_body LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, provider_id BINARY(16) NOT NULL, api_key_id BINARY(16) DEFAULT NULL, INDEX idx_request_log_provider_created (provider_id, created_at), INDEX IDX_421529898BE312B3 (api_key_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE request_log ADD CONSTRAINT fk_request_log_provider FOREIGN KEY (provider_id) REFERENCES provider (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE request_log ADD CONSTRAINT fk_request_log_api_key FOREIGN KEY (api_key_id) REFERENCES api_key (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE request_log DROP FOREIGN KEY fk_request_log_provider');
        $this->addSql('ALTER TABLE request_log DROP FOREIGN KEY fk_request_log_api_key');
        $this->addSql('DROP TABLE request_log');
    }
}
