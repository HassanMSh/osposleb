<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_item_boxes extends Migration
{
    /**
     * Adds saved box fields to item offers and allows box selling prices to stay unset.
     */
    public function up(): void
    {
        if (! $this->db->tableExists('item_offers')) {
            return;
        }

        $this->db->resetDataCache();
        $columns = [];
        if (! $this->db->fieldExists('box_kind', 'item_offers')) {
            $columns['box_kind'] = ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true, 'default' => null, 'after' => 'item_id'];
        }
        if (! $this->db->fieldExists('box_cost', 'item_offers')) {
            $columns['box_cost'] = ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => true, 'default' => null, 'after' => 'price'];
        }
        if ($columns !== []) {
            $this->forge->addColumn('item_offers', $columns);
            $this->db->resetDataCache();
        }

        $this->forge->modifyColumn('item_offers', [
            'price' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => true, 'default' => null],
        ]);
        $this->db->resetDataCache();
    }

    /**
     * Removes saved boxes without converting them into offers and restores required offer prices.
     */
    public function down(): void
    {
        if (! $this->db->tableExists('item_offers')) {
            return;
        }

        $this->db->resetDataCache();
        if ($this->db->fieldExists('box_kind', 'item_offers')) {
            $this->db->table('item_offers')->where('box_kind IS NOT NULL', null, false)->update(['deleted' => 1]);
        }
        $this->db->table('item_offers')->where('price IS NULL', null, false)->update(['price' => '0.00']);

        foreach (['box_cost', 'box_kind'] as $column) {
            if ($this->db->fieldExists($column, 'item_offers')) {
                $this->forge->dropColumn('item_offers', $column);
                $this->db->resetDataCache();
            }
        }

        $this->forge->modifyColumn('item_offers', [
            'price' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => false],
        ]);
        $this->db->resetDataCache();
    }
}
