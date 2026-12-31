<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;
use Throwable;

class Migration_return_link extends Migration
{
    private const INDEX_NAME    = 'return_sale_line';
    private const PERMISSION_ID = 'sales_return_no_receipt';
    private const CONFIG_KEYS   = ['return_link_sale_id_at_update', 'return_link_sale_time_at_update'];

    /**
     * Adds original sale links to returned lines and grants no-receipt returns to existing Sales users.
     */
    public function up(): void
    {
        $this->db->resetDataCache();

        $columns = [];
        if (! $this->db->fieldExists('return_sale_id', 'sales_items')) {
            $columns['return_sale_id'] = [
                'type'       => 'INT',
                'constraint' => 10,
                'null'       => true,
                'default'    => null,
                'after'      => 'line',
            ];
        }
        if (! $this->db->fieldExists('return_line', 'sales_items')) {
            $columns['return_line'] = [
                'type'       => 'INT',
                'constraint' => 3,
                'null'       => true,
                'default'    => null,
                'after'      => 'return_sale_id',
            ];
        }
        if ($columns !== []) {
            $this->forge->addColumn('sales_items', $columns);
            $this->db->resetDataCache();
        }

        if (! $this->indexExists(self::INDEX_NAME, 'sales_items')) {
            $table = $this->db->prefixTable('sales_items');
            $this->db->query('ALTER TABLE `' . $table . '` ADD INDEX `' . self::INDEX_NAME . '` (`return_sale_id`, `return_line`)');
        }

        $highest_sale_id = $this->db->table('sales')->selectMax('sale_id', 'highest_sale_id')->where('sale_status', COMPLETED)->get()->getRow()->highest_sale_id;
        $highest_time    = $this->db->table('sales')->selectMax('sale_time', 'highest_sale_time')->where('sale_status', COMPLETED)->get()->getRow()->highest_sale_time;
        $markers         = [
            self::CONFIG_KEYS[0] => $highest_sale_id === null ? '0' : (string) $highest_sale_id,
            self::CONFIG_KEYS[1] => $highest_time === null ? '' : (string) $highest_time,
        ];

        foreach ($markers as $key => $value) {
            $this->db->table('app_config')->ignore(true)->insert(['key' => $key, 'value' => $value]);
        }

        $permissions_table = $this->db->prefixTable('permissions');
        $grants_table      = $this->db->prefixTable('grants');
        $this->db->transStart();

        try {
            $permission_exists = $this->db->table($permissions_table)->where('permission_id', self::PERMISSION_ID)->countAllResults() > 0;
            if (! $permission_exists) {
                $this->db->table($permissions_table)->insert([
                    'permission_id' => self::PERMISSION_ID,
                    'module_id'     => 'sales',
                    'location_id'   => null,
                ]);
            }

            if (! $permission_exists) {
                $sales_person_ids = array_values(array_unique(array_map('intval', array_column(
                    $this->db->table($grants_table)->select('person_id')->where('permission_id', 'sales')->get()->getResultArray(),
                    'person_id',
                ))));

                foreach ($sales_person_ids as $person_id) {
                    $this->db->table($grants_table)->ignore(true)->insert([
                        'permission_id' => self::PERMISSION_ID,
                        'person_id'     => $person_id,
                        'menu_group'    => '--',
                    ]);
                }
            }

            $this->db->transComplete();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        if (! $this->db->transStatus()) {
            throw new RuntimeException('Cannot add receipt return links and permissions: the database transaction failed.');
        }
    }

    /**
     * Removes the schema, markers, and permission rows introduced by this migration.
     */
    public function down(): void
    {
        $permissions_table = $this->db->prefixTable('permissions');
        $grants_table      = $this->db->prefixTable('grants');
        $this->db->transStart();

        try {
            $this->db->table($grants_table)->where('permission_id', self::PERMISSION_ID)->delete();
            $this->db->table($permissions_table)->where('permission_id', self::PERMISSION_ID)->delete();
            $this->db->table('app_config')->whereIn('key', self::CONFIG_KEYS)->delete();
            $this->db->transComplete();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        if (! $this->db->transStatus()) {
            throw new RuntimeException('Cannot remove receipt return links and permissions: the database transaction failed.');
        }

        if ($this->indexExists(self::INDEX_NAME, 'sales_items')) {
            $table = $this->db->prefixTable('sales_items');
            $this->db->query('ALTER TABLE `' . $table . '` DROP INDEX `' . self::INDEX_NAME . '`');
        }

        $this->db->resetDataCache();

        foreach (['return_line', 'return_sale_id'] as $column) {
            if ($this->db->fieldExists($column, 'sales_items')) {
                $this->forge->dropColumn('sales_items', $column);
                $this->db->resetDataCache();
            }
        }
    }

    private function indexExists(string $index_name, string $table_name): bool
    {
        $table = $this->db->prefixTable($table_name);

        return $this->db->query('SHOW INDEX FROM `' . $table . '` WHERE `Key_name` = ?', [$index_name])->getNumRows() > 0;
    }
}
