<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Setup\Patch\Data;

use Hryvinskyi\FreeGiftApi\Api\GiftRuleActionInterface;
use Hryvinskyi\FreeGiftApi\Api\GiftRuleSkusInterface;
use Hryvinskyi\FreeGiftApi\Api\PastGiftMarkInterface;
use Hryvinskyi\FreeGiftImportAmasty\Api\DroppedRuleOptionsInterface;
use Hryvinskyi\FreeGiftImportAmasty\Api\SettingsMapperInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\CouldNotSaveException;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Psr\Log\LoggerInterface;

/**
 * Imports the free gift rules, the Free Bar profile and the settings of Amasty Free Gift and Free Bar into the free
 * gift module and the cart progress bar
 *
 * A rule with the Free Gift action "gift for every X spent" gets the free gift action and the gift SKUs it had; options
 * that action cannot express are dropped and logged. A rule with any other Free Gift action is switched off, and so is
 * every active rule whose conditions name an Amasty class, because such a condition can no longer be built and every
 * cart collection would fail. The active Free Bar profile of the lowest priority value shown for a converted active
 * rule becomes the bar's settings. Gift lines Free Gift put into active carts are deleted and their carts recollect
 * their totals on the next load; the Free Gift settings are deleted. The legacy tables are read only when they exist,
 * and stay in place; without Free Gift's rule table no setting is written.
 *
 * Every converted or switched-off rule is logged with its id and old values, which is what a rollback restores. The
 * patch runs inside the transaction the patch applier opens around a data patch, so it applies whole or not at all.
 */
class ImportFreeGiftSetupPatch implements DataPatchInterface
{
    private const LEGACY_GIFT_ACTION = 'ampromo_spent';
    private const LEGACY_ACTION_PATTERN = 'ampromo\_%';
    private const REMOVED_CLASS_PATTERN = '%Amasty%';
    private const LEGACY_SETTINGS_PATTERN = 'ampromo/%';
    private const LEGACY_GIFT_MARK_PATTERN = '%"ampromo_rule_id"%';
    private const LEGACY_BAR_TYPE = 'ampromo_bar';
    private const BUY_REQUEST_OPTION = 'info_buyRequest';
    private const CHUNK = 1000;
    private const LOG_PREFIX = 'Free gift import: ';

    private const TABLE_RULE = 'amasty_ampromo_rule';
    private const TABLE_RULE_BAR = 'amasty_ampromo_bar';
    private const TABLE_PROFILE = 'amasty_freebar_profile';
    private const TABLE_LABEL = 'amasty_freebar_label';
    private const TABLE_PROFILE_STORE = 'amasty_freebar_store';

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup Gives the connection the rows are read and written through
     * @param GiftRuleSkusInterface $giftRuleSkus Writes the gift SKUs of a converted rule
     * @param SettingsMapperInterface $settingsMapper Turns the legacy rows into the new settings
     * @param DroppedRuleOptionsInterface $droppedRuleOptions Names the options a converted rule loses
     * @param PastGiftMarkInterface $legacyGiftMark Tells a buy request of a Free Gift gift line
     * @param SerializerInterface $serializer Reads a stored buy request
     * @param WriterInterface $configWriter Writes a setting at its scope
     * @param LoggerInterface $logger Records every rule changed and every value left out
     */
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly GiftRuleSkusInterface $giftRuleSkus,
        private readonly SettingsMapperInterface $settingsMapper,
        private readonly DroppedRuleOptionsInterface $droppedRuleOptions,
        private readonly PastGiftMarkInterface $legacyGiftMark,
        private readonly SerializerInterface $serializer,
        private readonly WriterInterface $configWriter,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Convert the rules, write the settings, clean the carts and delete the Free Gift settings
     *
     * @return $this
     * @throws CouldNotSaveException When the gift SKUs of a converted rule cannot be written
     */
    public function apply(): self
    {
        $connection = $this->moduleDataSetup->getConnection();

        $giftRuleIds = $this->convertGiftRules($connection);
        $this->deactivateOtherLegacyRules($connection);
        $this->deactivateRulesWithRemovedConditions($connection, $giftRuleIds);
        if ($connection->isTableExists($this->moduleDataSetup->getTable(self::TABLE_RULE))) {
            $this->writeSettings($connection, $giftRuleIds);
        }
        $this->removeLegacyGiftLines($connection);

        $connection->delete(
            $this->moduleDataSetup->getTable('core_config_data'),
            ['path LIKE ?' => self::LEGACY_SETTINGS_PATTERN]
        );

        return $this;
    }

