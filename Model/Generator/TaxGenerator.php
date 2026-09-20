<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Model\ResourceModel\Product\Action as ProductAction;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Tax\Api\Data\TaxClassInterfaceFactory;
use Magento\Tax\Api\Data\TaxRateInterfaceFactory;
use Magento\Tax\Api\Data\TaxRuleInterfaceFactory;
use Magento\Tax\Api\TaxClassRepositoryInterface;
use Magento\Tax\Api\TaxRateRepositoryInterface;
use Magento\Tax\Api\TaxRuleRepositoryInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds the profile's VAT/sales-tax setup: one rate per destination country, an optional reduced-rate
 * product tax class, and the rules that bind them.
 *
 * A reduced rate MUST live in its own product tax class. Two rules bound to the same product class
 * both match a given address and their rates *stack* — bind a 21% and a 9% rule to "Taxable Goods"
 * and every Dutch order is taxed at 30%. The reduced rate therefore gets a dedicated class, and a
 * seeded share of the profile's products is moved onto it.
 *
 * Runs after the catalog phase (it needs products to assign) and before orders (they need the rates).
 */
class TaxGenerator implements GeneratorInterface
{
    /** Magento's stock classes, present on every install. */
    private const STANDARD_PRODUCT_CLASS = 2;
    private const RETAIL_CUSTOMER_CLASS = 3;

    public function __construct(
        private readonly TaxRateRepositoryInterface $rateRepository,
        private readonly TaxRateInterfaceFactory $rateFactory,
        private readonly TaxRuleRepositoryInterface $ruleRepository,
        private readonly TaxRuleInterfaceFactory $ruleFactory,
        private readonly TaxClassRepositoryInterface $taxClassRepository,
        private readonly TaxClassInterfaceFactory $taxClassFactory,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly ProductAction $productAction,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'tax';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = $context->profile->get('tax', []);
        $rates = (array) ($config['rates'] ?? []);

        if ($rates === []) {
            $output->writeln('  <comment>No tax config; skipping tax.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();

        $reducedClassId = null;
        $reducedClassName = (string) ($config['reduced_product_class'] ?? '');

        if ($reducedClassName !== '') {
            $reducedClassId = $this->ensureProductTaxClass($reducedClassName, $context, $profileCode);
        }

        $standardRateIds = [];
        $reducedRateIds = [];

        foreach ($rates as $spec) {
            $code = (string) ($spec['code'] ?? '');
            $country = strtoupper((string) ($spec['country'] ?? ''));
            $percent = (float) ($spec['rate'] ?? 0);

            if ($code === '' || $country === '') {
                $output->writeln('  <comment>Skipping a tax rate with no code or country.</comment>');
                continue;
            }

            $rateId = $this->ensureRate($code, $country, $percent, $context, $profileCode);

            if ((string) ($spec['class'] ?? 'standard') === 'reduced') {
                $reducedRateIds[] = $rateId;
            } else {
                $standardRateIds[] = $rateId;
            }
        }

        if ($standardRateIds !== []) {
            $this->ensureRule(
                (string) ($config['standard_rule'] ?? 'Sample Data standard rate'),
                $standardRateIds,
                self::STANDARD_PRODUCT_CLASS,
                $context,
                $profileCode
            );
        }

        if ($reducedRateIds !== [] && $reducedClassId !== null) {
            $this->ensureRule(
                (string) ($config['reduced_rule'] ?? 'Sample Data reduced rate'),
                $reducedRateIds,
                $reducedClassId,
                $context,
                $profileCode
            );
        } elseif ($reducedRateIds !== []) {
            $output->writeln(
                '  <comment>Reduced rates defined without "reduced_product_class"; they would stack '
                . 'onto the standard rate, so they were skipped.</comment>'
            );
        }

        $assigned = 0;

        if ($reducedClassId !== null) {
            $assigned = $this->assignReducedProducts(
                $reducedClassId,
                (float) ($config['reduced_product_share'] ?? 0.0),
                $context,
                $profileCode
            );
        }

        $output->writeln(sprintf(
            '  %d rate(s), %d rule(s), %d product(s) on the reduced rate.',
            count($standardRateIds) + count($reducedRateIds),
            ($standardRateIds !== [] ? 1 : 0) + ($reducedRateIds !== [] && $reducedClassId !== null ? 1 : 0),
            $assigned
        ));
    }

    /**
     * Rates are keyed by code, so a re-run updates the existing rate rather than colliding with the
     * unique-code constraint.
     */
    private function ensureRate(
        string $code,
        string $country,
        float $percent,
        RunContext $context,
        string $profileCode
    ): int {
        $existing = $this->findRateByCode($code);
        $rate = $existing ?? $this->rateFactory->create();

        $rate->setCode($code)
            ->setTaxCountryId($country)
            ->setTaxPostcode('*')
            ->setTaxRegionId(0)
            ->setRate($percent);

        $saved = $this->rateRepository->save($rate);
        $rateId = (int) $saved->getId();

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_TAX_RATE,
            (string) $rateId,
            $code
        );

        return $rateId;
    }

    /**
     * @param int[] $rateIds
     */
    private function ensureRule(
        string $code,
        array $rateIds,
        int $productClassId,
        RunContext $context,
        string $profileCode
    ): void {
        $rule = null;

        foreach ($this->ruleRepository->getList($this->searchCriteriaBuilder->create())->getItems() as $candidate) {
            if ($candidate->getCode() === $code) {
                $rule = $candidate;
                break;
            }
        }

        $rule = $rule ?? $this->ruleFactory->create();

        $rule->setCode($code)
            ->setTaxRateIds($rateIds)
            ->setCustomerTaxClassIds([self::RETAIL_CUSTOMER_CLASS])
            ->setProductTaxClassIds([$productClassId])
            ->setPriority(0)
            ->setPosition(0);

        $saved = $this->ruleRepository->save($rule);

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_TAX_RULE,
            (string) $saved->getId(),
            $code
        );
    }

