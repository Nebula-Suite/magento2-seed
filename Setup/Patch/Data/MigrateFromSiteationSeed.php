<?php

declare(strict_types=1);

namespace Nebula\Seed\Setup\Patch\Data;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\NonTransactionableInterface;
use Nebula\Seed\Model\Tracking\EntityTracker;

/**
 * Carries a shop seeded by the module under its old name (Siteation_Seed) over to Nebula_Seed:
 * tracking rows, snapshot flags, config paths, the setup_module row and the attribute sets the
 * bundled profiles named "Siteation <Type>". Teardown and reseed then find what the old module made.
 *
 * Not transactional: it renames or drops a table, and DDL inside the patch transaction waits forever on
 * its own metadata lock.
 */
class MigrateFromSiteationSeed implements DataPatchInterface, NonTransactionableInterface
{
    private const OLD_TABLE = 'siteation_seed_entity';
    private const OLD_PREFIX = 'siteation_seed';
    private const NEW_PREFIX = 'nebula_seed';
    private const OLD_MODULE = 'Siteation_Seed';
    private const NEW_MODULE = 'Nebula_Seed';
    private const OLD_SET_PREFIX = 'Siteation ';
    private const NEW_SET_PREFIX = 'Nebula ';

    /**
     * @param ModuleDataSetupInterface $setup
     */
    public function __construct(private readonly ModuleDataSetupInterface $setup)
    {
    }

    /**
     * @return $this
     */
    public function apply(): self
    {
        $connection = $this->setup->getConnection();
        $connection->startSetup();
        $this->moveTrackingRows($connection);
        $this->renameFlags($connection);
        $this->renameConfigPaths($connection);
        $this->renameModuleRow($connection);
        $this->renameAttributeSets($connection);
        $connection->endSetup();

        return $this;
    }

    /**
     * Renames the old tracking table, or merges it into the new one when declarative schema made that.
     *
     * @param AdapterInterface $connection
     * @return void
     */
    private function moveTrackingRows(AdapterInterface $connection): void
    {
        $old = $this->setup->getTable(self::OLD_TABLE);
        $new = $this->setup->getTable(EntityTracker::TABLE);
        if (!$connection->isTableExists($old)) {
            if ($connection->isTableExists($new)) {
                // A run that died between rename and index rename leaves the old index names behind.
                $this->renameIndexes($connection, $new);
            }
            return;
        }
        // The first setup:upgrade after the package swap reads the old module list for declarative
        // schema, so the new table often does not exist yet when this patch runs.
        if (!$connection->isTableExists($new)) {
            $connection->renameTable($old, $new);
            $this->renameIndexes($connection, $new);
            return;
        }
        $columns = array_keys($connection->describeTable($new));
        $oldColumns = array_keys($connection->describeTable($old));
        // entry_id is left out so old rows get fresh ids instead of colliding with the new table's.
        $shared = array_values(array_diff(array_intersect($columns, $oldColumns), ['entry_id']));
        // INSERT IGNORE: a row the new module already wrote for the same natural key wins over the old one.
        $connection->query($connection->insertFromSelect(
            $connection->select()->from($old, $shared),
            $new,
            $shared,
            AdapterInterface::INSERT_IGNORE
        ));
        $connection->dropTable($old);
    }

    /**
     * Gives a renamed table the index names declarative schema expects, else it adds a second set.
     *
     * The names come from the connection's own resolver, as declarative schema does: a table prefix or
     * MySQL's 64 character cap changes them, so they cannot be derived by swapping a prefix.
     *
     * @param AdapterInterface $connection
     * @param string $table
     * @return void
     */
    private function renameIndexes(AdapterInterface $connection, string $table): void
    {
        foreach ($connection->getIndexList($table) as $index) {
            if (strtolower((string) $index['INDEX_TYPE']) === AdapterInterface::INDEX_TYPE_PRIMARY) {
                continue;
            }
            $name = (string) $index['KEY_NAME'];
            $expected = $connection->getIndexName($table, $index['COLUMNS_LIST'], $index['INDEX_TYPE']);
            if ($name === $expected) {
                continue;
            }
            $connection->dropIndex($table, $name);
            $connection->addIndex($table, $expected, $index['COLUMNS_LIST'], $index['INDEX_TYPE']);
        }
    }

