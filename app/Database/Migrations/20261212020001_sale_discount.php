<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_sale_discount extends Migration
{
    public function up(): void
    {
        $this->db->resetDataCache();
        if (! $this->db->fieldExists('sale_discount_share', 'sales_items')) {
            $this->forge->addColumn('sales_items', [
                'sale_discount_share' => [
                    'type'       => 'DECIMAL',
                    'constraint' => '15,2',
                    'null'       => false,
                    'default'    => 0,
                    'after'      => 'discount_type',
                ],
            ]);
            $this->db->resetDataCache();
        }

        $columns = [];
        if (! $this->db->fieldExists('sale_discount', 'sales')) {
            $columns['sale_discount'] = [
                'type'       => 'DECIMAL',
                'constraint' => '15,2',
                'null'       => true,
                'default'    => null,
                'after'      => 'sale_type',
            ];
        }
        if (! $this->db->fieldExists('sale_discount_type', 'sales')) {
            $columns['sale_discount_type'] = [
                'type'    => 'TINYINT',
                'null'    => true,
                'default' => null,
                'after'   => 'sale_discount',
            ];
        }
        if ($columns !== []) {
            $this->forge->addColumn('sales', $columns);
            $this->db->resetDataCache();
        }
    }

    public function down(): void
    {
        $this->db->resetDataCache();
        if ($this->db->fieldExists('sale_discount_type', 'sales')) {
            $this->forge->dropColumn('sales', 'sale_discount_type');
            $this->db->resetDataCache();
        }
        if ($this->db->fieldExists('sale_discount', 'sales')) {
            $this->forge->dropColumn('sales', 'sale_discount');
            $this->db->resetDataCache();
        }
        if ($this->db->fieldExists('sale_discount_share', 'sales_items')) {
            $this->forge->dropColumn('sales_items', 'sale_discount_share');
            $this->db->resetDataCache();
        }
    }
}
