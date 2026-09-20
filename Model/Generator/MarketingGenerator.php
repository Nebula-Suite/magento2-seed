<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\CatalogRule\Api\CatalogRuleRepositoryInterface;
use Magento\CatalogRule\Model\RuleFactory as CatalogRuleFactory;
use Magento\Framework\App\ResourceConnection;
use Magento\SalesRule\Model\CouponFactory;
use Magento\SalesRule\Model\ResourceModel\Coupon as CouponResource;
use Magento\SalesRule\Model\ResourceModel\Rule as SalesRuleResource;
use Magento\SalesRule\Model\RuleFactory as SalesRuleFactory;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Promotions from extras.marketing: cart price rules (with a fixed coupon, a deterministic
 * generated-coupon pool, and a free-shipping threshold rule) and catalog price rules. Rules are
 * tracked; coupons cascade with their rule. Coupon codes come from the run's PRNG, never
 * random_bytes, so two machines generate the same pool.
 */
class MarketingGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly SalesRuleFactory $salesRuleFactory,
        private readonly SalesRuleResource $salesRuleResource,
        private readonly CouponFactory $couponFactory,
        private readonly CouponResource $couponResource,
        private readonly CatalogRuleFactory $catalogRuleFactory,
        private readonly CatalogRuleRepositoryInterface $catalogRuleRepository,
        private readonly ResourceConnection $resource,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'marketing';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['marketing'] ?? []);
        if ($config === []) {
            $output->writeln('  <comment>No marketing config; skipping.</comment>');
            return;
        }

        $store = $context->getStore();
        $websiteIds = $store?->allWebsiteIds() ?? [1];
        $groupIds = $this->allCustomerGroupIds();

        $cartRules = 0;
        $coupons = 0;
        foreach ((array) ($config['cart_rules'] ?? []) as $ruleData) {
            $ruleId = $this->ensureCartRule($context, (array) $ruleData, $websiteIds, $groupIds);
            if ($ruleId === null) {
                continue;
            }
            $cartRules++;
            $generated = (array) (((array) $ruleData)['generated_coupons'] ?? []);
            if ($generated !== []) {
                $coupons += $this->ensureCoupons($context, $ruleId, $generated);
            }
        }

        $catalogRules = 0;
        foreach ((array) ($config['catalog_rules'] ?? []) as $ruleData) {
            $catalogRules += $this->ensureCatalogRule($context, (array) $ruleData, $websiteIds, $groupIds) ? 1 : 0;
        }

        $output->writeln(sprintf(
            '  <info>%d cart rule(s), %d generated coupon(s), %d catalog rule(s).</info>',
            $cartRules,
            $coupons,
            $catalogRules
        ));
    }

    /**
     * @param array<string, mixed> $data
     * @param int[] $websiteIds
     * @param int[] $groupIds
     */
    private function ensureCartRule(RunContext $context, array $data, array $websiteIds, array $groupIds): ?int
    {
        $name = (string) ($data['name'] ?? '');
        if ($name === '') {
            return null;
        }
        $profileCode = $context->profile->getCode();
        $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_SALES_RULE, $name);
        if ($existing !== null) {
            return (int) $existing;
        }

        $coupon = (string) ($data['coupon'] ?? '');
        $usesCoupons = $coupon !== '' || !empty($data['generated_coupons']);

        $rule = $this->salesRuleFactory->create();
        $rule->setName($name)
            ->setDescription('Seeded by seed:generate (profile ' . $profileCode . ').')
            ->setIsActive(1)
            ->setWebsiteIds($websiteIds)
            ->setCustomerGroupIds($groupIds)
            ->setFromDate($context->referenceDate)
            ->setCouponType($usesCoupons ? 2 : 1)
            ->setUsesPerCustomer(0)
            ->setDiscountAmount((float) ($data['discount'] ?? 0))
            ->setSimpleAction((string) ($data['action'] ?? 'by_percent'))
            ->setStopRulesProcessing(0);

        if ($coupon !== '') {
            $rule->setCouponCode($coupon);
        }
        if (!empty($data['generated_coupons'])) {
            $rule->setUseAutoGeneration(1);
        }
        if (!empty($data['free_shipping'])) {
            $rule->setSimpleFreeShipping(1);
        }
        if (($minSubtotal = (float) ($data['min_subtotal'] ?? 0)) > 0) {
            $rule->setConditionsSerialized(json_encode([
                'type' => \Magento\SalesRule\Model\Rule\Condition\Combine::class,
                'attribute' => null,
                'operator' => null,
                'value' => '1',
                'is_value_processed' => null,
                'aggregator' => 'all',
                'conditions' => [[
                    'type' => \Magento\SalesRule\Model\Rule\Condition\Address::class,
                    'attribute' => 'base_subtotal',
                    'operator' => '>=',
                    'value' => (string) $minSubtotal,
                    'is_value_processed' => false,
                ]],
            ]));
        }

        $this->salesRuleResource->save($rule);
        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_SALES_RULE, (string) $rule->getId(), $name);

        return (int) $rule->getId();
    }

    /** @param array<string, mixed> $config */
    private function ensureCoupons(RunContext $context, int $ruleId, array $config): int
    {
        $count = (int) ($config['count'] ?? 5);
        $prefix = (string) ($config['prefix'] ?? 'QA-');
        $random = $context->sub('coupons:' . $ruleId);

        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName('salesrule_coupon');
        $created = 0;

        for ($i = 0; $i < $count; $i++) {
            $code = $prefix . strtoupper(substr(hash('sha256', 'qa-coupon-' . $random->range(0, PHP_INT_MAX >> 3)), 0, 8));
            $exists = (bool) $connection->fetchOne(
                $connection->select()->from($table, 'coupon_id')->where('code = ?', $code)
            );
            if ($exists) {
                continue;
            }
            $coupon = $this->couponFactory->create();
            $coupon->setRuleId($ruleId)
                ->setCode($code)
                ->setType(1)
                ->setIsPrimary(null)
                ->setUsageLimit(10)
                ->setUsagePerCustomer(1);
            $this->couponResource->save($coupon);
            $created++;
        }

        return $created;
    }

    /**
     * @param array<string, mixed> $data
     * @param int[] $websiteIds
     * @param int[] $groupIds
     */
    private function ensureCatalogRule(RunContext $context, array $data, array $websiteIds, array $groupIds): bool
    {
        $name = (string) ($data['name'] ?? '');
        if ($name === '') {
            return false;
        }
        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CATALOG_RULE, $name) !== null) {
            return false;
        }

        $rule = $this->catalogRuleFactory->create();
        $rule->setName($name)
            ->setDescription('Seeded by seed:generate (profile ' . $profileCode . ').')
            ->setIsActive(1)
            ->setWebsiteIds($websiteIds)
            ->setCustomerGroupIds($groupIds)
            ->setFromDate($context->referenceDate)
            ->setSimpleAction((string) ($data['action'] ?? 'by_percent'))
            ->setDiscountAmount((float) ($data['discount'] ?? 10));

        $saved = $this->catalogRuleRepository->save($rule);
        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_CATALOG_RULE, (string) $saved->getRuleId(), $name);

        return true;
    }

    /** @return int[] */
    private function allCustomerGroupIds(): array
    {
        $connection = $this->resource->getConnection();

        return array_map(
            'intval',
            $connection->fetchCol(
                $connection->select()->from($this->resource->getTableName('customer_group'), 'customer_group_id')
            )
        );
    }
}
