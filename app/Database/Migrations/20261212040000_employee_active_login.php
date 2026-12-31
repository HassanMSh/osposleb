<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class Migration_employee_active_login extends Migration
{
    public function up(): void
    {
        $this->db->resetDataCache();

        if (! $this->db->fieldExists('active_login', 'employees')) {
            $this->forge->addColumn('employees', [
                'active_login' => [
                    'type'       => 'VARCHAR',
                    'constraint' => 80,
                    'null'       => true,
                    'default'    => null,
                ],
            ]);
            $this->db->resetDataCache();
        }
    }

    public function down(): void
    {
        $this->db->resetDataCache();

        if ($this->db->fieldExists('active_login', 'employees')) {
            $this->forge->dropColumn('employees', 'active_login');
            $this->db->resetDataCache();
        }
    }
}
