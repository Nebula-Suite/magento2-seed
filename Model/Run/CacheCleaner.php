<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Run;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\CacheInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Cleans the cache types a seed run changes (config values, CMS content, layout), so a generated
 * store serves them without a manual cache:clean. Never flushes the whole cache storage.
 */
class CacheCleaner
{
    /**
     * @param TypeListInterface $typeList
     * @param CacheInterface $cache
     * @param string[] $types Cache type ids to clean.
     * @param string[] $tags Extra cache tags to clean.
     */
    public function __construct(
        private readonly TypeListInterface $typeList,
        private readonly CacheInterface $cache,
        private readonly array $types = [],
        private readonly array $tags = []
    ) {
    }

    /**
     * @param OutputInterface $output
     * @return void
     */
    public function clean(OutputInterface $output): void
    {
        foreach ($this->types as $type) {
            $output->writeln('Cache clean: <comment>' . $type . '</comment>');
            $this->typeList->cleanType($type);
        }

        if ($this->tags !== []) {
            $this->cache->clean($this->tags);
        }
    }
}
