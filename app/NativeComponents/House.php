<?php

namespace App\NativeComponents;

use App\Exceptions\HomesideException;
use App\Services\Homeside\HouseholdsService;
use App\Services\Settings\LocaleService;
use App\Support\Concerns\HasHouseholdSwitcher;
use Carbon\CarbonImmutable;
use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Facades\Share;

/**
 * Hogar activo: quiénes viven ahí, cómo viene la semana y qué módulos están
 * habilitados. Todo de lectura; cambiar de hogar (T-96), invitaciones (T-97) e
 * invitar (T-98) llegan en tareas aparte.
 *
 * Los módulos habilitados vienen del dashboard del hogar y las etiquetas del
 * catálogo del servidor, así no hay que hardcodear `economy`/`recipes` acá: si
 * mañana aparece otro módulo, se muestra solo.
 */
final class House extends NativeComponent
{
    use HasHouseholdSwitcher;

    public bool $loading = true;

    public bool $needsLogin = false;

    public ?string $error = null;

    public ?string $householdId = null;

    public string $householdName = '';

    public string $householdInitial = '';

    public ?string $householdDescription = null;

    public ?string $householdColor = null;

    public int $membersCount = 0;

    public ?string $since = null;

    public int $pendingCount = 0;

    public int $listsCount = 0;

    public int $recipesCount = 0;

    /** @var list<array<string, mixed>> */
    public array $members = [];

    /** @var list<array{key: string, label: string, enabled: bool}> */
    public array $modules = [];

    /** @var list<array<string, mixed>> */
    public array $invitations = [];

    public int $invitationCount = 0;

    public bool $inviteOpen = false;

    public string $inviteEmail = '';

    public ?string $inviteError = null;

    public ?string $inviteNotice = null;

    public bool $inviting = false;

    /** @var list<string> */
    private array $enabledModules = [];

    public function mount(): void
    {
        $this->load();
    }

    private function load(): void
    {
        $this->loading = true;
        $this->error = null;

        try {
            (new LocaleService)->apply();

            $households = app(HouseholdsService::class);

            // Las invitaciones se cargan antes de mirar el hogar activo: alguien
            // recién invitado no tiene hogar y aun así tiene que ver el aviso.
            // Si esa llamada falla, la pantalla sigue: es información secundaria
            // y no puede tumbar el hogar. Sólo la falta de sesión se propaga.
            try {
                $this->applyInvitations($households->invitations());
            } catch (\Throwable $exception) {
                // Sólo la falta de sesión corta la pantalla; cualquier otra falla
                // deja la sección de invitaciones vacía.
                if ($exception instanceof HomesideException && $exception->requiresLogin()) {
                    throw $exception;
                }
            }

            $active = $households->active();

            if ($active === null) {
                // Sin hogar activo: la pantalla queda en estado vacío, no en error.
                return;
            }

            $this->householdId = (string) $active['id'];

            $this->applyHousehold($households->find($this->householdId));
            $this->applyDashboard($households->dashboard($this->householdId));
            $this->applyModules($households->moduleCatalog(), $this->enabledModules);
        } catch (HomesideException $exception) {
            $this->needsLogin = $exception->requiresLogin();
            $this->error = $exception->getMessage();
        } finally {
            $this->loading = false;
        }
    }

