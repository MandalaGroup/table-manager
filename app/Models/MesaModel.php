<?php

namespace App\Models;

use CodeIgniter\Model;

class MesaModel extends Model
{
    protected $table            = 'tm_mesas';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = true;
    protected $allowedFields    = [
        'ambiente_id', 'sucursal_id', 'floorplan_id', 'numero', 'pax', 'minimo', 'maximo',
        'estatus', 'forma', 'pos_x', 'pos_y', 'ancho', 'alto', 'rotacion', 'fabric_id',
        'xetux_space_id', 'xetux_space_label',
    ];
    protected $useTimestamps = true;
    protected $deletedField  = 'deleted_at';

    public function porAmbiente(int $ambienteId): array
    {
        return $this->where('ambiente_id', $ambienteId)
            ->orderBy('numero', 'ASC')
            ->findAll();
    }

    /**
     * Inventario de mesas de una sucursal con el nombre de su ambiente.
     */
    public function inventarioPorSucursal(int $sucursalId): array
    {
        return $this->select('tm_mesas.*, tm_ambientes.descripcion AS ambiente_nombre')
            ->join('tm_ambientes', 'tm_ambientes.id = tm_mesas.ambiente_id', 'left')
            ->where('tm_mesas.sucursal_id', $sucursalId)
            ->orderBy('tm_mesas.ambiente_id', 'ASC')
            ->orderBy('tm_mesas.numero', 'ASC')
            ->findAll();
    }

    /** Mesa del plano ligada a una mesa (space) de Xetux en la sucursal. */
    public function porXetuxSpace(int $sucursalId, int $spaceId): ?array
    {
        if ($sucursalId <= 0 || $spaceId <= 0) {
            return null;
        }

        // Con varios planos, la mesa del plano activo; luego cualquier plano; al final el inventario
        return $this->select('tm_mesas.*')
            ->join('tm_floorplans f', 'f.id = tm_mesas.floorplan_id AND f.deleted_at IS NULL', 'left')
            ->where('tm_mesas.sucursal_id', $sucursalId)
            ->where('tm_mesas.xetux_space_id', $spaceId)
            ->orderBy('f.id IS NULL', 'ASC', false)
            ->orderBy('f.activo', 'DESC')
            ->orderBy('tm_mesas.id', 'DESC')
            ->first();
    }

    /**
     * Liga (o desliga con $spaceId null) la mesa con su mesa de Xetux. Una mesa de Xetux
     * se liga una vez por plano (cada plano de la sucursal tiene su propia mesa para ella):
     * se le quita a otra mesa del mismo plano y a las del inventario que la tuvieran.
     */
    public function ligarXetux(int $mesaId, int $sucursalId, ?int $spaceId, ?string $label): void
    {
        if ($mesaId <= 0) {
            return;
        }
        $spaceId = $spaceId !== null && $spaceId > 0 ? $spaceId : null;
        $label   = $spaceId !== null ? mb_substr(trim((string) $label), 0, 100) : null;

        if ($spaceId !== null && $sucursalId > 0) {
            $mesa        = $this->find($mesaId);
            $floorplanId = ! empty($mesa['floorplan_id']) ? (int) $mesa['floorplan_id'] : null;

            $builder = $this->builder()
                ->where('sucursal_id', $sucursalId)
                ->where('xetux_space_id', $spaceId)
                ->where('id !=', $mesaId)
                ->where('deleted_at', null);
            if ($floorplanId !== null) {
                $builder->groupStart()
                    ->where('floorplan_id', $floorplanId)
                    ->orWhere('floorplan_id', null)
                    ->groupEnd();
            } else {
                $builder->where('floorplan_id', null);
            }
            $builder->update(['xetux_space_id' => null, 'xetux_space_label' => null]);
        }

        $this->update($mesaId, [
            'xetux_space_id'    => $spaceId,
            'xetux_space_label' => $label !== '' ? $label : null,
        ]);
    }

    /**
     * Copia las mesas de un plano a otro (mismo fabric_id, para que el editor las enlace con
     * el dibujo copiado) con su liga a Xetux. Devuelve cuántas copió.
     */
    public function copiarAPlano(int $origenId, int $destinoId): int
    {
        $copiadas = 0;
        foreach ($this->where('floorplan_id', $origenId)->findAll() as $mesa) {
            unset($mesa['id'], $mesa['created_at'], $mesa['updated_at'], $mesa['deleted_at']);
            $mesa['floorplan_id'] = $destinoId;
            if ($this->insert($mesa)) {
                $copiadas++;
            }
        }

        return $copiadas;
    }

    public function porFloorplan(int $floorplanId): array
    {
        return $this->where('floorplan_id', $floorplanId)
            ->where('estatus', 'activo')
            ->findAll();
    }

    /**
     * Conteo de mesas activas/inactivas agrupadas por floorplan.
     * Devuelve [floorplan_id => ['activo' => n, 'inactivo' => n, 'total' => n]].
     */
    public function conteoPorFloorplans(array $floorplanIds): array
    {
        if ($floorplanIds === []) {
            return [];
        }

        $rows = $this->select('floorplan_id, estatus, COUNT(*) AS total')
            ->whereIn('floorplan_id', $floorplanIds)
            ->groupBy(['floorplan_id', 'estatus'])
            ->findAll();

        $mapa = [];

        foreach ($floorplanIds as $id) {
            $mapa[(int) $id] = ['activo' => 0, 'inactivo' => 0, 'total' => 0];
        }

        foreach ($rows as $r) {
            $fpId  = (int) $r['floorplan_id'];
            $clave = $r['estatus'] === 'activo' ? 'activo' : 'inactivo';
            $total = (int) $r['total'];

            $mapa[$fpId][$clave] = ($mapa[$fpId][$clave] ?? 0) + $total;
            $mapa[$fpId]['total'] = ($mapa[$fpId]['total'] ?? 0) + $total;
        }

        return $mapa;
    }

    public function porSucursal(int $sucursalId): array
    {
        return $this->select('tm_mesas.*')
            ->join('tm_floorplans f', 'f.id = tm_mesas.floorplan_id', 'left')
            ->where('f.sucursal_id', $sucursalId)
            ->where('tm_mesas.estatus', 'activo')
            ->findAll();
    }

    /**
     * Calcula aforo máximo del floorplan activo.
     */
    public function calcularAforo(int $floorplanId): int
    {
        $result = $this->selectSum('maximo', 'aforo')
            ->where('floorplan_id', $floorplanId)
            ->where('estatus', 'activo')
            ->first();

        return (int) ($result['aforo'] ?? 0);
    }
}
