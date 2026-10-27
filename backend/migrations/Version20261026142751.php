<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261026142751 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Провайдеры, их API-ключи и конфигурации моделей';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE api_key (id BINARY(16) NOT NULL, key_hash VARCHAR(64) NOT NULL, encrypted_key LONGTEXT NOT NULL, key_preview VARCHAR(40) NOT NULL, last_used_at DATETIME DEFAULT NULL, rate_limit_remaining INT NOT NULL, rate_limit_reset DATETIME DEFAULT NULL, is_exhausted TINYINT NOT NULL, created_at DATETIME NOT NULL, provider_id BINARY(16) NOT NULL, INDEX idx_api_key_provider_used (provider_id, last_used_at), INDEX IDX_C912ED9DA53A8AA (provider_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE model_config (id BINARY(16) NOT NULL, model_name VARCHAR(100) NOT NULL, priority INT NOT NULL, supports_streaming TINYINT NOT NULL, provider_id BINARY(16) NOT NULL, UNIQUE INDEX uniq_model_config_provider_model (provider_id, model_name), INDEX IDX_F76D0BE3A53A8AA (provider_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE provider (id BINARY(16) NOT NULL, name VARCHAR(100) NOT NULL, base_url VARCHAR(500) NOT NULL, priority INT NOT NULL, is_active TINYINT NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE api_key ADD CONSTRAINT FK_C912ED9DA53A8AA FOREIGN KEY (provider_id) REFERENCES provider (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE model_config ADD CONSTRAINT FK_F76D0BE3A53A8AA FOREIGN KEY (provider_id) REFERENCES provider (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE api_key DROP FOREIGN KEY FK_C912ED9DA53A8AA');
        $this->addSql('ALTER TABLE model_config DROP FOREIGN KEY FK_F76D0BE3A53A8AA');
        $this->addSql('DROP TABLE api_key');
        $this->addSql('DROP TABLE model_config');
        $this->addSql('DROP TABLE provider');
    }
}
