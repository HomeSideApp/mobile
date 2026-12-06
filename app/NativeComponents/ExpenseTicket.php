<?php

namespace App\NativeComponents;

use App\Exceptions\HomesideException;
use App\Services\Homeside\AuthService;
use App\Services\Homeside\EconomyService;
use App\Services\Homeside\HouseholdsService;
use App\Services\Media\GalleryPicker;
use App\Services\Offline\PendingImports;
use App\Support\Money;
use HomeSide\Network\Events\NetworkStatusChanged;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Native\Mobile\Attributes\On;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Events\Gallery\MediaSelected;
use Vipertecpro\ImageCropper\Events\CropCancelled;
use Vipertecpro\ImageCropper\Events\ImageCropped;
use Vipertecpro\ImageCropper\Facades\ImageCropper;

/**
 * Ticket con OCR: elegir la foto, subirla, esperar el reconocimiento y confirmar.
 *
 * El servidor manda `poll_after_ms` mientras está `queued`/`processing`, así que
 * se sondea con `#[Poll]` y se corta solo cuando llega a `review_required`.
 * Nada se crea hasta confirmar: el borrador se descarta sin dejar rastro.
 */
final class ExpenseTicket extends NativeComponent
{
    public ?string $importId = null;

    /**
     * Ruta de la foto elegida que está esperando el recorte nativo. Mientras no
     * sea `null`, el ticket todavía no salió del teléfono.
     */
    public ?string $croppingPhoto = null;

    /**
     * Id de correlación del recorte en curso. El evento viaja por el bridge, así
     * que el de un recorte viejo puede llegar después de empezar otro: con el id
     * se descarta en vez de subir una foto que ya no es la de esta pantalla.
     */
    public ?string $cropId = null;

    public string $status = 'idle';

    public int $progress = 0;

    public bool $busy = false;

    public ?string $error = null;

    /**
     * Código del fallo (`ocr_empty`, `entitlement_denied`…). El mensaje del
     * servidor viene en inglés y cuenta el síntoma; el código dice qué hacer.
     */
    public ?string $errorCode = null;

    /** Texto localizado del fallo; en `null` manda el mensaje del servidor. */
    public ?string $failureTitle = null;

    public ?string $failureBody = null;

    /**
     * El ticket no se pudo leer con IA porque el proveedor no corre en el
     * servidor del usuario y todavía no dio permiso. No es un error: es una
     * pregunta, y el import queda esperando la respuesta.
     */
    public bool $consentRequired = false;

    /** Nombre del proveedor, para que la pregunta sea concreta. */
    public ?string $consentProvider = null;

    public string $scope = 'home';

    public string $currency = 'EUR';

    public int $amountMinor = 0;

    public string $total = '—';

    public ?string $place = null;

    public ?string $date = null;

    public ?string $title = null;

    /** @var list<string> */
    public array $warnings = [];

    public function mount(): void
    {
        $this->scope = (string) ($this->data('scope', 'home') ?? 'home');
    }

    private function householdId(): ?string
    {
        return $this->scope === 'home' ? app(HouseholdsService::class)->activeId() : null;
    }

    public function pickTicket(): void
    {
        $this->error = null;

        if (! (new GalleryPicker)->pickImage()) {
            $this->error = (string) __('app.list_detail.photo_unavailable');
        }
    }

    /**
     * El picker devuelve el resultado por evento, no por retorno: sin este
     * listener el nativo despacha y la pantalla no se entera, que se ve
     * exactamente como "el botón no hace nada".
     *
     * Acá NO se sube nada: primero se recorta. Una foto sin recortar suele ser
     * un ticket torcido, con la mesa de fondo y a resolución completa, que es
     * justo lo que el OCR no puede leer.
     */
    #[On(MediaSelected::class)]
    public function onMediaSelected(bool $success = false, array $files = []): void
    {
        if (! $success || $files === []) {
            return;
        }

        $first = $files[0] ?? null;
        $path = is_array($first) ? ($first['path'] ?? null) : $first;

        if (! is_string($path) || $path === '') {
            return;
        }

        // Si la foto no se puede leer no hay nada que recortar: mismo error que
        // antes, en el mismo momento.
        if (! $this->isReadableImage($path)) {
            $this->error = (string) __('app.list_detail.photo_failed');

            return;
        }

        $this->error = null;
        $this->croppingPhoto = $path;
        $this->cropId = (string) Str::uuid();

        try {
            ImageCropper::open($path, $this->cropOptions($path, $this->cropId));
        } catch (\InvalidArgumentException) {
            // Un formato que el cropper no puede abrir (TIFF, RAW…) no puede
            // dejar la pantalla esperando un evento que nunca va a llegar: se
            // sube la foto tal cual, como antes de existir el recorte.
            $this->croppingPhoto = null;
            $this->cropId = null;

            $this->uploadPhoto($path);
        }
    }