    /**
     * @param  array<string, mixed>  $household
     */
    private function applyHousehold(array $household): void
    {
        $this->householdName = (string) ($household['name'] ?? '');
        $this->householdInitial = mb_strtoupper(mb_substr($this->householdName, 0, 1));
        $this->householdDescription = is_string($household['description'] ?? null)
            ? $household['description']
            : null;
        $this->householdColor = is_string($household['color'] ?? null) ? $household['color'] : null;
        $this->membersCount = (int) ($household['members_count'] ?? 0);
        $this->since = $this->month($household['created_at'] ?? null);

        $members = is_array($household['members'] ?? null) ? $household['members'] : [];

        $this->members = array_values(array_map(function (array $member): array {
            $user = is_array($member['user'] ?? null) ? $member['user'] : [];
            $name = is_string($user['name'] ?? null) && $user['name'] !== ''
                ? $user['name']
                : __('app.house.unknown_member');

            $role = is_string($member['role'] ?? null) ? $member['role'] : 'member';

            return [
                'id' => (string) ($member['id'] ?? ''),
                'name' => $name,
                'initial' => mb_strtoupper(mb_substr($name, 0, 1)),
                'email' => is_string($user['email'] ?? null) ? $user['email'] : '',
                'role' => $role,
                'role_label' => (string) __('app.house.role_'.$role),
                'joined' => $this->month($member['joined_at'] ?? null),
            ];
        }, array_filter($members, 'is_array')));

        if ($this->membersCount === 0) {
            $this->membersCount = count($this->members);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $invitations
     */
    private function applyInvitations(array $invitations): void
    {
        $this->invitations = array_values(array_map(function (array $invitation): array {
            $household = is_array($invitation['household'] ?? null) ? $invitation['household'] : [];
            $inviter = is_array($invitation['inviter'] ?? null) ? $invitation['inviter'] : [];

            return [
                'id' => (string) ($invitation['id'] ?? ''),
                'household' => is_string($household['name'] ?? null) ? $household['name'] : '',
                'inviter' => is_string($inviter['name'] ?? null) ? $inviter['name'] : '',
                'expires' => $this->month($invitation['expires_at'] ?? null),
            ];
        }, array_filter($invitations, 'is_array')));

        $this->invitationCount = count($this->invitations);
    }

    /** Pilot glue: hs-field emits the new value. */
    public function onInviteEmailField(?string $value = null): void
    {
        $this->inviteEmail = (string) $value;
    }

    /** Pilot glue: hs-invitation-row emits (invitationId, action). */
    public function onInvitationAction(string $invitationId, string $action): void
    {
        if ($action === 'accept') {
            $this->acceptInvitation($invitationId);
        } elseif ($action === 'decline') {
            $this->declineInvitation($invitationId);
        }
    }

    public function acceptInvitation(string $invitationId): void
    {
        $this->respondToInvitation(fn (HouseholdsService $service) => $service->acceptInvitation($invitationId));
    }

    public function declineInvitation(string $invitationId): void
    {
        $this->respondToInvitation(fn (HouseholdsService $service) => $service->declineInvitation($invitationId));
    }

    /**
     * Aceptar o rechazar cambian las invitaciones y, al aceptar, el hogar: se
     * recarga la pantalla entera en vez de parchear el estado a mano.
     */
    private function respondToInvitation(callable $action): void
    {
        $this->error = null;

        try {
            $action(app(HouseholdsService::class));
        } catch (HomesideException $exception) {
            $this->needsLogin = $exception->requiresLogin();
            $this->error = $exception->getMessage();

            return;
        }

        $this->load();
    }

    /**
     * @param  array<string, mixed>  $dashboard
     */
    private function applyDashboard(array $dashboard): void
    {
        $this->pendingCount = (int) ($dashboard['pending_items_count'] ?? 0);
        $this->listsCount = (int) ($dashboard['active_lists_count'] ?? 0);
        $this->recipesCount = (int) ($dashboard['household_recipes_count'] ?? 0);

        $enabled = is_array($dashboard['enabled_modules'] ?? null) ? $dashboard['enabled_modules'] : [];

        $this->enabledModules = array_values(array_filter($enabled, 'is_string'));
    }

    /**
     * @param  array<int, array<string, mixed>>  $catalog
     * @param  list<string>  $enabled
     */
    private function applyModules(array $catalog, array $enabled): void
    {
        $this->modules = array_values(array_map(function (array $module) use ($enabled): array {
            $key = (string) ($module['key'] ?? '');

            return [
                'key' => $key,
                'label' => $this->moduleLabel($key, $module['label'] ?? null),
                'enabled' => in_array($key, $enabled, true),
            ];
        }, $catalog));
    }

    /**
     * El catálogo del servidor devuelve etiquetas ya traducidas… salvo cuando
     * `__()` no resuelve la clave y viaja cruda (`households.modules.recipes_label`).
     * Se usa la traducción de la app cuando la hay, y si no se humaniza la clave.
     */
    private function moduleLabel(string $key, mixed $fromServer): string
    {
        $translated = 'app.modules.'.$key;

        if ($key !== '' && trans()->has($translated)) {
            return (string) __($translated);
        }

        if (is_string($fromServer) && $fromServer !== '' && ! str_contains($fromServer, '.')) {
            return $fromServer;
        }

        return $key === '' ? '' : (string) str($key)->replace('_', ' ')->title();
    }

    private function month(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->translatedFormat('M Y');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Crear hogar vive en el selector, al que se llega por la acción de la barra.
     * Esa acción es un ⋮ en Android y no se descubre sola, así que Casa también
     * ofrece el camino: es la pantalla donde alguien busca "mi casa".
     */
    public function openHouseholds(): void
    {
        $this->navigate('/households');
    }

    public function createHousehold(): void
    {
        $this->navigate('/households/create');
    }

    public function openInvite(): void
    {
        $this->inviteOpen = true;
        $this->inviteEmail = '';
        $this->inviteError = null;
        $this->inviteNotice = null;
    }

    public function closeInvite(): void
    {
        $this->inviteOpen = false;
        $this->inviteEmail = '';
        $this->inviteError = null;
    }

    public function sendInvite(): void
    {
        $this->inviteError = null;
        $this->inviteNotice = null;

        $email = trim($this->inviteEmail);

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->inviteError = (string) __('app.house.invite_email_invalid');

            return;
        }

        if ($this->householdId === null) {
            return;
        }

        $this->inviting = true;

        try {
            app(HouseholdsService::class)->inviteByEmail($this->householdId, $email);
        } catch (HomesideException $exception) {
            $this->inviteError = $exception->getMessage();

            return;
        } finally {
            $this->inviting = false;
        }

        $this->inviteOpen = false;
        $this->inviteEmail = '';
        $this->inviteNotice = (string) __('app.house.invite_sent', ['email' => $email]);
    }

    /**
     * Crea un link de invitación y lo comparte con la hoja del sistema.
     *
     * `Share.Url` no viene en `nativephp/mobile` (4.7.0 no lo implementa en
     * ninguna plataforma: el bridge respondía `Function 'Share.Url' not found`);
     * lo aporta el plugin `nativephp/mobile-share`, que registra el handler en
     * Android e iOS.
     *
     * El link lo arma el servidor: la app no compone URLs de invitación.
     */
    public function shareInviteLink(): void
    {
        $this->inviteError = null;
        $this->inviteNotice = null;

        if ($this->householdId === null) {
            return;
        }

        $this->inviting = true;

        try {
            $link = app(HouseholdsService::class)->createInviteLink($this->householdId);
        } catch (HomesideException $exception) {
            $this->inviteError = $exception->getMessage();

            return;
        } finally {
            $this->inviting = false;
        }

        $url = $link['url'] ?? null;

        if (! is_string($url) || $url === '') {
            $this->inviteError = (string) __('app.house.invite_link_failed');

            return;
        }

        Share::url(
            (string) __('app.house.invite_share_title'),
            (string) __('app.house.invite_share_text', ['household' => $this->householdName]),
            $url,
        );

        $this->inviteNotice = (string) __('app.house.invite_link_shared');
    }

    public function goToLogin(): void
    {
        $this->navigate('/login');
    }

    public function navTitle(): string
    {
        return (string) __('app.house.title');
    }

    public function render(): View
    {
        if (\App\Support\UiPilot::enabled('house')) {
            return view('native.house-pilot');
        }

        return view('native.house');
    }
}
