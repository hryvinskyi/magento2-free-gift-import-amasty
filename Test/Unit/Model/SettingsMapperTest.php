<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Test\Unit\Model;

use Hryvinskyi\CartProgressBar\Model\LinkPolicy;
use Hryvinskyi\CartProgressBar\Model\PageTypes;
use Hryvinskyi\FreeGiftImportAmasty\Model\SettingsMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Turns the settings of Amasty Free Gift and its Free Bar profile into the settings of the free gift module and the
 * cart progress bar
 */
class SettingsMapperTest extends TestCase
{
    private const PROFILE = [
        'salesrule_id' => '189',
        'pages' => 'home,category,search,cart',
        'action_clickable' => '1',
        'action_link' => 'https://www.example.com/lamp.html',
    ];

    /**
     * Test: every label of a store goes to that store with both placeholders translated
     *
     * @return void
     */
    public function testCopiesTheLabelsOfAStoreWithThePlaceholdersTranslated(): void
    {
        $writes = $this->map(self::PROFILE, [
            ['store_id' => '3', 'action' => 'init_message', 'label' => 'Spend {{ruleGoal}} & get a FREE lamp!'],
            ['store_id' => '3', 'action' => 'progress_message', 'label' => 'Spend {{ruleGoalLeft}} more!'],
            ['store_id' => '3', 'action' => 'achieved_message', 'label' => 'Free gift unlocked!'],
            ['store_id' => '3', 'action' => 'terms_message', 'label' => 'Spend {{ruleGoal}}, {{ruleGoalLeft}} to go'],
        ], ['3', '4'], [])['writes'];

        self::assertSame('Spend {{goal}} & get a FREE lamp!', $writes['stores/3 free_gift/bar/label_initial']);
        self::assertSame('Spend {{goal_left}} more!', $writes['stores/3 free_gift/bar/label_progress']);
        self::assertSame('Free gift unlocked!', $writes['stores/3 free_gift/bar/label_achieved']);
        self::assertSame('Spend {{goal}}, {{goal_left}} to go', $writes['stores/3 free_gift/bar/label_terms']);
        self::assertSame([], $this->labelWritesOf($writes, 'stores/4'), 'A store without labels gets none');
    }

    /**
     * Test: a label set for all store views becomes the default label
     *
     * @return void
     */
    public function testWritesALabelOfAllStoreViewsAtTheDefaultScope(): void
    {
        $writes = $this->map(self::PROFILE, [
            ['store_id' => '0', 'action' => 'init_message', 'label' => 'Spend {{ruleGoal}}'],
        ], ['3'], [])['writes'];

        self::assertSame('Spend {{goal}}', $writes['default/0 free_gift/bar/label_initial']);
        self::assertArrayNotHasKey('stores/0 free_gift/bar/label_initial', $writes);
    }

    /**
     * Test: a label holding markup is written as its text, and the change is reported
     *
     * @return void
     */
    public function testStripsTheMarkupOfALabelAndReportsIt(): void
    {
        $result = $this->map(self::PROFILE, [
            ['store_id' => '3', 'action' => 'init_message', 'label' => '<strong>Spend {{ruleGoal}}</strong> &amp; win'],
        ], ['3'], []);

        self::assertSame('Spend {{goal}} & win', $result['writes']['stores/3 free_gift/bar/label_initial']);
        self::assertCount(1, $result['notes']);
        self::assertStringContainsString('<strong>Spend {{ruleGoal}}</strong> &amp; win', $result['notes'][0]);
    }

    /**
     * Test: both the gift goal and the bar are on for the profile's stores and off by default
     *
     * @return void
     */
    public function testEnablesTheBarForTheProfileStoresOnly(): void
    {
        $writes = $this->map(self::PROFILE, [], ['3', '12'], [])['writes'];

        foreach (['free_gift/bar/enabled', 'cart_progress_bar/general/enabled'] as $path) {
            self::assertSame('0', $writes['default/0 ' . $path]);
            self::assertSame('1', $writes['stores/3 ' . $path]);
            self::assertSame('1', $writes['stores/12 ' . $path]);
        }
    }

    /**
     * Test: a profile shown on all store views turns the bar on by default
     *
     * @return void
     */
    public function testEnablesTheBarByDefaultForAProfileOfAllStoreViews(): void
    {
        $writes = $this->map(self::PROFILE, [], ['0'], [])['writes'];

        self::assertSame('1', $writes['default/0 free_gift/bar/enabled']);
        self::assertSame('1', $writes['default/0 cart_progress_bar/general/enabled']);
        self::assertArrayNotHasKey('stores/0 free_gift/bar/enabled', $writes);
    }

