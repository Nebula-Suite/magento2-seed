<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Profile;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Filesystem\Driver\File as FileDriver;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Resolves a profile code to its directory, merges any sibling section files (categories.json,
 * products.json, ...) and the shared _base defaults, and returns an immutable {@see Profile}.
 *
 * Profiles come from the module's own profiles/ folder and from other modules, which register theirs
 * in di.xml on the `profileSources` argument: item name is the profile code, value is
 * `Module_Name::relative/dir`.
 */
class ProfileLoader
{
    private const SECTION_FILES = [
        'store', 'config', 'attributes', 'categories', 'products', 'tax', 'customers', 'orders', 'cms', 'images',
        'translations', 'extras', 'media', 'menu', 'activation',
    ];

    /**
     * @param array<string, string> $profileSources profile code => `Module_Name::relative/dir`
     */
    public function __construct(
        private readonly ComponentRegistrar $registrar,
        private readonly FileDriver $file,
        private readonly Json $json,
        private readonly array $profileSources = []
    ) {
    }

    public function load(string $code): Profile
    {
        $root = $this->profilesRoot();
        $dir = $this->profileDir($code);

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

        $i18n = $this->readI18n($dir);
        if ($i18n !== []) {
            $data['i18n'] = $i18n;
        }

        // Shallow-merge _base defaults beneath the profile's own values.
        $baseFile = $root . '/_base/profile.json';
        if ($this->file->isExists($baseFile)) {
            $data = array_replace($this->readJson($baseFile), $data);
        }

        $data['code'] = $code;

        return new Profile($data, $dir);
    }

    /** @return string[] sorted list of available profile codes */
    public function listCodes(): array
    {
        $codes = array_values(array_unique(array_merge(
            array_map('strval', array_keys($this->profileSources)),
            $this->bundledCodes()
        )));
        sort($codes);

        return $codes;
    }

    /**
     * Directory holding the profile's profile.json. A code both bundled and registered is refused, so
     * which profile runs never depends on what happens to be installed.
     *
     * @param string $code
     * @return string
     */
    private function profileDir(string $code): string
    {
        if (!isset($this->profileSources[$code])) {
            return $this->profilesRoot() . '/' . $code;
        }

        if (in_array($code, $this->bundledCodes(), true)) {
            throw new \InvalidArgumentException(sprintf(
                'Profile "%s" is both bundled with Siteation_Seed and registered by %s; rename one.',
                $code,
                $this->profileSources[$code]
            ));
        }

        return $this->resolveSource($code, (string) $this->profileSources[$code]);
    }

    /**
     * @param string $code
     * @param string $source `Module_Name::relative/dir`
     * @return string absolute directory
     */
    private function resolveSource(string $code, string $source): string
    {
        $parts = explode('::', $source, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new \InvalidArgumentException(sprintf(
                'Profile source for "%s" must be "Module_Name::relative/dir", got "%s".',
                $code,
                $source
            ));
        }

        $moduleDir = $this->registrar->getPath(ComponentRegistrar::MODULE, $parts[0]);
        if ($moduleDir === null) {
            throw new \InvalidArgumentException(sprintf(
                'Profile "%s" is registered by module %s, which is not installed.',
                $code,
                $parts[0]
            ));
        }

        return rtrim($moduleDir, '/') . '/' . trim($parts[1], '/');
    }

    /** @return string[] codes of the profiles shipped in this module's profiles/ folder */
    private function bundledCodes(): array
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

        return $codes;
    }

    /**
     * The per locale translation files in the profile's i18n/ folder.
     *
     * @param string $dir profile directory
     * @return array<string, array<string, mixed>> locale => file contents, sorted by locale
     */
    private function readI18n(string $dir): array
    {
        if (!$this->file->isDirectory($dir . '/i18n')) {
            return [];
        }
        $files = [];
        foreach ($this->file->readDirectory($dir . '/i18n') as $path) {
            if (str_ends_with($path, '.json')) {
                $files[basename($path, '.json')] = $this->readJson($path);
            }
        }
        ksort($files);

        return $files;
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
