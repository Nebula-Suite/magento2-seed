<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Widget\Model\ResourceModel\Widget\Instance as InstanceResource;
use Magento\Widget\Model\Widget\InstanceFactory;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Widget instances from extras.widgets, placed on the home page of the profile's views: a CMS
 * static block widget (pointing at a seeded block) and a product widget. Runs after the cms phase
 * so the block exists. The theme id comes from the primary view's design config, since a widget
 * instance is bound to a theme. Tracked; the page rows cascade with the instance.
 */
class WidgetGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly InstanceFactory $instanceFactory,
        private readonly InstanceResource $instanceResource,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'widgets';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $widgets = (array) ($context->profile->get('extras', [])['widgets'] ?? []);
        if ($widgets === []) {
            $output->writeln('  <comment>No widget config; skipping.</comment>');
            return;
        }

        $store = $context->getStore();
        $viewIds = $store !== null ? array_keys($store->viewLocales) : [0];
        $themeId = (int) $this->scopeConfig->getValue(
            'design/theme/theme_id',
            ScopeInterface::SCOPE_STORES,
            $store?->storeViewId
        );
        if ($themeId < 1) {
            $output->writeln('  <comment>No theme resolved for the primary view; skipping widgets.</comment>');
            return;
        }

        $created = 0;
        foreach ($widgets as $widgetData) {
            $created += $this->ensureWidget($context, (array) $widgetData, $themeId, $viewIds, $output) ? 1 : 0;
        }

        $output->writeln(sprintf('  <info>%d widget instance(s).</info>', $created));
    }

    /**
     * @param array<string, mixed> $data
     * @param int[] $viewIds
     */
    private function ensureWidget(RunContext $context, array $data, int $themeId, array $viewIds, OutputInterface $output): bool
    {
        $title = (string) ($data['title'] ?? '');
        if ($title === '') {
            return false;
        }
        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_WIDGET, $title) !== null) {
            return false;
        }

        $kind = (string) ($data['kind'] ?? 'cms_block');
        if ($kind === 'cms_block') {
            $blockId = $this->tracker->findEntityId($profileCode, EntityTracker::TYPE_CMS_BLOCK, (string) ($data['block'] ?? ''));
            if ($blockId === null) {
                $output->writeln(sprintf('  <comment>Widget "%s" skipped: block %s not tracked.</comment>', $title, $data['block'] ?? '?'));
                return false;
            }
            $type = \Magento\Cms\Block\Widget\Block::class;
            $template = 'widget/static_block/default.phtml';
            $parameters = ['block_id' => (string) $blockId];
        } else {
            $type = \Magento\Catalog\Block\Product\Widget\NewWidget::class;
            $template = 'product/widget/new/content/new_grid.phtml';
            $parameters = ['display_type' => 'all_products', 'products_count' => '4', 'show_pager' => '0'];
        }

        $instance = $this->instanceFactory->create();
        $instance->setType($type)
            ->setCode($kind === 'cms_block' ? 'cms_static_block' : 'new_products')
            ->setThemeId($themeId)
            ->setTitle($title)
            ->setStoreIds($viewIds)
            ->setWidgetParameters($parameters)
            ->setSortOrder(0)
            ->setPageGroups([[
                'page_group' => 'pages',
                'pages' => [
                    'page_id' => 0,
                    'layout_handle' => 'cms_index_index',
                    'for' => 'all',
                    'block' => 'content',
                    'template' => $template,
                ],
            ]]);
        $this->instanceResource->save($instance);

        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_WIDGET, (string) $instance->getId(), $title);

        return true;
    }
}