    /**
     * El recorte confirmado: recién ahora se sube, y se sube ESTE archivo.
     */
    #[On(ImageCropped::class)]
    public function onCropped(string $path, ?string $id = null): void
    {
        if (! $this->isCurrentCrop($id)) {
            return;
        }

        $this->croppingPhoto = null;
        $this->cropId = null;

        $this->uploadPhoto($path);
    }

    /**
     * Cancelar el recorte devuelve a elegir foto, sin error: el usuario cambió de
     * idea, no falló nada.
     */
    #[On(CropCancelled::class)]
    public function onCropCancelled(?string $id = null): void
    {
        if (! $this->isCurrentCrop($id)) {
            return;
        }

        $this->croppingPhoto = null;
        $this->cropId = null;
        $this->error = null;
        $this->status = 'idle';
    }

    private function isCurrentCrop(?string $id): bool
    {
        // Sin recorte en curso no hay evento que atender: el de una foto anterior
        // no puede subir nada por su cuenta.
        if ($this->cropId === null) {
            return false;
        }

        return $id === null || $id === $this->cropId;
    }

    /**
     * Config del recorte para un ticket.
     *
     * El plugin NO tiene marco libre por más que su docblock lo insinúe: el
     * nativo convierte cualquier `aspectRatio` <= 0 en 1.0 (Android
     * `ImageCropperFunctions.kt:158`, iOS `ImageCropperFunctions.swift:99`), y
     * `presets => []` sólo esconde el selector, no desbloquea el marco. Lo más
     * cerca de "sin proporción fija" es abrir el marco con la proporción de la
     * propia foto: a escala 1 se ve el ticket entero y recortar es opcional, no
     * un cuadrado que se come los bordes. Los presets quedan a la vista para
     * poder cambiarla, sólo rectangulares: un recorte circular no se lee.
     *
     * `outputSize` es el lado mayor del archivo final (2048), así el OCR recibe
     * una imagen derecha (el plugin aplica el EXIF) y de tamaño razonable.
     *
     * @return array<string, mixed>
     */
    private function cropOptions(string $path, ?string $id): array
    {
        return [
            'shape' => 'rect',
            'aspectRatio' => $this->photoRatio($path),
            'presets' => ['square', 'portrait', 'landscape'],
            'tools' => ['zoom', 'rotate'],
            'modes' => ['crop', 'adjust'],
            'outputSize' => 2048,
            'id' => $id,
        ];
    }

    /**
     * Proporción (ancho / alto) de la foto elegida, acotada a algo que el editor
     * pueda dibujar. Sin medidas creíbles, un cuadrado.
     */
    private function photoRatio(string $path): float
    {
        if (! $this->isReadableImage($path)) {
            return 1.0;
        }

        $size = @getimagesize($path);
        $width = is_array($size) ? (int) ($size[0] ?? 0) : 0;
        $height = is_array($size) ? (int) ($size[1] ?? 0) : 0;

        if ($width <= 0 || $height <= 0) {
            return 1.0;
        }

        return max(0.05, min(20.0, $width / $height));
    }

    private function isReadableImage(string $path): bool
    {
        $contents = @file_get_contents($path);

        return is_string($contents) && $contents !== '';
    }

