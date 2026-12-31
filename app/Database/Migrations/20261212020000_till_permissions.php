<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;
use Throwable;

class Migration_till_permissions extends Migration
{
    /**
     * Adds return and discount permissions and grants them to current Sales users.
     *
     * @throws RuntimeException When the transaction fails.
     */
    public function up(): void
    {
        $permissions_table = $this->db->prefixTable('permissions');
        $grants_table      = $this->db->prefixTable('grants');
        $permission_ids    = ['sales_return_items', 'sales_give_discount'];

        $this->db->transStart();

        try {
            foreach ($permission_ids as $permission_id) {
                if ($this->db->table($permissions_table)->where('permission_id', $permission_id)->countAllResults() === 0) {
                    $this->db->table($permissions_table)->insert([
                        'permission_id' => $permission_id,
                        'module_id'     => 'sales',
                        'location_id'   => null,
                    ]);
                }
            }

            $sales_person_ids = array_values(array_unique(array_map('intval', array_column(
                $this->db->table($grants_table)
                    ->select('person_id')
                    ->where('permission_id', 'sales')
                    ->get()
                    ->getResultArray(),
                'person_id',
            ))));

            foreach ($sales_person_ids as $person_id) {
                foreach ($permission_ids as $permission_id) {
                    $grant = $this->db->table($grants_table)
                        ->where('permission_id', $permission_id)
                        ->where('person_id', $person_id)
                        ->get()
                        ->getRowArray();

                    if ($grant === null) {
                        $this->db->table($grants_table)->insert([
                            'permission_id' => $permission_id,
                            'person_id'     => $person_id,
                            'menu_group'    => '--',
                        ]);
                    }
                }
            }

            $this->db->transComplete();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        if (! $this->db->transStatus()) {
            throw new RuntimeException('Cannot add till permissions: the database transaction failed.');
        }
    }

    /**
     * Removes only the two till grants and permissions.
     *
     * @throws RuntimeException When the rollback transaction fails.
     */
    public function down(): void
    {
        $permissions_table = $this->db->prefixTable('permissions');
        $grants_table      = $this->db->prefixTable('grants');
        $permission_ids    = ['sales_return_items', 'sales_give_discount'];

        $this->db->transStart();

        try {
            $this->db->table($grants_table)->whereIn('permission_id', $permission_ids)->delete();
            $this->db->table($permissions_table)->whereIn('permission_id', $permission_ids)->delete();
            $this->db->transComplete();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        if (! $this->db->transStatus()) {
            throw new RuntimeException('Cannot remove till permissions: the database transaction failed.');
        }
    }
}
