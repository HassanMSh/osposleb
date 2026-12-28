<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_receivings_pack_units extends Migration
{
    /**
     * Adds the price and unit saved for receiving a whole small or big box.
     */
    public function up(): void
    {
        $this->db->resetDataCache();
        $columns = [];

        if (! $this->db->fieldExists('pack_price', 'receivings_items')) {
            $columns['pack_price'] = [
                'type'       => 'DECIMAL',
                'constraint' => '15,2',
                'null'       => true,
                'default'    => null,
                'after'      => 'item_unit_price',
            ];
        }
        if (! $this->db->fieldExists('pack_unit', 'receivings_items')) {
            $columns['pack_unit'] = [
                'type'       => 'VARCHAR',
                'constraint' => 10,
                'null'       => true,
                'default'    => null,
                'after'      => 'pack_price',
            ];
        }

        if ($columns !== []) {
            $this->forge->addColumn('receivings_items', $columns);
            $this->db->resetDataCache();
        }
    }

    /**
     * Removes the pack fields when rolling the migration back.
     */
    public function down(): void
    {
        $this->db->resetDataCache();

        foreach (['pack_unit', 'pack_price'] as $column) {
            if ($this->db->fieldExists($column, 'receivings_items')) {
                $this->forge->dropColumn('receivings_items', $column);
                $this->db->resetDataCache();
            }
        }
    }
}
