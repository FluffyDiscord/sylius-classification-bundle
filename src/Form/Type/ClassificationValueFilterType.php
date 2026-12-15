<?php

declare(strict_types=1);

namespace FluffyDiscord\SyliusClassificationBundle\Form\Type;

use Doctrine\Common\Collections\Order;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use FluffyDiscord\SyliusClassificationBundle\Entity\ClassificationValueInterface;
use FluffyDiscord\SyliusClassificationBundle\Product\ClassificationLabelResolverInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<list<ClassificationValueInterface>>
 */
class ClassificationValueFilterType extends AbstractType
{
    public function __construct(
        private readonly ClassificationLabelResolverInterface $labelResolver,
        private readonly string $classificationValueClass,
    ) {}

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'class' => $this->classificationValueClass,
                'classification_code' => null,
                'multiple' => true,
                'required' => false,
                'autocomplete' => true,
                'choice_value' => 'code',
                'choice_label' => $this->getValueLabel(...),
                'choice_translation_domain' => false,
                'group_by' => fn(Options $options): ?callable => $this->getClassificationCode($options) === null ? $this->getClassificationLabel(...) : null,
                'query_builder' => fn(Options $options): callable => $this->createQueryBuilderFactory($this->getClassificationCode($options)),
            ])
            ->setAllowedTypes('classification_code', ['null', 'string'])
        ;
    }

    public function getParent(): string
    {
        return EntityType::class;
    }

    public function getBlockPrefix(): string
    {
        return 'sylius_classification_classification_value_filter';
    }

    /**
     * @param Options<array<string, mixed>> $options
     */
    private function getClassificationCode(Options $options): ?string
    {
        $classificationCode = $options['classification_code'];

        return is_string($classificationCode) ? $classificationCode : null;
    }

    private function getValueLabel(ClassificationValueInterface $value): string
    {
        return $this->labelResolver->getLabel($value);
    }

    private function getClassificationLabel(ClassificationValueInterface $value): ?string
    {
        $classification = $value->getClassification();

        return $classification === null ? null : $this->labelResolver->getLabel($classification);
    }

    private function createQueryBuilderFactory(?string $classificationCode): callable
    {
        return static function (EntityRepository $repository) use ($classificationCode): QueryBuilder {
            $queryBuilder = $repository->createQueryBuilder('value')
                ->addSelect('valueTranslation', 'classification', 'classificationTranslation')
                ->innerJoin('value.classification', 'classification')
                ->leftJoin('value.translations', 'valueTranslation')
                ->leftJoin('classification.translations', 'classificationTranslation')
                ->orderBy('classification.position', Order::Ascending->value)
                ->addOrderBy('classification.code', Order::Ascending->value)
                ->addOrderBy('value.position', Order::Ascending->value)
                ->addOrderBy('value.code', Order::Ascending->value)
            ;

            if ($classificationCode !== null) {
                $queryBuilder
                    ->andWhere('classification.code = :classificationCode')
                    ->setParameter('classificationCode', $classificationCode)
                ;
            }

            return $queryBuilder;
        };
    }
}
