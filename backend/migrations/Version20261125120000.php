<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Кулдаун провайдера после HTTP 502';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE provider ADD unavailable_until DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE provider DROP unavailable_until');
    }
}
