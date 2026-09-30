<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Api\Data\ProductAttributeInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Eav\Api\AttributeManagementInterface;
use Magento\Eav\Api\AttributeSetRepositoryInterface;
use Magento\Eav\Api\Data\AttributeOptionInterfaceFactory;
use Magento\Eav\Api\Data\AttributeOptionLabelInterfaceFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Model\Entity\Attribute\SetFactory as AttributeSetFactory;
use Magento\Eav\Model\Entity\Attribute\Source\Table as TableSource;
use Magento\Framework\Exception\NoSuchEntityException;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds the EAV layer for a profile: select attributes (with options) and custom attribute sets
 * based on Default. Idempotent — an attribute/set that already exists is reused (and, if we did not
 * create it, not tracked, so teardown never removes pre-existing Magento attributes such as `color`).
 */
class SchemaGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly ProductAttributeRepositoryInterface $attributeRepository,
        private readonly ProductAttributeInterfaceFactory $attributeFactory,
        private readonly AttributeOptionInterfaceFactory $optionFactory,
        private readonly AttributeOptionLabelInterfaceFactory $optionLabelFactory,
        private readonly AttributeSetFactory $attributeSetFactory,
        private readonly AttributeSetRepositoryInterface $attributeSetRepository,
        private readonly AttributeManagementInterface $attributeManagement,
        private readonly EavConfig $eavConfig,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'schema';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = $context->profile->getAttributes();
        if ($config === []) {
            $output->writeln('  <comment>No attribute config; skipping schema.</comment>');
            return;
        }

        $created = 0;
        foreach (($config['definitions'] ?? []) as $definition) {
            if ($this->ensureAttribute($context, $definition)) {
                $created++;
            }
        }
        $output->writeln(sprintf('  <info>%d new attributes created.</info>', $created));

        foreach ($context->profile->getAttributeSets() as $setConfig) {
            $this->ensureAttributeSet($context, $setConfig, $output);
        }
    }

    /**
     * @param array<string, mixed> $definition
     * @return bool true if a new attribute was created
     */
    private function ensureAttribute(RunContext $context, array $definition): bool
    {
        $code = (string) ($definition['code'] ?? '');
        if ($code === '') {
            return false;
        }

        try {
            $this->attributeRepository->get($code);
            return false; // already exists (ours or Magento's) — reuse, do not track
        } catch (NoSuchEntityException) {
            // fall through and create
        }

        $input = (string) ($definition['input'] ?? 'select');
        $entityTypeId = (int) $this->eavConfig->getEntityType(Product::ENTITY)->getId();

        $attribute = $this->attributeFactory->create();
        $attribute->setAttributeCode($code)
            ->setEntityTypeId($entityTypeId)
            ->setIsUserDefined(true)
            ->setFrontendInput($input)
            ->setBackendType($input === 'select' ? 'int' : 'varchar')
            ->setDefaultFrontendLabel((string) ($definition['label'] ?? $code))
            ->setIsRequired(false)
            ->setScope(ScopedAttributeInterface::SCOPE_GLOBAL) // global → usable as configurable axis
            ->setIsVisible(true)
            ->setIsSearchable(false)
            ->setIsFilterable(true)
            ->setIsComparable(false)
            ->setIsVisibleOnFront(true)
            ->setUsedInProductListing(true);

        if ($input === 'select') {
            $attribute->setSourceModel(TableSource::class);
            $attribute->setOptions($this->buildOptions((array) ($definition['options'] ?? [])));
        }

        $this->attributeRepository->save($attribute);

        $this->tracker->record(
            $context->runId,
            $context->profile->getCode(),
            EntityTracker::TYPE_ATTRIBUTE,
            $code,
            $code
        );

        return true;
    }

    /**
     * @param string[] $labels
     * @return \Magento\Eav\Api\Data\AttributeOptionInterface[]
     */
    private function buildOptions(array $labels): array
    {
        $options = [];
        foreach (array_values($labels) as $index => $label) {
            $storeLabel = $this->optionLabelFactory->create();
            $storeLabel->setStoreId(0);
            $storeLabel->setLabel((string) $label);

            $option = $this->optionFactory->create();
            $option->setLabel((string) $label);
            $option->setStoreLabels([$storeLabel]);
            $option->setSortOrder($index);
            $option->setIsDefault(false);

            $options[] = $option;
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $setConfig
     */
    private function ensureAttributeSet(RunContext $context, array $setConfig, OutputInterface $output): void
    {
        $name = (string) ($setConfig['name'] ?? '');
        if ($name === '') {
            return;
        }

        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_ATTRIBUTE_SET, $name) !== null) {
            $output->writeln(sprintf('  <comment>Attribute set "%s" already present.</comment>', $name));
            return;
        }

        $entityType = $this->eavConfig->getEntityType(Product::ENTITY);
        $skeletonId = (int) $entityType->getDefaultAttributeSetId();

        $set = $this->attributeSetFactory->create();
        $set->setEntityTypeId((int) $entityType->getId());
        $set->setAttributeSetName($name);
        $set->validate();
        $set = $this->attributeSetRepository->save($set);
        $set->initFromSkeleton($skeletonId);
        $set = $this->attributeSetRepository->save($set);

        $setId = (int) $set->getId();
        $groupId = (int) $set->getDefaultGroupId($setId);

        $sortOrder = 10;
        foreach (($setConfig['attributes'] ?? []) as $code) {
            $this->attributeManagement->assign(Product::ENTITY, $setId, $groupId, (string) $code, $sortOrder);
            $sortOrder += 10;
        }

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_ATTRIBUTE_SET,
            (string) $setId,
            $name
        );

        $output->writeln(sprintf('  <info>Attribute set "%s" created (id %d).</info>', $name, $setId));
    }
}
