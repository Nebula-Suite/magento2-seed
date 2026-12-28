<?php

declare(strict_types=1);

namespace Nebula\Seed\Model\Catalog;

/**
 * Decides which seeded values a re-seed may write on a tracked category. A value is the seed's to
 * replace only while it still equals what the seed last wrote, or while the field is empty; anything
 * else is the merchant's and stays.
 */
class CategoryUpdatePlan
{
    /**
     * @param array<string, string> $shipped attribute code => value the profile ships now
     * @param array<string, string> $current attribute code => store 0 value, absent when empty
     * @param array<string, string> $snapshot attribute code => value the seed last wrote
     * @return array{writes: array<string, string>, snapshot: array<string, string>}
     */
    public static function plan(array $shipped, array $current, array $snapshot): array
    {
        $writes = [];
        // A field the profile stops naming stays remembered, so naming it again can update it.
        $next = array_diff_key($snapshot, $shipped);
        foreach ($shipped as $code => $value) {
            $now = $current[$code] ?? null;
            if ($now === $value) {
                $next[$code] = $value;
                continue;
            }
            $ours = array_key_exists($code, $snapshot) ? $now === $snapshot[$code] : $now === null;
            if ($ours) {
                $writes[$code] = $value;
                $next[$code] = $value;
            } elseif (array_key_exists($code, $snapshot)) {
                $next[$code] = $snapshot[$code];
            }
        }

        return ['writes' => $writes, 'snapshot' => $next];
    }
}