    /**
     * Sube una foto (ya recortada) y arranca el reconocimiento.
     *
     * Sin red el ticket no se pierde: la foto queda en la cola y se sube cuando
     * vuelva la conexión. `imports` no viaja por /sync/push.
     */
    private function uploadPhoto(string $path): void
    {
        $contents = @file_get_contents($path);

        if (! is_string($contents) || $contents === '') {
            $this->error = (string) __('app.list_detail.photo_failed');
            $this->status = 'idle';

            return;
        }

        $this->busy = true;
        $this->status = 'processing';

        try {
            $import = (new EconomyService)->createImport($this->householdId(), $contents, 'ticket.jpg');
        } catch (HomesideException $exception) {
            $this->busy = false;

            if ($exception->reason === HomesideException::NETWORK) {
                app(PendingImports::class)->enqueue($contents, 'ticket.jpg', $this->householdId());
                $this->status = 'offline';
                $this->error = null;

                return;
            }

            $this->error = $exception->getMessage();
            $this->status = 'idle';

            return;
        } finally {
            $this->busy = false;
        }

        $this->importId = is_string($import['id'] ?? null) ? $import['id'] : null;
        $this->applyImport($import);
    }

    /**
     * Volvió la conexión: la foto que quedó en la cola se sube y la pantalla se
     * entera, en vez de seguir diciendo "sin conexión" para siempre.
     *
     * La cola la vacía también el motor de sincronización, así que "vacía" es
     * el final feliz aunque el ticket lo haya subido otro.
     */
    #[On(NetworkStatusChanged::class)]
    public function onNetworkStatusChanged(bool $online = false, string $type = 'none', bool $metered = false): void
    {
        if (! $online) {
            return;
        }

        if ($this->status === 'offline') {
            $imports = app(PendingImports::class);
            $imports->flush();

            // `flush()` no devuelve el import que creó, así que esta pantalla no
            // puede sondearlo: se dice que la foto ya salió y se sigue en la web.
            if ($imports->count() === 0) {
                $this->status = 'uploaded';
            }

            return;
        }

        // Un import ya creado que quedó a medias: se retoma el sondeo.
        $this->refreshImport();
    }

    /**
     * Sondeo mientras el servidor procesa. Es barato: si ya hay borrador o hubo
     * error, vuelve enseguida.
     */
    #[Poll(1500)]
    public function refreshImport(): void
    {
        if ($this->importId === null || ! in_array($this->status, ['queued', 'processing'], true)) {
            return;
        }

        if ($this->consentRequired) {
            return;
        }

        try {
            $this->applyImport((new EconomyService)->importStatus($this->householdId(), $this->importId));
        } catch (HomesideException $exception) {
            $this->error = $exception->getMessage();
        }
    }

    /**
     * Permite que la IA lea este ticket fuera del servidor y relanza el análisis.
     *
     * El ticket quedó intacto esperando esta decisión: sin el permiso nunca salió
     * del servidor. Se guarda en el perfil, así que vale para los próximos y se
     * puede revocar desde ahí.
     */
    public function allowCloudAi(): void
    {
        if ($this->importId === null || $this->busy) {
            return;
        }

        $this->busy = true;
        $this->error = null;

        try {
            (new AuthService)->allowCloudAi(true);

            $import = (new EconomyService)->retryImport(
                $this->householdId(),
                $this->importId,
                (string) Str::uuid(),
            );

            $this->consentRequired = false;
            $this->status = 'processing';

            if ($import !== []) {
                $this->applyImport($import);
            }
        } catch (HomesideException $exception) {
            $this->error = $exception->getMessage();
        } finally {
            $this->busy = false;
        }
    }

    /**
     * @param  array<string, mixed>  $import
     */
    private function applyImport(array $import): void
    {
        $this->status = is_string($import['status'] ?? null) ? $import['status'] : 'processing';
        $this->progress = (int) ($import['progress'] ?? 0);
        $this->warnings = is_array($import['warnings'] ?? null)
            ? array_values(array_filter($import['warnings'], 'is_string'))
            : [];

        $error = is_array($import['error'] ?? null) ? $import['error'] : [];
        $code = is_string($error['code'] ?? null) ? $error['code'] : null;

        $this->errorCode = $code;
        [$this->failureTitle, $this->failureBody] = $this->failureCopy($this->status, $code);

        // Dos formas del mismo estado: el `status` nuevo y el código viejo, que
        // el servidor sigue mandando cuando el import ya estaba creado.
        $this->consentRequired = $this->status === 'consent_required' || $code === 'ai_consent_required';

        // Sin mensaje nuevo no queda el viejo colgado de la vuelta anterior.
        $this->error = is_string($error['message'] ?? null) ? $error['message'] : null;

        if ($this->consentRequired) {
            // Se resuelve con una pregunta, no con un mensaje de error rojo.
            $this->consentProvider = is_string($error['provider'] ?? null) ? $error['provider'] : null;
            $this->error = null;
        }

        $draft = is_array($import['draft'] ?? null) ? $import['draft'] : [];

        if ($draft === []) {
            return;
        }

        $this->currency = is_string($draft['currency'] ?? null) ? $draft['currency'] : $this->currency;
        $minor = (int) ($draft['amount_minor'] ?? 0);
        $this->amountMinor = $minor;
        $this->total = $minor > 0 ? Money::format($minor, $this->currency) : '—';
        $this->place = is_string($draft['place'] ?? null) ? $draft['place'] : null;
        $this->date = is_string($draft['occurred_at'] ?? null) ? substr($draft['occurred_at'], 0, 10) : null;
        $this->title = is_string($draft['title'] ?? null) ? $draft['title'] : null;
    }

