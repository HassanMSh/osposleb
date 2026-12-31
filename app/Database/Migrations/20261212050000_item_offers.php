<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_item_offers extends Migration
{
    public function up(): void
    {
        if (! $this->db->tableExists('item_offers')) {
            $this->forge->addField([
                'offer_id'     => ['type' => 'INT', 'constraint' => 10, 'auto_increment' => true],
                'item_id'      => ['type' => 'INT', 'constraint' => 10],
                'quantity'     => ['type' => 'DECIMAL', 'constraint' => '15,3'],
                'price'        => ['type' => 'DECIMAL', 'constraint' => '15,2'],
                'offer_number' => ['type' => 'VARCHAR', 'constraint' => 255],
                'deleted'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            ]);
            $this->forge->addKey('offer_id', true);
            $this->forge->addKey('item_id');
            $this->forge->addKey('offer_number', false, true);
            $this->forge->createTable('item_offers');
        }

        $this->db->resetDataCache();
        $columns = [];
        if (! $this->db->fieldExists('offer_id', 'sales_items')) {
            $columns['offer_id'] = ['type' => 'INT', 'constraint' => 10, 'null' => true, 'default' => null, 'after' => 'line'];
        }
        if (! $this->db->fieldExists('offer_quantity', 'sales_items')) {
            $columns['offer_quantity'] = ['type' => 'DECIMAL', 'constraint' => '15,3', 'null' => true, 'default' => null, 'after' => 'offer_id'];
        }
        if (! $this->db->fieldExists('offer_discount', 'sales_items')) {
            $columns['offer_discount'] = ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => false, 'default' => '0.00', 'after' => 'offer_quantity'];
        }
        if ($columns !== []) {
            $this->forge->addColumn('sales_items', $columns);
            $this->db->resetDataCache();
        }
    }

    public function down(): void
    {
        if ($this->db->tableExists('item_offers')) {
            $this->forge->dropTable('item_offers');
            $this->db->resetDataCache();
        }

        foreach (['offer_discount', 'offer_quantity', 'offer_id'] as $column) {
            if ($this->db->fieldExists($column, 'sales_items')) {
                $this->forge->dropColumn('sales_items', $column);
                $this->db->resetDataCache();
            }
        }
    }
}
