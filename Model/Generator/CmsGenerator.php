<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterfaceFactory;
use Magento\Cms\Api\Data\PageInterfaceFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use Siteation\Seed\Model\Media\ContentAssetLookupGuard;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates CMS pages and blocks from the profile's cms.json, so the storefront has real content
 * surfaces (about pages, promo blocks). Matched by identifier: a re-run overwrites
 * the pages and blocks it owns, even when a merchant edited them. Tracked for teardown.
 *
 * An entry may carry `"translations": {"nl_NL": {title, content, content_heading?}, ...}`. Store
 * views are then grouped by locale: each translated locale gets its own row (same identifier,
 * assigned to exactly those views), and the base entry covers the views whose locale has no
 * translation. Without translations the entry attaches to the primary view, as before.
 */
class CmsGenerator implements GeneratorInterface
{
    /** Optional page fields, written only when the entry carries them. */
    private const PAGE_META_SETTERS = [
        'meta_title' => 'setMetaTitle',
        'meta_description' => 'setMetaDescription',
        'meta_keywords' => 'setMetaKeywords',
    ];

    public function __construct(
        private readonly PageInterfaceFactory $pageFactory,
        private readonly PageRepositoryInterface $pageRepository,
        private readonly BlockInterfaceFactory $blockFactory,
        private readonly BlockRepositoryInterface $blockRepository,
        private readonly EntityTracker $tracker,
        private readonly ContentAssetLookupGuard $guard
    ) {
    }

    public function label(): string
    {
        return 'cms';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = $context->profile->get('cms', []);
        $pages = is_array($config['pages'] ?? null) ? $config['pages'] : [];
        $blocks = is_array($config['blocks'] ?? null) ? $config['blocks'] : [];

        if ($pages === [] && $blocks === []) {
            $output->writeln('  <comment>No CMS config; skipping cms.</comment>');
            return;
        }

        $storeCtx = $context->getStore();
        $defaultStores = [$storeCtx !== null ? $storeCtx->storeViewId : (int) Store::DEFAULT_STORE_ID];
        $viewLocales = $storeCtx?->viewLocales ?? [];

        $pageCounts = ['created' => 0, 'updated' => 0];
        foreach ($pages as $page) {
            foreach ($this->variants((array) $page, $viewLocales, $defaultStores) as [$data, $stores, $key]) {
                $result = $this->ensurePage($context, $data, $stores, $key, $output);
                if ($result !== null) {
                    $pageCounts[$result]++;
                }
            }
        }

        $blockCounts = ['created' => 0, 'updated' => 0];
        foreach ($blocks as $block) {
            foreach ($this->variants((array) $block, $viewLocales, $defaultStores) as [$data, $stores, $key]) {
                $result = $this->ensureBlock($context, $data, $stores, $key, $output);
                if ($result !== null) {
                    $blockCounts[$result]++;
                }
            }
        }

        $output->writeln(sprintf(
            '  <info>CMS pages: %d created, %d updated. CMS blocks: %d created, %d updated.</info>',
            $pageCounts['created'],
            $pageCounts['updated'],
            $blockCounts['created'],
            $blockCounts['updated']
        ));
    }

    /**
     * Splits an entry into (data, storeIds, naturalKey) variants: one per translated locale plus
     * the base entry for the remaining views.
     *
     * @param array<string, mixed> $entry
     * @param array<int, string> $viewLocales
     * @param int[] $defaultStores
     * @return array<int, array{0: array<string, mixed>, 1: int[], 2: string}>
     */
    private function variants(array $entry, array $viewLocales, array $defaultStores): array
    {
        $identifier = (string) ($entry['identifier'] ?? '');
        $translations = (array) ($entry['translations'] ?? []);
        unset($entry['translations']);

        if ($translations === [] || $viewLocales === []) {
            return [[$entry, $defaultStores, $identifier]];
        }

        $byLocale = [];
        foreach ($viewLocales as $viewId => $locale) {
            $byLocale[$locale][] = (int) $viewId;
        }

        $variants = [];
        $baseViews = [];
        foreach ($byLocale as $locale => $viewIds) {
            $localized = (array) ($translations[$locale] ?? []);
            if ($localized === []) {
                $baseViews = array_merge($baseViews, $viewIds);
                continue;
            }
            $variants[] = [array_merge($entry, $localized), $viewIds, $identifier . ':' . $locale];
        }

        // The base entry covers every view without a translation of its own.
        array_unshift($variants, [$entry, $baseViews !== [] ? $baseViews : $defaultStores, $identifier]);

        return $variants;
    }