    /**
     * Test: the rule, the pages and the link of the profile become default settings
     *
     * @return void
     */
    public function testCopiesTheRuleThePagesAndTheLinkAtTheDefaultScope(): void
    {
        $result = $this->map(self::PROFILE, [], ['3'], []);
        $writes = $result['writes'];

        self::assertSame('189', $writes['default/0 free_gift/bar/rule_id']);
        self::assertSame('home,category,search,cart', $writes['default/0 cart_progress_bar/general/page_types']);
        self::assertSame('https://www.example.com/lamp.html', $writes['default/0 free_gift/bar/link_url']);
        self::assertSame([], $result['notes'], 'Pages the bar has are copied without a note');
    }

    /**
     * Test: a page the bar has no page type for is left out of the pages, and a note names it
     *
     * @param string $pages Pages of the profile
     * @param string $expected Pages written for the bar
     * @param string $dropped The page left out
     * @return void
     */
    #[DataProvider('pagesWithoutAPageTypeProvider')]
    public function testLeavesOutAPageTheBarHasNoPageTypeForAndNamesIt(
        string $pages,
        string $expected,
        string $dropped
    ): void {
        $result = $this->map(['pages' => $pages] + self::PROFILE, [], ['3'], []);

        self::assertSame($expected, $result['writes']['default/0 cart_progress_bar/general/page_types']);
        self::assertCount(1, $result['notes']);
        self::assertStringContainsString('"' . $dropped . '"', $result['notes'][0]);
    }

    /**
     * Pages with one the bar has no page type for
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function pagesWithoutAPageTypeProvider(): array
    {
        return [
            'a known page beside an unknown one keeps the known one' => ['home,other', 'home', 'other'],
            'no known page leaves the bar on no page' => ['checkout', '', 'checkout'],
        ];
    }

    /**
     * Test: a link the bar would refuse, or a bar that is not clickable, leaves the link empty
     *
     * @return void
     */
    public function testWritesNoLinkTheBarRefusesOrForABarThatIsNotClickable(): void
    {
        $refused = $this->map(['action_link' => 'javascript:alert(1)'] + self::PROFILE, [], ['3'], []);
        $notClickable = $this->map(['action_clickable' => '0'] + self::PROFILE, [], ['3'], []);

        self::assertArrayNotHasKey('default/0 free_gift/bar/link_url', $refused['writes']);
        self::assertStringContainsString('javascript:alert(1)', implode("\n", $refused['notes']));
        self::assertArrayNotHasKey('default/0 free_gift/bar/link_url', $notClickable['writes']);
        self::assertArrayHasKey('default/0 free_gift/bar/rule_id', $notClickable['writes']);
    }

    /**
     * Test: the spent flags are copied at their own default or website scope; a store-scope flag is dropped and reported
     *
     * @return void
     */
    public function testCopiesTheSpentFlagsAtTheirOwnScope(): void
    {
        $result = $this->map(self::PROFILE, [], ['3'], [
            ['scope' => 'default', 'scope_id' => '0', 'path' => 'ampromo/general/tax_include', 'value' => '1'],
            ['scope' => 'websites', 'scope_id' => '2', 'path' => 'ampromo/general/tax_include', 'value' => '0'],
            ['scope' => 'stores', 'scope_id' => '3', 'path' => 'ampromo/general/tax_include', 'value' => '0'],
            ['scope' => 'default', 'scope_id' => '0', 'path' => 'ampromo/general/discount_include', 'value' => '0'],
        ]);

        self::assertSame('1', $result['writes']['default/0 free_gift/spent/include_tax']);
        self::assertSame('0', $result['writes']['websites/2 free_gift/spent/include_tax']);
        self::assertSame('0', $result['writes']['default/0 free_gift/spent/subtract_discount']);
        self::assertArrayNotHasKey('stores/3 free_gift/spent/include_tax', $result['writes']);
        self::assertStringContainsString('stores 3', implode("\n", $result['notes']));
    }

