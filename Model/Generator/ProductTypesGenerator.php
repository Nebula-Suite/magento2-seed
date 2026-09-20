<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Magento\Bundle\Api\Data\LinkInterfaceFactory as BundleLinkFactory;
use Magento\Bundle\Api\Data\OptionInterfaceFactory as BundleOptionFactory;
use Magento\Catalog\Api\CategoryLinkManagementInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\Data\ProductLinkInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Downloadable\Api\Data\LinkInterfaceFactory as DownloadableLinkFactory;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\App\DeploymentConfig;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The product types the catalog phase does not build: virtual, downloadable, grouped and bundle,
 * from extras.product_types. Grouped and bundle products compose the profile's own simple products,
 * so they are created after the catalog phase and tracked as ordinary products (children are
 * tracked earlier, so newest-first teardown removes the composite first).
 */
class ProductTypesGenerator implements GeneratorInterface
{
    public function __construct(
        private readonly ProductInterfaceFactory $productFactory,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly CategoryLinkManagementInterface $categoryLinkManagement,
        private readonly ProductLinkInterfaceFactory $productLinkFactory,
        private readonly DownloadableLinkFactory $downloadableLinkFactory,
        private readonly BundleOptionFactory $bundleOptionFactory,
        private readonly BundleLinkFactory $bundleLinkFactory,
        private readonly EavConfig $eavConfig,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly EntityTracker $tracker
    ) {
    }

    public function label(): string
    {
        return 'product-types';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $config = (array) ($context->profile->get('extras', [])['product_types'] ?? []);
        if ($config === []) {
            $output->writeln('  <comment>No product type config; skipping.</comment>');
            return;
        }

        $profileCode = $context->profile->getCode();
        $simples = $this->simpleSkus($profileCode);
        if ($simples === []) {
            $output->writeln('  <comment>No simple products to build on; skipping.</comment>');
            return;
        }

        $store = $context->getStore();
        $websiteIds = $store?->allWebsiteIds() ?? [1];
        $categoryId = $this->firstCategoryId($profileCode);
        $random = $context->sub('product-types');
        $created = ['virtual' => 0, 'downloadable' => 0, 'grouped' => 0, 'bundle' => 0];

        for ($i = 1; $i <= (int) ($config['virtual'] ?? 0); $i++) {
            $created['virtual'] += $this->ensureProduct(
                $context,
                sprintf('sd-%s-virtual-%d', $profileCode, $i),
                'QA Care Plan ' . $i,
                'virtual',
                (float) $random->range(9, 49),
                $websiteIds,
                $categoryId
            ) ? 1 : 0;
        }

        $downloadDomain = $this->downloadableDomain();
        if ($downloadDomain === null && (int) ($config['downloadable'] ?? 0) > 0) {
            $output->writeln(
                '  <comment>No downloadable_domains in env.php; skipping downloadable products. '
                . 'Add one with bin/magento downloadable:domains:add.</comment>'
            );
        }

        for ($i = 1; $downloadDomain !== null && $i <= (int) ($config['downloadable'] ?? 0); $i++) {
            $created['downloadable'] += $this->ensureProduct(
                $context,
                sprintf('sd-%s-download-%d', $profileCode, $i),
                'QA Digital Guide ' . $i,
                'downloadable',
                (float) $random->range(5, 29),
                $websiteIds,
                $categoryId,
                function (Product $product) use ($i, $downloadDomain): void {
                    $link = $this->downloadableLinkFactory->create();
                    $link->setTitle('Guide download');
                    $link->setPrice(0.0);
                    $link->setLinkType('url');
                    $link->setLinkUrl(sprintf('https://%s/qa-guide-%d.pdf', $downloadDomain, $i));
                    $link->setNumberOfDownloads(0);
                    $link->setIsShareable(2);
                    $link->setSortOrder(1);
                    $product->setData('links_purchased_separately', 0);
                    $product->setData('links_title', 'Downloads');
                    $product->getExtensionAttributes()->setDownloadableProductLinks([$link]);
                }
            ) ? 1 : 0;
        }

        for ($i = 1; $i <= (int) ($config['grouped'] ?? 0); $i++) {
            $children = array_slice($simples, ($i - 1) * 2, 3);
            $created['grouped'] += $this->ensureProduct(
                $context,
                $sku = sprintf('sd-%s-grouped-%d', $profileCode, $i),
                'QA Starter Set ' . $i,
                'grouped',
                0.0,
                $websiteIds,
                $categoryId,
                function (Product $product) use ($sku, $children): void {
                    $links = [];
                    foreach ($children as $position => $childSku) {
                        $link = $this->productLinkFactory->create();
                        $link->setSku($sku)
                            ->setLinkedProductSku($childSku)
                            ->setLinkType('associated')
                            ->setPosition($position + 1);
                        $link->getExtensionAttributes()->setQty(1);
                        $links[] = $link;
                    }
                    $product->setProductLinks($links);
                }
            ) ? 1 : 0;
        }

        for ($i = 1; $i <= (int) ($config['bundle'] ?? 0); $i++) {
            // Children from the tail of the catalog: the MSI phase assigns the first products to
            // extra sources, and a ship-together bundle refuses multi-source children.
            $children = array_slice($simples, -2 - ($i - 1) * 2, 2);
            $created['bundle'] += $this->ensureProduct(
                $context,
                sprintf('sd-%s-bundle-%d', $profileCode, $i),
                'QA Gift Bundle ' . $i,
                'bundle',
                0.0,
                $websiteIds,
                $categoryId,
                function (Product $product) use ($children): void {
                    // Dynamic price, SKU and weight: the bundle derives everything from its picks.
                    $product->setData('price_type', 0);
                    $product->setData('sku_type', 0);
                    $product->setData('weight_type', 0);
                    $product->setData('price_view', 0);
                    $product->setData('shipment_type', 1);

                    $links = [];
                    foreach ($children as $n => $childSku) {
                        $link = $this->bundleLinkFactory->create();
                        $link->setSku($childSku);
                        $link->setQty(1.0);
                        $link->setIsDefault($n === 0);
                        $link->setPrice(0.0);
                        $link->setPriceType(0);
                        $links[] = $link;
                    }
                    $option = $this->bundleOptionFactory->create();
                    $option->setTitle('Pick your item');
                    $option->setType('select');
                    $option->setRequired(true);
                    $option->setPosition(1);
                    $option->setProductLinks($links);
                    $product->getExtensionAttributes()->setBundleProductOptions([$option]);
                }
            ) ? 1 : 0;
        }

        $output->writeln(sprintf(
            '  <info>%d virtual, %d downloadable, %d grouped, %d bundle product(s) created.</info>',
            $created['virtual'],
            $created['downloadable'],
            $created['grouped'],
            $created['bundle']
        ));
    }

