<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Test\Integration;

use Hryvinskyi\FreeGiftApi\Api\GiftItemIdentifierInterface;
use Hryvinskyi\FreeGiftApi\Api\GiftRuleActionInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Checkout\Test\Fixture\PlaceOrder as PlaceOrderFixture;
use Magento\Checkout\Test\Fixture\SetBillingAddress as SetBillingAddressFixture;
use Magento\Checkout\Test\Fixture\SetDeliveryMethod as SetDeliveryMethodFixture;
use Magento\Checkout\Test\Fixture\SetPaymentMethod as SetPaymentMethodFixture;
use Magento\Checkout\Test\Fixture\SetShippingAddress as SetShippingAddressFixture;
use Magento\Customer\Test\Fixture\Customer as CustomerFixture;
use Magento\Framework\DataObject;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Test\Fixture\AddProductToCart as AddProductToCartFixture;
use Magento\Quote\Test\Fixture\CustomerCart as CustomerCartFixture;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\OrderItemRepositoryInterface;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\Sales\Model\Reorder\Data\Error;
use Magento\Sales\Model\Reorder\Reorder;
use Magento\SalesRule\Model\Validator;
use Magento\SalesRule\Test\Fixture\Rule as RuleFixture;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\AppIsolation;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * A reorder of an order placed while Amasty Free Gift gave the gifts: the order holds a bought unit of the gift product
 * and a unit Free Gift gave, marked with its rule id. The bought unit comes back at its price, the marked unit is
 * refused and reported, and the cart holds the free gift module's own gift line, at no charge, since it earns one. A
 * rule gives one gift of 14.99 for every 70.00 spent; it is created after the order, so the order holds no gift of its
 * own.
 */
#[
    AppArea('frontend'),
    AppIsolation(true),
    DbIsolation(true),
    DataFixture(ProductFixture::class, ['price' => 14.99, 'custom_attributes' => ['tax_class_id' => '0']], 'gift'),
    DataFixture(ProductFixture::class, ['price' => 70, 'custom_attributes' => ['tax_class_id' => '0']], 'product'),
    DataFixture(CustomerFixture::class, as: 'customer'),
    DataFixture(CustomerCartFixture::class, ['customer_id' => '$customer.id$'], 'cart'),
    DataFixture(AddProductToCartFixture::class, ['cart_id' => '$cart.id$', 'product_id' => '$product.id$']),
    DataFixture(SetBillingAddressFixture::class, ['cart_id' => '$cart.id$']),
    DataFixture(SetShippingAddressFixture::class, ['cart_id' => '$cart.id$']),
    DataFixture(SetDeliveryMethodFixture::class, ['cart_id' => '$cart.id$']),
    DataFixture(SetPaymentMethodFixture::class, ['cart_id' => '$cart.id$']),
    DataFixture(PlaceOrderFixture::class, ['cart_id' => '$cart.id$'], 'order'),
    DataFixture(
        RuleFixture::class,
        [
            'simple_action' => GiftRuleActionInterface::CODE,
            'discount_amount' => 1,
            'discount_step' => 70,
            'stop_rules_processing' => 0,
            'free_gift_skus' => '$gift.sku$',
        ],
        'gift_rule'
    )
]
class ReorderedLegacyGiftTest extends TestCase
{
    private const LEGACY_RULE_ID = '189';

    /**
     * @return void
     */
    public function testAMarkedUnitOrderedBeforeTheBoughtOneIsRefusedAndTheBoughtOneKeepsItsPrice(): void
    {
        $this->addGiftProductItem(true);
        $this->addGiftProductItem(false);

        $this->assertReorderKeepsTheBoughtUnitAndRefusesTheMarkedOne();
    }

    /**
     * @return void
     */
    public function testAMarkedUnitOrderedAfterTheBoughtOneIsRefusedAndTheBoughtOneKeepsItsPrice(): void
    {
        $this->addGiftProductItem(false);
        $this->addGiftProductItem(true);

        $this->assertReorderKeepsTheBoughtUnitAndRefusesTheMarkedOne();
    }

