<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\GroupInterfaceFactory;
use Magento\Customer\Api\GroupRepositoryInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Extra customer groups from extras.customer_groups, with a share of the profile's customers moved
 * into them, so group grids, group pricing and per-group promotions have something to bite on.
 * Runs between the customer and order phases so orders snapshot the varied group ids.
 */
class CustomerGroupGenerator implements GeneratorInterface
{
    private const RETAIL_TAX_CLASS_ID = 3;

    public function __construct(
        private readonly GroupInterfaceFactory $groupFactory,
        private readonly GroupRepositoryInterface $groupRepository,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'customer-groups';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['customer_groups'] ?? []);
        if ($config === []) {
            $output->writeln('  <comment>No customer group config; skipping.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();
        $groupIds = [];
        foreach ($config as $groupData) {
            $name = (string) (((array) $groupData)['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CUSTOMER_GROUP, $name);
            if ($existing !== null) {
                $groupIds[] = (int) $existing;
                continue;
            }

            $group = $this->groupFactory->create();
            $group->setCode($name)->setTaxClassId(self::RETAIL_TAX_CLASS_ID);
            $saved = $this->groupRepository->save($group);
            $groupIds[] = (int) $saved->getId();
            $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_CUSTOMER_GROUP, (string) $saved->getId(), $name);
        }

        if ($groupIds === []) {
            return;
        }

        // Every third customer moves into one of the new groups, round-robin, so the spread is
        // deterministic and most customers stay in the default group.
        $moved = 0;
        foreach ($this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_CUSTOMER) as $i => $entry) {
            if ($i % 3 !== 0) {
                continue;
            }
            try {
                $customer = $this->customerRepository->getById((int) $entry['entity_id']);
            } catch (\Throwable) {
                continue;
            }
            $target = $groupIds[($i / 3) % count($groupIds)];
            if ((int) $customer->getGroupId() !== $target) {
                $customer->setGroupId($target);
                $this->customerRepository->save($customer);
            }
            $moved++;
        }

        $output->writeln(sprintf('  <info>%d customer group(s), %d customer(s) assigned.</info>', count($groupIds), $moved));
    }
}
