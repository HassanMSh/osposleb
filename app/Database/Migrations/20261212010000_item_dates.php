<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_item_dates extends Migration
{
    /**
     * Add optional creation, expiry, and reminder dates to items.
     */
    public function up(): void
    {
        $this->db->resetDataCache();
        $columns = [];

        foreach (['creation_date', 'expiry_date', 'reminder_date'] as $column) {
            if (! $this->db->fieldExists($column, 'items')) {
                $columns[$column] = [
                    'type'    => 'DATE',
                    'null'    => true,
                    'default' => null,
                ];
            }
        }

        if ($columns !== []) {
            $this->forge->addColumn('items', $columns);
            $this->db->resetDataCache();
        }
    }

    /**
     * Remove the optional item dates.
     */
    public function down(): void
    {
        $this->db->resetDataCache();

        foreach (['reminder_date', 'expiry_date', 'creation_date'] as $column) {
            if ($this->db->fieldExists($column, 'items')) {
                $this->forge->dropColumn('items', $column);
                $this->db->resetDataCache();
            }
        }
    }
}
