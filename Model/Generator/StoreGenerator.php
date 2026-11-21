<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterfaceFactory;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Design\Theme\ThemeProviderInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\GroupFactory;
use Magento\Store\Model\ResourceModel\Group as GroupResource;
use Magento\Store\Model\ResourceModel\Store as StoreResource;
use Magento\Store\Model\ResourceModel\Website as WebsiteResource;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\WebsiteFactory;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Run\StoreContext;
use Siteation\Seed\Model\Store\ValetEnvWriter;
use Siteation\Seed\Model\Store\ViewLocale;
use Siteation\Seed\Model\Store\ViewOwnership;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Provisions the profile's storefront scope(s). Two `store` section shapes:
 *
 *  - Single store (the original shape): `{view_code, view_name, group_name, root_category_name,
 *    theme, locale, host}` creates one root category + store group + view on the default website
 *    and makes that group the website default, so the bare host serves the seeded view.
 *
 *  - Topology: `{websites: [{code, name, currency?, groups: [{code, name, root_category_name?,
 *    views: [{code, name, locale, theme?, host?}]}]}], root_category_name, primary_view?}` creates
 *    whole websites. A group without its own `root_category_name` shares the profile's root
 *    category, so those shops sell the same catalog; a group with one gets its own (empty) tree.
 *    Per-website `currency` sets the display currency at website scope (base currency stays
 *    global; give the rate in config.json). The primary view (named, else the first) is where
 *    customers, orders and CMS attach.
 *
 *  - Default view: `{default: true, locale?}` creates nothing. It resolves the run to the store view
 *    coded like the profile when the shop has one, else to the shop's default website, group, view
 *    and that group's root category, so a demo installs into a clean shop's default store view and
 *    the bare host serves it. The locale is written at that view's
 *    scope and tracked, so teardown restores it. Theme and the rest of the view's presentation
 *    belong to the activation section. Teardown never removes the default scope. An optional
 *    `views: [{code, name?, locale, sort_order?}]` list adds extra views to that same website and
 *    group (same catalog and root category), tracked like any created view; their skin and config
 *    come from the `views` blocks of activation.json and config.json.
 *
 * Runs first; populates the run's StoreContext so later phases target this scope. Idempotent by
 * entity code; everything is tracked for teardown. Profiles without a `store` section fall back to
 * the default store.
 */
class StoreGenerator implements GeneratorInterface
{
    /** @var array<int, true> Website ids created by this run, keyed by id. */
    private array $createdWebsiteIds = [];

    public function __construct(
        private readonly CategoryInterfaceFactory $categoryFactory,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly WebsiteFactory $websiteFactory,
        private readonly WebsiteResource $websiteResource,
        private readonly GroupFactory $groupFactory,
        private readonly GroupResource $groupResource,
        private readonly StoreFactory $storeFactory,
        private readonly StoreResource $storeResource,
        private readonly StoreManagerInterface $storeManager,
        private readonly WriterInterface $configWriter,
        private readonly ThemeProviderInterface $themeProvider,
        private readonly ValetEnvWriter $hostMap,
        private readonly EntityTracker $tracker,
        private readonly ViewOwnership $viewOwnership,
        private readonly ViewLocale $viewLocale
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

        if (isset($store['websites'])) {
            $this->generateTopology($context, $store, $output);
            return;
        }

        if (($store['default'] ?? false) === true) {
            $this->generateDefault($context, $store, $output);
            return;
        }

        $this->generateSingle($context, $store, $output);
    }

    // ---------------------------------------------------------------- default view shape

