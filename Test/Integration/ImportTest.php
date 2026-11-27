<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Test\Integration;

use Hryvinskyi\FreeGiftApi\Api\GiftRuleSkusInterface;
use Hryvinskyi\FreeGiftImportAmasty\Setup\Patch\Data\ImportFreeGiftSetupPatch;
use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\Model\AbstractModel;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Quote\Test\Fixture\AddProductToCart as AddProductToCartFixture;
use Magento\Quote\Test\Fixture\GuestCart as GuestCartFixture;
use Magento\TestFramework\Fixture\AppIsolation;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * The import on a database that holds the tables Amasty Free Gift and Free Bar left behind: the gift rule becomes a
 * free gift rule with its SKUs, the other Free Gift rule is switched off, the Free Bar profile of the lowest priority
 * value becomes the bar's settings, the spent and note settings are mapped, the Free Gift settings are deleted, and an
 * active cart loses exactly the lines that carry a Free Gift rule id and recollects its totals
 *
 * The legacy tables are created with their real columns before the class runs and dropped after it, outside the
 * transaction each test runs in; they are dropped through the adapter, which forgets that they existed.
 */
#[AppIsolation(true), DbIsolation(true)]
class ImportTest extends TestCase
{
    private const LEGACY_TABLES = [
        'amasty_ampromo_rule' => 'entity_id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            salesrule_id INT UNSIGNED NOT NULL, sku TEXT NOT NULL, type SMALLINT NOT NULL,
            top_banner_show_gift_name TINYINT(1) NOT NULL, top_banner_show_gift_images TINYINT(1) NOT NULL,
            after_product_banner_show_gift_images TINYINT(1) NOT NULL,
            after_product_banner_show_gift_name TINYINT(1) NOT NULL, items_discount VARCHAR(255) NULL DEFAULT \'\',
            minimal_items_price FLOAT NULL, apply_tax TINYINT(1) NOT NULL, apply_shipping TINYINT(1) NOT NULL',
        'amasty_ampromo_bar' => 'salesrule_id INT UNSIGNED NOT NULL, bar_id INT UNSIGNED NOT NULL,
            PRIMARY KEY (salesrule_id, bar_id)',
        'amasty_freebar_profile' => 'id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            bar_type VARCHAR(255) NOT NULL, status TINYINT(1) NOT NULL, priority SMALLINT NOT NULL DEFAULT 1,
            position INT NULL, goal FLOAT(10,2) NOT NULL, pages VARCHAR(255) NULL, action_clickable TINYINT(1) NOT NULL,
            action_link VARCHAR(255) NULL, closeable TINYINT(1) NOT NULL, text_font VARCHAR(255) NOT NULL,
            text_size INT NOT NULL, text_color VARCHAR(255) NOT NULL, extra_color VARCHAR(255) NOT NULL,
            background_color VARCHAR(255) NULL, custom_style TEXT NULL',
        'amasty_freebar_label' => 'id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            profile_id INT UNSIGNED NOT NULL, store_id SMALLINT UNSIGNED NOT NULL, action VARCHAR(64) NOT NULL,
            label VARCHAR(255) NOT NULL',
        'amasty_freebar_store' => 'profile_id INT UNSIGNED NOT NULL, store_id SMALLINT UNSIGNED NOT NULL,
            PRIMARY KEY (profile_id, store_id)',
    ];

    /**
     * Create the legacy tables
     *
     * @return void
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $connection = self::connection();
        foreach (self::LEGACY_TABLES as $table => $columns) {
            $name = self::table($table);
            $connection->dropTable($name);
            $connection->query(sprintf(
                'CREATE TABLE %s (%s) ENGINE=InnoDB',
                $connection->quoteIdentifier($name),
                $columns
            ));
        }
    }

    /**
     * Drop the legacy tables
     *
     * @return void
     */
    public static function tearDownAfterClass(): void
    {
        $connection = self::connection();
        foreach (array_keys(self::LEGACY_TABLES) as $table) {
            $connection->dropTable(self::table($table));
        }
        parent::tearDownAfterClass();
    }

