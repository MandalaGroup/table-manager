<?php

namespace App\Services;

use App\Models\SucursalModel;
use CodeIgniter\HTTP\CURLRequest;

/**
 * Cliente HTTP para integración POS Xetux (meseros, mesas, órdenes).
 */
class XetuxApiService
{
    private ?string $ultimoError = null;
    /** La última llamada falló por conexión o timeout (Xetux pudo haberla procesado). */
    private bool $ultimoFueConexion = false;

    /** @var array<string, mixed>|null */
    private ?array $ultimaRespuesta = null;

    public function obtenerUltimoError(): ?string
    {
        return $this->ultimoError;
    }

    /**
     * @return array<string, mixed>|null
     */
    /** La última llamada no obtuvo respuesta (conexión/timeout): no se sabe si Xetux la procesó. */
    public function ultimoFueErrorDeConexion(): bool
    {
        return $this->ultimoFueConexion;
    }

    public function obtenerUltimaRespuesta(): ?array
    {
        return $this->ultimaRespuesta;
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    public function meserosDisponibles(int $sucursalId): array
    {
        $datos = $this->getJson($sucursalId, '/xspos/api/integration/order/availableWaiters');
        if ($datos === null) {
            return [];
        }

        // Respuesta: data.waiters[] = {id, firstName, lastName, spaces, numberOfDiners}
        return $this->normalizarListaId($datos, static function (array $fila): string {
            $nombre = trim(
                trim((string) ($fila['firstName'] ?? '')) . ' ' . trim((string) ($fila['lastName'] ?? ''))
            );
            if ($nombre === '') {
                $nombre = trim((string) ($fila['name'] ?? $fila['nombre'] ?? ''));
            }
            if ($nombre === '') {
                $nombre = 'Mesero #' . ($fila['id'] ?? '');
            }

            if (isset($fila['spaces']) && is_numeric($fila['spaces'])) {
                $mesas = (int) $fila['spaces'];
                $pax   = (int) ($fila['numberOfDiners'] ?? 0);
                $nombre .= ' (' . $mesas . ' ' . ($mesas === 1 ? 'mesa' : 'mesas') . ' · ' . $pax . ' pax)';
            }

            return $nombre;
        });
    }

    /**
     * Formas de pago del POS (GET order/availablePayforms).
     *
     * @return list<array{id: int, label: string}>
     */
    public function formasPagoDisponibles(int $sucursalId): array
    {
        $datos = $this->getJson($sucursalId, '/xspos/api/integration/order/availablePayforms');
        if ($datos === null) {
            return [];
        }

        return $this->normalizarListaId($datos, static function (array $fila): string {
            return trim((string) (
                $fila['name'] ?? $fila['payformName'] ?? $fila['description'] ?? $fila['descripcion'] ?? ''
            ));
        });
    }

    /**
     * Subórdenes de una orden (GET order/suborders). null si Xetux no respondió.
     *
     * @return list<array<string, mixed>>|null
     */
    public function subordenes(int $sucursalId, int $orderId): ?array
    {
        $datos = $this->getJson(
            $sucursalId,
            '/xspos/api/integration/order/suborders?' . http_build_query(['orderId' => $orderId])
        );
        if ($datos === null) {
            return null;
        }

        return array_values(array_filter($this->extraerFilas($datos), 'is_array'));
    }

    /** Nombre de una forma de pago por ID; null si no se pudo consultar o no existe. */
    public function nombreFormaPago(int $sucursalId, int $payformId): ?string
    {
        foreach ($this->formasPagoDisponibles($sucursalId) as $forma) {
            if ($forma['id'] === $payformId && $forma['label'] !== '') {
                return $forma['label'];
            }
        }

        return null;
    }

    /**
     * Catálogo de mesas de Xetux para ligarlas con el plano, con la etiqueta que
     * usa table-manager ("1 · SALON 1"). Xetux solo expone las mesas libres, así
     * que una mesa ocupada en el POS no aparece hasta que se libera.
     *
     * @return list<array{id: int, label: string}>|null null si Xetux no está configurado o falló
     */
    public function catalogoMesasPlano(int $sucursalId): ?array
    {
        if ($this->configuracion($sucursalId) === null) {
            return null;
        }
        $mesas = $this->mesasDisponibles($sucursalId);
        if ($mesas === [] && $this->ultimoError !== null) {
            return null;
        }

        $lista = [];
        foreach ($mesas as $m) {
            $numero = $m['space_number'] ?? (string) $m['id'];
            $lista[] = [
                'id'    => (int) $m['id'],
                'label' => $numero . (! empty($m['environment']) ? ' · ' . $m['environment'] : ''),
            ];
        }

        return $lista;
    }

    /**
     * Mesas POS; la etiqueta incluye ambiente para distinguir números repetidos.
     *
     * @return list<array{id: int, label: string, space_number: ?string, environment: ?string}>
     */
    public function mesasDisponibles(int $sucursalId): array
    {
        $datos = $this->getJson($sucursalId, '/xspos/api/integration/order/availableSpaces');
        if ($datos === null) {
            return [];
        }

        $lista = [];
        foreach ($this->extraerFilas($datos) as $fila) {
            if (! is_array($fila)) {
                continue;
            }
            $id = $this->extraerId($fila);
            if ($id === null) {
                continue;
            }
            $numero = trim((string) ($fila['spaceNumber'] ?? $fila['number'] ?? $fila['mesa'] ?? $fila['name'] ?? ''));
            $ambiente = trim((string) ($fila['environment'] ?? $fila['ambiente'] ?? $fila['area'] ?? ''));
            $label = 'Mesa: ' . ($numero !== '' ? $numero : (string) $id);
            if ($ambiente !== '') {
                $label .= ' AMBIENTE: ' . $ambiente;
            }
            $lista[] = [
                'id'            => $id,
                'label'         => $label,
                'space_number'  => $numero !== '' ? $numero : null,
                'environment'   => $ambiente !== '' ? $ambiente : null,
            ];
        }

        return $lista;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>|null
     */
    public function crearOrden(int $sucursalId, array $payload): ?array
    {
        return $this->postJson($sucursalId, '/xspos/api/integration/order/create', $payload);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>|null
     */
    public function agregarPago(int $sucursalId, array $payload): ?array
    {
        return $this->postJson($sucursalId, '/xspos/api/integration/order/addPayment', $payload);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function infoOrden(int $sucursalId, int $suborderId, bool $detailProductAmounts = true): ?array
    {
        $query = http_build_query([
            'suborderId'             => $suborderId,
            'detailProductAmounts'   => $detailProductAmounts ? 'true' : 'false',
        ]);

        return $this->getJson($sucursalId, '/xspos/api/integration/order/info?' . $query);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getJson(int $sucursalId, string $pathConQuery): ?array
    {
        $this->ultimoError = null;
        $this->ultimaRespuesta = null;
        $this->ultimoFueConexion = false;

        $cfg = $this->configuracion($sucursalId);
        if ($cfg === null) {
            return null;
        }

        $url = $cfg['base'] . $pathConQuery;

        try {
            /** @var CURLRequest $client */
            $client = \Config\Services::curlrequest(['timeout' => 30], null, null, false);
            $response = $client->get($url, [
                'headers' => $this->headers($cfg['api_key']),
                'http_errors' => false,
            ]);
        } catch (\Throwable $e) {
            $this->ultimoError = 'No se pudo conectar con Xetux: ' . $e->getMessage();
            $this->ultimoFueConexion = true;
            log_message('error', 'Xetux GET ' . $url . ' — ' . $e->getMessage());

            return null;
        }

        return $this->interpretarRespuesta($response->getStatusCode(), (string) $response->getBody(), 'GET ' . $pathConQuery);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>|null
     */
    private function postJson(int $sucursalId, string $path, array $payload): ?array
    {
        $this->ultimoError = null;
        $this->ultimaRespuesta = null;
        $this->ultimoFueConexion = false;

        $cfg = $this->configuracion($sucursalId);
        if ($cfg === null) {
            return null;
        }

        $url = $cfg['base'] . $path;

        try {
            /** @var CURLRequest $client */
            $client = \Config\Services::curlrequest(['timeout' => 45], null, null, false);
            $response = $client->post($url, [
                'headers' => array_merge($this->headers($cfg['api_key']), [
                    'Content-Type' => 'application/json',
                ]),
                'body' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'http_errors' => false,
            ]);
        } catch (\Throwable $e) {
            $this->ultimoError = 'No se pudo conectar con Xetux: ' . $e->getMessage();
            $this->ultimoFueConexion = true;
            log_message('error', 'Xetux POST ' . $url . ' — ' . $e->getMessage());

            return null;
        }

        return $this->interpretarRespuesta($response->getStatusCode(), (string) $response->getBody(), 'POST ' . $path);
    }

    /**
     * @return array{base: string, api_key: string, station_code: string, payform_id: ?int}|null
     */
    public function configuracion(int $sucursalId): ?array
    {
        $sucursal = model(SucursalModel::class)->find($sucursalId);
        if (! $sucursal) {
            $this->ultimoError = 'Sucursal no encontrada.';

            return null;
        }

        $base = rtrim(trim((string) ($sucursal['xetux_base_url'] ?? '')), '/');
        $apiKey = trim((string) ($sucursal['xetux_api_key'] ?? ''));
        $station = trim((string) ($sucursal['xetux_station_code'] ?? 'RES01'));

        if ($base === '') {
            $this->ultimoError = 'Configure la URL base de Xetux en la sucursal.';

            return null;
        }
        if ($apiKey === '') {
            $this->ultimoError = 'Configure la API Key de Xetux en la sucursal.';

            return null;
        }

        $payform = $sucursal['xetux_payform_id'] ?? null;

        return [
            'base'          => $base,
            'api_key'       => $apiKey,
            'station_code'  => $station !== '' ? $station : 'RES01',
            'payform_id'    => $payform !== null && $payform !== '' ? (int) $payform : null,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function headers(string $apiKey): array
    {
        return [
            'Authorization' => $apiKey,
            'Accept'        => 'application/json',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function interpretarRespuesta(int $status, string $body, string $contexto = ''): ?array
    {
        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            $this->ultimoError = 'Respuesta inválida de Xetux (HTTP ' . $status . ').';
            log_message('error', 'Xetux ' . $contexto . ' HTTP ' . $status . ' body no JSON: ' . substr($body, 0, 1000));

            return null;
        }

        $this->ultimaRespuesta = $decoded;

        // Sin meseros con turno o sin mesas libres, Xetux responde 404 con success=true:
        // es una lista vacía, no una falla.
        if ($status === 404 && ($decoded['success'] ?? null) === true
            && preg_match('#/order/available(Waiters|Spaces)#', $contexto)) {
            return ['data' => []];
        }

        $fallo = $status < 200 || $status >= 300
            || (isset($decoded['success']) && $decoded['success'] === false);

        if ($fallo) {
            $msg = $this->mensajeError($decoded);
            $this->ultimoError = $msg !== ''
                ? $msg
                : 'Xetux rechazó la operación sin dar motivo (HTTP ' . $status . ').';
            // El cuerpo no lleva la API key; se registra para poder diagnosticar.
            log_message('error', 'Xetux ' . $contexto . ' HTTP ' . $status . ': ' . substr($body, 0, 1000));

            return null;
        }

        return $decoded;
    }

    /**
     * Junta el motivo de error que traiga Xetux (message, error, errors…).
     *
     * @param array<string, mixed> $decoded
     */
    private function mensajeError(array $decoded): string
    {
        $partes = [];
        foreach (['message', 'error', 'mensaje', 'errors', 'details', 'detail'] as $clave) {
            $valor = $decoded[$clave] ?? null;
            if (is_string($valor) && trim($valor) !== '') {
                $partes[] = trim($valor);
            } elseif (is_array($valor)) {
                array_walk_recursive($valor, static function ($v) use (&$partes) {
                    if (is_scalar($v) && trim((string) $v) !== '') {
                        $partes[] = trim((string) $v);
                    }
                });
            }
        }

        return implode(' · ', array_unique($partes));
    }

    /**
     * @param array<string, mixed> $decoded
     *
     * @return list<mixed>
     */
    private function extraerFilas(array $decoded): array
    {
        if (isset($decoded['data']) && is_array($decoded['data'])) {
            $data = $decoded['data'];
            if ($this->esLista($data)) {
                return array_values($data);
            }
            // Xetux envuelve las listas: data.waiters[], data.spaces[], data.suborders[], data.payforms[]…
            foreach (['waiters', 'spaces', 'payforms', 'suborders', 'items'] as $clave) {
                if (isset($data[$clave]) && is_array($data[$clave])) {
                    return array_values($data[$clave]);
                }
            }
            foreach ($data as $valor) {
                if (is_array($valor) && $this->esLista($valor)) {
                    return array_values($valor);
                }
            }

            return [];
        }
        if (isset($decoded['items']) && is_array($decoded['items'])) {
            return array_values($decoded['items']);
        }
        if ($this->esLista($decoded)) {
            return array_values($decoded);
        }

        return [];
    }

    /**
     * @param array<string, mixed> $decoded
     * @param callable(array<string, mixed>): string $etiqueta
     *
     * @return list<array{id: int, label: string}>
     */
    private function normalizarListaId(array $decoded, callable $etiqueta): array
    {
        $lista = [];
        foreach ($this->extraerFilas($decoded) as $fila) {
            if (! is_array($fila)) {
                continue;
            }
            $id = $this->extraerId($fila);
            if ($id === null) {
                continue;
            }
            $lista[] = [
                'id'    => $id,
                'label' => $etiqueta($fila),
            ];
        }

        return $lista;
    }

    /**
     * @param array<string, mixed> $fila
     */
    private function extraerId(array $fila): ?int
    {
        foreach (['id', 'Id', 'ID', 'waiterId', 'spaceId', 'payformId', 'userId'] as $clave) {
            if (isset($fila[$clave]) && is_numeric($fila[$clave])) {
                return (int) $fila[$clave];
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $arr
     */
    private function esLista(array $arr): bool
    {
        if ($arr === []) {
            return true;
        }

        return array_keys($arr) === range(0, count($arr) - 1);
    }

    /**
     * Separa nombre completo en nombre y apellido(s).
     *
     * @return array{0: string, 1: string}
     */
    public static function partirNombre(string $nombreCompleto): array
    {
        $partes = preg_split('/\s+/u', trim($nombreCompleto), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($partes === []) {
            return ['Invitado', ''];
        }
        if (count($partes) === 1) {
            return [$partes[0], ''];
        }

        return [$partes[0], implode(' ', array_slice($partes, 1))];
    }
}
