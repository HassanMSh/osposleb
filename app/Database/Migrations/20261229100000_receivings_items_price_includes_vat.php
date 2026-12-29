<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_receivings_items_price_includes_vat extends Migration
{
    /**
     * Records whether each receiving line's typed price already contained VAT.
     */
    public function up(): void
    {
        if (! $this->db->tableExists('receivings_items')) {
            return;
        }

        $this->db->resetDataCache();
        if (! $this->db->fieldExists('price_includes_vat', 'receivings_items')) {
            $this->forge->addColumn('receivings_items', [
                'price_includes_vat' => ['type' => 'TINYINT', 'constraint' => 1, 'null' => false, 'default' => 0, 'after' => 'vat_amount'],
            ]);
            $this->db->resetDataCache();
        }
    }

    /**
     * Removes the saved receiving price VAT rule.
     */
    public function down(): void
    {
        $this->db->resetDataCache();
        if ($this->db->tableExists('receivings_items') && $this->db->fieldExists('price_includes_vat', 'receivings_items')) {
            $this->forge->dropColumn('receivings_items', 'price_includes_vat');
            $this->db->resetDataCache();
        }
    }
}
