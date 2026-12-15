<?php

namespace App\Models;

use CodeIgniter\Model;

class ReservaXetuxOrdenModel extends Model
{
    protected $table            = 'tm_reserva_xetux_ordenes';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $allowedFields    = [
        'reserva_codigo',
        'sucursal_id',
        'order_id',
        'suborder_id',
        'waiter_id',
        'space_id',
        'estatus',
        'consumo_total',
        'consumos_json',
        'consumos_enviados_at',
        'payload_create_json',
        'payload_response_json',
        'created_at',
        'updated_at',
    ];
    protected $useTimestamps = true;

    /**
     * Última orden (activa o ya cerrada en el POS) cuyo consumo no se ha enviado a OR.
     */
    public function pendienteDeConsumo(string $codigo, int $sucursalId): ?array
    {
        return $this->where('reserva_codigo', $codigo)
            ->where('sucursal_id', $sucursalId)
            ->whereIn('estatus', ['activa', 'cerrada'])
            ->where('consumos_enviados_at', null)
            ->orderBy('id', 'DESC')
            ->first();
    }

    /**
     * Orden vigente de la reserva para mostrar en el detalle: la activa o, si ya
     * se cerró la cuenta, la cerrada (las canceladas permiten volver a sentar).
     */
    public function vigentePorCodigo(string $codigo, int $sucursalId): ?array
    {
        return $this->where('reserva_codigo', $codigo)
            ->where('sucursal_id', $sucursalId)
            ->whereIn('estatus', ['activa', 'cerrada'])
            ->orderBy('id', 'DESC')
            ->first();
    }

    /**
     * Orden vigente (activa o ya cerrada) de varias reservas, la más reciente por código.
     *
     * @param list<string> $codigos
     * @return array<string, array>
     */
    public function vigentesPorCodigos(array $codigos, int $sucursalId): array
    {
        $codigos = array_values(array_filter(array_map('strval', $codigos), static fn ($c) => $c !== ''));
        if ($codigos === []) {
            return [];
        }
        $rows = $this->where('sucursal_id', $sucursalId)
            ->whereIn('reserva_codigo', $codigos)
            ->whereIn('estatus', ['activa', 'cerrada'])
            ->orderBy('id', 'ASC')
            ->findAll();
        $mapa = [];
        foreach ($rows as $row) {
            $mapa[$row['reserva_codigo']] = $row;
        }
        return $mapa;
    }

    public function activaPorCodigo(string $codigo, int $sucursalId): ?array
    {
        return $this->where('reserva_codigo', $codigo)
            ->where('sucursal_id', $sucursalId)
            ->where('estatus', 'activa')
            ->orderBy('id', 'DESC')
            ->first();
    }
}