    /**
     * @return void
     */
    #[
        DataFixture(ProductFixture::class, as: 'gift'),
        DataFixture(ProductFixture::class, as: 'bought'),
        DataFixture(GuestCartFixture::class, as: 'cart'),
        DataFixture(AddProductToCartFixture::class, ['cart_id' => '$cart.id$', 'product_id' => '$gift.id$']),
        DataFixture(AddProductToCartFixture::class, ['cart_id' => '$cart.id$', 'product_id' => '$bought.id$'])
    ]
    public function testImportsTheRulesTheBarTheSettingsAndCleansTheCarts(): void
    {
        $giftSku = $this->fixtureValue('gift', 'sku');
        $giftRule = $this->insertRule('ampromo_spent', 70);
        $discountedGiftRule = $this->insertRule('ampromo_spent', 100);
        $otherRule = $this->insertRule('ampromo_items', 1);
        $this->insertLegacyRule($giftRule, $giftSku . ', ABC', '');
        $this->insertLegacyRule($discountedGiftRule, 'XYZ', '50%');

        $lowestPriorityValue = $this->insertProfile(1, 'home,cart', [$giftRule, $discountedGiftRule]);
        $this->insertProfile(5, 'category', [$giftRule]);
        $this->insert('amasty_freebar_label', [
            'profile_id' => $lowestPriorityValue,
            'store_id' => 1,
            'action' => 'init_message',
            'label' => 'Spend {{ruleGoal}} & get a FREE lamp!',
        ]);
        $this->insert('amasty_freebar_store', ['profile_id' => $lowestPriorityValue, 'store_id' => 1]);

        $this->insertSetting('ampromo/general/tax_include', '1');
        $this->insertSetting('ampromo/messages/cart_message', 'Free Gift Worth £7.99!');
        $this->insertSetting('ampromo/messages/popup_title', 'Pick your gift');

        $cartId = $this->fixtureId('cart');
        $giftLine = $this->lineOf($cartId, $this->fixtureId('gift'));
        $boughtLine = $this->lineOf($cartId, $this->fixtureId('bought'));
        $this->markLine($giftLine, (string)$giftRule);
        $this->markLine($boughtLine, '');

        $logger = new RecordingLogger();
        $patch = Bootstrap::getObjectManager()->create(ImportFreeGiftSetupPatch::class, ['logger' => $logger]);
        self::assertInstanceOf(ImportFreeGiftSetupPatch::class, $patch);
        $patch->apply();

        self::assertSame('free_gift_spent', $this->ruleColumn($giftRule, 'simple_action'));
        self::assertSame('1', $this->ruleColumn($giftRule, 'is_active'));
        $skus = Bootstrap::getObjectManager()->get(GiftRuleSkusInterface::class);
        self::assertInstanceOf(GiftRuleSkusInterface::class, $skus);
        self::assertSame([$giftSku, 'ABC'], $skus->skusOf($giftRule));
        self::assertSame('0', $this->ruleColumn($otherRule, 'is_active'), 'Another Free Gift action is switched off');

        self::assertSame((string)$giftRule, $this->setting('free_gift/bar/rule_id'));
        self::assertSame('home,cart', $this->setting('cart_progress_bar/general/page_types'), 'Lowest priority value');
        self::assertSame('1', $this->setting('free_gift/bar/enabled', 'stores', 1));
        self::assertSame(
            'Spend {{goal}} & get a FREE lamp!',
            $this->setting('free_gift/bar/label_initial', 'stores', 1)
        );
        self::assertSame('1', $this->setting('free_gift/spent/include_tax'));
        self::assertSame('0', $this->setting('free_gift/spent/subtract_discount'), 'Free Gift default of a setting never saved');
        self::assertSame('Free Gift Worth £7.99!', $this->setting('free_gift/cart/gift_line_note'));
        self::assertSame([], $this->legacySettingPaths());

        self::assertSame([$boughtLine], $this->lineIdsOf($cartId), 'Only the line with a Free Gift rule id leaves');
        self::assertSame('1', $this->quoteColumn($cartId, 'trigger_recollect'));

        $warnings = implode("\n", $logger->messagesAt(LogLevel::WARNING));
        self::assertStringContainsString('2 active progress bar profiles', $warnings, 'Profiles are counted once');
        self::assertStringContainsString(
            sprintf('cart price rule %d', $discountedGiftRule),
            $warnings,
            'A converted rule that loses an option is named'
        );
        self::assertStringContainsString('items_discount', $warnings);
    }

    /**
     * Insert a cart price rule with an action of Amasty Free Gift
     *
     * @param string $action Rule action
     * @param int $step Spend per step
     * @return int Rule id
     */
    private function insertRule(string $action, int $step): int
    {
        return $this->insert('salesrule', [
            'name' => 'Imported ' . $action,
            'is_active' => 1,
            'simple_action' => $action,
            'discount_amount' => 1,
            'discount_step' => $step,
            'conditions_serialized' => '{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Combine"}',
            'actions_serialized' => '{"type":"Magento\\\\SalesRule\\\\Model\\\\Rule\\\\Condition\\\\Product\\\\Combine"}',
        ]);
    }

    /**
     * Insert the Free Gift row of a rule
     *
     * @param int $ruleId Rule id
     * @param string $skus Gift SKUs separated by commas
     * @param string $discount Gift discount
     * @return void
     */
    private function insertLegacyRule(int $ruleId, string $skus, string $discount): void
    {
        $this->insert('amasty_ampromo_rule', [
            'salesrule_id' => $ruleId,
            'sku' => $skus,
            'type' => 0,
            'top_banner_show_gift_name' => 0,
            'top_banner_show_gift_images' => 0,
            'after_product_banner_show_gift_images' => 0,
            'after_product_banner_show_gift_name' => 0,
            'items_discount' => $discount,
            'apply_tax' => 0,
            'apply_shipping' => 0,
        ]);
    }

    /**
     * Insert an active Free Bar profile for gift rules
     *
     * @param int $priority Priority value
     * @param string $pages Pages it shows on
     * @param list<int> $ruleIds Rules it shows
     * @return int Profile id
     */
    private function insertProfile(int $priority, string $pages, array $ruleIds): int
    {
        $profileId = $this->insert('amasty_freebar_profile', [
            'bar_type' => 'ampromo_bar',
            'status' => 1,
            'priority' => $priority,
            'goal' => 0,
            'pages' => $pages,
            'action_clickable' => 1,
            'action_link' => 'https://www.example.com/lamp.html',
            'closeable' => 0,
            'text_font' => 'Arial',
            'text_size' => 14,
            'text_color' => '#000000',
            'extra_color' => '#282033',
        ]);
        foreach ($ruleIds as $ruleId) {
            $this->insert('amasty_ampromo_bar', ['salesrule_id' => $ruleId, 'bar_id' => $profileId]);
        }

        return $profileId;
    }

    /**
     * Insert a setting at the default scope
     *
     * @param string $path Setting path
     * @param string $value Value
     * @return void
     */
    private function insertSetting(string $path, string $value): void
    {
        $this->insert('core_config_data', ['scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => $value]);
    }

    /**
     * Write a Free Gift rule id among the buy request options of a cart line
     *
     * @param int $itemId Cart line id
     * @param string $ruleId Rule id as Free Gift wrote it
     * @return void
     */
    private function markLine(int $itemId, string $ruleId): void
    {
        $connection = self::connection();
        $table = self::table('quote_item_option');
        $where = ['item_id = ?' => $itemId, 'code = ?' => 'info_buyRequest'];
        $value = $connection->fetchOne($connection->select()->from($table, ['value'])->where('item_id = ?', $itemId)
            ->where('code = ?', 'info_buyRequest'));
        $buyRequest = json_decode($value, true);
        self::assertIsArray($buyRequest, 'The cart line has a buy request');
        $buyRequest['options'] = ['ampromo_rule_id' => $ruleId];
        $connection->update($table, ['value' => json_encode($buyRequest)], $where);
    }

    /**
     * Get the id of the line of a product in a cart
     *
     * @param int $cartId Cart id
     * @param int $productId Product id
     * @return int
     */
    private function lineOf(int $cartId, int $productId): int
    {
        $connection = self::connection();
        $id = $connection->fetchOne($connection->select()
            ->from(self::table('quote_item'), ['item_id'])
            ->where('quote_id = ?', $cartId)
            ->where('product_id = ?', $productId));
        self::assertIsNumeric($id, 'The cart holds a line of the product');

        return (int)$id;
    }

    /**
     * Get the line ids of a cart
     *
     * @param int $cartId Cart id
     * @return list<int>
     */
    private function lineIdsOf(int $cartId): array
    {
        $connection = self::connection();
        $ids = $connection->fetchCol($connection->select()
            ->from(self::table('quote_item'), ['item_id'])
            ->where('quote_id = ?', $cartId)
            ->order('item_id ASC'));

        return array_values(array_map(static fn (mixed $id): int => is_numeric($id) ? (int)$id : 0, $ids));
    }

    /**
     * Read a column of a cart price rule
     *
     * @param int $ruleId Rule id
     * @param string $column Column
     * @return string|null
     */
    private function ruleColumn(int $ruleId, string $column): ?string
    {
        return $this->column('salesrule', $column, 'rule_id', $ruleId);
    }

    /**
     * Read a column of a cart
     *
     * @param int $cartId Cart id
     * @param string $column Column
     * @return string|null
     */
    private function quoteColumn(int $cartId, string $column): ?string
    {
        return $this->column('quote', $column, 'entity_id', $cartId);
    }

    /**
     * Read one column of one row
     *
     * @param string $table Table
     * @param string $column Column
     * @param string $key Key column
     * @param int $id Key value
     * @return string|null
     */
    private function column(string $table, string $column, string $key, int $id): ?string
    {
        $connection = self::connection();
        $values = $connection->fetchCol($connection->select()
            ->from(self::table($table), [$column])
            ->where($key . ' = ?', $id));

        return $this->first($values);
    }

    /**
     * Read a stored setting
     *
     * @param string $path Setting path
     * @param string $scope Scope
     * @param int $scopeId Scope id
     * @return string|null The stored value, or null for no row
     */
    private function setting(string $path, string $scope = 'default', int $scopeId = 0): ?string
    {
        $connection = self::connection();
        $values = $connection->fetchCol($connection->select()
            ->from(self::table('core_config_data'), ['value'])
            ->where('path = ?', $path)
            ->where('scope = ?', $scope)
            ->where('scope_id = ?', $scopeId));

        return $this->first($values);
    }

    /**
     * Read the first fetched value as text
     *
     * @param array<mixed> $values Fetched values
     * @return string|null The first value, or null when nothing was fetched
     */
    private function first(array $values): ?string
    {
        $value = $values[0] ?? null;

        return is_scalar($value) ? (string)$value : null;
    }

    /**
     * Get the paths of the Free Gift settings left
     *
     * @return list<string>
     */
    private function legacySettingPaths(): array
    {
        $connection = self::connection();
        $paths = $connection->fetchCol($connection->select()
            ->from(self::table('core_config_data'), ['path'])
            ->where('path LIKE ?', 'ampromo/%'));

        return array_values(array_map(static fn (mixed $path): string => is_scalar($path) ? (string)$path : '', $paths));
    }

    /**
     * Insert a row
     *
     * @param string $table Unprefixed table name
     * @param array<string, int|float|string> $row Row
     * @return int Id of the inserted row, 0 for a table without an identity column
     */
    private function insert(string $table, array $row): int
    {
        $connection = self::connection();
        self::assertInstanceOf(Mysql::class, $connection);
        $connection->insert(self::table($table), $row);
        $id = $connection->lastInsertId();

        return is_numeric($id) ? (int)$id : 0;
    }

    /**
     * Get the id of a fixture's object
     *
     * @param string $name Fixture name
     * @return int
     */
    private function fixtureId(string $name): int
    {
        $fixture = DataFixtureStorageManager::getStorage()->get($name);
        self::assertInstanceOf(AbstractModel::class, $fixture);
        $id = $fixture->getId();
        self::assertIsNumeric($id);

        return (int)$id;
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

    /**
     * Get the database connection
     *
     * @return AdapterInterface
     */
    private static function connection(): AdapterInterface
    {
        return self::resource()->getConnection();
    }

    /**
     * Get the full name of a table
     *
     * @param string $table Unprefixed table name
     * @return string
     */
    private static function table(string $table): string
    {
        return self::resource()->getTableName($table);
    }

    /**
     * Get the resource connection
     *
     * @return ResourceConnection
     */
    private static function resource(): ResourceConnection
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        self::assertInstanceOf(ResourceConnection::class, $resource);

        return $resource;
    }
}
