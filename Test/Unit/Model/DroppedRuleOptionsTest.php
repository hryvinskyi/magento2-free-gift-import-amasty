<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Test\Unit\Model;

use Hryvinskyi\FreeGiftImportAmasty\Model\DroppedRuleOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Names the options of an Amasty gift rule that the free gift action cannot express, so that converting the rule
 * into a free gift of every SKU drops them
 */
class DroppedRuleOptionsTest extends TestCase
{
    private const FREE_GIFT_OF_EVERY_SKU = [
        'type' => '0',
        'items_discount' => '',
        'minimal_items_price' => null,
        'apply_tax' => '0',
        'apply_shipping' => '0',
    ];

    /**
     * Test: an option the free gift action has no counterpart for is named with its old value; a rule that gives every
     * SKU free, untaxed and shipped free loses nothing
     *
     * @dataProvider legacyRules
     * @param array<string, string|null> $changes Columns of the legacy rule row that differ from a free gift of every SKU
     * @param array<string, string> $expected Dropped options by column, with their old values
     * @return void
     */
    #[DataProvider('legacyRules')]
    public function testNamesTheOptionsTheFreeGiftActionCannotExpress(array $changes, array $expected): void
    {
        self::assertSame($expected, (new DroppedRuleOptions())->in($changes + self::FREE_GIFT_OF_EVERY_SKU));
    }

    /**
     * Legacy rule rows and the options their conversion drops
     *
     * @return array<string, array{array<string, string|null>, array<string, string>}>
     */
    public static function legacyRules(): array
    {
        return [
            'gift discount left empty: the gift is free' => [[], []],
            'gift discount of 100%: the gift is free' => [['items_discount' => ' 100% '], []],
            'a discounted gift' => [['items_discount' => '50%'], ['items_discount' => '50%']],
            'the shopper chooses one of the SKUs' => [['type' => '1'], ['type' => '1']],
            'a minimal price of 0 limits nothing' => [['minimal_items_price' => '0'], []],
            'a minimal gift price' => [['minimal_items_price' => '5.5'], ['minimal_items_price' => '5.5']],
            'tax on the original price of the gift' => [['apply_tax' => '1'], ['apply_tax' => '1']],
            'shipping charged for the gift' => [['apply_shipping' => '1'], ['apply_shipping' => '1']],
            'several options at once' => [
                ['type' => '1', 'apply_shipping' => '1'],
                ['type' => '1', 'apply_shipping' => '1'],
            ],
        ];
    }
}
