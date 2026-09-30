<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit;

/**
 * Creates and removes throwaway directories for tests that need a real filesystem.
 */
trait TempDir
{
    /** @var string[] */
    private array $tempDirs = [];

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/seed-test-' . bin2hex(random_bytes(6));
        mkdir($dir, 0775, true);
        $this->tempDirs[] = $dir;

        return realpath($dir) ?: $dir;
    }

    private function writeFile(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, $contents);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            exec('rm -rf ' . escapeshellarg($dir));
        }
        $this->tempDirs = [];
    }
}
