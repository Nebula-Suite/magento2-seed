<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Profile;

/**
 * Immutable, read-only view over a merged profile bundle (profile.json + sibling files + _base
 * defaults). Typed getters cover the keys Phase 0 needs; {@see get()} exposes the rest for later phases.
 */
class Profile
{
    /**
     * @param array<string, mixed> $data
     * @param string $directory absolute directory the profile was loaded from, for files it references
     */
    public function __construct(private readonly array $data, private readonly string $directory = '')
    {
    }

    public function getDirectory(): string
    {
        return $this->directory;
    }

    /**
     * Absolute path of a file the profile ships, refusing anything that climbs out of its directory.
     *
     * @param string $relative path relative to the profile directory
     * @return string
     */
    public function resolveFile(string $relative): string
    {
        if ($this->directory === '' || $relative === '' || str_starts_with($relative, '/')
            || in_array('..', explode('/', $relative), true)
        ) {
            throw new \InvalidArgumentException(sprintf(
                'Profile "%s" references "%s", which is not a file inside its directory.',
                $this->getCode(),
                $relative
            ));
        }

        return $this->directory . '/' . $relative;
    }

    public function getCode(): string
    {
        return (string) ($this->data['code'] ?? '');
    }

    public function getLabel(): string
    {
        return (string) ($this->data['label'] ?? $this->getCode());
    }

    public function getSeed(): ?int
    {
        return isset($this->data['seed']) ? (int) $this->data['seed'] : null;
    }

    public function getReferenceDate(): string
    {
        return (string) ($this->data['reference_date'] ?? '2026-01-01');
    }

    /** @return array<int, array<string, mixed>> */
    public function getCategories(): array
    {
        return is_array($this->data['categories'] ?? null) ? $this->data['categories'] : [];
    }

    /** @return array<string, mixed> */
    public function getProducts(): array
    {
        return is_array($this->data['products'] ?? null) ? $this->data['products'] : [];
    }

    /**
     * Attribute config: { "definitions": [...], "set": { name, based_on, attributes: [codes] } },
     * or "sets": [ { name, based_on, attributes: [codes] }, ... ] in place of "set".
     *
     * @return array<string, mixed>
     */
    public function getAttributes(): array
    {
        return is_array($this->data['attributes'] ?? null) ? $this->data['attributes'] : [];
    }

    /**
     * The attribute sets the profile declares, from "sets" or the single "set".
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAttributeSets(): array
    {
        $attributes = $this->getAttributes();
        if (is_array($attributes['sets'] ?? null)) {
            return array_values(array_filter($attributes['sets'], 'is_array'));
        }

        return is_array($attributes['set'] ?? null) ? [$attributes['set']] : [];
    }

    /**
     * Custom category attribute codes the profile lets category nodes set.
     *
     * @return string[]
     */
    public function getCategoryAttributes(): array
    {
        $codes = $this->data['category_attributes'] ?? [];

        return is_array($codes) ? array_values(array_filter($codes, 'is_string')) : [];
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }
}
