<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Api;

/**
 * Turns the settings of Amasty Free Gift and its Free Bar profile into the settings of the free gift module and the
 * cart progress bar
 */
interface SettingsMapperInterface
{
    /**
     * Map the legacy rows to the settings to write
     *
     * @param array<string, mixed>|null $profile The Free Bar profile shown for the gift rule (`salesrule_id`, `pages`,
     *     `action_clickable`, `action_link`), or null for none
     * @param list<array<string, mixed>> $labels Label rows of that profile (`store_id`, `action`, `label`)
     * @param list<int|string> $storeIds Store views the profile is shown on; 0 stands for all store views
     * @param list<array<string, mixed>> $settings Free Gift settings rows (`scope`, `scope_id`, `path`, `value`)
     * @return array{
     *     writes: list<array{path: string, scope: string, scope_id: int, value: string}>,
     *     notes: list<string>
     * } The settings to write, and a line for every value that was changed or left out on the way
     */
    public function map(?array $profile, array $labels, array $storeIds, array $settings): array;
}
