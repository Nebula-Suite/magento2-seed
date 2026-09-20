<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\AddressInterfaceFactory;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Customer\Api\Data\RegionInterfaceFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\StoreManagerInterface;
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

    private const FIRST_NAMES = ['Emma', 'Liam', 'Olivia', 'Noah', 'Ava', 'Lucas', 'Sophie', 'Daan',
        'Mila', 'Finn', 'Julia', 'Sem', 'Nora', 'Luca', 'Saar', 'Bram', 'Lina', 'Tess', 'Adam', 'Eva'];
    private const LAST_NAMES = ['Jansen', 'DeVries', 'Bakker', 'Visser', 'Smit', 'Meijer', 'Mulder',
        'Bos', 'Vos', 'Peters', 'Hendriks', 'Dijkstra', 'Brouwer', 'King', 'Carter', 'Reed'];
    private const CITIES = ['Amsterdam', 'Rotterdam', 'Utrecht', 'Eindhoven', 'Haarlem', 'Delft',
        'Leiden', 'Groningen'];
    private const STREETS = ['Kerkstraat', 'Dorpsstraat', 'Hoofdweg', 'Molenpad', 'Stationsweg',
        'Lindenlaan', 'Parkweg'];

    public function __construct(
        private readonly CustomerInterfaceFactory $customerFactory,
        private readonly AddressInterfaceFactory $addressFactory,
        private readonly RegionInterfaceFactory $regionFactory,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly EncryptorInterface $encryptor,
        private readonly StoreManagerInterface $storeManager,
        private readonly EntityTracker $tracker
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

        $created = 0;
        for ($i = 1; $i <= $count; $i++) {
            // Per-customer sub-stream: each customer's draws are independent, so skipping an existing
            // one (idempotency) never desyncs the names/emails of the others.
            $random = $context->sub('customer:' . $i);
            $first = $random->pick(self::FIRST_NAMES);
            $last = $random->pick(self::LAST_NAMES);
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
            $customer->setAddresses([$this->buildAddress($first, $last, $random)]);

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

    private function buildAddress(string $first, string $last, SeededRandom $random)
    {
        // Netherlands: region not required, so no region-id fragility.
        $address = $this->addressFactory->create();
        $address->setFirstname($first)
            ->setLastname($last)
            ->setStreet([$random->pick(self::STREETS) . ' ' . $random->range(1, 240)])
            ->setCity($random->pick(self::CITIES))
            ->setPostcode(sprintf('%04d %s%s', $random->range(1000, 9999), $this->letter($random), $this->letter($random)))
            ->setCountryId('NL')
            ->setTelephone(sprintf('06%08d', $random->range(10000000, 99999999)))
            ->setIsDefaultBilling(true)
            ->setIsDefaultShipping(true);

        return $address;
    }

    private function letter(SeededRandom $random): string
    {
        return chr($random->range(65, 90)); // A-Z
    }
}
