<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Store\Model\GroupFactory;
use Magento\Store\Model\ResourceModel\Group as GroupResource;
use Magento\Store\Model\ResourceModel\Store as StoreResource;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreFactory;
use Magento\Store\Model\StoreManagerInterface;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Store\ValetEnvWriter;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Provisions a dedicated storefront for a profile that defines a `store` section: a new root category,
 * a Store Group on the existing default website, and a Store View (theme, name, locale, base URL).
 * Runs first; populates the run's StoreContext so later phases target this store. Idempotent by view
 * code; tracked for teardown. Profiles without a `store` section fall back to the default store.
 */
class StoreGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly CategoryInterfaceFactory $categoryFactory,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly GroupFactory $groupFactory,
        private readonly GroupResource $groupResource,
        private readonly StoreFactory $storeFactory,
        private readonly StoreResource $storeResource,
        private readonly StoreManagerInterface $storeManager,
        private readonly WriterInterface $configWriter,
        private readonly ThemeProviderInterface $themeProvider,
        private readonly ValetEnvWriter $hostMap,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'store';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $store = (array) $context->profile->get('store', []);
        if ($store === []) {
            $output->writeln('  <comment>No store config; using the default store.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();
        $viewCode = (string) ($store['view_code'] ?? $profileCode);
        $websiteId = (int) $this->storeManager->getDefaultStoreView()->getWebsiteId();

        // Idempotent: reuse an already-created store view.
        $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_STORE_VIEW, $viewCode);
        if ($existing !== null) {
            $view = $this->storeManager->getStore((int) $existing);
            $context->setStore(new StoreContext(
                $websiteId,
                (int) $view->getStoreGroupId(),
                (int) $view->getId(),
                (int) $this->storeManager->getGroup((int) $view->getStoreGroupId())->getRootCategoryId()
            ));
            $this->hostMap->rebuild();
            $output->writeln(sprintf('  <comment>Store view "%s" already present.</comment>', $viewCode));
            return;
        }

        $rootCategoryId = $this->createRootCategory((string) ($store['root_category_name'] ?? $context->profile->getLabel()));
        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_ROOT_CATEGORY, (string) $rootCategoryId, $viewCode . '_root');

        $group = $this->groupFactory->create();
        $group->setWebsiteId($websiteId)
            ->setName((string) ($store['group_name'] ?? $context->profile->getLabel()))
            ->setRootCategoryId($rootCategoryId)
            ->setCode($viewCode . '_group');
        $this->groupResource->save($group);
        $groupId = (int) $group->getId();
        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_STORE_GROUP, (string) $groupId, $viewCode . '_group');

        $view = $this->storeFactory->create();
        $view->setCode($viewCode)
            ->setName((string) ($store['view_name'] ?? $context->profile->getLabel()))
            ->setWebsiteId($websiteId)
            ->setGroupId($groupId)
            ->setIsActive(1)
            ->setSortOrder(10);
        $this->storeResource->save($view);
        $viewId = (int) $view->getId();

        $group->setDefaultStoreId($viewId);
        $this->groupResource->save($group);
        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_STORE_VIEW, (string) $viewId, $viewCode);

        // Refresh in-memory store list so config writes + later phases see the new view.
        $this->storeManager->reinitStores();

        $this->applyConfig($viewId, $store, (string) ($store['view_name'] ?? $context->profile->getLabel()), $output);

        $context->setStore(new StoreContext($websiteId, $groupId, $viewId, $rootCategoryId));
        $this->hostMap->rebuild();
        $output->writeln(sprintf(
            '  <info>Store "%s" created (view %d, group %d, root category %d).</info>',
            $viewCode,
            $viewId,
            $groupId,
            $rootCategoryId
        ));
    }

    private function createRootCategory(string $name): int
    {
        // Root categories sit directly under the root-of-roots (entity 1), at level 1.
        try {
            $parentPath = $this->categoryRepository->get(1)->getPath();
        } catch (\Throwable) {
            $parentPath = '1';
        }

        $category = $this->categoryFactory->create();
        $category->setName($name)
            ->setIsActive(true)
            ->setData('include_in_menu', 1)
            ->setParentId(1)
            ->setPath($parentPath)
            ->setData('is_anchor', 1)
            ->setAvailableSortBy(['position'])
            ->setDefaultSortBy('position');

        $saved = $this->categoryRepository->save($category);

        $expectedPath = '1/' . $saved->getId();
        if ($saved->getPath() !== $expectedPath) {
            $saved->setPath($expectedPath)->setLevel(1);
            $saved = $this->categoryRepository->save($saved);
        }

        return (int) $saved->getId();
    }

    /** @param array<string, mixed> $store */
    private function applyConfig(int $viewId, array $store, string $viewName, OutputInterface $output): void
    {
        $scope = ScopeInterface::SCOPE_STORES;
        $this->configWriter->save('general/store_information/name', $viewName, $scope, $viewId);

        if (($locale = (string) ($store['locale'] ?? '')) !== '') {
            $this->configWriter->save('general/locale/code', $locale, $scope, $viewId);
        }

        if (($host = (string) ($store['host'] ?? '')) !== '') {
            // Match the existing base URL's scheme so the subdomain doesn't end up mixed http/https.
            $scheme = parse_url((string) $this->storeManager->getDefaultStoreView()->getBaseUrl(), PHP_URL_SCHEME) ?: 'https';
            $base = $scheme . '://' . rtrim($host, '/') . '/';
            $this->configWriter->save('web/unsecure/base_url', $base, $scope, $viewId);
            $this->configWriter->save('web/secure/base_url', $base, $scope, $viewId);
        }

        $themeCode = (string) ($store['theme'] ?? '');
        if ($themeCode !== '') {
            $theme = $this->themeProvider->getThemeByFullPath('frontend/' . $themeCode);
            if ($theme && $theme->getId()) {
                $this->configWriter->save('design/theme/theme_id', (string) $theme->getId(), $scope, $viewId);
            } else {
                $output->writeln(sprintf('  <comment>Theme "%s" not found; store uses the default theme.</comment>', $themeCode));
            }
        }
    }
}
