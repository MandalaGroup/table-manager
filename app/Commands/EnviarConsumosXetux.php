<?php

namespace App\Commands;

use App\Models\ReservaXetuxOrdenModel;
use App\Services\XetuxConsumoService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Envío automático del consumo: revisa las cuentas abiertas desde table-manager y, si ya se
 * cerraron en el POS (Xetux), manda su consumo a la auditoría de One Reservations y libera la mesa.
 * Es lo mismo que hace CERRAR CUENTA, sin que la hostess tenga que presionarlo.
 *
 * Cron (cada 3 minutos):
 *   docker exec -u www-data tablemanager php /var/www/html/spark xetux:enviar-consumos --no-header >> /home/ubuntu/logs/tablemanager/enviar-consumos.log 2>&1
 */
class EnviarConsumosXetux extends BaseCommand
{
    protected $group       = 'Xetux';
    protected $name        = 'xetux:enviar-consumos';
    protected $description = 'Envía a la auditoría de OR el consumo de las cuentas ya cerradas en Xetux y libera sus mesas.';
    protected $usage       = 'xetux:enviar-consumos [--dry-run] [--limite 50] [--horas 48] [--verbose]';
    protected $options     = [
        '--dry-run' => 'Solo consulta Xetux y muestra qué enviaría; no envía ni libera nada.',
        '--limite'  => 'Máximo de órdenes por corrida (default 50).',
        '--horas'   => 'Solo órdenes abiertas en las últimas N horas (default 48).',
        '--verbose' => 'Imprime también las cuentas que siguen abiertas.',
    ];

    public function run(array $params): void
    {
        $dryRun  = CLI::getOption('dry-run') !== null;
        $verbose = CLI::getOption('verbose') !== null;
        $limite  = max(1, min(200, (int) (CLI::getOption('limite') ?: 50)));
        $horas   = max(1, min(168, (int) (CLI::getOption('horas') ?: 48)));

        $ordenes  = model(ReservaXetuxOrdenModel::class)->pendientesAutomaticas($horas, $limite);
        $servicio = new XetuxConsumoService();
        $cuenta   = ['enviadas' => 0, 'abiertas' => 0, 'errores' => 0];

        foreach ($ordenes as $orden) {
            $codigo     = (string) $orden['reserva_codigo'];
            $sucursalId = (int) $orden['sucursal_id'];
            $etiqueta   = $codigo . ' (orden ' . $orden['order_id'] . ', sucursal ' . $sucursalId . ')';

            if ($dryRun) {
                $estado = $servicio->estadoSubordenes($sucursalId, $orden);
                if ($estado['error'] !== null) {
                    $cuenta['errores']++;
                    $this->linea('ERROR ' . $etiqueta . ': ' . $estado['error']);
                } elseif ($estado['abiertas'] > 0) {
                    $cuenta['abiertas']++;
                    $this->linea('abierta ' . $etiqueta . ': ' . $estado['abiertas'] . ' suborden(es) abierta(s)');
                } else {
                    $cuenta['enviadas']++;
                    $this->linea('enviaría ' . $etiqueta . ': ' . number_format($estado['total'], 2)
                        . ' en ' . count($estado['tickets']) . ' ticket(s)');
                }

                continue;
            }

            $resultado = $servicio->enviarConsumo($codigo, $sucursalId, XetuxConsumoService::ACTOR_AUTOMATICO);

            if ($resultado['error'] === null) {
                if ($resultado['enviado'] === null) {
                    continue; // Ya lo envió la hostess entre la consulta y el envío
                }
                $servicio->liberarMesa(
                    $codigo,
                    $sucursalId,
                    'liberó la mesa al cerrarse la cuenta en Xetux',
                    XetuxConsumoService::ACTOR_AUTOMATICO
                );
                $cuenta['enviadas']++;
                $this->linea('enviada ' . $etiqueta . ': ' . number_format((float) $resultado['enviado']['total'], 2)
                    . ' en ' . $resultado['enviado']['tickets'] . ' ticket(s)');
            } elseif ($resultado['status'] === 409) {
                // Cuenta abierta en el POS (lo normal) o envío en curso desde hostess
                $cuenta['abiertas']++;
                if ($verbose) {
                    $this->linea('abierta ' . $etiqueta);
                }
            } else {
                $cuenta['errores']++;
                // Un error permanente (p. ej. reserva cancelada o ya auditada en OR) se repetiría cada
                // 3 minutos: se registra una vez por hora mientras no cambie el mensaje
                $clave = 'xetux_consumo_err_' . $orden['id'];
                if (cache($clave) !== $resultado['error']) {
                    cache()->save($clave, $resultado['error'], 3600);
                    log_message('error', 'xetux:enviar-consumos ' . $etiqueta . ': ' . $resultado['error']);
                    $this->linea('ERROR ' . $etiqueta . ': ' . $resultado['error']);
                }
            }
        }

        // Una línea de resumen solo si pasó algo (corre cada 3 minutos)
        if ($dryRun || $verbose || $cuenta['enviadas'] > 0 || $cuenta['errores'] > 0) {
            $vencidas = model(ReservaXetuxOrdenModel::class)->activasVencidas($horas);
            $this->linea(($dryRun ? '[dry-run] ' : '') . 'revisadas ' . count($ordenes)
                . ' · ' . ($dryRun ? 'listas para enviar ' : 'enviadas ') . $cuenta['enviadas']
                . ' · abiertas ' . $cuenta['abiertas'] . ' · errores ' . $cuenta['errores']
                . ($vencidas > 0 ? ' · ' . $vencidas . ' activa(s) de más de ' . $horas . ' h sin revisar' : ''));
        }
    }

    private function linea(string $texto): void
    {
        CLI::write(date('Y-m-d H:i:s') . ' ' . $texto);
    }
}
