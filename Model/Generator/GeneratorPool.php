<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

/**
 * Ordered collection of generation phases, wired in etc/di.xml. The array order is the run order.
 */
class GeneratorPool
{
    /** @param GeneratorInterface[] $generators */
    public function __construct(private readonly array $generators = [])
    {
        foreach ($this->generators as $generator) {
            if (!$generator instanceof GeneratorInterface) {
                throw new \InvalidArgumentException(
                    'All sample data generators must implement ' . GeneratorInterface::class
                );
            }
        }
    }

    /** @return GeneratorInterface[] */
    public function getGenerators(): array
    {
        return $this->generators;
    }
}
