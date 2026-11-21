<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterface;
use Magento\Cms\Api\Data\BlockInterfaceFactory;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\Data\PageInterfaceFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use Siteation\Seed\Model\Media\ContentAssetLookupGuard;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\ContentHash;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates CMS pages and blocks from the profile's cms.json, so the storefront has real content
 * surfaces (about pages, promo blocks). Matched by identifier. A re-run brings a page or block it
 * created up to cms.json while its seeded fields (title, content, heading, layout, meta) still hash
 * to what the seed last wrote, and leaves it alone once someone edited one of them (see
 * ContentHash). Status and store assignment are never rewritten. `seed:generate --fresh` cleans
 * the profile first and so recreates everything. Tracked for teardown.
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

    private const PAGE_DEFAULT_LAYOUT = '1column';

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
        $viewLocales = $storeCtx?->viewLocales ?? [];
        // Every run view, so a view the seed adds never falls back to Magento's tagless default 404.
        $defaultStores = match (true) {
            $storeCtx === null => [(int) Store::DEFAULT_STORE_ID],
            $viewLocales !== [] => array_map('intval', array_keys($viewLocales)),
            default => [$storeCtx->storeViewId],
        };

        $pageCounts = ['created' => 0, 'updated' => 0, 'kept' => 0];
        foreach ($pages as $page) {
            foreach ($this->variants((array) $page, $viewLocales, $defaultStores) as [$data, $stores, $key]) {
                $result = $this->ensurePage($context, $data, $stores, $key, $output);
                if ($result !== null) {
                    $pageCounts[$result]++;
                }
            }
        }

        $blockCounts = ['created' => 0, 'updated' => 0, 'kept' => 0];
        foreach ($blocks as $block) {
            foreach ($this->variants((array) $block, $viewLocales, $defaultStores) as [$data, $stores, $key]) {
                $result = $this->ensureBlock($context, $data, $stores, $key, $output);
                if ($result !== null) {
                    $blockCounts[$result]++;
                }
            }
        }

        $output->writeln(sprintf(
            '  <info>CMS pages: %d created, %d updated, %d kept. CMS blocks: %d created, %d updated, %d kept.</info>',
            $pageCounts['created'],
            $pageCounts['updated'],
            $pageCounts['kept'],
            $blockCounts['created'],
            $blockCounts['updated'],
            $blockCounts['kept']
        ));
    }

    /**
     * Hash of the seed owned fields a page holds now, comparable with the hash the tracker keeps.
     *
     * @param PageInterface $page
     * @return string
     */
    public static function pageHash(PageInterface $page): string
    {
        return ContentHash::of([
            'title' => $page->getTitle(),
            'content' => $page->getContent(),
            'content_heading' => $page->getContentHeading(),
            'layout' => $page->getPageLayout(),
            'meta_title' => $page->getMetaTitle(),
            'meta_description' => $page->getMetaDescription(),
            'meta_keywords' => $page->getMetaKeywords(),
        ]);
    }

    /**
     * @param BlockInterface $block
     * @return string hash of the seed owned fields the block holds now
     */
    public static function blockHash(BlockInterface $block): string
    {
        return ContentHash::of(['title' => $block->getTitle(), 'content' => $block->getContent()]);
    }

    /**
     * Adds run views a tracked page or block is missing, so views added after the first run get it too.
     * Never removes a view: an owner may have assigned more.
     *
     * @param \Magento\Framework\Model\AbstractModel $entity
     * @param int[] $storeIds
     * @param callable $save
     * @return void
     */
    private function widenStores(\Magento\Framework\Model\AbstractModel $entity, array $storeIds, callable $save): void
    {
        $current = array_map('intval', (array) $entity->getData('store_id'));
        if (in_array((int) Store::DEFAULT_STORE_ID, $current, true)) {
            return;
        }
        $missing = array_diff($storeIds, $current);
        if ($missing === []) {
            return;
        }
        $entity->setData('stores', array_values(array_unique(array_merge($current, $missing))));
        $this->guard->run($save);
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
     * @return string|null 'created', 'updated', 'kept' (current or edited), or null when skipped.
     */
    private function ensurePage(RunContext $context, array $data, array $storeIds, string $naturalKey, OutputInterface $output): ?string
    {
        $identifier = (string) ($data['identifier'] ?? '');
        if ($identifier === '') {
            return null;
        }

        $profileCode = $context->profile->getCode();
        $fields = $this->pageFields($data, $identifier);
        $shipped = ContentHash::of($fields);
        $trackedId = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CMS_PAGE, $naturalKey);
        if ($trackedId !== null) {
            try {
                $page = $this->pageRepository->getById($trackedId);
            } catch (NoSuchEntityException) {
                $page = null;
            }
            if ($page !== null) {
                $this->widenStores($page, $storeIds, fn () => $this->pageRepository->save($page));
                $current = self::pageHash($page);
                $decision = $this->decide($profileCode, EntityTracker::TYPE_CMS_PAGE, $naturalKey, $current, $shipped);
                if ($decision !== ContentHash::UPDATE) {
                    $this->reportEdited($decision, 'page', $naturalKey, $output);

                    return 'kept';
                }
                $this->fillPage($page, $fields, true);

                return $this->savePage($context, $page, $naturalKey, $shipped, false, $output);
            }
        }
        $page = $this->pageFactory->create();
        $page->setIdentifier($identifier)
            ->setIsActive(true)
            ->setData('stores', $storeIds);
        $this->fillPage($page, $fields, false);

        return $this->savePage($context, $page, $naturalKey, $shipped, true, $output);
    }

    /**
     * The page fields the seed owns, normalized the way they are written and hashed.
     *
     * @param array<string, mixed> $data
     * @param string $identifier
     * @return array<string, string>
     */
    private function pageFields(array $data, string $identifier): array
    {
        $fields = [
            'title' => (string) ($data['title'] ?? $identifier),
            'content' => (string) ($data['content'] ?? ''),
            'content_heading' => (string) ($data['content_heading'] ?? ($data['title'] ?? '')),
            'layout' => (string) ($data['layout'] ?? self::PAGE_DEFAULT_LAYOUT),
        ];
        foreach (array_keys(self::PAGE_META_SETTERS) as $field) {
            $fields[$field] = (string) ($data[$field] ?? '');
        }

        return $fields;
    }

    /**
     * @param PageInterface $page
     * @param array<string, string> $fields from pageFields()
     * @param bool $clearMeta whether an absent meta field empties a value an earlier seed wrote
     */
    private function fillPage(PageInterface $page, array $fields, bool $clearMeta): void
    {
        $page->setTitle($fields['title'])
            ->setContent($fields['content'])
            ->setContentHeading($fields['content_heading'])
            ->setPageLayout($fields['layout']);

        foreach (self::PAGE_META_SETTERS as $field => $setter) {
            if ($fields[$field] !== '' || $clearMeta) {
                $page->{$setter}($fields[$field]);
            }
        }
    }

    /**
     * @param RunContext $context
     * @param PageInterface $page
     * @param string $naturalKey
     * @param string $hash content hash of what the page holds after the save
     * @param bool $create whether this is a new page that still needs tracking
     * @param OutputInterface $output
     * @return string|null 'created' or 'updated', null when the save failed
     */
    private function savePage(
        RunContext $context,
        PageInterface $page,
        string $naturalKey,
        string $hash,
        bool $create,
        OutputInterface $output
    ): ?string {
        try {
            $saved = $this->guard->run(fn () => $this->pageRepository->save($page));
        } catch (\Throwable $e) {
            $output->writeln(sprintf('  <comment>CMS page %s skipped: %s</comment>', $page->getIdentifier(), $e->getMessage()));
            return null;
        }

        $profileCode = $context->profile->getCode();
        if ($create) {
            $this->tracker->record(
                $context->runId,
                $profileCode,
                EntityTracker::TYPE_CMS_PAGE,
                (string) $saved->getId(),
                $naturalKey
            );
        }
        $this->tracker->saveContentHash($profileCode, EntityTracker::TYPE_CMS_PAGE, $naturalKey, $hash);

        return $create ? 'created' : 'updated';
    }

    /**
     * Names a page or block that stays as it is because it differs from what the seed wrote.
     *
     * @param string $decision a ContentHash constant
     * @param string $kind page or block
     * @param string $naturalKey
     * @param OutputInterface $output
     */
    private function reportEdited(string $decision, string $kind, string $naturalKey, OutputInterface $output): void
    {
        if ($decision === ContentHash::MERCHANT) {
            $output->writeln(sprintf('  <comment>CMS %s %s kept: edited since the seed wrote it.</comment>', $kind, $naturalKey));
        }
    }

    /**
     * Applies the ContentHash decision's bookkeeping and returns it.
     *
     * @param string $profileCode
     * @param string $type
     * @param string $naturalKey
     * @param string $current hash of the entity's seeded fields now
     * @param string $shipped hash of the fields cms.json ships now
     * @return string a ContentHash constant
     */
    private function decide(string $profileCode, string $type, string $naturalKey, string $current, string $shipped): string
    {
        $decision = ContentHash::decide($this->tracker->contentHash($profileCode, $type, $naturalKey), $current, $shipped);
        if ($decision === ContentHash::ADOPT) {
            $this->tracker->saveContentHash($profileCode, $type, $naturalKey, $shipped);
        }

        return $decision;
    }

    /**
     * @param array<string, mixed> $data
     * @param int[] $storeIds
     * @return string|null 'created', 'updated', 'kept' (current or edited), or null when skipped.
     */
    private function ensureBlock(RunContext $context, array $data, array $storeIds, string $naturalKey, OutputInterface $output): ?string
    {
        $identifier = (string) ($data['identifier'] ?? '');
        if ($identifier === '') {
            return null;
        }

        $profileCode = $context->profile->getCode();
        $title = (string) ($data['title'] ?? $identifier);
        $content = (string) ($data['content'] ?? '');
        $shipped = ContentHash::of(['title' => $title, 'content' => $content]);
        $create = true;
        $trackedId = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CMS_BLOCK, $naturalKey);
        $block = null;
        if ($trackedId !== null) {
            try {
                $block = $this->blockRepository->getById($trackedId);
            } catch (NoSuchEntityException) {
                $block = null;
            }
        }
        if ($block !== null) {
            $this->widenStores($block, $storeIds, fn () => $this->blockRepository->save($block));
            $current = self::blockHash($block);
            $decision = $this->decide($profileCode, EntityTracker::TYPE_CMS_BLOCK, $naturalKey, $current, $shipped);
            if ($decision !== ContentHash::UPDATE) {
                $this->reportEdited($decision, 'block', $naturalKey, $output);

                return 'kept';
            }
            $create = false;
        } else {
            $block = $this->blockFactory->create();
            $block->setIdentifier($identifier)
                ->setIsActive(true)
                ->setData('stores', $storeIds)
                ->setData('store_id', $storeIds);
        }
        $block->setTitle($title)->setContent($content);

        try {
            $saved = $this->guard->run(fn () => $this->blockRepository->save($block));
        } catch (\Throwable $e) {
            $output->writeln(sprintf('  <comment>CMS block %s skipped: %s</comment>', $identifier, $e->getMessage()));
            return null;
        }

        if ($create) {
            $this->tracker->record(
                $context->runId,
                $profileCode,
                EntityTracker::TYPE_CMS_BLOCK,
                (string) $saved->getId(),
                $naturalKey
            );
        }
        $this->tracker->saveContentHash($profileCode, EntityTracker::TYPE_CMS_BLOCK, $naturalKey, $shipped);

        return $create ? 'created' : 'updated';
    }
}