    /**
     * Give every Free Gift "gift for every X spent" rule the free gift action and its gift SKUs
     *
     * @param AdapterInterface $connection Database connection
     * @return list<int> Ids of the converted rules
     * @throws CouldNotSaveException When the gift SKUs of a rule cannot be written
     */
    private function convertGiftRules(AdapterInterface $connection): array
    {
        $ruleTable = $this->moduleDataSetup->getTable('salesrule');
        $rules = $this->rows($connection, $connection->select()
            ->from($ruleTable, ['rule_id', 'is_active', 'discount_step'])
            ->where('simple_action = ?', self::LEGACY_GIFT_ACTION)
            ->order('rule_id ASC'));
        if ($rules === []) {
            return [];
        }

        $ruleIds = array_map(fn (array $rule): int => (int)$this->text($rule['rule_id'] ?? null), $rules);
        $legacyRules = $this->legacyRules($connection, $ruleIds);
        $connection->update(
            $ruleTable,
            ['simple_action' => GiftRuleActionInterface::CODE],
            ['rule_id IN (?)' => $ruleIds]
        );

        foreach ($rules as $rule) {
            $ruleId = (int)$this->text($rule['rule_id'] ?? null);
            $legacyRule = $legacyRules[$ruleId] ?? [];
            $skus = $this->skus($legacyRule);
            $this->giftRuleSkus->replace($ruleId, $skus);
            $this->logger->info(sprintf(
                self::LOG_PREFIX . 'cart price rule %d converted from %s to %s (is_active %s, spend step %s, '
                . 'gift SKUs "%s")',
                $ruleId,
                self::LEGACY_GIFT_ACTION,
                GiftRuleActionInterface::CODE,
                $this->text($rule['is_active'] ?? null),
                $this->text($rule['discount_step'] ?? null),
                implode(',', $skus)
            ));
            $this->logDroppedOptions($ruleId, $legacyRule);
        }

        return $ruleIds;
    }

    /**
     * Read the Free Gift rows of the rules
     *
     * @param AdapterInterface $connection Database connection
     * @param list<int> $ruleIds Rule ids
     * @return array<int, array<string, mixed>> Rows by rule id; none when the table does not exist
     */
    private function legacyRules(AdapterInterface $connection, array $ruleIds): array
    {
        $table = $this->moduleDataSetup->getTable(self::TABLE_RULE);
        if (!$connection->isTableExists($table)) {
            return [];
        }

        $legacyRules = [];
        $rows = $this->rows($connection, $connection->select()
            ->from($table, ['salesrule_id', 'sku', 'type', 'items_discount', 'minimal_items_price', 'apply_tax',
                'apply_shipping'])
            ->where('salesrule_id IN (?)', $ruleIds));
        foreach ($rows as $row) {
            $legacyRules[(int)$this->text($row['salesrule_id'] ?? null)] = $row;
        }

        return $legacyRules;
    }

