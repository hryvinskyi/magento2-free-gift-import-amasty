<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Plugin;

use Hryvinskyi\FreeGiftApi\Api\PastGiftMarkInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\AdminOrder\Create;
use Magento\Sales\Model\Order\Item as OrderItem;

/**
 * Keeps a legacy gift of an earlier order out of an order the admin creates from it
 *
 * The admin order form rebuilds the options of an order item's request from the item's custom options before it adds
 * the item, and the legacy gift's rule id sits among those options, so the cart's own refusal of a past gift never
 * sees it. The mark is read from the request the order item keeps before anything is rebuilt. A marked item is not
 * added, the admin reads the sentence the cart shows for a refused past gift, and the other items of the order are
 * added as usual.
 */
class RefuseLegacyGiftOnAdminReorder
{
    /**
     * Product option of an order item that holds the request its product was added with
     */
    private const BUY_REQUEST = 'info_buyRequest';

    /**
     * @param PastGiftMarkInterface $legacyGiftMark Finds the legacy gift's mark in a request
     * @param ManagerInterface $messageManager Shows the refusal to the admin
     */
    public function __construct(
        private readonly PastGiftMarkInterface $legacyGiftMark,
        private readonly ManagerInterface $messageManager
    ) {
    }

    /**
     * Add the order item unless its request carries a legacy gift's mark
     *
     * @param Create $subject Admin order being created
     * @param callable $proceed Adds the order item to the admin order's cart
     * @param OrderItem $orderItem Order item to add
     * @param mixed $qty Quantity to add, or null for the item's own
     * @return mixed The admin order for a refused item, as for any refused add; what adding the item returns otherwise
     */
    public function aroundInitFromOrderItem(
        Create $subject,
        callable $proceed,
        OrderItem $orderItem,
        mixed $qty = null
    ): mixed {
        $buyRequest = $orderItem->getProductOptions()[self::BUY_REQUEST] ?? null;
        if (!is_array($buyRequest) || $this->legacyGiftMark->ruleIdIn($buyRequest) === null) {
            return $proceed($orderItem, $qty);
        }

        $this->messageManager->addErrorMessage((string)__(
            '%1 was a free gift of an earlier order. The cart adds its free gift again when it earns one.',
            (string)$orderItem->getName()
        ));

        return $subject;
    }
}
