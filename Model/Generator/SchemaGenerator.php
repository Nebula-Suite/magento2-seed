<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Api\Data\ProductAttributeInterfaceFactory;
use Magento\Catalog\Api\ProductAttributeOptionManagementInterface;
use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Api\AttributeGroupRepositoryInterface;
use Magento\Eav\Api\AttributeManagementInterface;
use Magento\Eav\Api\AttributeSetRepositoryInterface;
use Magento\Eav\Api\Data\AttributeGroupInterface;
use Magento\Eav\Api\Data\AttributeGroupInterfaceFactory;
use Magento\Eav\Api\Data\AttributeOptionInterfaceFactory;
use Magento\Eav\Api\Data\AttributeOptionLabelInterfaceFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Model\Entity\Attribute\Set;
use Magento\Eav\Model\Entity\Attribute\SetFactory as AttributeSetFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Schema\SetLayout;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds the EAV layer for a profile: select attributes (with options) and custom attribute sets
 * based on Default. Idempotent — an attribute/set that already exists is reused (and, if we did not
 * create it, not tracked, so teardown never removes pre-existing Magento attributes such as `color`).
 * An existing select marked `extend` gains the profile's missing options; only those options are tracked.
 */
class SchemaGenerator implements GeneratorInterface
{
    private const HEX_COLOR = '/^#[0-9a-f]{3,8}$/i';

    /** Inputs the catalog attribute repository refuses to save as filterable. */
    private const UNFILTERABLE_INPUTS = ['date', 'datetime', 'text', 'textarea', 'texteditor'];

    /**
     * Profile input => [Magento frontend_input, frontend_class]. Backend type and source model are left to
     * the catalog attribute repository, which derives them from the input and rejects any other value.
     */
    private const INPUTS = [
        'select' => ['select', null],
        'boolean' => ['boolean', null],
        'multiselect' => ['multiselect', null],
        'textarea' => ['textarea', null],
        'date' => ['date', null],
        'price' => ['price', null],
        'text' => ['text', null],
        'number' => ['text', 'validate-number'],
    ];

