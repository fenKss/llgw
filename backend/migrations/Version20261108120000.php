<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261108120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Кулдаун модели после серии ошибок провайдера';
    }

    public function up(Schema $schema): void
    {
        // DEFAULT 0 нужен только чтобы заполнить существующие строки;
        // затем убираем его, чтобы схема совпадала с Doctrine-маппингом.
        $this->addSql('ALTER TABLE model_config ADD consecutive_failures INT NOT NULL DEFAULT 0, ADD unavailable_until DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE model_config MODIFY consecutive_failures INT NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE model_config DROP consecutive_failures, DROP unavailable_until');
    }
}