    /**
     * Test: the cart message becomes the gift line note at every scope it was set
     *
     * @return void
     */
    public function testCopiesTheCartMessageIntoTheGiftLineNote(): void
    {
        $writes = $this->map(self::PROFILE, [], ['3'], [
            ['scope' => 'default', 'scope_id' => '0', 'path' => 'ampromo/messages/cart_message', 'value' => 'Free!'],
            ['scope' => 'stores', 'scope_id' => '4', 'path' => 'ampromo/messages/cart_message', 'value' => 'Gratis!'],
        ])['writes'];

        self::assertSame('Free!', $writes['default/0 free_gift/cart/gift_line_note']);
        self::assertSame('Gratis!', $writes['stores/4 free_gift/cart/gift_line_note']);
    }

    /**
     * Test: a setting the store never saved at the default scope held the old module's default, which is written at
     * the default scope, since the new settings default to other values
     *
     * @return void
     */
    public function testWritesTheOldDefaultOfASettingNeverSavedAtTheDefaultScope(): void
    {
        $writes = $this->map(null, [], [], [
            ['scope' => 'websites', 'scope_id' => '2', 'path' => 'ampromo/general/tax_include', 'value' => '1'],
        ])['writes'];

        self::assertSame('0', $writes['default/0 free_gift/spent/include_tax'], 'A row of a website only');
        self::assertSame('1', $writes['websites/2 free_gift/spent/include_tax']);
        self::assertSame('0', $writes['default/0 free_gift/spent/subtract_discount'], 'No row at all');
        self::assertSame('FREE!', $writes['default/0 free_gift/cart/gift_line_note'], 'No row at all');
    }

    /**
     * Test: without a profile only the spent flags and the note are written, each default row copied once
     *
     * @return void
     */
    public function testWritesOnlyTheSpentFlagsAndTheNoteWithoutAProfile(): void
    {
        $writes = $this->map(null, [], [], [
            ['scope' => 'default', 'scope_id' => '0', 'path' => 'ampromo/general/tax_include', 'value' => '1'],
            ['scope' => 'default', 'scope_id' => '0', 'path' => 'ampromo/general/discount_include', 'value' => '1'],
            ['scope' => 'default', 'scope_id' => '0', 'path' => 'ampromo/messages/cart_message', 'value' => 'Free!'],
            ['scope' => 'default', 'scope_id' => '0', 'path' => 'ampromo/messages/popup_title', 'value' => 'Pick'],
        ])['writes'];

        self::assertSame([
            'default/0 free_gift/cart/gift_line_note',
            'default/0 free_gift/spent/include_tax',
            'default/0 free_gift/spent/subtract_discount',
        ], $this->sortedKeys($writes));
    }

    /**
     * Run the mapper and index its writes by scope, scope id and path
     *
     * @param array<string, string>|null $profile Progress bar profile row with the id of its gift rule
     * @param list<array{store_id: string, action: string, label: string}> $labels Label rows of the profile
     * @param list<string> $storeIds Store views of the profile
     * @param list<array{scope: string, scope_id: string, path: string, value: string|null}> $settings Promotion settings
     * @return array{writes: array<string, string>, notes: list<string>}
     */
    private function map(?array $profile, array $labels, array $storeIds, array $settings): array
    {
        $pageTypes = new PageTypes(array_fill_keys(
            ['home', 'category', 'search', 'cart', 'product'],
            ['action' => 'any_page_view', 'label' => 'Page']
        ));
        $result = (new SettingsMapper(new LinkPolicy(), $pageTypes))->map($profile, $labels, $storeIds, $settings);
        $writes = [];
        foreach ($result['writes'] as $write) {
            $key = $write['scope'] . '/' . $write['scope_id'] . ' ' . $write['path'];
            self::assertArrayNotHasKey($key, $writes, 'Each setting is written once');
            $writes[$key] = $write['value'];
        }

        return ['writes' => $writes, 'notes' => $result['notes']];
    }

    /**
     * Get the label writes of one scope
     *
     * @param array<string, string> $writes Writes indexed by scope, scope id and path
     * @param string $scope Scope and scope id, such as `stores/4`
     * @return array<string, string>
     */
    private function labelWritesOf(array $writes, string $scope): array
    {
        return array_filter(
            $writes,
            static fn (string $key): bool => str_starts_with($key, $scope . ' free_gift/bar/label_'),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Get the keys of the writes in sorted order
     *
     * @param array<string, string> $writes Writes indexed by scope, scope id and path
     * @return list<string>
     */
    private function sortedKeys(array $writes): array
    {
        $keys = array_keys($writes);
        sort($keys);

        return $keys;
    }
}
