<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Api\Data\RegionInterfaceFactory;
use Magento\Directory\Model\RegionFactory as DirectoryRegionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Siteation\Seed\Model\Customer\AddressPool;
use Siteation\Seed\Model\Random\SeededRandom;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates seeded customers with a default billing/shipping address on the @sample.test domain.
 * Saved via CustomerRepository with a pre-hashed password (so the accounts can log in) and WITHOUT
 * the welcome email that AccountManagement would send. Idempotent by email; tracked for teardown.
 */
class CustomerGenerator implements GeneratorInterface
{
    private const PASSWORD = 'Sample123!';
    private const DOMAIN = '@sample.test';

    public function __construct(
        private readonly CustomerInterfaceFactory $customerFactory,
        private readonly AddressInterfaceFactory $addressFactory,
        private readonly RegionInterfaceFactory $regionFactory,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly EncryptorInterface $encryptor,
        private readonly StoreManagerInterface $storeManager,
        private readonly EntityTracker $tracker,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly DirectoryRegionFactory $directoryRegionFactory,
        private readonly AddressPool $addressPool
    ) {
    }

    public function label(): string
    {
        return 'customers';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = $context->profile->get('customers', []);
        $count = (int) ($config['count'] ?? 0);
        if ($count < 1) {
            $output->writeln('  <comment>No customer config; skipping customers.</comment>');
            return;
        }

        $groupId = (int) ($config['group_id'] ?? 1);
        $store = $context->getStore();
        $websiteId = $store !== null ? $store->websiteId : (int) $this->storeManager->getWebsite()->getId();
        $storeId = $store !== null ? $store->storeViewId : (int) $this->storeManager->getStore()->getId();
        $profileCode = $context->profile->getCode();
        $passwordHash = $this->encryptor->getHash(self::PASSWORD, true);
        $country = $this->country($config, $storeId, $output);

        $created = 0;
        for ($i = 1; $i <= $count; $i++) {
            // Per-customer sub-stream: each customer's draws are independent, so skipping an existing
            // one (idempotency) never desyncs the names/emails of the others.
            $random = $context->sub('customer:' . $i);
            ['firstname' => $first, 'lastname' => $last] = $this->addressPool->name($country, $random);
            $email = strtolower(sprintf('%s.%s.%d', $first, $last, $i)) . self::DOMAIN;

            if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CUSTOMER, $email) !== null) {
                continue;
            }

            $customer = $this->customerFactory->create();
            $customer->setWebsiteId($websiteId)
                ->setStoreId($storeId)
                ->setGroupId($groupId)
                ->setEmail($email)
                ->setFirstname($first)
                ->setLastname($last);
            $customer->setAddresses([$this->buildAddress($first, $last, $country, $random)]);

            try {
                $saved = $this->customerRepository->save($customer, $passwordHash);
            } catch (\Throwable $e) {
                // e.g. the email already exists outside our tracking — skip rather than abort.
                $output->writeln(sprintf('  <comment>Customer %s skipped: %s</comment>', $email, $e->getMessage()));
                continue;
            }

            $this->tracker->record(
                $context->runId,
                $profileCode,
                EntityTracker::TYPE_CUSTOMER,
                (string) $saved->getId(),
                $email
            );
            $created++;
        }

        $output->writeln(sprintf('  <info>%d customers created (password %s).</info>', $created, self::PASSWORD));
    }

    /**
     * The profile's `country`, else the store's default country. Without a pool of its own a country
     * falls back to the default pools, so the addresses stay valid for Magento.
     *
     * @param array<string, mixed> $config
     */
    private function country(array $config, int $storeId, OutputInterface $output): string
    {
        $country = strtoupper((string) ($config['country'] ?? $this->scopeConfig->getValue(
            'general/country/default',
            ScopeInterface::SCOPE_STORE,
            $storeId
        )));
        if (!$this->addressPool->supports($country)) {
            $output->writeln(sprintf(
                '  <comment>No address pool for country "%s"; using %s addresses.</comment>',
                $country,
                AddressPool::DEFAULT_COUNTRY
            ));

            return AddressPool::DEFAULT_COUNTRY;
        }

        return $country;
    }

    private function buildAddress(string $first, string $last, string $country, SeededRandom $random)
    {
        $data = $this->addressPool->address($country, $random);
        $address = $this->addressFactory->create();
        $address->setFirstname($first)
            ->setLastname($last)
            ->setStreet([$data['street']])
            ->setCity($data['city'])
            ->setPostcode($data['postcode'])
            ->setCountryId($country)
            ->setTelephone($data['telephone'])
            ->setIsDefaultBilling(true)
            ->setIsDefaultShipping(true);

        $region = $this->directoryRegionFactory->create();
        if ($data['region_code'] !== null) {
            $region->loadByCode($data['region_code'], $country);
        } elseif ($data['region'] !== null) {
            $region->loadByName($data['region'], $country);
        }
        if ($region->getId()) {
            $address->setRegionId((int) $region->getId())
                ->setRegion(
                    $this->regionFactory->create()
                        ->setRegionId((int) $region->getId())
                        ->setRegionCode((string) $region->getData('code'))
                        ->setRegion((string) $region->getName())
                );
        } elseif ($data['region'] !== null) {
            $address->setRegion($this->regionFactory->create()->setRegion($data['region']));
        }

        return $address;
    }
}
