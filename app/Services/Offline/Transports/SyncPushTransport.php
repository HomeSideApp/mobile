<?php

namespace App\Services\Offline\Transports;

use App\Exceptions\HomesideException;
use App\Services\Homeside\Session;
use HomeSide\Outbox\OutboxEntry;
use HomeSide\Outbox\Transport\EntryOutcome;
use HomeSide\Outbox\Transport\Transport;
use HomeSide\Outbox\Transport\TransportUnavailable;

/**
 * Canal `sync`: manda el lote JSON de `/sync/push` con el contrato del servidor.
 *
 * El paquete no conoce ese contrato, así que la forma de cada operación
 * (`op_id` = clave de idempotencia, método en mayúsculas, path ya normalizado a
 * `/v1/...`) se arma acá, igual que la armaba el motor.
 *
 * Fotos y recetas no viajan por este lote: cada una tiene su propio canal o
 * servicio, y el servidor rechaza crear recetas con `sync_operation_not_allowed`.
 * Las filas se dejan intactas —no se gasta un intento— porque no se intentaron.
 */
final class SyncPushTransport implements Transport
{
    /**
     * Entidades que suben por otro camino aunque compartan la tabla.
     *
     * @var list<string>
     */
    private const array OTHER_CHANNELS = ['recipe_photo', 'recipe'];

    public function __construct(
        private readonly Session $session = new Session,
    ) {}

    /**
     * @param  iterable<int, OutboxEntry>  $entries
     * @return list<EntryOutcome>
     *
     * @throws TransportUnavailable
     */
    public function send(iterable $entries): iterable
    {
        $batch = [];

        foreach ($entries as $entry) {
            if (! in_array((string) $entry->entity, self::OTHER_CHANNELS, true)) {
                $batch[] = $entry;
            }
        }

        if ($batch === []) {
            return [];
        }

        $operations = array_map(static fn (OutboxEntry $entry): array => [
            'op_id' => (string) $entry->idempotency_key,
            'method' => strtoupper((string) $entry->op),
            'path' => (string) $entry->path,
            'body' => $entry->body(),
            'idempotency_key' => (string) $entry->idempotency_key,
        ], $batch);

        try {
            $payload = Session::data(
                $this->session->client()->post('/sync/push', ['operations' => $operations]),
            );
        } catch (HomesideException $exception) {
            // Sin red no llegó nada: el flusher corta y las filas quedan como
            // estaban, sin gastar intentos. Cualquier otra falla del request
            // entero (sesión vencida, rechazo del lote) se propaga tal cual:
            // `run()` la usa para decidir entre "sin conexión" y "hay que
            // volver a entrar".
            if ($exception->reason === HomesideException::NETWORK) {
                throw new TransportUnavailable($exception->getMessage(), 0, $exception);
            }

            throw $exception;
        }

        /** @var array<int, array<string, mixed>> $results */
        $results = is_array($payload['results'] ?? null) ? $payload['results'] : [];

        /** @var array<string, true> $known */
        $known = [];
        foreach ($batch as $entry) {
            $known[(string) $entry->idempotency_key] = true;
        }

        $outcomes = [];

        foreach ($results as $result) {
            $key = (string) ($result['op_id'] ?? '');

            if (! isset($known[$key])) {
                continue;
            }

            $status = (string) ($result['status'] ?? 'failed');

            $outcomes[] = match ($status) {
                'applied' => EntryOutcome::applied($key, $result),
                // 5xx: se puede reintentar solo, así que la fila sigue pendiente.
                'failed' => EntryOutcome::retryLater($key, $this->errorFor($result)),
                // conflicto o rechazo: reintentarlo no va a servir.
                default => EntryOutcome::rejected($key, $this->errorFor($result)),
            };
        }

        return $outcomes;
    }

    /**
     * El motivo que se guardaba en `last_error`: el cuerpo de la respuesta.
     *
     * @param  array<string, mixed>  $result
     */
    private function errorFor(array $result): string
    {
        return mb_substr(json_encode($result['body'] ?? []) ?: '', 0, 1000);
    }
}
