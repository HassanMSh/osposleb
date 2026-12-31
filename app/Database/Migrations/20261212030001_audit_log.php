<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_audit_log extends Migration
{
    /**
     * Creates the append-only audit table when it is not already present.
     */
    public function up(): void
    {
        $table = $this->db->prefixTable('audit_log');

        $this->db->query('CREATE TABLE IF NOT EXISTS `' . $table . '` (
            `audit_id` INT NOT NULL AUTO_INCREMENT,
            `created_at` DATETIME NOT NULL,
            `employee_id` INT NOT NULL,
            `employee_name` VARCHAR(255) NOT NULL,
            `action` VARCHAR(20) NOT NULL,
            `record_type` VARCHAR(50) NOT NULL,
            `record_id` INT NOT NULL,
            `old_values` MEDIUMTEXT NULL,
            `new_values` MEDIUMTEXT NULL,
            PRIMARY KEY (`audit_id`),
            KEY `audit_record_idx` (`record_type`, `record_id`),
            KEY `audit_created_at_idx` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /**
     * Drops the audit table. This erases the history.
     */
    public function down(): void
    {
        $this->db->query('DROP TABLE IF EXISTS `' . $this->db->prefixTable('audit_log') . '`');
    }
}
