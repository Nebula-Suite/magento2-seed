<?php

declare(strict_types=1);

namespace Siteation\Seed\Test\Unit\Verify;

use Magento\Catalog\Api\ProductAttributeRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\TestCase;
use Siteation\Seed\Model\Profile\Profile;
use Siteation\Seed\Model\Verify\DeclaredOptionsCheck;

class DeclaredOptionsCheckTest extends TestCase
{
    public function testReportsDeclaredOptionsOnAnAttributeThatCannotHoldThem(): void
    {
        $problems = $this->check(['material' => 'text'])->problems($this->profile([
            ['code' => 'material', 'input' => 'multiselect', 'extend' => true, 'options' => ['Cotton', 'Wool']],
        ]));

        self::assertCount(1, $problems);
        self::assertStringContainsString('material', $problems[0]);
        self::assertStringContainsString('text', $problems[0]);
    }

    public function testPassesWhenTheShopAttributeHoldsOptions(): void
    {
        $problems = $this->check(['material' => 'multiselect', 'color' => 'select'])->problems($this->profile([
            ['code' => 'material', 'extend' => true, 'options' => ['Cotton']],
            ['code' => 'color', 'options' => ['Red']],
        ]));

        self::assertSame([], $problems);
    }

    public function testIgnoresDefinitionsWithoutOptionsAndAttributesNotInTheShop(): void
    {
        $problems = $this->check(['weight_note' => 'text'])->problems($this->profile([
            ['code' => 'weight_note', 'input' => 'text'],
            ['code' => 'not_generated_yet', 'options' => ['A']],
        ]));

        self::assertSame([], $problems);
    }

    /**
     * @param array<string, string> $shop frontend input per attribute code that exists in the shop
     */
    private function check(array $shop): DeclaredOptionsCheck
    {
        $repository = $this->createStub(ProductAttributeRepositoryInterface::class);
        $repository->method('get')->willReturnCallback(function (string $code) use ($shop) {
            if (!isset($shop[$code])) {
                throw new NoSuchEntityException();
            }
            $attribute = $this->createStub(Attribute::class);
            $attribute->method('getFrontendInput')->willReturn($shop[$code]);
            return $attribute;
        });

        return new DeclaredOptionsCheck($repository);
    }

    /**
     * @param array<int, array<string, mixed>> $definitions
     */
    private function profile(array $definitions): Profile
    {
        return new Profile(['code' => 'test', 'attributes' => ['definitions' => $definitions]]);
    }
}
