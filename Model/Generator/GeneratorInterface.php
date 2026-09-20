<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Generator;

use Siteation\Seed\Model\Run\RunContext;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One phase of the generation pipeline. Implementations must be idempotent (safe to re-run) and must
 * record every created entity via the EntityTracker so teardown can remove it.
 */
interface GeneratorInterface
{
    /** Short label for CLI progress output, e.g. "categories". */
    public function label(): string;

    public function generate(RunContext $context, OutputInterface $output): void;
}
