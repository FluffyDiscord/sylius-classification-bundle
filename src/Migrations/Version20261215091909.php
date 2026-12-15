<?php

declare(strict_types=1);

namespace FluffyDiscord\SyliusClassificationBundle\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215091909 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store classification codes, locales and names as TEXT (MySQL keeps the indexed codes and locales as VARCHAR).';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            $this->addSql('ALTER TABLE sylius_classification ALTER code TYPE TEXT');
            $this->addSql('ALTER TABLE sylius_classification_translation ALTER name TYPE TEXT');
            $this->addSql('ALTER TABLE sylius_classification_translation ALTER locale TYPE TEXT');
            $this->addSql('ALTER TABLE sylius_classification_value ALTER code TYPE TEXT');
            $this->addSql('ALTER TABLE sylius_classification_value_translation ALTER name TYPE TEXT');
            $this->addSql('ALTER TABLE sylius_classification_value_translation ALTER locale TYPE TEXT');

            return;
        }

        $this->abortIf(! $platform instanceof AbstractMySQLPlatform, 'Only PostgreSQL and MySQL/MariaDB are supported.');

        $this->addSql('ALTER TABLE sylius_classification_translation CHANGE name name LONGTEXT NOT NULL');
        $this->addSql('ALTER TABLE sylius_classification_value_translation CHANGE name name LONGTEXT NOT NULL');
        $this->addSql('ALTER TABLE sylius_classification_variant_value RENAME INDEX fk_sylius_classification_variant_value_axis TO IDX_C72333942A86559F');
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            $this->addSql('ALTER TABLE sylius_classification ALTER code TYPE VARCHAR(64)');
            $this->addSql('ALTER TABLE sylius_classification_translation ALTER name TYPE VARCHAR(255)');
            $this->addSql('ALTER TABLE sylius_classification_translation ALTER locale TYPE VARCHAR(255)');
            $this->addSql('ALTER TABLE sylius_classification_value ALTER code TYPE VARCHAR(96)');
            $this->addSql('ALTER TABLE sylius_classification_value_translation ALTER name TYPE VARCHAR(255)');
            $this->addSql('ALTER TABLE sylius_classification_value_translation ALTER locale TYPE VARCHAR(255)');

            return;
        }

        $this->addSql('ALTER TABLE sylius_classification_translation CHANGE name name VARCHAR(255) NOT NULL');
        $this->addSql('ALTER TABLE sylius_classification_value_translation CHANGE name name VARCHAR(255) NOT NULL');
        $this->addSql('ALTER TABLE sylius_classification_variant_value RENAME INDEX IDX_C72333942A86559F TO fk_sylius_classification_variant_value_axis');
    }
}
