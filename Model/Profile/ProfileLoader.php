<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Profile;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Filesystem\Driver\File as FileDriver;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Resolves a profile code to its bundled directory under the module's profiles/ folder, merges any
 * sibling section files (categories.json, products.json, ...) and the shared _base defaults, and
 * returns an immutable {@see Profile}.
 */
class ProfileLoader
{
    private const SECTION_FILES = [
        'store', 'config', 'attributes', 'categories', 'products', 'tax', 'customers', 'orders', 'cms', 'images',
        'translations', 'extras',
    ];

    public function __construct(
        private readonly ComponentRegistrar $registrar,
        private readonly FileDriver $file,
        private readonly Json $json
    ) {
    }

    public function load(string $code): Profile
    {
        $root = $this->profilesRoot();
        $dir = $root . '/' . $code;

        if (!$this->file->isExists($dir . '/profile.json')) {
            throw new \InvalidArgumentException(
                sprintf('Sample data profile "%s" not found (expected %s/profile.json).', $code, $dir)
            );
        }

        $data = $this->readJson($dir . '/profile.json');

        foreach (self::SECTION_FILES as $section) {
            $sectionFile = $dir . '/' . $section . '.json';
            if ($this->file->isExists($sectionFile)) {
                $data[$section] = $this->readJson($sectionFile);
            }
        }

        // Shallow-merge _base defaults beneath the profile's own values.
        $baseFile = $root . '/_base/profile.json';
        if ($this->file->isExists($baseFile)) {
            $data = array_replace($this->readJson($baseFile), $data);
        }

        $data['code'] = $code;

        return new Profile($data);
    }

    /** @return string[] sorted list of available profile codes */
    public function listCodes(): array
    {
        $root = $this->profilesRoot();
        if (!$this->file->isDirectory($root)) {
            return [];
        }

        $codes = [];
        foreach ($this->file->readDirectory($root) as $path) {
            $name = basename($path);
            if ($name !== '_base' && $this->file->isExists($path . '/profile.json')) {
                $codes[] = $name;
            }
        }
        sort($codes);

        return $codes;
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        $contents = $this->file->fileGetContents($path);
        $decoded = $this->json->unserialize($contents);

        if (!is_array($decoded)) {
            throw new \RuntimeException(sprintf('Profile file "%s" is not a JSON object.', $path));
        }

        return $decoded;
    }

    private function profilesRoot(): string
    {
        $moduleDir = $this->registrar->getPath(ComponentRegistrar::MODULE, 'Siteation_Seed');

        return $moduleDir . '/profiles';
    }
}