    /**
     * @param array<string, mixed> $data
     * @param int[] $storeIds
     * @return string|null 'created', 'updated', or null when skipped.
     */
    private function ensurePage(RunContext $context, array $data, array $storeIds, string $naturalKey, OutputInterface $output): ?string
    {
        $identifier = (string) ($data['identifier'] ?? '');
        if ($identifier === '') {
            return null;
        }

        $profileCode = $context->profile->getCode();
        $page = null;
        $trackedId = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CMS_PAGE, $naturalKey);
        if ($trackedId !== null) {
            try {
                $page = $this->pageRepository->getById($trackedId);
            } catch (NoSuchEntityException) {
                $trackedId = null;
            }
        }
        $page ??= $this->pageFactory->create();
        $page->setIdentifier($identifier)
            ->setTitle((string) ($data['title'] ?? $identifier))
            ->setContent((string) ($data['content'] ?? ''))
            ->setContentHeading((string) ($data['content_heading'] ?? ($data['title'] ?? '')))
            ->setPageLayout((string) ($data['layout'] ?? '1column'))
            ->setIsActive(true)
            ->setData('stores', $storeIds);

        foreach (self::PAGE_META_SETTERS as $field => $setter) {
            if (isset($data[$field])) {
                $page->{$setter}((string) $data[$field]);
            }
        }

        try {
            $saved = $this->guard->run(fn () => $this->pageRepository->save($page));
        } catch (\Throwable $e) {
            $output->writeln(sprintf('  <comment>CMS page %s skipped: %s</comment>', $identifier, $e->getMessage()));
            return null;
        }

        if ($trackedId !== null) {
            return 'updated';
        }

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_CMS_PAGE,
            (string) $saved->getId(),
            $naturalKey
        );

        return 'created';
    }

    /**
     * @param array<string, mixed> $data
     * @param int[] $storeIds
     * @return string|null 'created', 'updated', or null when skipped.
     */
    private function ensureBlock(RunContext $context, array $data, array $storeIds, string $naturalKey, OutputInterface $output): ?string
    {
        $identifier = (string) ($data['identifier'] ?? '');
        if ($identifier === '') {
            return null;
        }

        $profileCode = $context->profile->getCode();
        $block = null;
        $trackedId = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CMS_BLOCK, $naturalKey);
        if ($trackedId !== null) {
            try {
                $block = $this->blockRepository->getById($trackedId);
            } catch (NoSuchEntityException) {
                $trackedId = null;
            }
        }
        $block ??= $this->blockFactory->create();
        $block->setIdentifier($identifier)
            ->setTitle((string) ($data['title'] ?? $identifier))
            ->setContent((string) ($data['content'] ?? ''))
            ->setIsActive(true)
            ->setData('stores', $storeIds);

        try {
            $saved = $this->guard->run(fn () => $this->blockRepository->save($block));
        } catch (\Throwable $e) {
            $output->writeln(sprintf('  <comment>CMS block %s skipped: %s</comment>', $identifier, $e->getMessage()));
            return null;
        }

        if ($trackedId !== null) {
            return 'updated';
        }

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_CMS_BLOCK,
            (string) $saved->getId(),
            $naturalKey
        );

        return 'created';
    }
}