    public function __construct(
        private readonly ProductAttributeRepositoryInterface $attributeRepository,
        private readonly ProductAttributeInterfaceFactory $attributeFactory,
        private readonly AttributeOptionInterfaceFactory $optionFactory,
        private readonly AttributeOptionLabelInterfaceFactory $optionLabelFactory,
        private readonly AttributeSetFactory $attributeSetFactory,
        private readonly AttributeSetRepositoryInterface $attributeSetRepository,
        private readonly AttributeManagementInterface $attributeManagement,
        private readonly EavConfig $eavConfig,
        private readonly EntityTracker $tracker,
        private readonly ProductAttributeOptionManagementInterface $optionManagement,
        private readonly AttributeGroupInterfaceFactory $groupFactory,
        private readonly AttributeGroupRepositoryInterface $groupRepository,
        private readonly SetLayout $setLayout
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
            if ($this->ensureAttribute($context, $definition, $output)) {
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
    private function ensureAttribute(RunContext $context, array $definition, OutputInterface $output): bool
    {
        $code = (string) ($definition['code'] ?? '');
        if ($code === '') {
            return false;
        }

        try {
            $existing = $this->attributeRepository->get($code);
            // Opt-in, so reusing an attribute stays untouched unless the profile asks for a layered nav slot
            $changed = $this->applyFlagsAdditively($existing, $definition);
            if (!empty($definition['reposition']) && isset($definition['position'])) {
                $existing->setPosition((int) $definition['position']);
                $changed = true;
            }
            if ($changed) {
                $this->attributeRepository->save($existing);
            }
            if (!empty($definition['extend'])) {
                $this->extendOptions($context, $existing, $definition, $output);
            }
            return false; // already exists (ours or Magento's) — reuse, do not track
        } catch (NoSuchEntityException) {
            // fall through and create
        }

        $input = (string) ($definition['input'] ?? 'select');
        if (!isset(self::INPUTS[$input])) {
            throw new \InvalidArgumentException(sprintf(
                'Attribute "%s" has unsupported input "%s"; use one of: %s.',
                $code,
                $input,
                implode(', ', array_keys(self::INPUTS))
            ));
        }
        [$frontendInput, $frontendClass] = self::INPUTS[$input];
        $filterable = !in_array($frontendInput, self::UNFILTERABLE_INPUTS, true)
            && (int) ($definition['filterable'] ?? 1) > 0;
        $entityTypeId = (int) $this->eavConfig->getEntityType(Product::ENTITY)->getId();

        $attribute = $this->attributeFactory->create();
        $attribute->setAttributeCode($code)
            ->setEntityTypeId($entityTypeId)
            ->setIsUserDefined(true)
            ->setFrontendInput($frontendInput)
            ->setFrontendClass($frontendClass)
            ->setDefaultFrontendLabel((string) ($definition['label'] ?? $code))
            ->setIsRequired(false)
            ->setScope(ScopedAttributeInterface::SCOPE_GLOBAL) // global → usable as configurable axis
            ->setIsVisible(true)
            ->setIsSearchable(false)
            ->setIsFilterable($filterable)
            ->setIsFilterableInSearch($filterable && (bool) ($definition['filterable_in_search'] ?? true))
            ->setIsComparable(false)
            ->setIsVisibleOnFront(true)
            ->setUsedInProductListing(true)
            ->setUsedForSortBy((bool) ($definition['used_for_sort_by'] ?? false))
            ->setPosition((int) ($definition['position'] ?? 0));

        if ($input === 'select' || $input === 'multiselect') {
            $rawOptions = (array) ($definition['options'] ?? []);
            $attribute->setOptions($this->buildOptions($rawOptions));
        }
        if ($input === 'select') {
            $this->applySwatches($attribute, $code, $rawOptions, (string) ($definition['swatch_input_type'] ?? ''));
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
     * Turns on the storefront flags the profile explicitly asks for. A flag is never turned off, since
     * another profile may rely on it.
     *
     * @param Attribute $existing
     * @param array<string, mixed> $definition
     * @return bool true if a flag was changed
     */
    private function applyFlagsAdditively(Attribute $existing, array $definition): bool
    {
        $changed = false;
        if (!empty($definition['used_for_sort_by']) && !$existing->getUsedForSortBy()) {
            $existing->setUsedForSortBy(true);
            $changed = true;
        }

        $filterable = !in_array((string) $existing->getFrontendInput(), self::UNFILTERABLE_INPUTS, true)
            && (int) ($definition['filterable'] ?? 0) > 0;
        if ($filterable && !$existing->getIsFilterable()) {
            $existing->setIsFilterable((int) $definition['filterable']);
            $changed = true;
        }
        if ($filterable && !empty($definition['filterable_in_search']) && !$existing->getIsFilterableInSearch()) {
            $existing->setIsFilterableInSearch(true);
            $changed = true;
        }

        return $changed;
    }

    /**
     * Adds the declared options an existing select or multiselect lacks, matched on admin label, and tracks each one so
     * teardown removes exactly those. Matched options are left as they are, swatch included. A plain dropdown
     * whose profile declares visual swatches is converted first, and the conversion is tracked so teardown
     * reverts it.
     *
     * @param Attribute $existing
     * @param array<string, mixed> $definition
     * @return void
     */
    private function extendOptions(
        RunContext $context,
        Attribute $existing,
        array $definition,
        OutputInterface $output
    ): void
    {
        $code = (string) $definition['code'];
        $frontendInput = (string) $existing->getFrontendInput();
        if (!in_array($frontendInput, ['select', 'multiselect'], true)) {
            $output->writeln(sprintf(
                '  <comment>Attribute "%s" is a %s and has no options to extend; left as it is.</comment>',
                $code,
                $frontendInput
            ));
            return;
        }

        $rawOptions = array_values((array) ($definition['options'] ?? []));
        if (($definition['swatch_input_type'] ?? '') === 'visual') {
            $this->assertHexSwatches($code, $rawOptions);
        }

        // Swatches only exist on a select, so a multiselect keeps its plain options
        if (($definition['swatch_input_type'] ?? '') === 'visual' && $frontendInput === 'select') {
            $this->ensureVisualSwatch($context, $existing, $code, $output);
        }

        $known = [];
        $items = $this->optionManagement->getItems($code);
        foreach ($items as $item) {
            $known[mb_strtolower(trim((string) $item->getLabel()))] = true;
        }

        $sortOrder = count($items);
        foreach ($rawOptions as $rawOption) {
            $label = trim($this->optionLabel($rawOption));
            if ($label === '' || isset($known[mb_strtolower($label)])) {
                continue;
            }
            $option = $this->buildOptions([$label])[0];
            $option->setSortOrder($sortOrder++);
            $swatch = is_array($rawOption) ? trim((string) ($rawOption['swatch'] ?? '')) : '';
            if ($swatch !== '') {
                // The Swatches plugin on add() reads the swatch from the option value
                $option->setValue($swatch);
            }

            $optionId = $this->optionManagement->add($code, $option);
            $known[mb_strtolower($label)] = true;
            $this->tracker->record(
                $context->runId,
                $context->profile->getCode(),
                EntityTracker::TYPE_ATTRIBUTE_OPTION,
                $optionId,
                $code . '/' . $label
            );
        }
    }

    /**
     * Makes a plain dropdown a visual swatch attribute so the options added next keep their hex values.
     * A text swatch is not ours to turn into a visual one.
     *
     * @param Attribute $existing
     * @return void
     */
    private function ensureVisualSwatch(
        RunContext $context,
        Attribute $existing,
        string $code,
        OutputInterface $output
    ): void {
        $additional = json_decode((string) $existing->getData('additional_data'), true);
        $additional = is_array($additional) ? $additional : [];
        $current = (string) ($additional['swatch_input_type'] ?? '');
        if ($current === 'visual') {
            return;
        }
        if ($current !== '') {
            throw new \InvalidArgumentException(sprintf(
                'Attribute "%s" is a %s swatch and cannot be extended with visual swatches.',
                $code,
                $current
            ));
        }

        $additional['swatch_input_type'] = 'visual';
        $existing->setData('additional_data', json_encode($additional));
        $this->attributeRepository->save($existing);
        $this->tracker->record(
            $context->runId,
            $context->profile->getCode(),
            EntityTracker::TYPE_ATTRIBUTE_SWATCH,
            $code,
            $code
        );
        $output->writeln(sprintf('  <comment>Attribute "%s" converted from a dropdown to visual swatches.</comment>', $code));
    }

    /**
     * @param string $code
     * @param array<int, string|array{label: string, swatch?: string}> $options
     * @return void
     */
    private function assertHexSwatches(string $code, array $options): void
    {
        foreach ($options as $rawOption) {
            $swatch = is_array($rawOption) ? trim((string) ($rawOption['swatch'] ?? '')) : '';
            if ($swatch !== '' && preg_match(self::HEX_COLOR, $swatch) !== 1) {
                throw new \InvalidArgumentException(sprintf(
                    'Attribute "%s" declares visual swatches but "%s" is not a hex colour.',
                    $code,
                    $swatch
                ));
            }
        }
    }

    /**
     * @param array<int, string|array{label: string, swatch?: string}> $options
     * @return \Magento\Eav\Api\Data\AttributeOptionInterface[]
     */
    private function buildOptions(array $options): array
    {
        $built = [];
        foreach (array_values($options) as $index => $rawOption) {
            $label = $this->optionLabel($rawOption);
            $storeLabel = $this->optionLabelFactory->create();
            $storeLabel->setStoreId(0);
            $storeLabel->setLabel($label);

            $option = $this->optionFactory->create();
            $option->setLabel($label);
            $option->setStoreLabels([$storeLabel]);
            $option->setSortOrder($index);
            $option->setIsDefault(false);

            $built[] = $option;
        }

        return $built;
    }

    /**
     * Turns the swatch values of {label, swatch} options into the data the Swatches plugin reads on save.
     * Options are keyed option_N, the same keys the catalog attribute repository gives them.
     *
     * @param array<int, string|array{label: string, swatch?: string}> $options
     * @param string $declaredType "visual" or "text" as the profile declares it, empty to infer
     */
    private function applySwatches(Attribute $attribute, string $code, array $options, string $declaredType): void
    {
        $swatches = [];
        foreach (array_values($options) as $index => $rawOption) {
            $swatch = is_array($rawOption) ? trim((string) ($rawOption['swatch'] ?? '')) : '';
            if ($swatch !== '') {
                $swatches['option_' . ($index + 1)] = $swatch;
            }
        }
        if ($swatches === []) {
            return;
        }

        $type = in_array($declaredType, ['visual', 'text'], true) ? $declaredType : $this->inferSwatchType($swatches);
        if ($type === 'visual') {
            $this->assertHexSwatches($code, $options);
        }
        $labels = [];
        $order = [];
        foreach (array_values($options) as $index => $rawOption) {
            $key = 'option_' . ($index + 1);
            $labels[$key] = [0 => $this->optionLabel($rawOption)];
            $order[$key] = $index;
        }

        $attribute->setData('swatch_input_type', $type);
        $attribute->setData('option' . $type, ['value' => $labels, 'order' => $order]);
        $values = $type === 'visual'
            ? $swatches
            : array_map(static fn (string $value): array => [0 => $value], $swatches);
        $attribute->setData('swatch' . $type, ['value' => $values]);
    }

    /**
     * @param string[] $swatches
     */
    private function inferSwatchType(array $swatches): string
    {
        foreach ($swatches as $swatch) {
            if (preg_match(self::HEX_COLOR, $swatch) !== 1) {
                return 'text';
            }
        }

        return 'visual';
    }

    /**
     * @param string|array{label?: string} $option
     */
    private function optionLabel(string|array $option): string
    {
        return (string) (is_array($option) ? ($option['label'] ?? '') : $option);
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
        $trackedId = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_ATTRIBUTE_SET, $name);
        if ($trackedId !== null) {
            $this->reconcileSet($context, $setConfig, (int) $trackedId);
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

        $this->assignAttributes($setId, $groupId, $setConfig['attributes'] ?? []);

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_ATTRIBUTE_SET,
            (string) $setId,
            $name
        );

        // Recorded after the set so a clean removes them first (newest first)
        foreach (($setConfig['groups'] ?? []) as $groupConfig) {
            $groupName = (string) ($groupConfig['name'] ?? '');
            if ($groupName === '') {
                continue;
            }
            $groupId = $this->ensureGroup($context, $set, $name, $groupName);
            $this->assignAttributes($setId, $groupId, $groupConfig['attributes'] ?? []);
        }

        $output->writeln(sprintf('  <info>Attribute set "%s" created (id %d).</info>', $name, $setId));
    }

    /**
     * Brings a set an earlier run created up to the profile: missing groups are created, and a declared
     * attribute moves into its group only while it is absent or still in the default group where the seed
     * left it. Groups and placements the merchant changed are left alone.
     *
     * @param array<string, mixed> $setConfig
     */
    private function reconcileSet(RunContext $context, array $setConfig, int $setId): void
    {
        $name = (string) $setConfig['name'];
        $defaultGroupId = $this->setLayout->defaultGroupId($setId);
        $groupIds = $this->setLayout->groupIds($setId);
        $placement = $this->setLayout->placement($setId);

        $this->placeAttributes($setId, $defaultGroupId, $defaultGroupId, $setConfig['attributes'] ?? [], $placement);

        foreach (($setConfig['groups'] ?? []) as $groupConfig) {
            $groupName = (string) ($groupConfig['name'] ?? '');
            if ($groupName === '') {
                continue;
            }
            $groupId = $groupIds[strtolower($groupName)]
                ?? $this->createGroup($context, $setId, $name, $groupName);
            $this->placeAttributes($setId, $groupId, $defaultGroupId, $groupConfig['attributes'] ?? [], $placement);
        }
    }

    /**
     * @param array<int, string> $codes
     * @param array<string, int> $placement group id by attribute code, current in the set
     */
    private function placeAttributes(int $setId, int $groupId, int $defaultGroupId, array $codes, array $placement): void
    {
        $sortOrder = 10;
        foreach ($codes as $code) {
            $current = $placement[(string) $code] ?? null;
            if ($current === null || ($current === $defaultGroupId && $current !== $groupId)) {
                $this->attributeManagement->assign(Product::ENTITY, $setId, $groupId, (string) $code, $sortOrder);
            }
            $sortOrder += 10;
        }
    }

    /**
     * @param array<int, string> $codes assigned in listed order
     */
    private function assignAttributes(int $setId, int $groupId, array $codes): void
    {
        $sortOrder = 10;
        foreach ($codes as $code) {
            $this->attributeManagement->assign(Product::ENTITY, $setId, $groupId, (string) $code, $sortOrder);
            $sortOrder += 10;
        }
    }

    /**
     * Id of the named group in a freshly built set: a skeleton group of that name is reused, any other is
     * created and tracked. Magento sorts each new group after the existing ones, so declared order holds.
     */
    private function ensureGroup(RunContext $context, Set $set, string $setName, string $groupName): int
    {
        foreach (($set->getData('groups') ?? []) as $existing) {
            if (strcasecmp((string) $existing->getAttributeGroupName(), $groupName) === 0) {
                return (int) $existing->getAttributeGroupId();
            }
        }

        return $this->createGroup($context, (int) $set->getId(), $setName, $groupName);
    }

    private function createGroup(RunContext $context, int $setId, string $setName, string $groupName): int
    {
        /** @var AttributeGroupInterface $group */
        $group = $this->groupFactory->create();
        $group->setAttributeSetId($setId);
        $group->setAttributeGroupName($groupName);
        $group = $this->groupRepository->save($group);
        $groupId = (int) $group->getAttributeGroupId();

        $this->tracker->record(
            $context->runId,
            $context->profile->getCode(),
            EntityTracker::TYPE_ATTRIBUTE_GROUP,
            (string) $groupId,
            $setName . '/' . $groupName
        );

        return $groupId;
    }
}