    /** @param array<string, mixed> $store */
    private function generateDefault(RunContext $context, array $store, OutputInterface $output): void
    {
        $view = $this->resolveDefaultShapeView($context->profile->getCode());
        $viewId = (int) $view->getId();
        $websiteId = (int) $view->getWebsiteId();
        $groupId = (int) $view->getStoreGroupId();
        $locale = (string) ($store['locale'] ?? '');
        $this->assertOwnsExtraViews($context->profile->getCode(), $store);

        if ($locale !== '') {
            $path = 'general/locale/code';
            $this->configWriter->save($path, $locale, ScopeInterface::SCOPE_STORES, $viewId);
            $key = ScopeInterface::SCOPE_STORES . '/' . $viewId . '/' . $path;
            $this->tracker->record(
                $context->runId,
                $context->profile->getCode(),
                EntityTracker::TYPE_CONFIG,
                $key,
                $key
            );
        }

        $extraViews = $this->ensureExtraViews($context, $store, $websiteId, $groupId, $output);
        $viewLocales = [$viewId => $locale];
        foreach ($extraViews as $code => $extraId) {
            $viewLocales[$extraId] = $this->extraViewLocale($store, $code, $locale);
        }

        $context->setStore(new StoreContext(
            $websiteId,
            $groupId,
            $viewId,
            (int) $this->storeManager->getGroup($groupId)->getRootCategoryId(),
            [$websiteId],
            $viewLocales,
            $extraViews
        ));
        // A default profile owns no subdomain; drop run codes an earlier profile left for views that are gone.
        $this->hostMap->rebuild();
        if ($extraViews === []) {
            $output->writeln(sprintf('  <info>Default store view %d targeted; nothing created.</info>', $viewId));
            return;
        }
        $output->writeln(sprintf(
            '  <info>Default store view %d targeted, extra view(s) in its group: %s.</info>',
            $viewId,
            implode(', ', array_keys($extraViews))
        ));
    }

    /**
     * Creates the store.json `views` in the default group, or reuses the ones this profile made before.
     *
     * @param RunContext $context
     * @param array<string, mixed> $store
     * @param int $websiteId
     * @param int $groupId
     * @param OutputInterface $output
     * @return array<string, int> view code => store view id
     */
    private function ensureExtraViews(
        RunContext $context,
        array $store,
        int $websiteId,
        int $groupId,
        OutputInterface $output
    ): array {
        $codes = ViewOwnership::declaredCodes($store);
        if ($codes === []) {
            return [];
        }

        $extraViews = [];
        foreach (array_values((array) $store['views']) as $i => $viewData) {
            $viewData = (array) $viewData;
            $code = (string) $viewData['code'];
            $viewData['sort_order'] ??= ($i + 1) * 10;
            $extraViews[$code] = $this->ensureView($context, $code, $viewData, $websiteId, $groupId, $output);
            $locale = (string) ($viewData['locale'] ?? '');
            if ($locale !== '') {
                $this->viewLocale->apply(
                    $context->runId,
                    $context->profile->getCode(),
                    $extraViews[$code],
                    $locale
                );
            }
        }
        $this->storeManager->reinitStores();

        return $extraViews;
    }

    /**
     * Runs before the default view gets any write, so a refused run leaves nothing to clean.
     *
     * @param string $profileCode
     * @param array<string, mixed> $store
     * @return void
     */
    private function assertOwnsExtraViews(string $profileCode, array $store): void
    {
        $foreign = $this->viewOwnership->foreignCodes($profileCode, ViewOwnership::declaredCodes($store));
        if ($foreign !== []) {
            throw new \RuntimeException(sprintf(
                'Store view code(s) "%s" already exist on this shop and were not created by profile "%s". '
                . 'Nothing created; rename the view(s) in store.json or remove the existing ones first.',
                implode('", "', $foreign),
                $profileCode
            ));
        }
    }

    /** @param array<string, mixed> $store */
    private function extraViewLocale(array $store, string $code, string $fallback): string
    {
        foreach ((array) $store['views'] as $viewData) {
            $viewData = (array) $viewData;
            if ((string) ($viewData['code'] ?? '') === $code) {
                return (string) ($viewData['locale'] ?? '') ?: $fallback;
            }
        }

        return $fallback;
    }

    /**
     * A store view whose code is the profile code is the profile's own view, so every scoped write
     * lands there; only a shop without one falls back to its default view.
     */
    private function resolveDefaultShapeView(string $profileCode): StoreInterface
    {
        try {
            return $this->storeManager->getStore($profileCode);
        } catch (NoSuchEntityException) {
            return $this->storeManager->getDefaultStoreView();
        }
    }

    // ---------------------------------------------------------------- topology shape

