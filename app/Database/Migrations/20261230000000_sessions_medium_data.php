<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use RuntimeException;

class Migration_sessions_medium_data extends Migration
{
    /**
     * Lets one session hold up to 16 MB, so a long open sale or delivery is not cut. Saved sessions stay as they are.
     */
    public function up(): void
    {
        $table  = $this->db->prefixTable('sessions');
        $query  = $this->db->query('SHOW COLUMNS FROM `' . $table . "` LIKE 'data'");
        $column = $query === false ? null : $query->getRowArray();
        if ($column === null) {
            throw new RuntimeException('The sessions data column could not be read.');
        }

        if (in_array(strtolower($column['Type']), ['mediumblob', 'longblob'], true)) {
            return;
        }

        if ($this->db->query('ALTER TABLE `' . $table . '` MODIFY `data` MEDIUMBLOB NOT NULL') === false) {
            throw new RuntimeException('The sessions data column could not be widened.');
        }
    }

    /**
     * Leaves the column wide: older versions read and write it unchanged, and narrowing it would cut long open carts.
     */
    public function down(): void
    {
    }
}
