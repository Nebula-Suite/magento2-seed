<?php

declare(strict_types=1);

namespace Siteation\Seed\Model\Verify;

use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Siteation\Seed\Model\Profile\Profile;

/**
 * Finds profile attributes that declare options while the shop attribute of that code cannot hold
 * any. The schema phase skips such an attribute with a notice and exits 0, so only verify can
 * catch a demo that seeded without its options.
 */
class DeclaredOptionsCheck
{
    public function __construct(private readonly ProductAttributeRepositoryInterface $attributeRepository)
    {
    }

    /**
     * @param Profile $profile
     * @return string[] one line per attribute that declares options the shop attribute cannot hold
     */
    public function problems(Profile $profile): array
    {
        $problems = [];
        foreach (($profile->getAttributes()['definitions'] ?? []) as $definition) {
            $code = (string) ($definition['code'] ?? '');
            if ($code === '' || empty($definition['options'])) {
                continue;
            }

            try {
                $input = (string) $this->attributeRepository->get($code)->getFrontendInput();
            } catch (NoSuchEntityException) {
                continue;
            }

            if (!in_array($input, ['select', 'multiselect'], true)) {
                $problems[] = sprintf(
                    'Profile "%s" declares options for attribute "%s", but the shop attribute is a %s and holds none.',
                    $profile->getCode(),
                    $code,
                    $input
                );
            }
        }

        return $problems;
    }
}