    /** @param array<string, mixed> $store */
    private function generateTopology(RunContext $context, array $store, OutputInterface $output): void
    {
        $profileCode = $context->profile->getCode();
        $sharedRootId = $this->ensureRootCategory(
            $context,
            (string) ($store['root_category_name'] ?? $context->profile->getLabel()),
            $profileCode . '_root'
        );

        $this->createdWebsiteIds = [];
        $websiteIds = [];
        $views = []; // view code => [viewId, websiteId, groupId, rootCategoryId, locale]
        $sortOrder = 10;

        foreach ((array) $store['websites'] as $websiteData) {
            $websiteData = (array) $websiteData;
            $websiteCode = (string) $websiteData['code'];
            $websiteId = $this->ensureWebsite($context, $websiteCode, (string) $websiteData['name'], $sortOrder);
            $websiteIds[] = $websiteId;
            $sortOrder += 10;

            $firstGroupId = null;
            foreach ((array) ($websiteData['groups'] ?? []) as $groupData) {
                $groupData = (array) $groupData;
                $groupCode = (string) $groupData['code'];

                $ownRootName = (string) ($groupData['root_category_name'] ?? '');
                $rootId = $ownRootName === ''
                    ? $sharedRootId
                    : $this->ensureRootCategory($context, $ownRootName, $groupCode . '_root');

                $groupId = $this->ensureGroup($context, $groupCode, (string) $groupData['name'], $websiteId, $rootId);
                $firstGroupId ??= $groupId;

                $firstViewId = null;
                foreach ((array) ($groupData['views'] ?? []) as $viewData) {
                    $viewData = (array) $viewData;
                    $viewCode = (string) $viewData['code'];
                    $viewId = $this->ensureView($context, $viewCode, $viewData, $websiteId, $groupId, $output);
                    $firstViewId ??= $viewId;
                    $views[$viewCode] = [
                        'view_id' => $viewId,
                        'website_id' => $websiteId,
                        'group_id' => $groupId,
                        'root_category_id' => $rootId,
                        'locale' => (string) ($viewData['locale'] ?? ''),
                    ];
                }

                if ($firstViewId !== null) {
                    $this->setGroupDefaultStore($groupId, $firstViewId);
                }
            }

            if ($firstGroupId !== null && isset($this->createdWebsiteIds[$websiteId])) {
                $this->setWebsiteDefaultGroup($websiteId, $firstGroupId);
            }

            $this->applyWebsiteCurrency($websiteId, (string) ($websiteData['currency'] ?? ''));
        }

        $this->storeManager->reinitStores();

        if ($views === []) {
            $output->writeln('  <error>Topology defined no store views; later phases use the default store.</error>');
            return;
        }

        $primaryCode = (string) ($store['primary_view'] ?? array_key_first($views));
        $primary = $views[$primaryCode] ?? $views[array_key_first($views)];

        $viewLocales = [];
        foreach ($views as $view) {
            $viewLocales[(int) $view['view_id']] = (string) $view['locale'];
        }

        $context->setStore(new StoreContext(
            (int) $primary['website_id'],
            (int) $primary['group_id'],
            (int) $primary['view_id'],
            (int) $primary['root_category_id'],
            array_values(array_unique($websiteIds)),
            $viewLocales
        ));

        $this->hostMap->rebuild();
        $output->writeln(sprintf(
            '  <info>Topology ready: %d website(s), %d view(s); primary view "%s" (%d).</info>',
            count($websiteIds),
            count($views),
            $primaryCode,
            (int) $primary['view_id']
        ));
    }

    private function ensureWebsite(RunContext $context, string $code, string $name, int $sortOrder): int
    {
        $profileCode = $context->profile->getCode();
        $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_WEBSITE, $code);
        if ($existing !== null) {
            return (int) $existing;
        }

