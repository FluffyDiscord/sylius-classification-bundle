<?php

declare(strict_types=1);

namespace FluffyDiscord\SyliusClassificationBundle\Doctrine\DBAL;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\StringType;

/**
 * @invariant MySQL/MariaDB cannot put a UNIQUE index on TEXT without a prefix length, so the column
 *            stays VARCHAR(length) there and is TEXT on every other platform.
 */
final class IndexedTextType extends StringType
{
    public const string NAME = 'sylius_classification_indexed_text';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        if ($platform instanceof AbstractMySQLPlatform) {
            return parent::getSQLDeclaration($column, $platform);
        }

        return $platform->getClobTypeDeclarationSQL($column);
    }
}
