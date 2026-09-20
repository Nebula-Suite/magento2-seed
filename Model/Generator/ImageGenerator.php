<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Siteation\Seed\Model\Image\ImagePool;
use Siteation\Seed\Model\Run\RunContext;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Warms the image pool for every tag declared in the profile's images.manifest.json, so the catalog
 * phase can attach images offline. If a profile has no manifest, tags are warmed lazily on first use
 * (placeholder provider), so this phase is a no-op rather than an error.
 */
class ImageGenerator implements GeneratorInterface
{
    public function __construct(private readonly ImagePool $pool)
    {
    }

    public function label(): string
    {
        return 'images';
    }

    public function generate(RunContext $context, OutputInterface $output): void
    {
        $manifest = $context->profile->get('images', []);
        $tags = is_array($manifest['tags'] ?? null) ? $manifest['tags'] : [];

        if ($tags === []) {
            $output->writeln('  <comment>No image manifest; tags warmed lazily on demand.</comment>');
            return;
        }

        $total = 0;
        foreach ($tags as $tag => $config) {
            $count = $this->pool->ensure(
                (string) $tag,
                (string) ($config['query'] ?? $tag),
                (int) ($config['count'] ?? 6),
                (string) ($config['provider'] ?? 'placeholder')
            );
            $total += $count;
        }

        $output->writeln(sprintf('  <info>%d images ready across %d tags.</info>', $total, count($tags)));
    }
}
