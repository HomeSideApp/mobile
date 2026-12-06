<?php

namespace Tests\Feature;

use App\NativeComponents\ExpenseTicket;
use App\Services\Offline\PendingImports;
use HomeSide\Network\Events\NetworkStatusChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Native\Mobile\Testing\TestableComponent;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;
use Vipertecpro\ImageCropper\Events\CropCancelled;
use Vipertecpro\ImageCropper\Events\ImageCropped;
use Vipertecpro\ImageCropper\Facades\ImageCropper;

/**
 * Ticket con OCR: subida, sondeo del estado y confirmación.
 */
class ExpenseTicketTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    private const WIDE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAQAAAACCAIAAADwyuo0AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgwAUAABoAAaQ3efYAAAAASUVORK5CYII=';

    private function fakeHousehold(): void
    {
        Http::fake([
            '*/api/v1/households/household-1/economy/documents' => Http::response(['data' => ['document' => ['id' => 'document-1']]], 201),
            '*/api/v1/me' => Http::response(['data' => $this->me()]),
            '*/api/v1/households' => Http::response(['data' => [
                ['id' => 'household-1', 'name' => 'Casa de Ana'],
            ]]),
        ]);
    }

    private function ticketFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ticket').'.jpg';
        file_put_contents($path, str_repeat('x', 1024));

        return $path;
    }

    /**
     * La foto recortada: el cropper nativo escribe OTRO archivo, así que lo que
     * se sube después tiene que ser este y no el elegido.
     */
    private function croppedFile(string $contents = 'FOTO-RECORTADA'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cropped').'.jpg';
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * PNG real de 4×2. El plugin no tiene marco libre, así que el marco se abre
     * con la proporción de la propia foto; para probarlo hace falta una imagen
     * que se pueda medir de verdad.
     */
    private function widePngFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'wide').'.png';
        file_put_contents($path, (string) base64_decode(self::WIDE_PNG, true));

        return $path;
    }

    /**
     * La pantalla con un import ya creado y el servidor devolviendo `$import`.
     *
     * @param  array<string, mixed>  $import
     */
    private function screenWithImport(array $import): TestableComponent
    {
        $this->connect();

        $this->fakeHttp([
            '*/api/v1/households/household-1/economy/documents' => Http::response(['data' => ['document' => ['id' => 'document-1']]], 201),
            '*/api/v1/me' => Http::response(['data' => $this->me()]),
            '*/api/v1/households' => Http::response(['data' => [['id' => 'household-1', 'name' => 'Casa']]]),
            '*/api/v1/households/household-1/economy/imports/import-1' => Http::response(['data' => $import]),
        ]);

        $screen = Native::test(ExpenseTicket::class, platform: 'android');
        $screen->set('importId', 'import-1');
        $screen->set('status', 'processing');
        $screen->call('refreshImport');

        return $screen;
    }

    public function test_a_consent_required_status_asks_instead_of_failing(): void
    {
        // El estado nuevo puede llegar sin `error`: la pregunta no depende del código.
        $screen = $this->screenWithImport([
            'id' => 'import-1',
            'status' => 'consent_required',
            'progress' => 0,
        ]);

        $screen->assertSet('status', 'consent_required')
            ->assertSet('consentRequired', true)
            ->assertSet('error', null)
            ->assertSet('consentProvider', null)
            ->assertSee(__('app.ticket.consent_title'))
            ->assertSee(__('app.ticket.consent_allow'))
            // Pregunta, no error: nada de reintentar a ciegas debajo.
            ->assertDontSee(__('app.ticket.retry'));
    }

    public function test_the_legacy_consent_code_still_asks(): void
    {
        $screen = $this->screenWithImport([
            'id' => 'import-1',
            'status' => 'failed',
            'error' => ['code' => 'ai_consent_required', 'message' => 'provider runs on cloud', 'provider' => 'openai'],
        ]);

        $screen->assertSet('consentRequired', true)
            ->assertSet('consentProvider', 'openai')
            ->assertSet('error', null)
            ->assertSee(__('app.ticket.consent_title'))
            ->assertDontSee(__('app.ticket.retry'));
    }

    public function test_an_unreadable_ticket_explains_what_to_do_and_keeps_the_server_detail(): void
    {
        $screen = $this->screenWithImport([
            'id' => 'import-1',
            'status' => 'ocr_empty',
            'error' => ['code' => 'ocr_empty', 'message' => 'OCR returned no text'],
        ]);

        $screen->assertSet('status', 'ocr_empty')
            ->assertSet('errorCode', 'ocr_empty')
            ->assertSet('consentRequired', false)
            ->assertSet('failureTitle', __('app.ticket.ocr_empty_title'))
            ->assertSet('failureBody', __('app.ticket.ocr_empty_body'))
            ->assertSee(__('app.ticket.ocr_empty_body'))
            // El texto del servidor queda como detalle, no como explicación.
            ->assertSee('OCR returned no text')
            // Sigue siendo reintentable: otra foto desde la misma pantalla.
            ->assertSee(__('app.ticket.retry'));
    }

    public function test_ai_unavailable_says_what_to_fix_for_each_code(): void
    {
        $this->connect();

        $code = 'entitlement_denied';

        // Un solo fake con bandera: `Http::fake()` acumula stubs y el primero gana.
        $this->fakeHttp(function ($request) use (&$code) {
            $url = $request->url();

            if (str_contains($url, '/economy/imports/import-1')) {
                return Http::response(['data' => [
                    'id' => 'import-1',
                    'status' => 'ai_unavailable',
                    'progress' => 0,
                    'error' => ['code' => $code, 'message' => 'server says: '.$code],
                ]]);
            }

            if (str_contains($url, '/households')) {
                return Http::response(['data' => [['id' => 'household-1', 'name' => 'Casa']]]);
            }

            return Http::response(['data' => $this->me()]);
        });

        $expected = [
            'entitlement_denied' => 'app.ticket.ai_unavailable_entitlement_denied',
            'no_credits' => 'app.ticket.ai_unavailable_no_credits',
            'no_provider' => 'app.ticket.ai_unavailable_no_provider',
        ];

        foreach ($expected as $code => $key) {
            $screen = Native::test(ExpenseTicket::class, platform: 'android');
            $screen->set('importId', 'import-1');
            $screen->set('status', 'processing');
            $screen->call('refreshImport');

            $screen->assertSet('status', 'ai_unavailable')
                ->assertSet('failureTitle', __('app.ticket.ai_unavailable_title'))
                ->assertSet('failureBody', __($key))
                ->assertSee(__($key))
                ->assertSee('server says: '.$code)
                ->assertSee(__('app.ticket.retry'));
        }
    }

    public function test_an_unknown_code_still_falls_back_to_the_server_message(): void
    {
        $screen = $this->screenWithImport([
            'id' => 'import-1',
            'status' => 'failed',
            'error' => ['code' => 'weird_code', 'message' => 'El servidor dice que no'],
        ]);

        $screen->assertSet('failureTitle', null)
            ->assertSet('failureBody', null)
            ->assertSee('El servidor dice que no')
            ->assertDontSee(__('app.ticket.ocr_empty_body'))
            ->assertSee(__('app.ticket.retry'));
    }

    public function test_a_ticket_captured_offline_is_uploaded_when_the_connection_returns(): void
    {
        $this->connect();

        $online = false;

        $this->fakeHttp(function ($request) use (&$online) {
            if (! $online) {
                throw new ConnectionException('sin red');
            }

            $url = $request->url();

            if (str_contains($url, '/economy/documents')) {
                return Http::response(['data' => ['document' => ['id' => 'document-1']]], 201);
            }

            if (str_contains($url, '/economy/imports')) {
                return Http::response(['data' => ['id' => 'import-1', 'status' => 'queued', 'progress' => 0, 'draft' => []]], 201);
            }

            if (str_contains($url, '/households')) {
                return Http::response(['data' => [['id' => 'household-1', 'name' => 'Casa']]]);
            }

            return Http::response(['data' => $this->me()]);
        });

        $screen = Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]])
            ->call('onCropped', $this->croppedFile());

        $screen->assertSet('status', 'offline');
        $this->assertSame(1, app(PendingImports::class)->count());

        // Vuelve la conexión: la cola se vacía sola y la pantalla deja de mentir.
        $online = true;
        $screen->emitNative(NetworkStatusChanged::class, ['online' => true, 'type' => 'wifi', 'metered' => false]);

        $screen->assertSet('status', 'uploaded')
            ->assertSee(__('app.ticket.queued_uploaded'));

        $this->assertSame(0, app(PendingImports::class)->count());

        // Sin red no se supo el hogar activo, así que la cola sube por la ruta
        // personal.
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/economy/me/imports'));
    }

    public function test_a_ticket_stays_offline_when_the_upload_still_fails(): void
    {
        $this->connect();

        $this->fakeHttp(fn () => throw new ConnectionException('sin red'));

        $screen = Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]])
            ->call('onCropped', $this->croppedFile());

        $screen->emitNative(NetworkStatusChanged::class, ['online' => true, 'type' => 'wifi', 'metered' => false]);

        $screen->assertSet('status', 'offline');
        $this->assertSame(1, app(PendingImports::class)->count(), 'La foto no puede perderse.');
    }

    public function test_it_uploads_the_photo_and_starts_the_recognition(): void
    {
        $this->connect();
        $this->fakeHousehold();

        Http::fake([
            '*/api/v1/households/household-1/economy/documents' => Http::response(['data' => ['document' => ['id' => 'document-1']]], 201),
            '*/api/v1/me' => Http::response(['data' => $this->me()]),
            '*/api/v1/households' => Http::response(['data' => [['id' => 'household-1', 'name' => 'Casa']]]),
            '*/api/v1/households/household-1/economy/imports' => Http::response(['data' => [
                'id' => 'import-1',
                'status' => 'queued',
                'progress' => 0,
                'draft' => [],
            ]], 201),
        ]);

        $screen = Native::test(ExpenseTicket::class)
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]])
            ->call('onCropped', $this->croppedFile());

        $this->assertSame('import-1', $screen->get('importId'));
        $this->assertSame('queued', $screen->get('status'));

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/economy/imports'));
    }

    public function test_polling_shows_the_draft_when_it_is_ready(): void
    {
        $this->connect();
        $this->fakeHousehold();

        Http::fake([
            '*/api/v1/households/household-1/economy/documents' => Http::response(['data' => ['document' => ['id' => 'document-1']]], 201),
            '*/api/v1/me' => Http::response(['data' => $this->me()]),
            '*/api/v1/households' => Http::response(['data' => [['id' => 'household-1', 'name' => 'Casa']]]),
            '*/api/v1/households/household-1/economy/imports' => Http::response(['data' => [
                'id' => 'import-1', 'status' => 'processing', 'progress' => 40, 'draft' => [],
            ]], 201),
            '*/api/v1/households/household-1/economy/imports/import-1' => Http::response(['data' => [
                'id' => 'import-1',
                'status' => 'review_required',
                'progress' => 100,
                'warnings' => ['El total no coincide con los ítems'],
                'draft' => [
                    'amount_minor' => 4235,
                    'currency' => 'EUR',
                    'place' => 'Mercadona',
                    'occurred_at' => '2026-11-12T00:00:00+00:00',
                    'title' => 'Compra',
                ],
            ]]),
        ]);

        $screen = Native::test(ExpenseTicket::class)
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]])
            ->call('onCropped', $this->croppedFile())
            ->call('refreshImport');

        $this->assertSame('review_required', $screen->get('status'));
        $this->assertSame('42,35 EUR', $screen->get('total'));
        $this->assertSame('Mercadona', $screen->get('place'));
        $this->assertSame('2026-11-12', $screen->get('date'));
        $this->assertCount(1, $screen->get('warnings'));
    }

    public function test_confirming_creates_the_expense(): void
    {
        $this->connect();
        $this->fakeHousehold();

        Http::fake([
            '*/api/v1/households/household-1/economy/documents' => Http::response(['data' => ['document' => ['id' => 'document-1']]], 201),
            '*/api/v1/me' => Http::response(['data' => $this->me()]),
            '*/api/v1/households' => Http::response(['data' => [['id' => 'household-1', 'name' => 'Casa']]]),
            '*/api/v1/households/household-1' => Http::response(['data' => [
                'id' => 'household-1', 'name' => 'Casa',
                'members' => [['id' => 'member-1', 'user' => ['id' => 'user-1', 'name' => 'Ana']]],
            ]]),
            '*/api/v1/households/household-1/economy/imports' => Http::response(['data' => [
                'id' => 'import-1', 'status' => 'review_required', 'progress' => 100,
                'draft' => ['amount_minor' => 4235, 'currency' => 'EUR', 'place' => 'Mercadona', 'title' => 'Compra'],
            ]], 201),
            '*/api/v1/households/household-1/economy/imports/import-1/confirm' => Http::response(['data' => ['id' => 'transaction-9']], 201),
        ]);

        Native::test(ExpenseTicket::class)
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]])
            ->call('onCropped', $this->croppedFile())
            ->call('confirm');

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/imports/import-1/confirm')
            && $request['title'] === 'Compra'
            && $request['amount_minor'] === 4235
            && $request['participants'][0]['household_member_id'] === 'member-1');
    }

    public function test_discarding_forgets_the_import(): void
    {
        $this->connect();
        $this->fakeHousehold();

        Http::fake([
            '*/api/v1/households/household-1/economy/documents' => Http::response(['data' => ['document' => ['id' => 'document-1']]], 201),
            '*/api/v1/me' => Http::response(['data' => $this->me()]),
            '*/api/v1/households' => Http::response(['data' => [['id' => 'household-1', 'name' => 'Casa']]]),
            '*/api/v1/households/household-1/economy/imports' => Http::response(['data' => [
                'id' => 'import-1', 'status' => 'review_required', 'progress' => 100, 'draft' => [],
            ]], 201),
            '*/api/v1/households/household-1/economy/imports/import-1' => Http::response(['data' => ['id' => 'import-1']]),
        ]);

        $screen = Native::test(ExpenseTicket::class)
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]])
            ->call('onCropped', $this->croppedFile())
            ->call('discard');

        $this->assertNull($screen->get('importId'));
        $this->assertSame('idle', $screen->get('status'));

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/imports/import-1'));
    }

    public function test_picking_a_photo_opens_the_cropper_and_does_not_upload_yet(): void
    {
        $this->connect();
        Http::fake();

        $photo = $this->widePngFile();
        $openedPath = null;
        $options = [];

        ImageCropper::shouldReceive('open')
            ->once()
            ->andReturnUsing(function (string $path, array $given) use (&$openedPath, &$options): void {
                $openedPath = $path;
                $options = $given;
            });

        $screen = Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $photo]]);

        // Se recorta lo que el usuario eligió, y todavía no sale nada del teléfono.
        $this->assertSame($photo, $openedPath);
        $this->assertSame($photo, $screen->get('croppingPhoto'));
        $this->assertNull($screen->get('importId'));
        $this->assertSame('idle', $screen->get('status'));
        Http::assertNothingSent();

        // Marco rectangular con la proporción de la propia foto (4×2 = 2.0): el
        // plugin no admite marco libre, así que esto es lo más cerca que se puede
        // estar de "sin proporción fija" y no recorta el ticket por defecto.
        $this->assertSame('rect', $options['shape']);
        $this->assertEqualsWithDelta(2.0, $options['aspectRatio'], 0.0001);
        $this->assertSame(['crop', 'adjust'], $options['modes']);
        $this->assertSame(2048, $options['outputSize']);
        $this->assertNotContains('profile', $options['presets'], 'Un recorte circular no sirve para leer un ticket.');
        $this->assertIsString($options['id']);
        $this->assertNotSame('', $options['id']);
    }

    public function test_the_cropped_photo_is_the_one_that_gets_uploaded(): void
    {
        $this->connect();
        $this->fakeHousehold();

        Http::fake([
            '*/api/v1/households/household-1/economy/documents' => Http::response(['data' => ['document' => ['id' => 'document-1']]], 201),
            '*/api/v1/me' => Http::response(['data' => $this->me()]),
            '*/api/v1/households' => Http::response(['data' => [['id' => 'household-1', 'name' => 'Casa']]]),
            '*/api/v1/households/household-1/economy/imports' => Http::response(['data' => [
                'id' => 'import-1', 'status' => 'queued', 'progress' => 0, 'draft' => [],
            ]], 201),
        ]);

        $screen = Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]]);

        $this->assertNull($screen->get('importId'));

        $screen->emitNative(ImageCropped::class, ['path' => $this->croppedFile()]);

        $screen->assertSet('croppingPhoto', null)->assertSet('status', 'queued');
        $this->assertSame('import-1', $screen->get('importId'));

        // Lo que viaja es el archivo recortado, no el original del picker.
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/economy/documents')
            && str_contains($request->body(), 'FOTO-RECORTADA'));
    }

    public function test_an_unreadable_cropped_file_reports_the_photo_error(): void
    {
        $this->connect();
        Http::fake();

        $screen = Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]]);

        $screen->emitNative(ImageCropped::class, ['path' => sys_get_temp_dir().'/no-existe-'.uniqid().'.jpg']);

        $screen->assertSet('error', __('app.list_detail.photo_failed'))
            ->assertSet('status', 'idle')
            ->assertSet('croppingPhoto', null);
        Http::assertNothingSent();
    }

    public function test_cancelling_the_crop_returns_to_the_pick_step_without_error(): void
    {
        $this->connect();
        Http::fake();

        $screen = Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]]);

        $this->assertNotNull($screen->get('croppingPhoto'));

        $screen->emitNative(CropCancelled::class);

        // Cancelar no es un error: se vuelve a poder elegir foto, sin rojo.
        $screen->assertSet('croppingPhoto', null)
            ->assertSet('status', 'idle')
            ->assertSet('error', null)
            ->assertSee(__('app.ticket.pick_hint'));
        Http::assertNothingSent();
    }

    public function test_a_crop_from_an_older_pick_is_ignored(): void
    {
        $this->connect();
        Http::fake();

        $screen = Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]]);

        $screen->emitNative(ImageCropped::class, ['path' => $this->croppedFile(), 'id' => 'recorte-viejo']);

        // El evento de un recorte que ya no está en curso no sube nada.
        $screen->assertSet('importId', null);
        $this->assertNotNull($screen->get('croppingPhoto'));
        Http::assertNothingSent();
    }

    public function test_cropping_offline_still_queues_the_cropped_photo(): void
    {
        $this->connect();

        // Se elige con red; el recorte llega cuando la conexión ya se cayó.
        $online = true;

        $this->fakeHttp(function () use (&$online) {
            if (! $online) {
                throw new ConnectionException('sin red');
            }

            return Http::response(['data' => $this->me()]);
        });

        $screen = Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]]);

        $online = false;

        $screen->emitNative(ImageCropped::class, ['path' => $this->croppedFile()]);

        $screen->assertSet('status', 'offline')->assertSet('error', null);
        $this->assertSame(1, app(PendingImports::class)->count(), 'La foto recortada no puede perderse.');
    }

    public function test_a_crop_event_after_cancelling_is_ignored(): void
    {
        $this->connect();
        Http::fake();

        $screen = Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]]);

        $screen->emitNative(CropCancelled::class);
        $screen->emitNative(ImageCropped::class, ['path' => $this->croppedFile()]);

        // Ya no hay recorte en curso: nada se sube solo.
        $screen->assertSet('importId', null)->assertSet('status', 'idle');
        Http::assertNothingSent();
    }

    public function test_the_crop_frame_falls_back_to_a_square_when_the_photo_cannot_be_measured(): void
    {
        $this->connect();
        Http::fake();

        $options = [];

        ImageCropper::shouldReceive('open')
            ->once()
            ->andReturnUsing(function (string $path, array $given) use (&$options): void {
                $options = $given;
            });

        // El fixture no es una imagen decodificable: sin medidas, marco cuadrado
        // pero SIEMPRE rectangular (nunca círculo) y con el mismo tamaño de salida.
        Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $this->ticketFile()]]);

        $this->assertSame('rect', $options['shape']);
        $this->assertEqualsWithDelta(1.0, $options['aspectRatio'], 0.0001);
        $this->assertSame(2048, $options['outputSize']);
    }

    public function test_a_photo_the_cropper_cannot_open_is_uploaded_as_it_is(): void
    {
        $this->connect();
        Http::fake([
            '*/economy/documents' => Http::response(['data' => ['document' => ['id' => 'document-1']]], 201),
            '*/economy/imports' => Http::response(['data' => ['id' => 'import-1', 'status' => 'queued', 'progress' => 0, 'draft' => []]], 201),
            '*/api/v1/me' => Http::response(['data' => $this->me()]),
            '*/api/v1/households' => Http::response(['data' => [['id' => 'household-1', 'name' => 'Casa']]]),
        ]);

        // El cropper rechaza formatos que no sabe decodificar. La pantalla no
        // puede quedarse esperando un evento que nunca va a llegar.
        $tiff = tempnam(sys_get_temp_dir(), 'ticket').'.tiff';
        file_put_contents($tiff, 'FOTO-SIN-RECORTAR');

        $screen = Native::test(ExpenseTicket::class, platform: 'android')
            ->call('onMediaSelected', true, [['path' => $tiff]]);

        $screen->assertSet('croppingPhoto', null);
        $this->assertSame('import-1', $screen->get('importId'));

        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/economy/documents')
            && str_contains($request->body(), 'FOTO-SIN-RECORTAR'));
    }
}
