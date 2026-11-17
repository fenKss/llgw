<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261116140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Вариант отключения reasoning у провайдера';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE provider ADD reasoning_mode VARCHAR(32) DEFAULT NULL, ADD reasoning_params JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE provider DROP reasoning_mode, DROP reasoning_params');
    }
}
