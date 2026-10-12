<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Activation;

/**
 * Decides which shipped activation values may replace what a store view holds now. A value is ours
 * to replace only while it still equals something we shipped; anything else is the merchant's.
 */
class ReapplyPlan
{
    /**
     * @param array<string, string> $shipped path => value the profile ships now
     * @param array<string, string> $current path => value at the store view, absent when no row
     * @param array<string, string> $snapshot path => value last applied
     * @param array<string, string[]> $previous path => earlier shipped defaults
     * @param string[] $appliedBefore paths an earlier seed run wrote at this store view
     * @return array<string, string> path => value to write
     */
    public static function writes(
        array $shipped,
        array $current,
        array $snapshot,
        array $previous,
        array $appliedBefore
    ): array {
        $writes = [];
        foreach ($shipped as $path => $value) {
            if (!array_key_exists($path, $current)) {
                // A row we wrote before and that is now gone means the merchant chose to inherit.
                if (!isset($snapshot[$path]) && !in_array($path, $appliedBefore, true)) {
                    $writes[$path] = $value;
                }
                continue;
            }
            $now = $current[$path];
            if ($now === $value) {
                continue;
            }
            $ours = $previous[$path] ?? [];
            if (isset($snapshot[$path])) {
                $ours[] = $snapshot[$path];
            }
            if (in_array($now, $ours, true)) {
                $writes[$path] = $value;
            }
        }

        return $writes;
    }

    /**
     * Snapshot paths the profile no longer ships. They go only while the row still holds the value we
     * wrote; a changed value is the merchant's.
     *
     * @param array<string, string> $shipped path => value the profile ships now
     * @param array<string, string> $current path => value at the store view
     * @param array<string, string> $snapshot path => value last applied
     * @return string[] paths to delete
     */
    public static function removals(array $shipped, array $current, array $snapshot): array
    {
        $paths = [];
        foreach ($snapshot as $path => $value) {
            if (!array_key_exists($path, $shipped) && ($current[$path] ?? null) === $value) {
                $paths[] = $path;
            }
        }

        return $paths;
    }
}
