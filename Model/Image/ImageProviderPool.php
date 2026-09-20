<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Image;

/**
 * Registry of image providers keyed by code, wired in etc/di.xml. New providers (bundled, AI, live)
 * plug in here without touching the pool or the generators.
 */
class ImageProviderPool
{
    /** @var array<string, ImageProviderInterface> */
    private array $providers = [];

    /** @param ImageProviderInterface[] $providers */
    public function __construct(array $providers = [])
    {
        foreach ($providers as $provider) {
            if (!$provider instanceof ImageProviderInterface) {
                throw new \InvalidArgumentException('Image providers must implement ' . ImageProviderInterface::class);
            }
            $this->providers[$provider->code()] = $provider;
        }
    }

    public function get(string $code): ImageProviderInterface
    {
        if (!isset($this->providers[$code])) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown image provider "%s". Available: %s.',
                $code,
                implode(', ', array_keys($this->providers))
            ));
        }

        return $this->providers[$code];
    }

    public function has(string $code): bool
    {
        return isset($this->providers[$code]);
    }
}