    /**
     * Reorder the order and check the new cart and the errors the reorder reports
     *
     * @return void
     */
    private function assertReorderKeepsTheBoughtUnitAndRefusesTheMarkedOne(): void
    {
        $order = $this->order();
        $objectManager = Bootstrap::getObjectManager();
        $validator = $objectManager->get(Validator::class);
        self::assertInstanceOf(Validator::class, $validator);
        $validator->_resetState();

        $reorder = $objectManager->get(Reorder::class);
        self::assertInstanceOf(Reorder::class, $reorder);
        $reordered = $reorder->execute((string)$order->getIncrementId(), (string)$order->getStoreId());

        $errors = array_map(static fn (Error $error): string => $error->getMessage(), $reordered->getErrors());
        self::assertCount(1, $errors, 'The reorder reports the marked unit and nothing else');
        self::assertStringContainsString($this->fixtureValue('gift', 'name'), $errors[0]);

        $giftSku = $this->fixtureValue('gift', 'sku');
        $expected = [
            [$this->fixtureValue('product', 'sku'), 1.0, 70.0, false],
            [$giftSku, 1.0, 14.99, false],
            [$giftSku, 1.0, 0.0, true],
        ];
        sort($expected);
        self::assertSame($expected, $this->linesOf((int)$reordered->getCart()->getId()));
    }

    /**
     * Add a unit of the gift product to the fixture's order, bought or given by Free Gift
     *
     * @param bool $legacyGift Whether the unit was a Free Gift gift, marked with its rule id
     * @return void
     */
    private function addGiftProductItem(bool $legacyGift): void
    {
        $order = $this->order();
        $gift = DataFixtureStorageManager::getStorage()->get('gift');
        self::assertInstanceOf(ProductInterface::class, $gift);
        $productId = (int)$gift->getId();
        $price = $legacyGift ? 0.0 : 14.99;
        $buyRequest = ['qty' => 1, 'product' => $productId];
        if ($legacyGift) {
            $buyRequest['options'] = ['ampromo_rule_id' => self::LEGACY_RULE_ID];
        }

        $objectManager = Bootstrap::getObjectManager();
        $item = $objectManager->create(OrderItemInterface::class);
        self::assertInstanceOf(OrderItem::class, $item);
        $item->setOrderId((int)$order->getEntityId())
            ->setStoreId((int)$order->getStoreId())
            ->setProductId($productId)
            ->setProductType('simple')
            ->setSku($this->fixtureValue('gift', 'sku'))
            ->setName($this->fixtureValue('gift', 'name'))
            ->setQtyOrdered(1)
            ->setPrice($price)
            ->setBasePrice($price)
            ->setOriginalPrice(14.99)
            ->setRowTotal($price)
            ->setBaseRowTotal($price)
            ->setProductOptions(['info_buyRequest' => $buyRequest]);
        $repository = $objectManager->get(OrderItemRepositoryInterface::class);
        self::assertInstanceOf(OrderItemRepositoryInterface::class, $repository);
        $repository->save($item);
    }

    /**
     * Get the SKU, the quantity, the price and the gift mark of every visible line of a stored cart, sorted
     *
     * @param int $cartId Cart id
     * @return list<array{0: string, 1: float, 2: float|null, 3: bool}>
     */
    private function linesOf(int $cartId): array
    {
        $objectManager = Bootstrap::getObjectManager();
        $carts = $objectManager->get(CartRepositoryInterface::class);
        self::assertInstanceOf(CartRepositoryInterface::class, $carts);
        $cart = $carts->get($cartId);
        self::assertInstanceOf(Quote::class, $cart);
        $gifts = $objectManager->get(GiftItemIdentifierInterface::class);
        self::assertInstanceOf(GiftItemIdentifierInterface::class, $gifts);

        $lines = [];
        foreach ($cart->getAllVisibleItems() as $line) {
            self::assertInstanceOf(Item::class, $line);
            $price = $line->getData('price');
            $lines[] = [
                (string)$line->getSku(),
                (float)$line->getQty(),
                is_numeric($price) ? round((float)$price, 2) : null,
                $gifts->isGift($line),
            ];
        }
        sort($lines);

        return $lines;
    }

    /**
     * Get the fixture's order
     *
     * @return OrderInterface
     */
    private function order(): OrderInterface
    {
        $order = DataFixtureStorageManager::getStorage()->get('order');
        self::assertInstanceOf(OrderInterface::class, $order);

        return $order;
    }

    /**
     * Get a value of a fixture's object
     *
     * @param string $name Fixture name
     * @param string $key Data key
     * @return string
     */
    private function fixtureValue(string $name, string $key): string
    {
        $fixture = DataFixtureStorageManager::getStorage()->get($name);
        self::assertInstanceOf(DataObject::class, $fixture);
        $value = $fixture->getData($key);
        self::assertIsScalar($value);

        return (string)$value;
    }
}
