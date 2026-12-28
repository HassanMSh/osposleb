<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_sales_item_boxes extends Migration
{
    /**
     * Adds the saved box name to sale lines so later box edits do not change sale history.
     */
    public function up(): void
    {
        if (! $this->db->tableExists('sales_items')) {
            return;
        }

        $this->db->resetDataCache();
        if (! $this->db->fieldExists('box_kind', 'sales_items')) {
            $this->forge->addColumn('sales_items', [
                'box_kind' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true, 'default' => null, 'after' => 'offer_discount'],
            ]);
            $this->db->resetDataCache();
        }
    }

    /**
     * Removes the saved box name from sale lines.
     */
    public function down(): void
    {
        if ($this->db->tableExists('sales_items') && $this->db->fieldExists('box_kind', 'sales_items')) {
            $this->forge->dropColumn('sales_items', 'box_kind');
            $this->db->resetDataCache();
        }
    }
}
