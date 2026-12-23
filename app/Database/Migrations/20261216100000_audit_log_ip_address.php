<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Adds the address of the PC that made each audit line, so the owner can tell registers apart (#390).
 */
class Migration_audit_log_ip_address extends Migration
{
    /**
     * Adds the nullable address column. Older lines keep an empty address.
     */
    public function up(): void
    {
        if (! $this->hasAddressColumn()) {
            $this->db->query('ALTER TABLE `' . $this->db->prefixTable('audit_log') . '` ADD COLUMN `ip_address` VARCHAR(45) NULL AFTER `employee_name`');
        }
    }

    /**
     * Removes the address column and the addresses it holds. Every other audit value stays.
     */
    public function down(): void
    {
        if ($this->hasAddressColumn()) {
            $this->db->query('ALTER TABLE `' . $this->db->prefixTable('audit_log') . '` DROP COLUMN `ip_address`');
        }
    }

    /**
     * Reads the column list from the database itself, because the connection caches field names.
     */
    private function hasAddressColumn(): bool
    {
        return (int) $this->db->query(
            'SELECT COUNT(*) AS column_count FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->db->prefixTable('audit_log'), 'ip_address'],
        )->getRow()->column_count > 0;
    }
}
