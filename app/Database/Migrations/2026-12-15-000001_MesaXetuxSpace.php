<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Liga cada mesa del plano con su mesa (space) del POS Xetux, para que SENTAR
 * asigne la reserva a la mesa del plano y el plano muestre su estado.
 */
class MesaXetuxSpace extends Migration
{
    public function up()
    {
        if (! $this->db->tableExists('tm_mesas')) {
            return;
        }

        $campos = [];
        if (! $this->db->fieldExists('xetux_space_id', 'tm_mesas')) {
            $campos['xetux_space_id'] = [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
                'after'      => 'fabric_id',
            ];
        }
        if (! $this->db->fieldExists('xetux_space_label', 'tm_mesas')) {
            $campos['xetux_space_label'] = [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
                'after'      => 'xetux_space_id',
            ];
        }

        if ($campos !== []) {
            $this->forge->addColumn('tm_mesas', $campos);
        }

        $indices = array_map(static fn ($i) => $i->name, $this->db->getIndexData('tm_mesas'));
        if (! in_array('idx_mesas_sucursal_xetux_space', $indices, true)) {
            $this->db->query('ALTER TABLE tm_mesas ADD INDEX idx_mesas_sucursal_xetux_space (sucursal_id, xetux_space_id)');
        }
    }

    public function down()
    {
        $indices = array_map(static fn ($i) => $i->name, $this->db->getIndexData('tm_mesas'));
        if (in_array('idx_mesas_sucursal_xetux_space', $indices, true)) {
            $this->db->query('ALTER TABLE tm_mesas DROP INDEX idx_mesas_sucursal_xetux_space');
        }
        foreach (['xetux_space_label', 'xetux_space_id'] as $campo) {
            if ($this->db->fieldExists($campo, 'tm_mesas')) {
                $this->forge->dropColumn('tm_mesas', $campo);
            }
        }
    }
}
