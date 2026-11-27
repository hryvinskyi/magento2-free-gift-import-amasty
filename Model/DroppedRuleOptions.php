<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Model;

use Hryvinskyi\FreeGiftImportAmasty\Api\DroppedRuleOptionsInterface;

/**
 * Names the options of an Amasty Free Gift rule that the free gift action cannot express
 *
 * A gift discount left empty or of 100% is a free gift; any other is a discounted one. A rule type other than 0 lets
 * the shopper choose one SKU. A minimal gift price above 0 limits the discount. Tax on the gift's original price and
 * shipping charged for the gift are options of their own.
 */
class DroppedRuleOptions implements DroppedRuleOptionsInterface
{
    private const FREE_GIFT_DISCOUNTS = ['', '100%'];

    /**
     * @inheritDoc
     */
    public function in(array $legacyRule): array
    {
        $dropped = [];

        $discount = $this->text($legacyRule['items_discount'] ?? null);
        if (!in_array($discount, self::FREE_GIFT_DISCOUNTS, true)) {
            $dropped['items_discount'] = $discount;
        }

        foreach (['type', 'minimal_items_price', 'apply_tax', 'apply_shipping'] as $column) {
            $value = $this->text($legacyRule[$column] ?? null);
            if ((float)$value !== 0.0) {
                $dropped[$column] = $value;
            }
        }

        return $dropped;
    }

    /**
     * Read a column value as text
     *
     * @param mixed $value Column value
     * @return string The value as text; an empty string for null or a value that is not scalar
     */
    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string)$value) : '';
    }
}
