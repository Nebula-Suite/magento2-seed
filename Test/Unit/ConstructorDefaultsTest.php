<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit;

use PHPUnit\Framework\TestCase;

/**
 * setup:di:compile var_exports constructor defaults into generated/metadata, and an object there
 * fatals at bootstrap on an undefined __set_state.
 */
class ConstructorDefaultsTest extends TestCase
{
    public function testNoConstructorParameterDefaultsToAnObject(): void
    {
        $root = dirname(__DIR__, 2);
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $path = $file->getPathname();
            $relative = substr($path, strlen($root) + 1);
            if ($file->getExtension() !== 'php' || preg_match('#^(Test|vendor)/#', $relative)) {
                continue;
            }
            if ($this->constructorDefaultsToObject((string) file_get_contents($path))) {
                $offenders[] = $relative;
            }
        }

        self::assertSame([], $offenders, 'Use a nullable default and build the object in the body.');
    }

    public function testDetectsAnObjectDefault(): void
    {
        self::assertTrue($this->constructorDefaultsToObject(
            '<?php class A { public function __construct(private B $b = new B()) {} }'
        ));
        self::assertFalse($this->constructorDefaultsToObject(
            '<?php class A { public function __construct(?B $b = null) { $this->b = $b ?? new B(); } }'
        ));
    }

    /**
     * @param string $code
     * @return bool whether a __construct parameter list contains a `new` expression
     */
    private function constructorDefaultsToObject(string $code): bool
    {
        $tokens = token_get_all($code);
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || strtolower($tokens[$i][1]) !== '__construct') {
                continue;
            }
            $depth = 0;
            for ($j = $i + 1; $j < $count; $j++) {
                $token = $tokens[$j];
                if ($token === '(') {
                    $depth++;
                } elseif ($token === ')' && --$depth === 0) {
                    break;
                } elseif ($depth > 0 && is_array($token) && $token[0] === T_NEW) {
                    return true;
                }
            }
        }

        return false;
    }
}
