<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use Config\ShopLockdown;
use RuntimeException;
use Throwable;

class Migration_restore_suppliers extends Migration
{
    /**
     * Restores Merchant access for active administrators without changing staff grants.
     *
     * @throws RuntimeException When the transaction fails.
     */
    public function up(): void
    {
        $modules_table     = $this->db->prefixTable('modules');
        $permissions_table = $this->db->prefixTable('permissions');
        $grants_table      = $this->db->prefixTable('grants');
        $employees_table   = $this->db->prefixTable('employees');
        $active_admin_ids  = array_values(array_unique(array_map('intval', array_column(
            $this->db->table($grants_table)
                ->select('grants.person_id')
                ->join($employees_table . ' AS employees', 'employees.person_id = grants.person_id')
                ->where('grants.permission_id', 'config')
                ->where('employees.deleted', 0)
                ->get()
                ->getResultArray(),
            'person_id',
        ))));

        $this->db->transStart();

        try {
            if ($this->db->table($modules_table)->where('module_id', 'suppliers')->countAllResults() === 0) {
                $this->db->table($modules_table)->insert([
                    'name_lang_key' => 'module_suppliers',
                    'desc_lang_key' => 'module_suppliers_desc',
                    'sort'          => 40,
                    'module_id'     => 'suppliers',
                ]);
            }

            if ($this->db->table($permissions_table)->where('permission_id', 'suppliers')->countAllResults() === 0) {
                $this->db->table($permissions_table)->insert([
                    'permission_id' => 'suppliers',
                    'module_id'     => 'suppliers',
                    'location_id'   => null,
                ]);
            }

            foreach ($active_admin_ids as $person_id) {
                $menu_group = ShopLockdown::menu_group('suppliers');
                $grant      = $this->db->table($grants_table)
                    ->where('permission_id', 'suppliers')
                    ->where('person_id', $person_id)
                    ->get()
                    ->getRowArray();

                if ($grant === null) {
                    $this->db->table($grants_table)->insert([
                        'permission_id' => 'suppliers',
                        'person_id'     => $person_id,
                        'menu_group'    => $menu_group,
                    ]);
                } elseif (($grant['menu_group'] ?? null) !== $menu_group) {
                    $this->db->table($grants_table)
                        ->where('permission_id', 'suppliers')
                        ->where('person_id', $person_id)
                        ->update(['menu_group' => $menu_group]);
                }
            }

            $this->db->transComplete();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        if (! $this->db->transStatus()) {
            throw new RuntimeException('Cannot restore Merchant access: the database transaction failed.');
        }
    }

    /**
     * Removes only Merchant grants, its permission, and its module.
     *
     * @throws RuntimeException When the rollback transaction fails.
     */
    public function down(): void
    {
        $modules_table     = $this->db->prefixTable('modules');
        $permissions_table = $this->db->prefixTable('permissions');
        $grants_table      = $this->db->prefixTable('grants');

        $this->db->transStart();

        try {
            $this->db->table($grants_table)->where('permission_id', 'suppliers')->delete();
            $this->db->table($permissions_table)->where('permission_id', 'suppliers')->delete();
            $this->db->table($modules_table)->where('module_id', 'suppliers')->delete();
            $this->db->transComplete();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        if (! $this->db->transStatus()) {
            throw new RuntimeException('Cannot roll back Merchant access: the database transaction failed.');
        }
    }
}