    private function ensureProductTaxClass(string $name, RunContext $context, string $profileCode): int
    {
        $classId = null;

        foreach ($this->taxClassRepository->getList($this->searchCriteriaBuilder->create())->getItems() as $class) {
            if ($class->getClassName() === $name && $class->getClassType() === 'PRODUCT') {
                $classId = (int) $class->getClassId();
                break;
            }
        }

        if ($classId === null) {
            $class = $this->taxClassFactory->create();
            $class->setClassName($name)->setClassType('PRODUCT');
            $classId = (int) $this->taxClassRepository->save($class);
        }

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_TAX_CLASS,
            (string) $classId,
            $name
        );

        return $classId;
    }

    /**
     * Move a deterministic share of this profile's products onto the reduced class.
     *
     * Only products this run created are touched — the tracker is the source of truth, so a shared
     * install's other catalogs keep their own tax classes.
     *
     * @return int number of products assigned
     */
    private function assignReducedProducts(
        int $reducedClassId,
        float $share,
        RunContext $context,
        string $profileCode
    ): int {
        if ($share <= 0.0) {
            return 0;
        }

        $productIds = [];

        foreach ($this->tracker->entries($profileCode, null) as $entry) {
            if ($entry['entity_type'] === EntityTracker::TYPE_PRODUCT) {
                $productIds[] = (int) $entry['entity_id'];
            }
        }

        if ($productIds === []) {
            return 0;
        }

        sort($productIds);

        // Reset first, so lowering the share in a profile does not strand products on the reduced
        // rate from an earlier run.
        $this->productAction->updateAttributes($productIds, ['tax_class_id' => self::STANDARD_PRODUCT_CLASS], 0);

        $random = $context->sub('tax');
        $wanted = min(count($productIds), max(1, (int) round(count($productIds) * min($share, 1.0))));

        // Deterministic sample: shuffle a copy with the seeded stream, then take the first N.
        $pool = $productIds;
        for ($i = count($pool) - 1; $i > 0; $i--) {
            $j = $random->range(0, $i);
            [$pool[$i], $pool[$j]] = [$pool[$j], $pool[$i]];
        }

        $selected = array_slice($pool, 0, $wanted);
        $this->productAction->updateAttributes($selected, ['tax_class_id' => $reducedClassId], 0);

        return count($selected);
    }

    private function findRateByCode(string $code): ?\Magento\Tax\Api\Data\TaxRateInterface
    {
        $criteria = $this->searchCriteriaBuilder->addFilter('code', $code)->create();
        $items = $this->rateRepository->getList($criteria)->getItems();

        return $items ? array_values($items)[0] : null;
    }
}
