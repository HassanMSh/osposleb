<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_item_offers_show_in_quick extends Migration
{
    /**
     * Add the shop quick-window selection flag to offers.
     */
    public function up(): void
    {
        $this->db->resetDataCache();

        if (! $this->db->fieldExists('show_in_quick', 'item_offers')) {
            $this->forge->addColumn('item_offers', [
                'show_in_quick' => [
                    'type'       => 'TINYINT',
                    'constraint' => 1,
                    'null'       => false,
                    'default'    => 0,
                    'after'      => 'offer_number',
                ],
            ]);
            $this->db->resetDataCache();
        }
    }

    /**
     * Remove the shop quick-window selection flag.
     */
    public function down(): void
    {
        $this->db->resetDataCache();

        if ($this->db->fieldExists('show_in_quick', 'item_offers')) {
            $this->forge->dropColumn('item_offers', 'show_in_quick');
            $this->db->resetDataCache();
        }
    }
}
