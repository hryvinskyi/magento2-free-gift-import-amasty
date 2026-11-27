<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Model;

use Hryvinskyi\CartProgressBar\Api\LinkPolicyInterface;
use Hryvinskyi\CartProgressBar\Api\PageTypesInterface;
use Hryvinskyi\FreeGiftImportAmasty\Api\SettingsMapperInterface;

/**
 * Maps Amasty Free Gift and its Free Bar profile onto the free gift and cart progress bar settings
 *
 * Labels go to the store view of their row, or to the default scope for a row of all store views, with the Free Bar
 * placeholders renamed and any markup reduced to its text, since the bar prints text. The bar is on for the profile's
 * store views and off by default, on the profile's pages the bar has a page type for; every other page is noted. The
 * spent flags keep their scope, except a store view row, which has no counterpart; the cart message becomes the gift
 * line note at its own scope. A spent flag or cart message never saved at the default scope gets Free Gift's own
 * default there, since the new settings default to other values.
 */
class SettingsMapper implements SettingsMapperInterface
{
    private const SCOPE_DEFAULT = 'default';
    private const SCOPE_STORES = 'stores';
    private const ALL_STORE_VIEWS = 0;

    /**
     * Target path of each label action of the legacy profile
     */
    private const LABEL_PATHS = [
        'init_message' => 'free_gift/bar/label_initial',
        'progress_message' => 'free_gift/bar/label_progress',
        'achieved_message' => 'free_gift/bar/label_achieved',
        'terms_message' => 'free_gift/bar/label_terms',
    ];

    /**
     * Legacy placeholders and the ones the bar fills in
     */
    private const PLACEHOLDERS = [
        '{{ruleGoalLeft}}' => '{{goal_left}}',
        '{{ruleGoal}}' => '{{goal}}',
    ];

    /**
     * Target path of each legacy spent flag; the target has no store view scope
     */
    private const SPENT_PATHS = [
        'ampromo/general/tax_include' => 'free_gift/spent/include_tax',
        'ampromo/general/discount_include' => 'free_gift/spent/subtract_discount',
    ];

    private const CART_MESSAGE_PATH = 'ampromo/messages/cart_message';

    /**
     * Target path of each mapped setting, and the value Free Gift's own configuration gave it while never saved
     */
    private const LEGACY_DEFAULTS = [
        'ampromo/general/tax_include' => ['free_gift/spent/include_tax', '0'],
        'ampromo/general/discount_include' => ['free_gift/spent/subtract_discount', '0'],
        self::CART_MESSAGE_PATH => [self::GIFT_LINE_NOTE_PATH, 'FREE!'],
    ];

    private const GIFT_LINE_NOTE_PATH = 'free_gift/cart/gift_line_note';
    private const ENABLED_PATHS = ['free_gift/bar/enabled', 'cart_progress_bar/general/enabled'];
    private const RULE_ID_PATH = 'free_gift/bar/rule_id';
    private const LINK_URL_PATH = 'free_gift/bar/link_url';
    private const PAGE_TYPES_PATH = 'cart_progress_bar/general/page_types';

    /**
     * @param LinkPolicyInterface $linkPolicy Tells which links the bar accepts
     * @param PageTypesInterface $pageTypes Tells which pages the bar can be shown on
     */
    public function __construct(
        private readonly LinkPolicyInterface $linkPolicy,
        private readonly PageTypesInterface $pageTypes
    ) {
    }

    /**
     * @inheritDoc
     */
    public function map(?array $profile, array $labels, array $storeIds, array $settings): array
    {
        $writes = [];
        $notes = [];

        foreach ($settings as $setting) {
            $this->mapSetting($setting, $writes, $notes);
        }
        $this->writeLegacyDefaults($settings, $writes);

        if ($profile !== null) {
            $this->mapProfile($profile, $storeIds, $writes, $notes);
            foreach ($labels as $label) {
                $this->mapLabel($label, $writes, $notes);
            }
        }

        return ['writes' => $writes, 'notes' => $notes];
    }

    /**
     * Write the Free Gift default of every setting the store never saved at the default scope
     *
     * Such a setting held the default of Free Gift's own configuration, which differs from the default of its
     * counterpart, so the counterpart gets the old default written at the default scope.
     *
     * @param list<array<string, mixed>> $settings Free Gift settings rows
     * @param list<array{path: string, scope: string, scope_id: int, value: string}> $writes Writes collected so far
     * @return void
     */
    private function writeLegacyDefaults(array $settings, array &$writes): void
    {
        $savedAtDefault = [];
        foreach ($settings as $setting) {
            if ($this->text($setting['scope'] ?? null) === self::SCOPE_DEFAULT) {
                $savedAtDefault[$this->text($setting['path'] ?? null)] = true;
            }
        }

        foreach (self::LEGACY_DEFAULTS as $path => [$target, $default]) {
            if (!isset($savedAtDefault[$path])) {
                $writes[] = $this->write($target, self::SCOPE_DEFAULT, 0, $default);
            }
        }
    }

