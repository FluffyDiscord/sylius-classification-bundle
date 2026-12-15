<?php

declare(strict_types=1);

namespace FluffyDiscord\SyliusClassificationBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use FluffyDiscord\SyliusClassificationBundle\Entity\Classification;
use FluffyDiscord\SyliusClassificationBundle\Entity\ClassificationInterface;
use FluffyDiscord\SyliusClassificationBundle\Entity\ClassificationValue;
use FluffyDiscord\SyliusClassificationBundle\Entity\ClassificationValueInterface;
use FluffyDiscord\SyliusClassificationBundle\Entity\ProductVariantClassificationValue;
use FluffyDiscord\SyliusClassificationBundle\Tests\Application\Entity\ProductVariant;
use PHPUnit\Framework\Attributes\DataProvider;
use Sylius\Component\Core\Model\AdminUserInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Locale\Model\LocaleInterface;
use Sylius\Component\Product\Factory\ProductFactoryInterface;
use Sylius\Resource\Factory\FactoryInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class AdminTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private const string LOCALE = 'en_US';

    private const string GRID_FILTER_CLASSIFICATION_CODE = 'test_color';

    private KernelBrowser $client;

    private AdminUserInterface $adminUser;

    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->token = bin2hex(random_bytes(4));
        $this->createLocaleUnlessExists();
        $this->adminUser = $this->createAdminUser();
        $this->client->loginUser($this->adminUser, 'admin');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminPageProvider(): iterable
    {
        yield 'classification index' => ['/admin/classifications/'];
        yield 'classification index searched' => ['/admin/classifications/?criteria[search][type]=contains&criteria[search][value]={classificationCode}'];
        yield 'classification index sorted' => ['/admin/classifications/?sorting[code]=desc'];
        yield 'classification create' => ['/admin/classifications/new'];
        yield 'classification update' => ['/admin/classifications/{classificationId}/edit'];
        yield 'value index' => ['/admin/classification-values/'];
        yield 'value index of one classification' => ['/admin/classification-values/?criteria[classification]={classificationId}'];
        yield 'value index sorted' => ['/admin/classification-values/?sorting[position]=desc'];
        yield 'value create' => ['/admin/classification-values/new'];
        yield 'value update' => ['/admin/classification-values/{valueId}/edit'];
        yield 'product index' => ['/admin/products/'];
        yield 'product index filtered' => ['/admin/products/?criteria[classification][]=test_color_red'];
        yield 'product variant index' => ['/admin/products/{productId}/variants/'];
        yield 'product variant index filtered' => ['/admin/products/{productId}/variants/?criteria[classification][]=test_color_red'];
        yield 'product variant create' => ['/admin/products/{productId}/variants/new'];
        yield 'product variant update' => ['/admin/products/{productId}/variants/{variantId}/edit'];
    }

    #[DataProvider('adminPageProvider')]
    public function testAdminPageRenders(string $pathTemplate): void
    {
        $classification = $this->createClassification(true);
        $value = $this->createValue($classification, 'Red');
        $variant = $this->createVariant();
        $this->assign($variant, $value);

        $path = strtr($pathTemplate, [
            '{classificationCode}' => (string) $classification->getCode(),
            '{classificationId}' => (string) $classification->getId(),
            '{valueId}' => (string) $value->getId(),
            '{productId}' => (string) $variant->getProduct()?->getId(),
            '{variantId}' => (string) $variant->getId(),
        ]);

        $crawler = $this->client->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('sylius_classification.', $crawler->filter('body')->text(), 'untranslated message key');
    }

    public function testValueIndexOfOneClassificationListsOnlyItsValues(): void
    {
        $classification = $this->createClassification(true);
        $otherClassification = $this->createClassification(true);
        $value = $this->createValue($classification, 'Red');
        $otherValue = $this->createValue($otherClassification, 'Blue');

        $this->client->request('GET', sprintf('/admin/classification-values/?criteria[classification]=%d&limit=50', $classification->getId()));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', (string) $value->getCode());
        self::assertSelectorTextNotContains('body', (string) $otherValue->getCode());
    }

    public function testProductGridsFilterByClassificationValue(): void
    {
        $classification = $this->createClassification(true, self::GRID_FILTER_CLASSIFICATION_CODE);
        $red = $this->createValue($classification, 'Red');
        $assignedVariant = $this->createVariant();
        $otherVariant = $this->createVariant();
        $this->assign($assignedVariant, $red);

        $crawler = $this->client->request('GET', sprintf('/admin/products/?criteria[classification][]=%s&limit=100', $red->getCode()));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf('select[name="criteria[classification][]"] option[value="%s"][selected]', $red->getCode())));
        self::assertSelectorTextContains('body', (string) $assignedVariant->getProduct()?->getCode());
        self::assertSelectorTextNotContains('body', (string) $otherVariant->getProduct()?->getCode());

        $this->client->request('GET', sprintf('/admin/products/%d/variants/?criteria[classification][]=%s', $assignedVariant->getProduct()?->getId(), $red->getCode()));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', (string) $assignedVariant->getCode());
    }

    public function testVariantTabComponentsUseTheAdminLiveRoute(): void
    {
        $classification = $this->createClassification(true);
        $variant = $this->createVariant();
        $this->assign($variant, $this->createValue($classification, 'Red'));

        $crawler = $this->client->request('GET', sprintf('/admin/products/%d/variants/%d/edit', $variant->getProduct()?->getId(), $variant->getId()));

        self::assertResponseIsSuccessful();
        foreach (['sylius_classification:admin:variant_classifications', 'sylius_classification:admin:variant_classification_row'] as $componentName) {
            $component = $crawler->filter(sprintf('[data-live-name-value="%s"]', $componentName));

            self::assertCount(1, $component, $componentName);
            self::assertStringStartsWith('/admin/' . self::LOCALE . '/_components/', (string) $component->attr('data-live-url-value'), $componentName);
        }
    }

    public function testVariantTabOpensAxisSearchesAssignsAndRemovesValues(): void
    {
        $classification = $this->createClassification(true);
        $red = $this->createValue($classification, 'Red');
        $green = $this->createValue($classification, 'Green');
        $blue = $this->createValue($classification, 'Blue');
        $variant = $this->createVariant();

        $tab = $this->createAdminLiveComponent('sylius_classification:admin:variant_classifications', [
            'variant' => $variant,
        ]);
        $tab->set('selectedTypeToAdd', (string) $classification->getCode())->call('addSelectedType');

        $tabCrawler = $tab->render()->crawler();

        self::assertCount(1, $tabCrawler->filter(sprintf('[data-test-classification-row="%s"]', $classification->getCode())));
        self::assertCount(0, $tabCrawler->filter('[data-live-ignore]'), 'live morphing can neither update nor remove an ignored add-type picker');

        $row = $this->createAdminLiveComponent('sylius_classification:admin:variant_classification_row', [
            'variantId' => $variant->getId(),
            'classificationCode' => $classification->getCode(),
        ]);
        $row->set('search', 'RED');

        self::assertCount(1, $row->render()->crawler()->filter(sprintf('[data-test-classification-candidate="%d"]', $red->getId())));

        $row->call('addValue', [
            'valueId' => (string) $red->getId(),
        ]);
        $row->call('addValue', [
            'valueId' => (string) $green->getId(),
        ]);

        self::assertSame([
            $red->getCode() => 0,
            $green->getCode() => 1,
        ], $this->findAssignedValuePositions($variant));
        self::assertCount(1, $row->render()->crawler()->filter(sprintf('[data-test-classification-remove-value="%s"]', $green->getCode())));

        $row->call('removeValue', [
            'valueCode' => (string) $red->getCode(),
        ]);
        $row->call('addValue', [
            'valueId' => (string) $blue->getId(),
        ]);

        self::assertSame([
            $green->getCode() => 1,
            $blue->getCode() => 2,
        ], $this->findAssignedValuePositions($variant));
    }

    public function testVariantTabReplacesTheValueOfSingleSelectAxis(): void
    {
        $classification = $this->createClassification(false);
        $red = $this->createValue($classification, 'Red');
        $green = $this->createValue($classification, 'Green');
        $variant = $this->createVariant();

        $row = $this->createAdminLiveComponent('sylius_classification:admin:variant_classification_row', [
            'variantId' => $variant->getId(),
            'classificationCode' => $classification->getCode(),
        ]);
        $row->call('addValue', [
            'valueId' => (string) $red->getId(),
        ]);
        $row->call('addValue', [
            'valueId' => (string) $green->getId(),
        ]);

        self::assertSame([
            $green->getCode() => 0,
        ], $this->findAssignedValuePositions($variant));
    }

    public function testAnonymousUsersCannotReachAdminApiOrVariantTabActions(): void
    {
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/api/v2/admin/classifications', server: [
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);

        self::assertContains($this->client->getResponse()->getStatusCode(), [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN]);

        $this->client->request('POST', '/admin/' . self::LOCALE . '/_components/sylius_classification:admin:variant_classification_row/removeValue');

        self::assertResponseRedirects('http://localhost/admin/login');
    }

    public function testClassificationCreateFormSavesAndShowsValidationErrors(): void
    {
        $code = 'material_' . $this->token;

        $crawler = $this->client->request('GET', '/admin/classifications/new');
        $form = $crawler->filter('form[name="sylius_classification_classification"]')->form();
        $form['sylius_classification_classification[translations][' . self::LOCALE . '][name]'] = 'Material';
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSelectorTextContains('body', 'Please enter a classification code.');

        $form['sylius_classification_classification[code]'] = $code;
        $form['sylius_classification_classification[multiple]']->tick();
        $this->client->submit($form);

        self::assertResponseRedirects();
        $classification = $this->getEntityManager()->getRepository(Classification::class)->findOneBy([
            'code' => $code,
        ]);
        self::assertInstanceOf(ClassificationInterface::class, $classification);
        self::assertTrue($classification->isMultiple());
        self::assertSame('Material', $classification->getTranslation(self::LOCALE)->getName());
    }

    public function testValueCreateFormDerivesCodeFromName(): void
    {
        $classification = $this->createClassification(false);

        $crawler = $this->client->request('GET', '/admin/classification-values/new');
        $form = $crawler->filter('form[name="sylius_classification_classification_value"]')->form();
        $form['sylius_classification_classification_value[classification]'] = (string) $classification->getId();
        $form['sylius_classification_classification_value[translations][' . self::LOCALE . '][name]'] = 'Limited Edition';
        $this->client->submit($form);

        self::assertResponseRedirects();
        $value = $this->getEntityManager()->getRepository(ClassificationValue::class)->findOneBy([
            'code' => $classification->getCode() . '_limited-edition',
        ]);
        self::assertInstanceOf(ClassificationValueInterface::class, $value);
    }

    public function testDeletingAssignedValueShowsErrorInsteadOfFailing(): void
    {
        $classification = $this->createClassification(false);
        $value = $this->createValue($classification, 'Red');
        $this->assign($this->createVariant(), $value);

        $crawler = $this->client->request('GET', sprintf('/admin/classification-values/?criteria[classification]=%d', $classification->getId()));
        $deleteForm = $crawler->filter(sprintf('form[action$="/admin/classification-values/%d"]', $value->getId()))->form();
        $this->client->submit($deleteForm);

        self::assertResponseRedirects();
        self::assertInstanceOf(ClassificationValueInterface::class, $this->getEntityManager()->find(ClassificationValue::class, $value->getId()));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function createAdminLiveComponent(string $name, array $data): TestLiveComponent
    {
        return $this->createLiveComponent($name, $data, $this->client)
            ->actingAs($this->adminUser, 'admin')
            ->setRouteLocale(self::LOCALE)
        ;
    }

    /**
     * @return array<string, int>
     */
    private function findAssignedValuePositions(ProductVariant $variant): array
    {
        $entityManager = $this->getEntityManager();
        $entityManager->clear();

        $assignments = $entityManager->getRepository(ProductVariantClassificationValue::class)->findBy([
            'productVariant' => $variant->getId(),
        ], [
            'position' => 'ASC',
        ]);

        $positions = [];
        foreach ($assignments as $assignment) {
            $positions[(string) $assignment->getClassificationValue()?->getCode()] = $assignment->getPosition();
        }

        return $positions;
    }

    private function createLocaleUnlessExists(): void
    {
        $entityManager = $this->getEntityManager();
        /** @var class-string<LocaleInterface> $localeClass */
        $localeClass = self::getContainer()->getParameter('sylius.model.locale.class');
        if ($entityManager->getRepository($localeClass)->findOneBy([
            'code' => self::LOCALE,
        ]) !== null) {
            return;
        }

        /** @var FactoryInterface<LocaleInterface> $localeFactory */
        $localeFactory = self::getContainer()->get('sylius.factory.locale');
        $locale = $localeFactory->createNew();
        $locale->setCode(self::LOCALE);
        $entityManager->persist($locale);
        $entityManager->flush();
    }

    private function createAdminUser(): AdminUserInterface
    {
        /** @var FactoryInterface<AdminUserInterface> $adminUserFactory */
        $adminUserFactory = self::getContainer()->get('sylius.factory.admin_user');
        $adminUser = $adminUserFactory->createNew();
        $adminUser->setEmail(sprintf('admin-%s@example.com', $this->token));
        $adminUser->setUsername('admin-' . $this->token);
        $adminUser->setPlainPassword('admin');
        $adminUser->setLocaleCode(self::LOCALE);
        $adminUser->setEnabled(true);

        $entityManager = $this->getEntityManager();
        $entityManager->persist($adminUser);
        $entityManager->flush();

        return $adminUser;
    }

    private function createClassification(bool $multiple, ?string $code = null): Classification
    {
        $classification = new Classification();
        $classification->setCode($code ?? sprintf('axis_%s_%s', $this->token, bin2hex(random_bytes(2))));
        $classification->setMultiple($multiple);
        $classification->setCurrentLocale(self::LOCALE);
        $classification->setFallbackLocale(self::LOCALE);
        $classification->setName('Axis ' . $this->token);

        $entityManager = $this->getEntityManager();
        $entityManager->persist($classification);
        $entityManager->flush();

        return $classification;
    }

    private function createValue(Classification $classification, string $name): ClassificationValue
    {
        $value = new ClassificationValue();
        $value->setClassification($classification);
        $value->setCode(sprintf('%s_%s_%s', $classification->getCode(), strtolower($name), $this->token));
        $value->setPosition($classification->getValues()->count());
        $value->setCurrentLocale(self::LOCALE);
        $value->setFallbackLocale(self::LOCALE);
        $value->setName($name . ' ' . $this->token);
        $classification->getValues()->add($value);

        $entityManager = $this->getEntityManager();
        $entityManager->persist($value);
        $entityManager->flush();

        return $value;
    }

    private function createVariant(): ProductVariant
    {
        /** @var ProductFactoryInterface<ProductInterface> $productFactory */
        $productFactory = self::getContainer()->get('sylius.factory.product');
        $code = sprintf('tee_%s_%s', $this->token, bin2hex(random_bytes(2)));
        $product = $productFactory->createWithVariant();
        $product->setCode($code);
        $product->setName('Tee ' . $code);
        $product->setSlug(str_replace('_', '-', $code));
        /** @var ProductVariant $variant */
        $variant = $product->getVariants()->first();
        $variant->setCode($code);
        $variant->setName('Tee ' . $code);

        $entityManager = $this->getEntityManager();
        $entityManager->persist($product);
        $entityManager->flush();

        return $variant;
    }

    private function assign(ProductVariant $variant, ClassificationValue $value): void
    {
        $assignment = new ProductVariantClassificationValue();
        $assignment->setClassificationValue($value);
        $variant->addClassificationValueAssignment($assignment);

        $entityManager = $this->getEntityManager();
        $entityManager->persist($assignment);
        $entityManager->flush();
    }

    private function getEntityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');

        return $entityManager;
    }
}
