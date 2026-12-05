<?php

namespace App\Services\Homeside;

/**
 * Economía: personales (`/economy/me`) y de hogar
 * (`/households/{household}/economy`), igual que las listas.
 *
 * La API devuelve importes en **unidades menores**: el formateo es de la vista.
 */
final class EconomyService
{
    public function __construct(
        private readonly Session $session = new Session,
    ) {}

    /**
     * Resumen del período: totales del mes, serie mensual y agrupaciones.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function overview(?string $householdId = null, array $query = []): array
    {
        return Session::data(
            $this->session->client()->get($this->path($householdId, 'overview'), $query),
        );
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<int, array<string, mixed>>
     */
    public function transactions(?string $householdId = null, array $query = []): array
    {
        return array_values(Session::data(
            $this->session->client()->get($this->path($householdId, 'transactions'), $query),
        ));
    }

    /**
     * Alta de movimiento. Con `idempotencyKey` el servidor no duplica si el
     * usuario toca dos veces.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function store(?string $householdId, array $payload, ?string $idempotencyKey = null): array
    {
        return Session::data(
            $this->session->client()->post($this->path($householdId, 'transactions'), $payload, $idempotencyKey),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function update(?string $householdId, string $transactionId, array $payload): array
    {
        return Session::data(
            $this->session->client()->put($this->path($householdId, 'transactions').'/'.$transactionId, $payload),
        );
    }

    public function destroy(?string $householdId, string $transactionId): void
    {
        Session::data(
            $this->session->client()->delete($this->path($householdId, 'transactions').'/'.$transactionId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function transaction(?string $householdId, string $transactionId): array
    {
        return Session::data(
            $this->session->client()->get($this->path($householdId, 'transactions').'/'.$transactionId),
        );
    }

    /**
     * Cuentas del usuario (endpoint agregado a la API para esto).
     *
     * @return array<int, array<string, mixed>>
     */
    public function accounts(): array
    {
        return array_values(Session::data(
            $this->session->client()->get('/economy/me/accounts'),
        ));
    }

    /**
     * Adjunta un ticket a un movimiento ya creado.
     *
     * @return array<string, mixed>
     */
    public function attachToTransaction(?string $householdId, string $transactionId, string $contents, string $filename): array
    {
        return Session::data(
            $this->session->client()->uploadFile(
                $this->path($householdId, 'transactions').'/'.$transactionId.'/attachments',
                'image',
                $contents,
                $filename,
            ),
        );
    }

    /**
     * Sube un documento (ticket escaneado) para adjuntarlo a un movimiento.
     *
     * @return array<string, mixed>
     */
    public function uploadDocument(?string $householdId, string $contents, string $filename): array
    {
        return Session::data(
            $this->session->client()->uploadFile(
                $this->path($householdId, 'documents'),
                'file',
                $contents,
                $filename,
            ),
        );
    }

    /**
     * Sube una foto de ticket y arranca el reconocimiento.
     *
     * @return array<string, mixed>
     */
    public function createImport(?string $householdId, string $contents, string $filename): array
    {
        // El import referencia un documento ya subido: mandar sólo el archivo
        // responde "document id obligatorio", porque la API separó las dos cosas
        // (el documento es el archivo, el import es la lectura que se le pide).
        $uploaded = Session::data($this->session->client()->uploadFile(
            $this->path($householdId, 'documents'),
            'file',
            $contents,
            $filename,
        ));

        $documentId = $uploaded['document']['id'] ?? $uploaded['id'] ?? null;

        return Session::data($this->session->client()->post(
            $this->path($householdId, 'imports'),
            [
                'document_id' => is_string($documentId) ? $documentId : null,
                'sections' => ['place' => 1, 'date' => 1, 'items' => 1, 'taxes' => 1],
            ],
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function importStatus(?string $householdId, string $importId): array
    {
        return Session::data(
            $this->session->client()->get($this->path($householdId, 'imports').'/'.$importId),
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function confirmImport(?string $householdId, string $importId, array $payload, string $idempotencyKey): array
    {
        return Session::data(
            $this->session->client()->post(
                $this->path($householdId, 'imports').'/'.$importId.'/confirm',
                $payload,
                $idempotencyKey,
            ),
        );
    }

    /**
     * Relanza el análisis de un import que quedó parado.
     *
     * Se usa cuando el usuario acaba de permitir la IA en la nube: el ticket no
     * salió del servidor esperando esa decisión, así que hay que volver a
     * pedirlo.
     *
     * @return array<string, mixed>
     */
    public function retryImport(?string $householdId, string $importId, string $idempotencyKey): array
    {
        return Session::data(
            $this->session->client()->post(
                $this->path($householdId, 'imports').'/'.$importId.'/retry',
                [],
                $idempotencyKey,
            ),
        );
    }

    public function discardImport(?string $householdId, string $importId): void
    {
        Session::data(
            $this->session->client()->delete($this->path($householdId, 'imports').'/'.$importId),
        );
    }

    private function path(?string $householdId, string $endpoint): string
    {
        $base = $householdId !== null && $householdId !== ''
            ? '/households/'.$householdId.'/economy'
            : '/economy/me';

        return $base.'/'.$endpoint;
    }
}
