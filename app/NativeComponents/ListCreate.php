<?php

namespace App\NativeComponents;

use App\Exceptions\HomesideException;
use App\Services\Homeside\HouseholdsService;
use App\Services\Homeside\ListsService;
use App\Services\Settings\LocaleService;
use App\Services\Offline\LocalStore;
use App\Support\ListPreferences;
use Illuminate\View\View;
use Native\Mobile\Attributes\On;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Events\Gallery\MediaSelected;

/**
 * Alta de lista: personal o del hogar activo.
 */
final class ListCreate extends NativeComponent
{
    public string $name = '';

    public string $scope = 'personal';

    public ?string $householdId = null;

    public ?string $householdName = null;

    public bool $busy = false;

    public ?string $error = null;

    public string $icon = 'shopping-basket';

    public string $cover = '';

    public function mount(): void
    {
        (new LocaleService)->apply();

        try {
            $households = app(HouseholdsService::class);

            $this->householdId = $households->activeId();
            $this->householdName = $households->name($this->householdId);

            $this->scope = $this->householdId !== null ? 'household' : 'personal';
        } catch (HomesideException) {
            $this->householdId = null;
            $this->scope = 'personal';
        }
    }

    public function navTitle(): string
    {
        return __('app.list_create.title');
    }

    public function chooseScope(string $scope): void
    {
        $this->scope = $scope;
        $this->error = null;
    }

    public function setScopeOption(?string $label = null): void
    {
        $householdLabel = $this->householdName !== null
            ? __('app.list_create.household_scope', ['name' => $this->householdName])
            : null;

        $this->chooseScope($label !== null && $label === $householdLabel ? 'household' : 'personal');
    }

    public function setNameField(?string $value = null): void
    {
        $this->name = (string) $value;
        $this->error = null;
    }

    public function cancel(): void
    {
        $this->back();
    }

    public function setIcon(string $icon): void
    {
        if (in_array($icon, ListPreferences::ICONS, true)) {
            $this->icon = $icon;
        }
    }

    public function pickCover(): void
    {
        $this->error = null;

        if (! ListPreferences::pickCover()) {
            $this->error = __('app.list_detail.photo_unavailable');
        }
    }

    public function removeCover(): void
    {
        $this->cover = '';
    }

    /** @param array<int, mixed> $files */
    #[On(MediaSelected::class)]
    public function onMediaSelected(bool $success = false, array $files = []): void
    {
        if (! $success || $files === []) {
            return;
        }

        $cover = ListPreferences::storeCover($files);

        if ($cover === null) {
            $this->error = __('app.list_detail.photo_failed');

            return;
        }

        $this->cover = $cover;
    }

    public function save(?string $submittedName = null): void
    {
        if ($this->busy) {
            return;
        }

        if (is_string($submittedName) && trim($submittedName) !== '') {
            $this->name = $submittedName;
        }

        $this->error = null;

        if (trim($this->name) === '') {
            $this->error = __('app.list_create.name_required');

            return;
        }

        $householdId = $this->scope === 'household' ? $this->householdId : null;

        $this->busy = true;

        $service = new ListsService;
        $name = trim($this->name);

        try {
            $created = $service->create($name, $householdId, ['icon' => $this->icon]);
        } catch (HomesideException $exception) {
            $this->error = $exception->getMessage();
            $this->busy = false;

            return;
        }

        $this->busy = false;

        if (is_array($created) && is_string($created['id'] ?? null) && $created['id'] !== '') {
            $coverFailed = false;

            if ($this->cover !== '') {
                $path = str_starts_with($this->cover, 'file://') ? substr($this->cover, 7) : $this->cover;

                if (is_file($path)) {
                    try {
                        $created = $service->uploadListCover(
                            $created['id'],
                            (string) file_get_contents($path),
                            'cover.'.(pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg'),
                            $name,
                            $householdId,
                        );
                    } catch (HomesideException) {
                        // La lista ya existe: si falla la portada, se conserva local
                        // para que el usuario no pierda la foto que eligió.
                        $coverFailed = true;
                    }
                }
            }

            $prefs = ['icon' => $this->icon];

            if ($coverFailed && $this->cover !== '') {
                $prefs['cover'] = $this->cover;
            }

            ListPreferences::put($created['id'], $prefs);

            $mirror = array_filter([
                'id' => $created['id'],
                'name' => $created['name'] ?? $name,
                'description' => $created['description'] ?? null,
                'icon' => $created['icon'] ?? $this->icon,
                'cover_image_url' => $created['cover_image_url'] ?? null,
                'household_id' => $created['household_id'] ?? $householdId,
                'updated_at' => $created['updated_at'] ?? now()->toIso8601String(),
            ], static fn ($value): bool => $value !== null);
            app(LocalStore::class)->put(LocalStore::LISTS, $mirror);
        }

        $this->name = '';
        $this->cover = '';

        $this->back();
    }

    public function render(): View
    {
        if (\App\Support\UiPilot::enabled('list_create')) {
            return view('native.list-create-pilot', [
                'iconOptions' => ListPreferences::ICONS,
                'scopeOptions' => array_values(array_filter([
                    __('app.list_create.personal'),
                    $this->householdName !== null
                        ? __('app.list_create.household_scope', ['name' => $this->householdName])
                        : null,
                ])),
                'scopeValue' => $this->scope === 'household' && $this->householdName !== null
                    ? __('app.list_create.household_scope', ['name' => $this->householdName])
                    : __('app.list_create.personal'),
            ]);
        }

        return view('native.list-create');
    }
}
