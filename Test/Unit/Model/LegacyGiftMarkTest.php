<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Test\Unit\Model;

use Hryvinskyi\FreeGiftImportAmasty\Model\LegacyGiftMark;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reads the rule id Amasty Free Gift wrote among a gift line's buy request options, which marks the request as a past
 * gift
 */
class LegacyGiftMarkTest extends TestCase
{
    /**
     * Test: a positive rule id among the options marks a past gift of that rule; anything else marks nothing
     *
     * @dataProvider buyRequests
     * @param array<mixed> $buyRequest Buy request fields
     * @param int|null $expected Rule id of the past gift, or null for none
     * @return void
     */
    #[DataProvider('buyRequests')]
    public function testReadsAPositiveRuleIdAmongTheOptions(array $buyRequest, ?int $expected): void
    {
        self::assertSame($expected, (new LegacyGiftMark())->ruleIdIn($buyRequest));
    }

    /**
     * Buy requests and the past gift rule each one names
     *
     * @return array<string, array{array<mixed>, int|null}>
     */
    public static function buyRequests(): array
    {
        return [
            'rule id stored as text' => [['qty' => 1, 'options' => ['ampromo_rule_id' => '189']], 189],
            'rule id stored as a number' => [['qty' => 1, 'options' => ['ampromo_rule_id' => 189]], 189],
            'no rule id' => [['qty' => 1, 'options' => ['12' => 'Red']], null],
            'rule id left empty' => [['qty' => 1, 'options' => ['ampromo_rule_id' => '']], null],
            'rule id of 0' => [['qty' => 1, 'options' => ['ampromo_rule_id' => '0']], null],
            'rule id that is not a number' => [['qty' => 1, 'options' => ['ampromo_rule_id' => '12abc']], null],
            'the free gift module\'s own mark' => [['qty' => 1, 'free_gift_rule_id' => 189], null],
        ];
    }
}
