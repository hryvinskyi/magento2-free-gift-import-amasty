<?php
/**
 * Copyright (c) 2026. Volodymyr Hryvinskyi. All rights reserved.
 * Author: Volodymyr Hryvinskyi <volodymyr@hryvinskyi.com>
 * GitHub: https://github.com/hryvinskyi
 */

declare(strict_types=1);

namespace Hryvinskyi\FreeGiftImportAmasty\Test\Integration;

use Hryvinskyi\FreeGiftImportAmasty\Setup\Patch\Data\ImportFreeGiftSetupPatch;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\TestFramework\Fixture\AppIsolation;
use Magento\TestFramework\Fixture\DbIsolation;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * The import on a database Amasty Free Gift never ran on: it runs, writes no setting and only deletes the settings
 * left under the Free Gift paths
 */
#[AppIsolation(true), DbIsolation(true)]
class ImportWithoutLegacyTablesTest extends TestCase
{
    /**
     * @return void
     */
    public function testOnlyDeletesTheFreeGiftSettings(): void
    {
        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        self::assertInstanceOf(ResourceConnection::class, $resource);
        $connection = $resource->getConnection();
        $settings = $resource->getTableName('core_config_data');
        self::assertFalse(
            $connection->isTableExists($resource->getTableName('amasty_ampromo_rule')),
            'The database holds no Free Gift table'
        );
        $connection->insert($settings, [
            'scope' => 'default',
            'scope_id' => 0,
            'path' => 'ampromo/general/tax_include',
            'value' => '1',
        ]);
        $before = $this->targetSettings($connection, $settings);

        $patch = Bootstrap::getObjectManager()->create(ImportFreeGiftSetupPatch::class);
        self::assertInstanceOf(ImportFreeGiftSetupPatch::class, $patch);
        $patch->apply();

        self::assertSame($before, $this->targetSettings($connection, $settings), 'No setting is written');
        self::assertSame(
            '0',
            (string)$connection->fetchOne(
                $connection->select()->from($settings, ['COUNT(*)'])->where('path LIKE ?', 'ampromo/%')
            ),
            'The Free Gift settings are deleted'
        );
    }

    /**
     * Get the stored settings of the free gift module and the cart progress bar
     *
     * @param AdapterInterface $connection Database connection
     * @param string $table Settings table
     * @return array<mixed>
     */
    private function targetSettings(AdapterInterface $connection, string $table): array
    {
        return $connection->fetchAll($connection->select()
            ->from($table, ['scope', 'scope_id', 'path', 'value'])
            ->where('path LIKE ?', 'free_gift/%')
            ->orWhere('path LIKE ?', 'cart_progress_bar/%')
            ->order(['path', 'scope', 'scope_id']));
    }
}
