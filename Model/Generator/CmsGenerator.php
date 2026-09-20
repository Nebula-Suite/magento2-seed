<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\Data\BlockInterfaceFactory;
use Magento\Cms\Api\Data\PageInterfaceFactory;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Store\Model\Store;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates CMS pages and blocks from the profile's cms.json, so the storefront has real content
 * surfaces (about pages, promo blocks). Idempotent by identifier; tracked for teardown.
 */
class CmsGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly PageInterfaceFactory $pageFactory,
        private readonly PageRepositoryInterface $pageRepository,
        private readonly BlockInterfaceFactory $blockFactory,
        private readonly BlockRepositoryInterface $blockRepository,
        private readonly EntityTracker $tracker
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
        $storeId = $storeCtx !== null ? $storeCtx->storeViewId : (int) Store::DEFAULT_STORE_ID;

        $createdPages = 0;
        foreach ($pages as $page) {
            $createdPages += $this->ensurePage($context, $page, $storeId, $output) ? 1 : 0;
        }

        $createdBlocks = 0;
        foreach ($blocks as $block) {
            $createdBlocks += $this->ensureBlock($context, $block, $storeId, $output) ? 1 : 0;
        }

        $output->writeln(sprintf('  <info>%d CMS pages, %d CMS blocks created.</info>', $createdPages, $createdBlocks));
    }

    /** @param array<string, mixed> $data */
    private function ensurePage(RunContext $context, array $data, int $storeId, OutputInterface $output): bool
    {
        $identifier = (string) ($data['identifier'] ?? '');
        if ($identifier === '') {
            return false;
        }

        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CMS_PAGE, $identifier) !== null) {
            return false;
        }

        $page = $this->pageFactory->create();
        $page->setIdentifier($identifier)
            ->setTitle((string) ($data['title'] ?? $identifier))
            ->setContent((string) ($data['content'] ?? ''))
            ->setContentHeading((string) ($data['content_heading'] ?? ($data['title'] ?? '')))
            ->setPageLayout((string) ($data['layout'] ?? '1column'))
            ->setIsActive(true)
            ->setData('stores', [$storeId]);

        try {
            $saved = $this->pageRepository->save($page);
        } catch (\Throwable $e) {
            $output->writeln(sprintf('  <comment>CMS page %s skipped: %s</comment>', $identifier, $e->getMessage()));
            return false;
        }

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_CMS_PAGE,
            (string) $saved->getId(),
            $identifier
        );

        return true;
    }

    /** @param array<string, mixed> $data */
    private function ensureBlock(RunContext $context, array $data, int $storeId, OutputInterface $output): bool
    {
        $identifier = (string) ($data['identifier'] ?? '');
        if ($identifier === '') {
            return false;
        }

        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CMS_BLOCK, $identifier) !== null) {
            return false;
        }

        $block = $this->blockFactory->create();
        $block->setIdentifier($identifier)
            ->setTitle((string) ($data['title'] ?? $identifier))
            ->setContent((string) ($data['content'] ?? ''))
            ->setIsActive(true)
            ->setData('stores', [$storeId]);

        try {
            $saved = $this->blockRepository->save($block);
        } catch (\Throwable $e) {
            $output->writeln(sprintf('  <comment>CMS block %s skipped: %s</comment>', $identifier, $e->getMessage()));
            return false;
        }

        $this->tracker->record(
            $context->runId,
            $profileCode,
            EntityTracker::TYPE_CMS_BLOCK,
            (string) $saved->getId(),
            $identifier
        );

        return true;
    }
}
