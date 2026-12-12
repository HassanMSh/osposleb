<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_item_quick_categories extends Migration
{
    /**
     * Add the shop quick-category selection flag.
     */
    public function up(): void
    {
        $this->db->resetDataCache();

        if (! $this->db->fieldExists('show_in_quick_categories', 'items')) {
            $this->forge->addColumn('items', [
                'show_in_quick_categories' => [
                    'type'       => 'TINYINT',
                    'constraint' => 1,
                    'null'       => false,
                    'default'    => 0,
                ],
            ]);
            $this->db->resetDataCache();
        }
    }

    /**
     * Remove the shop quick-category selection flag.
     */
    public function down(): void
    {
        $this->db->resetDataCache();

        if ($this->db->fieldExists('show_in_quick_categories', 'items')) {
            $this->forge->dropColumn('items', 'show_in_quick_categories');
            $this->db->resetDataCache();
        }
    }
}