    /**
     * Map one settings row of the legacy promotion
     *
     * @param array<string, mixed> $setting Settings row
     * @param list<array{path: string, scope: string, scope_id: int, value: string}> $writes Writes collected so far
     * @param list<string> $notes Notes collected so far
     * @return void
     */
    private function mapSetting(array $setting, array &$writes, array &$notes): void
    {
        $path = $this->text($setting['path'] ?? null);
        $value = $setting['value'] ?? null;
        $scope = $this->text($setting['scope'] ?? null);
        $scopeId = (int)$this->text($setting['scope_id'] ?? null);
        if (!is_scalar($value)) {
            return;
        }

        if ($path === self::CART_MESSAGE_PATH) {
            $writes[] = $this->write(self::GIFT_LINE_NOTE_PATH, $scope, $scopeId, (string)$value);
            return;
        }

        $target = self::SPENT_PATHS[$path] ?? null;
        if ($target === null) {
            return;
        }

        if ($scope === self::SCOPE_STORES) {
            $notes[] = sprintf(
                '%s at %s %d is not copied: %s has no store view scope',
                $path,
                $scope,
                $scopeId,
                $target
            );
            return;
        }

        $writes[] = $this->write($target, $scope, $scopeId, (string)$value);
    }

    /**
     * Map the profile's store views, gift rule, pages and link
     *
     * @param array<string, mixed> $profile Progress bar profile with the id of its gift rule
     * @param list<int|string> $storeIds Store views the profile is shown on
     * @param list<array{path: string, scope: string, scope_id: int, value: string}> $writes Writes collected so far
     * @param list<string> $notes Notes collected so far
     * @return void
     */
    private function mapProfile(array $profile, array $storeIds, array &$writes, array &$notes): void
    {
        $storeIds = array_values(array_unique(array_map('intval', $storeIds)));
        $onEverywhere = in_array(self::ALL_STORE_VIEWS, $storeIds, true);

        foreach (self::ENABLED_PATHS as $path) {
            $writes[] = $this->write($path, self::SCOPE_DEFAULT, 0, $onEverywhere ? '1' : '0');
            if ($onEverywhere) {
                continue;
            }
            foreach ($storeIds as $storeId) {
                $writes[] = $this->write($path, self::SCOPE_STORES, $storeId, '1');
            }
        }

        $ruleId = $this->text($profile['salesrule_id'] ?? null);
        $writes[] = $this->write(self::RULE_ID_PATH, self::SCOPE_DEFAULT, 0, $ruleId);

        $pages = $this->text($profile['pages'] ?? null);
        if ($pages !== '') {
            $writes[] = $this->write(self::PAGE_TYPES_PATH, self::SCOPE_DEFAULT, 0, $this->knownPages($pages, $notes));
        }

        $link = $this->text($profile['action_link'] ?? null);
        if ($this->text($profile['action_clickable'] ?? null) !== '1' || $link === '') {
            return;
        }
        if (!$this->linkPolicy->accepts($link)) {
            $notes[] = sprintf('Link "%s" is refused by the cart progress bar; the bar is not a link', $link);
            return;
        }

        $writes[] = $this->write(self::LINK_URL_PATH, self::SCOPE_DEFAULT, 0, $link);
    }

    /**
     * Keep the pages the bar has a page type for, and note every other one
     *
     * @param string $pages Comma-separated page codes of the profile
     * @param list<string> $notes Notes collected so far
     * @return string Comma-separated codes of the pages the bar can be shown on, in the profile's order
     */
    private function knownPages(string $pages, array &$notes): string
    {
        $known = [];
        foreach (explode(',', $pages) as $code) {
            if ($this->pageTypes->actionOf($code) !== null) {
                $known[] = $code;
                continue;
            }
            $notes[] = sprintf(
                'Page "%s" of the progress bar profile is not copied: the cart progress bar has no such page type',
                $code
            );
        }

        return implode(',', $known);
    }

    /**
     * Map one label row of the profile
     *
     * @param array<string, mixed> $label Label row
     * @param list<array{path: string, scope: string, scope_id: int, value: string}> $writes Writes collected so far
     * @param list<string> $notes Notes collected so far
     * @return void
     */
    private function mapLabel(array $label, array &$writes, array &$notes): void
    {
        $path = self::LABEL_PATHS[$this->text($label['action'] ?? null)] ?? null;
        if ($path === null) {
            return;
        }

        $storeId = (int)$this->text($label['store_id'] ?? null);
        $source = $this->text($label['label'] ?? null);
        $text = trim((string)preg_replace(
            '/\s+/u',
            ' ',
            html_entity_decode(strip_tags($source), ENT_QUOTES | ENT_HTML5, 'UTF-8')
        ));
        if ($text !== $source) {
            $notes[] = sprintf('%s of store %d: "%s" is written as "%s"', $path, $storeId, $source, $text);
        }

        $writes[] = $storeId === self::ALL_STORE_VIEWS
            ? $this->write($path, self::SCOPE_DEFAULT, 0, strtr($text, self::PLACEHOLDERS))
            : $this->write($path, self::SCOPE_STORES, $storeId, strtr($text, self::PLACEHOLDERS));
    }

    /**
     * Build one write
     *
     * @param string $path Setting path
     * @param string $scope Scope: default, websites or stores
     * @param int $scopeId Website or store view id; 0 for the default scope
     * @param string $value Value to store
     * @return array{path: string, scope: string, scope_id: int, value: string}
     */
    private function write(string $path, string $scope, int $scopeId, string $value): array
    {
        return ['path' => $path, 'scope' => $scope, 'scope_id' => $scopeId, 'value' => $value];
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