    /**
     * @param int[] $websiteIds
     * @param callable(Product): void|null $decorate type-specific wiring, applied before save
     */
    private function ensureProduct(
        RunContext $context,
        string $sku,
        string $name,
        string $typeId,
        float $price,
        array $websiteIds,
        ?int $categoryId,
        ?callable $decorate = null
    ): bool {
        $profileCode = $context->profile->getCode();
        if ($this->tracker->findEntityId($profileCode, EntityTracker::TYPE_PRODUCT, $sku) !== null) {
            return false;
        }

        /** @var Product $product */
        $product = $this->productFactory->create();
        $product->setSku($sku)
            ->setName($name)
            ->setData('url_key', $sku)
            ->setAttributeSetId((int) $this->eavConfig->getEntityType(Product::ENTITY)->getDefaultAttributeSetId())
            ->setTypeId($typeId)
            ->setStatus(Status::STATUS_ENABLED)
            ->setVisibility(Visibility::VISIBILITY_BOTH)
            ->setWebsiteIds($websiteIds);

        if (in_array($typeId, ['virtual', 'downloadable'], true)) {
            $product->setPrice($price);
            $product->setStockData(['use_config_manage_stock' => 0, 'manage_stock' => 0, 'is_in_stock' => 1]);
        } else {
            // Grouped and bundle stock and price derive from the children.
            $product->setStockData(['use_config_manage_stock' => 0, 'manage_stock' => 0, 'is_in_stock' => 1]);
        }

        if ($decorate !== null) {
            $decorate($product);
        }

        $saved = $this->productRepository->save($product);
        if ($categoryId !== null) {
            $this->categoryLinkManagement->assignProductToCategories($sku, [$categoryId]);
        }
        $this->tracker->record($context->runId, $profileCode, EntityTracker::TYPE_PRODUCT, (string) $saved->getId(), $sku);

        return true;
    }

    /** Downloadable link URLs must use a whitelisted domain, so take the install's first one. */
    private function downloadableDomain(): ?string
    {
        $domains = (array) $this->deploymentConfig->get('downloadable_domains');

        return $domains !== [] ? (string) reset($domains) : null;
    }

    /** @return string[] skus of the profile's simple products, in creation order */
    private function simpleSkus(string $profileCode): array
    {
        $skus = [];
        foreach ($this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_PRODUCT) as $entry) {
            try {
                if ($this->productRepository->get($entry['natural_key'])->getTypeId() === 'simple') {
                    $skus[] = $entry['natural_key'];
                }
            } catch (\Throwable) {
            }
        }

        return $skus;
    }

    private function firstCategoryId(string $profileCode): ?int
    {
        $categories = $this->tracker->entriesOfType($profileCode, EntityTracker::TYPE_CATEGORY);

        return $categories !== [] ? (int) $categories[0]['entity_id'] : null;
    }
}
