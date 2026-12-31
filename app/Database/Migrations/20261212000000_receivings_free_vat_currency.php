<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_receivings_free_vat_currency extends Migration
{
    /**
     * Adds currency, free quantity, VAT, and the receiving cost setting.
     */
    public function up(): void
    {
        $this->db->resetDataCache();

        if (! $this->db->fieldExists('currency', 'receivings')) {
            $this->forge->addColumn('receivings', [
                'currency' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 3,
                    'null'       => true,
                    'default'    => null,
                    'after'      => 'reference',
                ],
            ]);
            $this->db->resetDataCache();
        }

        $columns = [];

        foreach ([
            'free_quantity' => ['type' => 'DECIMAL', 'constraint' => '15,3', 'default' => '0.000'],
            'vat_rate'      => ['type' => 'DECIMAL', 'constraint' => '15,3', 'default' => '0.000'],
            'vat_amount'    => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => '0.00'],
        ] as $name => $definition) {
            if (! $this->db->fieldExists($name, 'receivings_items')) {
                $columns[$name] = $definition + ['null' => false];
            }
        }

        if ($columns !== []) {
            $this->forge->addColumn('receivings_items', $columns);
            $this->db->resetDataCache();
        }

        $this->db->table('app_config')->ignore(true)->insert([
            'key'   => 'receiving_cost_includes_vat',
            'value' => '0',
        ]);
    }

    /**
     * Removes the new receiving fields and setting.
     */
    public function down(): void
    {
        $this->db->resetDataCache();

        foreach (['vat_amount', 'vat_rate', 'free_quantity'] as $column) {
            if ($this->db->fieldExists($column, 'receivings_items')) {
                $this->forge->dropColumn('receivings_items', $column);
                $this->db->resetDataCache();
            }
        }

        if ($this->db->fieldExists('currency', 'receivings')) {
            $this->forge->dropColumn('receivings', 'currency');
            $this->db->resetDataCache();
        }

        $this->db->table('app_config')->where('key', 'receiving_cost_includes_vat')->delete();
    }
}
