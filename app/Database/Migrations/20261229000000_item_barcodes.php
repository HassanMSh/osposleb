<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_item_barcodes extends Migration
{
    /**
     * Creates the item barcode table when it does not exist.
     */
    public function up(): void
    {
        if (! $this->db->tableExists('item_barcodes')) {
            $this->forge->addField([
                'barcode_id' => ['type' => 'INT', 'constraint' => 10, 'auto_increment' => true],
                'item_id'    => ['type' => 'INT', 'constraint' => 10, 'null' => false],
                'barcode'    => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => false],
            ]);
            $this->forge->addKey('barcode_id', true);
            $this->forge->addKey('item_id');
            $this->forge->addKey('barcode', false, true);
            $this->forge->createTable('item_barcodes');
        }

        $this->db->resetDataCache();
    }

    /**
     * Drops only the item barcode table.
     */
    public function down(): void
    {
        if ($this->db->tableExists('item_barcodes')) {
            $this->forge->dropTable('item_barcodes');
            $this->db->resetDataCache();
        }
    }
}
