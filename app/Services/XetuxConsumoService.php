<?php

namespace App\Services;

use App\Models\ReservaAsignacionModel;
use App\Models\ReservaXetuxOrdenModel;

/**
 * Consumo de Xetux hacia la auditoría de One Reservations.
 * Lo usan CERRAR CUENTA / liberar (hostess) y el comando xetux:enviar-consumos (cron).
 */
class XetuxConsumoService
{
    /** Nombre en la bitácora cuando el envío lo hace la tarea automática. */
    public const ACTOR_AUTOMATICO = 'Sistema (cierre automático)';

    /**
     * Envía el consumo de la orden pendiente de la reserva si su cuenta ya se cerró en el POS.
     * Candado por reserva: la hostess y la tarea automática no envían a la vez.
     *
     * @return array{error: ?string, status: int, enviado: ?array<string, mixed>}
     */
    public function enviarConsumo(string $codigo, int $sucursalId, ?string $actor = null): array
    {
        $db       = db_connect();
        $candado  = 'tm_consumo_' . md5($sucursalId . '|' . $codigo);
        $obtenido = (int) ($db->query('SELECT GET_LOCK(?, 10) AS l', [$candado])->getRow()->l ?? 0);
        if ($obtenido !== 1) {
            return [
                'error'   => 'El consumo de esta reserva se está enviando en este momento. Intenta de nuevo en unos segundos.',
                'status'  => 409,
                'enviado' => null,
            ];
        }

        try {
            return $this->enviarConsumoSinCompetencia($codigo, $sucursalId, $actor);
        } finally {
            $db->query('SELECT RELEASE_LOCK(?)', [$candado]);
        }
    }

    /**
     * Deja libre la mesa de la reserva (tras enviar el consumo). No hace nada si ya estaba libre.
     */
    public function liberarMesa(string $codigo, int $sucursalId, string $descripcion, ?string $actor = null): ?array
    {
        $model      = model(ReservaAsignacionModel::class);
        $asignacion = $model->porCodigo($codigo, $sucursalId);
        if (! $asignacion || ($asignacion['estado_mesa'] ?? '') === 'liberada') {
            return $asignacion ?: null;
        }

        $model->update($asignacion['id'], [
            'estado_mesa'  => 'liberada',
            'liberated_at' => date('Y-m-d H:i:s'),
        ]);
        (new ReservaActividadService())->registrar(
            $codigo,
            'liberar',
            $descripcion,
            ['estado_mesa' => 'liberada'],
            $sucursalId,
            'Table Manager',
            $actor
        );

        return $model->find($asignacion['id']);
    }

    /**
     * Estado de las subórdenes Xetux de una orden.
     *
     * @return array{error: ?string, abiertas: int, tickets: list<array{numero_ticket: string, cheque: string, monto: float}>, total: float}
     */
    public function estadoSubordenes(int $sucursalId, array $orden): array
    {
        $xetux      = new XetuxApiService();
        $subordenes = $xetux->subordenes($sucursalId, (int) $orden['order_id']);
        if ($subordenes === null) {
            return [
                'error'    => 'No se pudo consultar la cuenta en Xetux: ' . ($xetux->obtenerUltimoError() ?? 'sin respuesta'),
                'abiertas' => 0,
                'tickets'  => [],
                'total'    => 0.0,
            ];
        }

        // Toda orden tiene al menos una suborden: una lista vacía es una respuesta rara de Xetux,
        // no una cuenta cerrada sin consumo (marcarla así perdería el consumo para la auditoría)
        if ($subordenes === []) {
            log_message('error', 'Xetux suborders vacío para la orden ' . ($orden['order_id'] ?? '?') . ': ' . json_encode($xetux->obtenerUltimaRespuesta(), JSON_UNESCAPED_UNICODE));

            return [
                'error'    => 'Xetux no devolvió las subórdenes de la cuenta. Intenta de nuevo en unos minutos.',
                'abiertas' => 0,
                'tickets'  => [],
                'total'    => 0.0,
            ];
        }

        $abiertas = 0;
        $tickets  = [];
        $total    = 0.0;
        foreach ($subordenes as $sub) {
            $estado = mb_strtolower(trim((string) ($sub['suborderStatusDescription'] ?? '')));
            if ($estado === 'cancelada') {
                continue;
            }
            if ($estado !== 'cerrada') {
                $abiertas++;

                continue;
            }
            // Consumo = total de la suborden (la propina viene aparte en tipPaid y no se incluye)
            $monto = round((float) ($sub['suborderTotal'] ?? 0), 2);
            if ($monto <= 0 || empty($sub['suborderId'])) {
                continue;
            }
            $tickets[] = [
                'numero_ticket' => (string) $sub['suborderId'],
                'cheque'        => (string) $orden['order_id'],
                'monto'         => $monto,
            ];
            $total += $monto;
        }

        return ['error' => null, 'abiertas' => $abiertas, 'tickets' => $tickets, 'total' => round($total, 2)];
    }

    /**
     * Antes de liberar: exige cuenta cerrada en Xetux y registra su consumo en la auditoría de OR.
     *
     * @return array{error: ?string, status: int, enviado: ?array<string, mixed>}
     */
    private function enviarConsumoSinCompetencia(string $codigo, int $sucursalId, ?string $actor): array
    {
        $ordenModel = model(ReservaXetuxOrdenModel::class);
        $orden      = $sucursalId > 0 ? $ordenModel->pendienteDeConsumo($codigo, $sucursalId) : null;
        if (! $orden || empty($orden['order_id'])) {
            return ['error' => null, 'status' => 200, 'enviado' => null];
        }

        $estado = $this->estadoSubordenes($sucursalId, $orden);
        if ($estado['error'] !== null) {
            return ['error' => $estado['error'], 'status' => 424, 'enviado' => null];
        }
        if ($estado['abiertas'] > 0) {
            return [
                'error'   => 'La cuenta sigue abierta en el POS. Ciérrala en Xetux antes de liberar la mesa.',
                'status'  => 409,
                'enviado' => null,
            ];
        }

        $respuesta = null;
        if ($estado['tickets'] !== []) {
            $api       = new ReservasApiService();
            $respuesta = $api->registrarConsumos($sucursalId, $codigo, $estado['tickets']);
            if ($respuesta === null) {
                return [
                    'error'   => 'No se pudo enviar el consumo a One Reservations: ' . ($api->obtenerUltimoError() ?? 'sin respuesta'),
                    'status'  => 424,
                    'enviado' => null,
                ];
            }
        }

        $ordenModel->update($orden['id'], [
            'estatus'              => 'cerrada',
            'consumo_total'        => $estado['total'],
            'consumos_json'        => json_encode(['tickets' => $estado['tickets'], 'respuesta' => $respuesta], JSON_UNESCAPED_UNICODE),
            'consumos_enviados_at' => date('Y-m-d H:i:s'),
        ]);

        $numTickets = count($estado['tickets']);
        (new ReservaActividadService())->registrar(
            $codigo,
            'otro',
            $numTickets === 0
                ? 'cerró la cuenta en Xetux sin consumo'
                : 'envió el consumo de Xetux a la auditoría de OR: ' . number_format($estado['total'], 2)
                    . ' (' . $numTickets . ' ' . ($numTickets === 1 ? 'ticket' : 'tickets') . ')',
            ['order_id' => $orden['order_id'], 'tickets' => $estado['tickets']],
            $sucursalId,
            'Table Manager',
            $actor
        );

        return [
            'error'   => null,
            'status'  => 200,
            'enviado' => ['total' => $estado['total'], 'tickets' => $numTickets],
        ];
    }
}
