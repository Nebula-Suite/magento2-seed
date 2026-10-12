<?php

declare(strict_types=1);

namespace Siteation\Seed\Plugin;

use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Siteation\Seed\Model\Generator\CmsGenerator;
use Siteation\Seed\Model\Run\RunContext;
use Siteation\Seed\Model\Tracking\EntityTracker;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Entity ids differ on every install, so the seeded CMS pages cannot carry literal ids. They carry
 * references instead, resolved here once categories, products and attribute options exist:
 * "@category:<url_key path>" and "@product:<sku>" (quoted, replaced by the id) and
 * "@option:<attribute code>:<label>" (bare, replaced by the option id).
 * A reference that does not resolve aborts the seed run.
 * When the seed wrote the unresolved content (its content hash still matches), the hash is moved
 * to the resolved content, so a re-seed does not mistake the resolution for a merchant edit.
 */
class ResolveCmsReferences
{
    private const ID_PATTERN = '/"@(category|product):([^"]+)"/';
    private const OPTION_PATTERN = '/@option:([a-z_]+):([^&"}\s]+)/';

    /**
     * @param EntityTracker $tracker
     * @param PageRepositoryInterface $pageRepository
     * @param BlockRepositoryInterface $blockRepository
     * @param ResourceConnection $resource
     * @param string[] $profiles Codes of the seed profiles this plugin applies to
     */
    public function __construct(
        private readonly EntityTracker $tracker,
        private readonly PageRepositoryInterface $pageRepository,
        private readonly BlockRepositoryInterface $blockRepository,
        private readonly ResourceConnection $resource,
        private readonly array $profiles = []
    ) {
    }

    /**
     * @param CmsGenerator $subject
     * @param mixed $result
     * @param RunContext $context
     * @param OutputInterface $output
     * @return mixed
     */
    public function afterGenerate(
        CmsGenerator $subject,
        mixed $result,
        RunContext $context,
        OutputInterface $output
    ): mixed {
        $profile = $context->profile->getCode();
        if (!in_array($profile, $this->profiles, true)) {
            return $result;
        }

        $resolved = 0;
        foreach ($this->tracker->entriesOfType($profile, EntityTracker::TYPE_CMS_PAGE) as $entry) {
            $page = $this->pageRepository->getById((int) $entry['entity_id']);
            $content = (string) $page->getContent();
            if (!$this->hasReference($content)) {
                continue;
            }

            $ours = $this->tracker->contentHash($profile, EntityTracker::TYPE_CMS_PAGE, $entry['natural_key'])
                === CmsGenerator::pageHash($page);
            $page->setContent($this->resolve($content, 'page ' . $page->getIdentifier(), $profile));
            $this->pageRepository->save($page);
            if ($ours) {
                $this->tracker->saveContentHash(
                    $profile,
                    EntityTracker::TYPE_CMS_PAGE,
                    $entry['natural_key'],
                    CmsGenerator::pageHash($page)
                );
            }
            $resolved++;
        }

        foreach ($this->tracker->entriesOfType($profile, EntityTracker::TYPE_CMS_BLOCK) as $entry) {
            $block = $this->blockRepository->getById((int) $entry['entity_id']);
            $content = (string) $block->getContent();
            if (!$this->hasReference($content)) {
                continue;
            }

            $ours = $this->tracker->contentHash($profile, EntityTracker::TYPE_CMS_BLOCK, $entry['natural_key'])
                === CmsGenerator::blockHash($block);
            $block->setContent($this->resolve($content, 'block ' . $block->getIdentifier(), $profile));
            $this->blockRepository->save($block);
            if ($ours) {
                $this->tracker->saveContentHash(
                    $profile,
                    EntityTracker::TYPE_CMS_BLOCK,
                    $entry['natural_key'],
                    CmsGenerator::blockHash($block)
                );
            }
            $resolved++;
        }

        $output->writeln(sprintf('  <info>%d CMS pages and blocks with references resolved.</info>', $resolved));

        return $result;
    }

    /**
     * @param string $content
     * @return bool
     */
    private function hasReference(string $content): bool
    {
        return str_contains($content, '@category:') || str_contains($content, '@product:')
            || str_contains($content, '@option:');
    }

    /**
     * @param string $content
     * @param string $label Page or block identifier, for the error on an unresolved reference.
     * @param string $profile Seed profile code the referenced entities were tracked under.
     * @return string
     * @throws LocalizedException When a reference does not resolve, so the seed run fails.
     */
    private function resolve(string $content, string $label, string $profile): string
    {
        $missing = [];
        $content = (string) preg_replace_callback(
            self::ID_PATTERN,
            function (array $match) use (&$missing, $profile): string {
                $id = $match[1] === 'category'
                    ? $this->tracker->findEntityId($profile, EntityTracker::TYPE_CATEGORY, '/' . $match[2])
                    : $this->tracker->findEntityId($profile, EntityTracker::TYPE_PRODUCT, $match[2]);

                return $this->idOrCollect($id, $match[0], $missing);
            },
            $content
        );

        $content = (string) preg_replace_callback(
            self::OPTION_PATTERN,
            function (array $match) use (&$missing): string {
                return $this->idOrCollect(
                    $this->optionId($match[1], urldecode($match[2])),
                    $match[0],
                    $missing
                );
            },
            $content
        );

        if ($missing !== []) {
            throw new LocalizedException(
                __('CMS %1: unresolved references: %2', $label, implode(', ', $missing))
            );
        }

        return $content;
    }

    /**
     * @param string|null $id
     * @param string $reference
     * @param string[] $missing Collects references that did not resolve.
     * @return string
     */
    private function idOrCollect(?string $id, string $reference, array &$missing): string
    {
        if ($id === null || $id === '') {
            $missing[] = trim($reference, '"');
            return $reference;
        }

        return $id;
    }

    /**
     * @param string $attributeCode
     * @param string $label
     * @return string|null
     */
    private function optionId(string $attributeCode, string $label): ?string
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['o' => $this->resource->getTableName('eav_attribute_option')], ['option_id'])
            ->join(
                ['a' => $this->resource->getTableName('eav_attribute')],
                'a.attribute_id = o.attribute_id AND a.attribute_code = ' . $connection->quote($attributeCode)
                    . ' AND a.entity_type_id = (SELECT entity_type_id FROM '
                    . $this->resource->getTableName('eav_entity_type') . " WHERE entity_type_code = 'catalog_product')",
                []
            )
            ->join(
                ['v' => $this->resource->getTableName('eav_attribute_option_value')],
                'v.option_id = o.option_id AND v.store_id = 0',
                []
            )
            ->where('v.value = ?', $label);

        $id = $connection->fetchOne($select);

        return $id === false ? null : (string) $id;
    }
}