    /**
     * Read the gift SKUs of a Free Gift row in their stored order
     *
     * @param array<string, mixed> $legacyRule Free Gift row, or an empty array for none
     * @return list<string>
     */
    private function skus(array $legacyRule): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', $this->text($legacyRule['sku'] ?? null))),
            static fn (string $sku): bool => $sku !== ''
        ));
    }

    /**
     * Log the options a converted rule loses, if any
     *
     * @param int $ruleId Rule id
     * @param array<string, mixed> $legacyRule Free Gift row, or an empty array for none
     * @return void
     */
    private function logDroppedOptions(int $ruleId, array $legacyRule): void
    {
        $dropped = $this->droppedRuleOptions->in($legacyRule);
        if ($dropped === []) {
            return;
        }

        $options = [];
        foreach ($dropped as $column => $value) {
            $options[] = sprintf('%s "%s"', $column, $value);
        }
        $this->logger->warning(sprintf(
            self::LOG_PREFIX . 'cart price rule %d now gives every gift SKU free of charge; the options the free gift '
            . 'action does not have are dropped: %s',
            $ruleId,
            implode(', ', $options)
        ));
    }

    /**
     * Switch off every rule that still carries a Free Gift action other than the gift action
     *
     * @param AdapterInterface $connection Database connection
     * @return void
     */
    private function deactivateOtherLegacyRules(AdapterInterface $connection): void
    {
        $ruleTable = $this->moduleDataSetup->getTable('salesrule');
        $rules = $this->rows($connection, $connection->select()
            ->from($ruleTable, ['rule_id', 'is_active', 'simple_action'])
            ->where('simple_action LIKE ?', self::LEGACY_ACTION_PATTERN)
            ->order('rule_id ASC'));

        foreach ($rules as $rule) {
            $ruleId = (int)$this->text($rule['rule_id'] ?? null);
            $connection->update($ruleTable, ['is_active' => 0], ['rule_id = ?' => $ruleId]);
            $this->logger->info(sprintf(
                self::LOG_PREFIX . 'cart price rule %d switched off (action %s, is_active was %s)',
                $ruleId,
                $this->text($rule['simple_action'] ?? null),
                $this->text($rule['is_active'] ?? null)
            ));
        }
    }

    /**
     * Switch off every active rule whose conditions or actions name an Amasty class
     *
     * @param AdapterInterface $connection Database connection
     * @param list<int> $giftRuleIds Ids of the converted gift rules
     * @return void
     */
    private function deactivateRulesWithRemovedConditions(AdapterInterface $connection, array $giftRuleIds): void
    {
        $ruleTable = $this->moduleDataSetup->getTable('salesrule');
        $rules = $this->rows($connection, $connection->select()
            ->from($ruleTable, ['rule_id', 'simple_action'])
            ->where('is_active = ?', 1)
            ->where(
                'conditions_serialized LIKE ? OR actions_serialized LIKE ?',
                self::REMOVED_CLASS_PATTERN
            )
            ->order('rule_id ASC'));

        foreach ($rules as $rule) {
            $ruleId = (int)$this->text($rule['rule_id'] ?? null);
            $connection->update($ruleTable, ['is_active' => 0], ['rule_id = ?' => $ruleId]);
            $message = sprintf(
                self::LOG_PREFIX . 'cart price rule %d switched off (action %s, is_active was 1): its conditions '
                . 'name a class of a removed module',
                $ruleId,
                $this->text($rule['simple_action'] ?? null)
            );
            if (in_array($ruleId, $giftRuleIds, true)) {
                $this->logger->critical($message . '; it is a free gift rule, so its gift is off until it is fixed');
                continue;
            }
            $this->logger->warning($message);
        }
    }

    /**
     * Write the bar, spent and gift line settings mapped from the legacy rows
     *
     * @param AdapterInterface $connection Database connection
     * @param list<int> $giftRuleIds Ids of the converted gift rules
     * @return void
     */
    private function writeSettings(AdapterInterface $connection, array $giftRuleIds): void
    {
        $profile = $this->barProfile($connection, $giftRuleIds);
        $profileId = $profile === null ? 0 : (int)$this->text($profile['id'] ?? null);

        $result = $this->settingsMapper->map(
            $profile,
            $profile === null ? [] : $this->profileRows($connection, self::TABLE_LABEL, $profileId),
            $profile === null ? [] : array_map(
                fn (array $row): string => $this->text($row['store_id'] ?? null),
                $this->profileRows($connection, self::TABLE_PROFILE_STORE, $profileId)
            ),
            $this->rows($connection, $connection->select()
                ->from($this->moduleDataSetup->getTable('core_config_data'), ['scope', 'scope_id', 'path', 'value'])
                ->where('path LIKE ?', self::LEGACY_SETTINGS_PATTERN))
        );

        foreach ($result['writes'] as $write) {
            $this->configWriter->save($write['path'], $write['value'], $write['scope'], $write['scope_id']);
        }
        foreach ($result['notes'] as $note) {
            $this->logger->warning(self::LOG_PREFIX . $note);
        }
    }

    /**
     * Find the active Free Bar profile the old bar showed for a converted active gift rule
     *
     * The old bar showed the matching profile of the lowest priority value. A profile linked to several converted
     * rules is one profile; it is imported with the lowest of their ids.
     *
     * @param AdapterInterface $connection Database connection
     * @param list<int> $giftRuleIds Ids of the converted gift rules
     * @return array<string, mixed>|null The profile row with `salesrule_id`, or null for none
     */
    private function barProfile(AdapterInterface $connection, array $giftRuleIds): ?array
    {
        $profileTable = $this->moduleDataSetup->getTable(self::TABLE_PROFILE);
        $linkTable = $this->moduleDataSetup->getTable(self::TABLE_RULE_BAR);
        if ($giftRuleIds === []
            || !$connection->isTableExists($profileTable)
            || !$connection->isTableExists($linkTable)
        ) {
            return null;
        }

        $profiles = $this->rows($connection, $connection->select()
            ->from(['profile' => $profileTable], ['id', 'priority', 'pages', 'action_clickable', 'action_link'])
            ->join(['link' => $linkTable], 'link.bar_id = profile.id', ['salesrule_id' => 'MIN(link.salesrule_id)'])
            ->join(['rule' => $this->moduleDataSetup->getTable('salesrule')], 'rule.rule_id = link.salesrule_id', [])
            ->where('profile.bar_type = ?', self::LEGACY_BAR_TYPE)
            ->where('profile.status = ?', 1)
            ->where('rule.is_active = ?', 1)
            ->where('link.salesrule_id IN (?)', $giftRuleIds)
            ->group(['profile.id', 'profile.priority', 'profile.pages', 'profile.action_clickable',
                'profile.action_link'])
            ->order(['profile.priority ASC', 'profile.id ASC']));
        if ($profiles === []) {
            return null;
        }

        if (count($profiles) > 1) {
            $this->logger->warning(sprintf(
                self::LOG_PREFIX . '%d active progress bar profiles show a gift rule; profile %s, of the lowest '
                . 'priority value, which the old bar showed, is imported',
                count($profiles),
                $this->text($profiles[0]['id'] ?? null)
            ));
        }

        return $profiles[0];
    }

    /**
     * Read the rows of a profile's child table, or none when the table does not exist
     *
     * @param AdapterInterface $connection Database connection
     * @param string $table Unprefixed table name
     * @param int $profileId Profile id
     * @return list<array<string, mixed>>
     */
    private function profileRows(AdapterInterface $connection, string $table, int $profileId): array
    {
        $table = $this->moduleDataSetup->getTable($table);
        if (!$connection->isTableExists($table)) {
            return [];
        }

        return $this->rows($connection, $connection->select()->from($table)->where('profile_id = ?', $profileId));
    }

    /**
     * Delete the Free Gift gift lines of active carts and make those carts recollect their totals on the next load
     *
     * A line is a Free Gift gift line exactly when the Free Gift mark finds a rule id in its buy request, so a line
     * whose rule id is empty or malformed stays. Child lines and options of a deleted line go with it through the
     * foreign keys.
     *
     * @param AdapterInterface $connection Database connection
     * @return void
     */
    private function removeLegacyGiftLines(AdapterInterface $connection): void
    {
        $itemTable = $this->moduleDataSetup->getTable('quote_item');
        $quoteTable = $this->moduleDataSetup->getTable('quote');
        $candidates = $this->rows($connection, $connection->select()
            ->from(['item' => $itemTable], ['item_id', 'quote_id'])
            ->join(['quote' => $quoteTable], 'quote.entity_id = item.quote_id', [])
            ->join(
                ['option' => $this->moduleDataSetup->getTable('quote_item_option')],
                'option.item_id = item.item_id',
                ['value']
            )
            ->where('quote.is_active = ?', 1)
            ->where('option.code = ?', self::BUY_REQUEST_OPTION)
            ->where('option.value LIKE ?', self::LEGACY_GIFT_MARK_PATTERN));

        $itemIds = [];
        $quoteIds = [];
        foreach ($candidates as $line) {
            if (!$this->isLegacyGift($this->text($line['value'] ?? null))) {
                continue;
            }
            $itemIds[(int)$this->text($line['item_id'] ?? null)] = true;
            $quoteIds[(int)$this->text($line['quote_id'] ?? null)] = true;
        }

        foreach (array_chunk(array_keys($itemIds), self::CHUNK) as $chunk) {
            $connection->delete($itemTable, ['item_id IN (?)' => $chunk]);
        }
        foreach (array_chunk(array_keys($quoteIds), self::CHUNK) as $chunk) {
            $connection->update($quoteTable, ['trigger_recollect' => 1], ['entity_id IN (?)' => $chunk]);
        }

        $this->logger->info(sprintf(
            self::LOG_PREFIX . '%d Free Gift gift lines deleted from %d active carts, which recollect their totals',
            count($itemIds),
            count($quoteIds)
        ));
    }

    /**
     * Check whether a stored buy request is the one of a Free Gift gift line
     *
     * @param string $storedBuyRequest Buy request as stored with the cart line
     * @return bool False for a buy request that cannot be read
     */
    private function isLegacyGift(string $storedBuyRequest): bool
    {
        try {
            $buyRequest = $this->serializer->unserialize($storedBuyRequest);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return is_array($buyRequest) && $this->legacyGiftMark->ruleIdIn($buyRequest) !== null;
    }

    /**
     * Fetch the rows of a select
     *
     * @param AdapterInterface $connection Database connection
     * @param Select $select Query
     * @return list<array<string, mixed>>
     */
    private function rows(AdapterInterface $connection, Select $select): array
    {
        $rows = [];
        foreach ($connection->fetchAll($select) as $row) {
            if (is_array($row)) {
                $rows[] = $this->stringKeyed($row);
            }
        }

        return $rows;
    }

    /**
     * Keep the column-named entries of a fetched row
     *
     * @param array<mixed> $row Fetched row
     * @return array<string, mixed>
     */
    private function stringKeyed(array $row): array
    {
        $keyed = [];
        foreach ($row as $column => $value) {
            if (is_string($column)) {
                $keyed[$column] = $value;
            }
        }

        return $keyed;
    }

    /**
     * Read a column value as text
     *
     * @param mixed $value Column value
     * @return string The value as text; an empty string for null
     */
    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAliases(): array
    {
        return [];
    }
}
