<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Model;

use Hryvinskyi\FreeGiftApi\Api\PastGiftMarkInterface;

/**
 * Reads the mark Amasty Free Gift left on the gift lines it added: the rule id among the buy request's options
 *
 * Only a positive whole number counts; an empty, zero or malformed value marks nothing.
 */
class LegacyGiftMark implements PastGiftMarkInterface
{
    private const OPTIONS = 'options';
    private const RULE_ID = 'ampromo_rule_id';

    /**
     * @inheritDoc
     */
    public function ruleIdIn(array $buyRequest): ?int
    {
        $options = $buyRequest[self::OPTIONS] ?? null;
        $ruleId = is_array($options) ? $options[self::RULE_ID] ?? null : null;
        if (!is_int($ruleId) && !is_string($ruleId)) {
            return null;
        }

        $ruleId = trim((string)$ruleId);

        return ctype_digit($ruleId) && (int)$ruleId > 0 ? (int)$ruleId : null;
    }
}