    /**
     * Qué decir cuando el servidor no pudo leer el ticket.
     *
     * Los tres estados nuevos son accionables: `ocr_empty` pide otra foto,
     * `ai_unavailable` se arregla en el plan o en el proveedor, y
     * `consent_required` es una pregunta. El mensaje crudo del servidor queda
     * como detalle; para cualquier otro código manda él, como antes.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function failureCopy(string $status, ?string $code): array
    {
        $aiCode = in_array($code, ['entitlement_denied', 'no_credits', 'no_provider'], true);

        if ($status === 'ocr_empty' || $code === 'ocr_empty') {
            return [
                (string) __('app.ticket.ocr_empty_title'),
                (string) __('app.ticket.ocr_empty_body'),
            ];
        }

        if ($status === 'ai_unavailable' || $aiCode) {
            return [
                (string) __('app.ticket.ai_unavailable_title'),
                (string) match ($code) {
                    'entitlement_denied' => __('app.ticket.ai_unavailable_entitlement_denied'),
                    'no_credits' => __('app.ticket.ai_unavailable_no_credits'),
                    'no_provider' => __('app.ticket.ai_unavailable_no_provider'),
                    default => __('app.ticket.ai_unavailable_body'),
                },
            ];
        }

        return [null, null];
    }

    public function confirm(): void
    {
        if ($this->importId === null) {
            return;
        }

        $this->error = null;
        $this->busy = true;

        $householdId = $this->householdId();

        $payload = [
            'type' => 'expense',
            'scope' => $householdId !== null ? 'shared' : 'personal',
            'title' => $this->title ?? (string) __('app.ticket.default_title'),
            'place' => $this->place,
            'occurred_at' => $this->date,
            'currency' => $this->currency,
            'amount_minor' => $this->amountMinor,
        ];

        if ($householdId !== null) {
            $memberId = app(HouseholdsService::class)->myMemberId($householdId);

            if ($memberId === null) {
                $this->error = (string) __('app.expense_form.member_missing');
                $this->busy = false;

                return;
            }

            $payload['participants'] = [
                ['household_member_id' => $memberId, 'split_type' => 'equal'],
            ];
        }

        try {
            (new EconomyService)->confirmImport(
                $householdId,
                $this->importId,
                $payload,
                'import-confirm:'.$this->importId,
            );
        } catch (HomesideException $exception) {
            $this->error = $exception->getMessage();

            return;
        } finally {
            $this->busy = false;
        }

        $this->navigate('/expenses');
    }

    public function discard(): void
    {
        if ($this->importId !== null) {
            try {
                (new EconomyService)->discardImport($this->householdId(), $this->importId);
            } catch (HomesideException) {
                // Descartar es best-effort: si falla, el servidor lo limpia solo.
            }
        }

        $this->importId = null;
        $this->status = 'idle';
        $this->croppingPhoto = null;
        $this->cropId = null;
        $this->total = '—';
        $this->place = null;
        $this->date = null;
        $this->title = null;
        $this->warnings = [];
        $this->error = null;
        $this->errorCode = null;
        $this->failureTitle = null;
        $this->failureBody = null;
        $this->consentRequired = false;
        $this->consentProvider = null;
    }

    public function navTitle(): string
    {
        return (string) __('app.ticket.title');
    }

    public function render(): View
    {
        return view('native.expense-ticket');
    }
}
