<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Api;

/**
 * Names the options of an Amasty Free Gift rule that the free gift action cannot express
 *
 * The action gives every gift SKU at no charge, taxed on its zero price and shipped free; a converted rule that asked
 * for anything else loses that option.
 */
interface DroppedRuleOptionsInterface
{
    /**
     * Get the options a converted rule loses
     *
     * @param array<string, mixed> $legacyRule The rule's row of `amasty_ampromo_rule` (`type`, `items_discount`,
     *     `minimal_items_price`, `apply_tax`, `apply_shipping`)
     * @return array<string, string> The old value of every dropped option, keyed by its column; empty when none
     */
    public function in(array $legacyRule): array;
}
