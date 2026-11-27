<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Test\Integration;

use Magento\Catalog\Api\Data\ProductCustomOptionInterface;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Checkout\Test\Fixture\PlaceOrder as PlaceOrderFixture;
use Magento\Checkout\Test\Fixture\SetBillingAddress as SetBillingAddressFixture;
use Magento\Checkout\Test\Fixture\SetDeliveryMethod as SetDeliveryMethodFixture;
use Magento\Checkout\Test\Fixture\SetPaymentMethod as SetPaymentMethodFixture;
use Magento\Checkout\Test\Fixture\SetShippingAddress as SetShippingAddressFixture;
use Magento\Customer\Test\Fixture\Customer as CustomerFixture;
use Magento\Framework\DataObject;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Message\MessageInterface;
use Magento\Framework\Registry;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Test\Fixture\AddProductToCart as AddProductToCartFixture;
use Magento\Quote\Test\Fixture\CustomerCart as CustomerCartFixture;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Sales\Api\OrderItemRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\AdminOrder\Create;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Item as OrderItem;
use Magento\TestFramework\Fixture\AppArea;
use Magento\TestFramework\Fixture\AppIsolation;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * An admin reorder of an order placed while Amasty Free Gift gave the gifts, where the gift product has a required
 * custom option: the admin order form rebuilds the request's options from the order item's custom options, which
 * takes the gift's rule id out of them. The marked unit still stays out of the new order and the admin reads why;
 * the bought product comes back.
 */
#[
    AppArea('adminhtml'),
    AppIsolation(true),
    DbIsolation(true),
    DataFixture(
        ProductFixture::class,
        ['price' => 14.99, 'options' => [[]], 'custom_attributes' => ['tax_class_id' => '0']],
        'gift'
    ),
    DataFixture(ProductFixture::class, ['price' => 70, 'custom_attributes' => ['tax_class_id' => '0']], 'product'),
    DataFixture(CustomerFixture::class, as: 'customer'),
    DataFixture(CustomerCartFixture::class, ['customer_id' => '$customer.id$'], 'cart'),
    DataFixture(AddProductToCartFixture::class, ['cart_id' => '$cart.id$', 'product_id' => '$product.id$']),
    DataFixture(SetBillingAddressFixture::class, ['cart_id' => '$cart.id$']),
    DataFixture(SetShippingAddressFixture::class, ['cart_id' => '$cart.id$']),
    DataFixture(SetDeliveryMethodFixture::class, ['cart_id' => '$cart.id$']),
    DataFixture(SetPaymentMethodFixture::class, ['cart_id' => '$cart.id$']),
    DataFixture(PlaceOrderFixture::class, ['cart_id' => '$cart.id$'], 'order')
]
class AdminReorderedLegacyGiftTest extends TestCase
{
    private const LEGACY_RULE_ID = '189';
    private const OPTION_VALUE = 'Engraved';

    /**
     * @return void
     */
    public function testAMarkedUnitWithCustomOptionsStaysOutOfTheAdminReorderAndTheAdminReadsWhy(): void
    {
        $this->addMarkedGiftItemWithItsCustomOption();
        $objectManager = Bootstrap::getObjectManager();
        $orders = $objectManager->get(OrderRepositoryInterface::class);
        self::assertInstanceOf(OrderRepositoryInterface::class, $orders);
        $order = $orders->get((int)$this->order()->getEntityId());
        self::assertInstanceOf(Order::class, $order);
        $order->setData('reordered', true);
        $registry = $objectManager->get(Registry::class);
        self::assertInstanceOf(Registry::class, $registry);
        $registry->unregister('rule_data');

        $create = $objectManager->create(Create::class);
        self::assertInstanceOf(Create::class, $create);
        $create->initFromOrder($order);

        $skus = [];
        foreach ($create->getQuote()->getAllVisibleItems() as $line) {
            self::assertInstanceOf(Item::class, $line);
            $skus[] = [(string)$line->getSku(), (float)$line->getQty()];
        }
        self::assertSame([[$this->fixtureValue('product', 'sku'), 1.0]], $skus);

        $messages = $objectManager->get(ManagerInterface::class);
        self::assertInstanceOf(ManagerInterface::class, $messages);
        $errors = array_map(
            static fn (MessageInterface $message): string => (string)$message->getText(),
            $messages->getMessages()->getErrors()
        );
        self::assertSame(
            [$this->fixtureValue('gift', 'name')
                . ' was a free gift of an earlier order. The cart adds its free gift again when it earns one.'],
            $errors
        );
    }

    /**
     * Add to the fixture's order a unit of the gift product that Free Gift gave, with its custom option filled in
     *
     * @return void
     */
    private function addMarkedGiftItemWithItsCustomOption(): void
    {
        $order = $this->order();
        $objectManager = Bootstrap::getObjectManager();
        $products = $objectManager->get(ProductRepositoryInterface::class);
        self::assertInstanceOf(ProductRepositoryInterface::class, $products);
        $gift = $products->get($this->fixtureValue('gift', 'sku'), false, null, true);
        self::assertInstanceOf(ProductInterface::class, $gift);
        $options = $gift->getOptions() ?? [];
        self::assertCount(1, $options);
        $option = reset($options);
        self::assertInstanceOf(ProductCustomOptionInterface::class, $option);
        $optionId = (int)$option->getOptionId();
        $productId = (int)$gift->getId();

        $item = $objectManager->create(OrderItemInterface::class);
        self::assertInstanceOf(OrderItem::class, $item);
        $item->setOrderId((int)$order->getEntityId())
            ->setStoreId((int)$order->getStoreId())
            ->setProductId($productId)
            ->setProductType('simple')
            ->setSku($this->fixtureValue('gift', 'sku'))
            ->setName($this->fixtureValue('gift', 'name'))
            ->setQtyOrdered(1)
            ->setPrice(0.0)
            ->setBasePrice(0.0)
            ->setOriginalPrice(14.99)
            ->setRowTotal(0.0)
            ->setBaseRowTotal(0.0)
            ->setProductOptions([
                'info_buyRequest' => [
                    'qty' => 1,
                    'product' => $productId,
                    'options' => [$optionId => self::OPTION_VALUE, 'ampromo_rule_id' => self::LEGACY_RULE_ID],
                ],
                'options' => [
                    [
                        'label' => (string)$option->getTitle(),
                        'value' => self::OPTION_VALUE,
                        'print_value' => self::OPTION_VALUE,
                        'option_id' => (string)$optionId,
                        'option_type' => ProductCustomOptionInterface::OPTION_TYPE_FIELD,
                        'option_value' => self::OPTION_VALUE,
                        'custom_view' => false,
                    ],
                ],
            ]);
        $repository = $objectManager->get(OrderItemRepositoryInterface::class);
        self::assertInstanceOf(OrderItemRepositoryInterface::class, $repository);
        $repository->save($item);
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