    /**
     * @param AdapterInterface $connection
     * @return void
     */
    private function renameFlags(AdapterInterface $connection): void
    {
        $table = $this->setup->getTable('flag');
        $codes = $connection->fetchCol(
            $connection->select()->from($table, 'flag_code')
                ->where('flag_code LIKE ?', self::OLD_PREFIX . '\_%')
        );
        foreach ($codes as $code) {
            $target = self::NEW_PREFIX . substr((string) $code, strlen(self::OLD_PREFIX));
            $taken = (bool) $connection->fetchOne(
                $connection->select()->from($table, 'flag_id')->where('flag_code = ?', $target)
            );
            if ($taken) {
                $connection->delete($table, ['flag_code = ?' => $code]);
                continue;
            }
            $connection->update($table, ['flag_code' => $target], ['flag_code = ?' => $code]);
        }
    }

    /**
     * @param AdapterInterface $connection
     * @return void
     */
    private function renameConfigPaths(AdapterInterface $connection): void
    {
        $table = $this->setup->getTable('core_config_data');
        $rows = $connection->fetchAll(
            $connection->select()->from($table, ['config_id', 'scope', 'scope_id', 'path'])
                ->where('path LIKE ?', self::OLD_PREFIX . '/%')
        );
        foreach ($rows as $row) {
            $target = self::NEW_PREFIX . substr((string) $row['path'], strlen(self::OLD_PREFIX));
            $taken = (bool) $connection->fetchOne(
                $connection->select()->from($table, 'config_id')
                    ->where('scope = ?', $row['scope'])
                    ->where('scope_id = ?', $row['scope_id'])
                    ->where('path = ?', $target)
            );
            if ($taken) {
                $connection->delete($table, ['config_id = ?' => $row['config_id']]);
                continue;
            }
            $connection->update($table, ['path' => $target], ['config_id = ?' => $row['config_id']]);
        }
    }

    /**
     * @param AdapterInterface $connection
     * @return void
     */
    private function renameModuleRow(AdapterInterface $connection): void
    {
        $table = $this->setup->getTable('setup_module');
        $taken = (bool) $connection->fetchOne(
            $connection->select()->from($table, 'module')->where('module = ?', self::NEW_MODULE)
        );
        if ($taken) {
            $connection->delete($table, ['module = ?' => self::OLD_MODULE]);
            return;
        }
        $connection->update($table, ['module' => self::NEW_MODULE], ['module = ?' => self::OLD_MODULE]);
    }

    /**
     * Renames only attribute sets the seed itself tracked, so a merchant's own set keeps its name.
     *
     * @param AdapterInterface $connection
     * @return void
     */
    private function renameAttributeSets(AdapterInterface $connection): void
    {
        $tracking = $this->setup->getTable(EntityTracker::TABLE);
        $sets = $this->setup->getTable('eav_attribute_set');
        $rows = $connection->fetchAll(
            $connection->select()->from($tracking, ['entry_id', 'entity_id', 'natural_key'])
                ->where('entity_type = ?', EntityTracker::TYPE_ATTRIBUTE_SET)
                ->where('natural_key LIKE ?', self::OLD_SET_PREFIX . '%')
        );
        foreach ($rows as $row) {
            $name = self::NEW_SET_PREFIX . substr((string) $row['natural_key'], strlen(self::OLD_SET_PREFIX));
            $connection->update(
                $sets,
                ['attribute_set_name' => $name],
                ['attribute_set_id = ?' => (int) $row['entity_id'], 'attribute_set_name = ?' => $row['natural_key']]
            );
            $connection->update($tracking, ['natural_key' => $name], ['entry_id = ?' => (int) $row['entry_id']]);
        }
    }

    /**
     * @return string[]
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * @return string[]
     */
    public function getAliases(): array
    {
        return [];
    }
}
