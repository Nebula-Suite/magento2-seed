<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Tracking;

/**
 * Tells a seeded entity the merchant never touched from one they edited, so a re-seed can bring the
 * untouched ones up to the profile without overwriting edits. The tracker keeps the hash of the
 * fields the seed last wrote; an entity whose fields still hash to that value is ours to update.
 */
class ContentHash
{
    /** The entity already holds what the profile ships. */
    public const CURRENT = 'current';
    /** The entity holds what the profile ships but the stored hash is missing or stale: record it. */
    public const ADOPT = 'adopt';
    /** The entity still holds what the seed last wrote and the profile changed: write it. */
    public const UPDATE = 'update';
    /** Someone else changed the entity, or there is no stored hash to prove otherwise: leave it. */
    public const MERCHANT = 'merchant';

    /**
     * @param array<string, mixed> $fields field => value as written; order does not matter
     * @return string
     */
    public static function of(array $fields): string
    {
        ksort($fields);

        return hash('sha256', (string) json_encode(
            array_map(static fn (mixed $value): string => (string) $value, $fields),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * @param string|null $stored hash the seed last recorded, null when never recorded
     * @param string $current hash of the entity's fields now
     * @param string $shipped hash of the fields the profile ships now
     * @return string one of the class constants
     */
    public static function decide(?string $stored, string $current, string $shipped): string
    {
        if ($current === $shipped) {
            return $stored === $shipped ? self::CURRENT : self::ADOPT;
        }

        return $stored === $current ? self::UPDATE : self::MERCHANT;
    }
}
