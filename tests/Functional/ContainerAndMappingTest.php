<?php

declare(strict_types=1);

namespace FluffyDiscord\SyliusClassificationBundle\Tests\Functional;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\SchemaValidator;
use FluffyDiscord\SyliusClassificationBundle\Entity\Classification;
use FluffyDiscord\SyliusClassificationBundle\Entity\ClassificationValue;
use FluffyDiscord\SyliusClassificationBundle\Entity\ProductVariantClassificationValue;
use FluffyDiscord\SyliusClassificationBundle\Grid\Filter\ClassificationValueExpressionBuilder;
use FluffyDiscord\SyliusClassificationBundle\Grid\Filter\ProductClassificationFilter;
use FluffyDiscord\SyliusClassificationBundle\Provider\AssignedClassificationValueProviderInterface;
use FluffyDiscord\SyliusClassificationBundle\Provider\RenderableClassificationProviderInterface;
use FluffyDiscord\SyliusClassificationBundle\Repository\ClassificationRepositoryInterface;
use FluffyDiscord\SyliusClassificationBundle\Repository\ClassificationValueRepositoryInterface;
use FluffyDiscord\SyliusClassificationBundle\Repository\ProductVariantClassificationValueRepositoryInterface;
use FluffyDiscord\SyliusClassificationBundle\Tests\Application\Entity\ProductVariant;
use PHPUnit\Framework\Attributes\DataProvider;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Product\Factory\ProductFactoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class ContainerAndMappingTest extends KernelTestCase
{
    private const array BUNDLE_TABLES = [
        'sylius_classification',
        'sylius_classification_translation',
        'sylius_classification_value',
        'sylius_classification_value_translation',
        'sylius_classification_variant_value',
    ];

    public function testPluginServicesAreWired(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        self::assertTrue($container->has(ClassificationRepositoryInterface::class));
        self::assertTrue($container->has(ClassificationValueRepositoryInterface::class));
        self::assertTrue($container->has(ProductVariantClassificationValueRepositoryInterface::class));
        self::assertTrue($container->has(AssignedClassificationValueProviderInterface::class));
        self::assertTrue($container->has(RenderableClassificationProviderInterface::class));
        self::assertTrue($container->has(ClassificationValueExpressionBuilder::class));
    }

    public function testGridFilterTypeIsRegistered(): void
    {
        self::bootKernel();

        self::assertTrue(self::getContainer()->has('sylius_classification.grid.filter.classification_value'));
        self::assertInstanceOf(
            ProductClassificationFilter::class,
            self::getContainer()->get('sylius_classification.grid.filter.classification_value'),
        );
    }

    public function testDoctrineMappingIsValid(): void
    {
        self::bootKernel();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');

        $validator = new SchemaValidator($entityManager);
        $errors = $validator->validateMapping();

        self::assertSame([], $errors, print_r($errors, true));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideIdentityGenerationPreferences(): iterable
    {
        yield 'sequence (Sylius default)' => [ClassMetadata::GENERATOR_TYPE_SEQUENCE];
        yield 'identity' => [ClassMetadata::GENERATOR_TYPE_IDENTITY];
    }

    #[DataProvider('provideIdentityGenerationPreferences')]
    public function testMigratedSchemaMatchesMapping(int $postgreSqlIdentityPreference): void
    {
        self::bootKernel();

        /** @var EntityManagerInterface $containerEntityManager */
        $containerEntityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        $configuration = clone $containerEntityManager->getConfiguration();
        $configuration->setIdentityGenerationPreferences([
            PostgreSQLPlatform::class => $postgreSqlIdentityPreference,
        ]);
        $configuration->setMetadataCache(new ArrayAdapter());
        $entityManager = new EntityManager($containerEntityManager->getConnection(), $configuration, $containerEntityManager->getEventManager());

        $connection = $entityManager->getConnection();
        $schemaManager = $connection->createSchemaManager();
        $comparator = $schemaManager->createComparator();
        $allMetadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $mappedSchema = (new SchemaTool($entityManager))->getSchemaFromMetadata($allMetadata);

        foreach (self::BUNDLE_TABLES as $tableName) {
            $tableDiff = $comparator->compareTables($schemaManager->introspectTable($tableName), $mappedSchema->getTable($tableName));
            $pendingSql = $connection->getDatabasePlatform()->getAlterTableSQL($tableDiff);

            self::assertSame([], $pendingSql, $tableName);
        }
    }

    public function testAxisValueAndVariantAssignmentPersistThroughOrm(): void
    {
        self::bootKernel();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        /** @var ProductFactoryInterface<ProductInterface> $productFactory */
        $productFactory = self::getContainer()->get('sylius.factory.product');
        $token = uniqid();

        $product = $productFactory->createWithVariant();
        $product->setCode('tee_' . $token);
        $product->setName('Tee');
        $product->setSlug('tee-' . $token);
        /** @var ProductVariant $variant */
        $variant = $product->getVariants()->first();
        $variant->setCode('tee_' . $token);

        $classification = new Classification();
        $classification->setCode('color_' . $token);
        $classification->setCurrentLocale('en_US');
        $classification->setFallbackLocale('en_US');
        $classification->setName('Color');

        $value = new ClassificationValue();
        $value->setClassification($classification);
        $value->setCode('color_red_' . $token);
        $value->setCurrentLocale('en_US');
        $value->setFallbackLocale('en_US');
        $value->setName('Red');

        $assignment = new ProductVariantClassificationValue();
        $assignment->setProductVariant($variant);
        $assignment->setClassificationValue($value);
        $variant->addClassificationValueAssignment($assignment);

        $entityManager->persist($product);
        $entityManager->persist($classification);
        $entityManager->persist($value);
        $entityManager->persist($assignment);
        $entityManager->flush();
        $assignmentId = $assignment->getId();
        $entityManager->clear();

        $storedAssignment = $entityManager->find(ProductVariantClassificationValue::class, $assignmentId);

        self::assertNotNull($storedAssignment);
        self::assertSame('tee_' . $token, $storedAssignment->getProductVariant()?->getCode());
        self::assertSame('color_red_' . $token, $storedAssignment->getClassificationValue()?->getCode());
        self::assertSame('Red', $storedAssignment->getClassificationValue()->getTranslation('en_US')->getName());
        self::assertSame('Color', $storedAssignment->getClassification()?->getTranslation('en_US')->getName());

        $entityManager->remove($storedAssignment);
        $entityManager->remove($storedAssignment->getClassificationValue());
        $entityManager->remove($storedAssignment->getClassification());
        $entityManager->remove($storedAssignment->getProductVariant()->getProduct());
        $entityManager->flush();
    }

    public function testRuntimeInverseMappingIsInstalledOnAwareVariant(): void
    {
        self::bootKernel();

        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');

        /** @var ClassMetadata<object> $variantMetadata */
        $variantMetadata = $entityManager->getClassMetadata(ProductVariant::class);

        self::assertTrue($variantMetadata->hasAssociation('classificationValues'));

        $association = $variantMetadata->getAssociationMapping('classificationValues');
        self::assertTrue($association->isOneToMany());
        self::assertSame('productVariant', $association->mappedBy);

        $assignmentMetadata = $entityManager->getClassMetadata($association->targetEntity);
        $owningMapping = $assignmentMetadata->getAssociationMapping('productVariant');
        self::assertSame('classificationValues', $owningMapping->inversedBy);
    }
}
