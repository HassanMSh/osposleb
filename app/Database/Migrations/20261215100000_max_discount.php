<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;
use Throwable;

class Migration_max_discount extends Migration
{
    private const PERMISSION_ID = 'sales_unlimited_discount';
    private const CONFIG_KEY    = 'max_discount_percent';

    /**
     * Adds the opt-in discount exemption and an empty, no-limit setting.
     *
     * @throws RuntimeException When the transaction fails.
     */
    public function up(): void
    {
        $this->db->transStart();

        try {
            if ($this->db->table('permissions')->where('permission_id', self::PERMISSION_ID)->countAllResults() === 0) {
                $this->db->table('permissions')->insert([
                    'permission_id' => self::PERMISSION_ID,
                    'module_id'     => 'sales',
                    'location_id'   => null,
                ]);
            }

            $this->db->table('app_config')->ignore(true)->insert([
                'key'   => self::CONFIG_KEY,
                'value' => '',
            ]);

            $this->db->transComplete();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        if (! $this->db->transStatus()) {
            throw new RuntimeException('Cannot add the maximum discount setting and permission: the database transaction failed.');
        }
    }

    /**
     * Removes the exemption, any grants added later, and its setting.
     *
     * @throws RuntimeException When the rollback transaction fails.
     */
    public function down(): void
    {
        $this->db->transStart();

        try {
            $this->db->table('grants')->where('permission_id', self::PERMISSION_ID)->delete();
            $this->db->table('permissions')->where('permission_id', self::PERMISSION_ID)->delete();
            $this->db->table('app_config')->where('key', self::CONFIG_KEY)->delete();
            $this->db->transComplete();
        } catch (Throwable $exception) {
            $this->db->transRollback();

            throw $exception;
        }

        if (! $this->db->transStatus()) {
            throw new RuntimeException('Cannot remove the maximum discount setting and permission: the database transaction failed.');
        }
    }
}