        $website = $this->websiteFactory->create();
        $this->websiteResource->load($website, $code, 'code');
        if (!$website->getId()) {
            $website->setCode($code)->setName($name)->setSortOrder($sortOrder);
            $this->websiteResource->save($website);
            $this->createdWebsiteIds[(int) $website->getId()] = true;
        }
        $websiteId = (int) $website->getId();
        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_WEBSITE, (string) $websiteId, $code);

        return $websiteId;
    }

    private function ensureGroup(RunContext $context, string $code, string $name, int $websiteId, int $rootCategoryId): int
    {
        $profileCode = $context->profile->getCode();
        $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_STORE_GROUP, $code);
        if ($existing !== null) {
            return (int) $existing;
        }

        $group = $this->groupFactory->create();
        $group->setWebsiteId($websiteId)
            ->setName($name)
            ->setRootCategoryId($rootCategoryId)
            ->setCode($code);
        $this->groupResource->save($group);
        $groupId = (int) $group->getId();
        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_STORE_GROUP, (string) $groupId, $code);

        return $groupId;
    }

    /** @param array<string, mixed> $viewData */
    private function ensureView(
        RunContext $context,
        string $code,
        array $viewData,
        int $websiteId,
        int $groupId,
        OutputInterface $output
    ): int {
        $profileCode = $context->profile->getCode();
        $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_STORE_VIEW, $code);
        if ($existing !== null) {
            return (int) $existing;
        }

        $view = $this->storeFactory->create();
        $view->setCode($code)
            ->setName((string) ($viewData['name'] ?? $code))
            ->setWebsiteId($websiteId)
            ->setGroupId($groupId)
            ->setIsActive(1)
            ->setSortOrder((int) ($viewData['sort_order'] ?? 10));
        $this->storeResource->save($view);
        $viewId = (int) $view->getId();
        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_STORE_VIEW, (string) $viewId, $code);

        $this->applyViewConfig($viewId, $viewData, (string) ($viewData['name'] ?? $code), $output);

        return $viewId;
    }

    private function setGroupDefaultStore(int $groupId, int $viewId): void
    {
        $group = $this->groupFactory->create();
        $this->groupResource->load($group, $groupId);
        if ($group->getId() && (int) $group->getDefaultStoreId() !== $viewId) {
            $group->setDefaultStoreId($viewId);
            $this->groupResource->save($group);
        }
    }

    private function setWebsiteDefaultGroup(int $websiteId, int $groupId): void
    {
        $website = $this->websiteFactory->create();
        $this->websiteResource->load($website, $websiteId);
        if ($website->getId() && (int) $website->getDefaultGroupId() !== $groupId) {
            $website->setDefaultGroupId($groupId);
            $this->websiteResource->save($website);
        }
    }

    /**
     * Display currency at website scope. The base currency is a global setting (catalog prices are
     * global scope by default), so only default + allowed are written here; the exchange rate from
     * the base currency must come from config.json's `currency.rates` or the switcher throws.
     */
    private function applyWebsiteCurrency(int $websiteId, string $currency): void
    {
        if ($currency === '') {
            return;
        }
        $scope = ScopeInterface::SCOPE_WEBSITES;
        $this->configWriter->save('currency/options/default', $currency, $scope, $websiteId);
        $this->configWriter->save('currency/options/allow', $currency, $scope, $websiteId);
    }

    // ---------------------------------------------------------------- single-store shape

    /** @param array<string, mixed> $store */
    private function generateSingle(RunContext $context, array $store, OutputInterface $output): void
    {
        $profileCode = $context->profile->getCode();
        $viewCode = (string) ($store['view_code'] ?? $profileCode);
        $websiteId = (int) $this->storeManager->getDefaultStoreView()->getWebsiteId();

        // Idempotent: reuse an already-created store view.
        $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_STORE_VIEW, $viewCode);
        if ($existing !== null) {
            $view = $this->storeManager->getStore((int) $existing);
            $groupId = (int) $view->getStoreGroupId();
            $context->setStore(new StoreContext(
                $websiteId,
                $groupId,
                (int) $view->getId(),
                (int) $this->storeManager->getGroup($groupId)->getRootCategoryId(),
                [$websiteId],
                [(int) $view->getId() => (string) ($store['locale'] ?? '')]
            ));
            $this->storeManager->reinitStores();
            $this->hostMap->rebuild();
            $output->writeln(sprintf('  <comment>Store view "%s" already present.</comment>', $viewCode));
            return;
        }

        $rootCategoryId = $this->ensureRootCategory(
            $context,
            (string) ($store['root_category_name'] ?? $context->profile->getLabel()),
            $viewCode . '_root'
        );

        $groupId = $this->ensureGroup(
            $context,
            $viewCode . '_group',
            (string) ($store['group_name'] ?? $context->profile->getLabel()),
            $websiteId,
            $rootCategoryId
        );

        $view = $this->storeFactory->create();
        $view->setCode($viewCode)
            ->setName((string) ($store['view_name'] ?? $context->profile->getLabel()))
            ->setWebsiteId($websiteId)
            ->setGroupId($groupId)
            ->setIsActive(1)
            ->setSortOrder(10);
        $this->storeResource->save($view);
        $viewId = (int) $view->getId();
        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_STORE_VIEW, (string) $viewId, $viewCode);

        $this->setGroupDefaultStore($groupId, $viewId);

        // Refresh in-memory store list so config writes + later phases see the new view.
        $this->storeManager->reinitStores();

        $this->applyViewConfig($viewId, $store, (string) ($store['view_name'] ?? $context->profile->getLabel()), $output);

        $context->setStore(new StoreContext(
            $websiteId,
            $groupId,
            $viewId,
            $rootCategoryId,
            [$websiteId],
            [$viewId => (string) ($store['locale'] ?? '')]
        ));
        $this->hostMap->rebuild();
        $output->writeln(sprintf(
            '  <info>Store "%s" created (view %d, group %d, root category %d).</info>',
            $viewCode,
            $viewId,
            $groupId,
            $rootCategoryId
        ));
    }

    // ---------------------------------------------------------------- shared plumbing

    private function ensureRootCategory(RunContext $context, string $name, string $naturalKey): int
    {
        $profileCode = $context->profile->getCode();
        $existing = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_ROOT_CATEGORY, $naturalKey);
        if ($existing !== null) {
            return (int) $existing;
        }

        $rootCategoryId = $this->createRootCategory($name);
        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_ROOT_CATEGORY,
            (string) $rootCategoryId,
            $naturalKey
        );

        return $rootCategoryId;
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
            ->setAvailableSortBy(['position', 'name', 'price'])
            ->setDefaultSortBy('position');

        $saved = $this->categoryRepository->save($category);

        $expectedPath = '1/' . $saved->getId();
        if ($saved->getPath() !== $expectedPath) {
            $saved->setPath($expectedPath)->setLevel(1);
            $saved = $this->categoryRepository->save($saved);
        }

        return (int) $saved->getId();
    }

    /** @param array<string, mixed> $viewData */
    private function applyViewConfig(int $viewId, array $viewData, string $viewName, OutputInterface $output): void
    {
        $scope = ScopeInterface::SCOPE_STORES;
        $this->configWriter->save('general/store_information/name', $viewName, $scope, $viewId);

        if (($locale = (string) ($viewData['locale'] ?? '')) !== '') {
            $this->configWriter->save('general/locale/code', $locale, $scope, $viewId);
        }

        // Per-view display currency (e.g. PLN on the Polish view of a EUR website). Falls back to
        // the website's currency when absent. Needs a rate from the base currency in config.json.
        if (($currency = (string) ($viewData['currency'] ?? '')) !== '') {
            $this->configWriter->save('currency/options/default', $currency, $scope, $viewId);
            $this->configWriter->save('currency/options/allow', $currency, $scope, $viewId);
        }

        if (($host = (string) ($viewData['host'] ?? '')) !== '') {
            // Match the existing base URL's scheme so the subdomain doesn't end up mixed http/https.
            $scheme = parse_url((string) $this->storeManager->getDefaultStoreView()->getBaseUrl(), PHP_URL_SCHEME) ?: 'https';
            $base = $scheme . '://' . rtrim($host, '/') . '/';
            $this->configWriter->save('web/unsecure/base_url', $base, $scope, $viewId);
            $this->configWriter->save('web/secure/base_url', $base, $scope, $viewId);
        }

        $themeCode = (string) ($viewData['theme'] ?? '');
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
