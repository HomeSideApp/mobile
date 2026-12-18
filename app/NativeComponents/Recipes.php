<?php

namespace App\NativeComponents;

use App\Exceptions\HomesideException;
use App\Services\Homeside\HouseholdsService;
use App\Services\Homeside\RecipesService;
use App\Services\Media\RecipeImageCache;
use App\Services\Offline\RecipeUploader;
use App\Services\Settings\LocaleService;
use App\Support\Concerns\HasHouseholdSwitcher;
use HomeSide\Outbox\OutboxEntry;
use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;

/**
 * Recetario personal y compartido.
 *
 * Lista lo propio y lo del hogar activo, y es la puerta a crear, importar,
 * generar con IA y cocinar.
 */
final class Recipes extends NativeComponent
{
    use HasHouseholdSwitcher;

    /** @var array<int, array<string, mixed>> */
    public array $personal = [];

    /** @var array<int, array<string, mixed>> */
    public array $household = [];

    public bool $loading = true;

    public bool $needsLogin = false;

    public ?string $error = null;

    public ?string $activeHouseholdId = null;

    public ?string $activeHouseholdName = null;

    public function mount(): void
    {
        (new LocaleService)->apply();

        $this->load();
    }

    public function onResume(): void
    {
        $this->load();
    }

    public function navTitle(): string
    {
        return __('app.recipes.title');
    }

    /** Handler de una fila que todavía no se puede abrir (receta en la cola). */
    public function nothing(): void {}

    public function load(): void
    {
        $this->loading = true;
        $this->error = null;

        // Las pendientes se leen antes de tocar la red: si la lista falla por
        // falta de conexión, es justo cuando el usuario necesita ver la receta
        // que dejó guardada. Dentro del try, la excepción se llevaba la lista.
        // Antes de leer, intentar subir lo que quedó esperando: si hay red, la
        // receta aparece ya creada en vez de como pendiente.
        try {
            (new RecipeUploader(new RecipesService))->run();
        } catch (\Throwable) {
            // El listado no puede romperse por el reintento.
        }

        $queued = $this->queuedRecipes();

        // Las que esperan subir se pintan ya, sin red: son lo único que la
        // pantalla puede saber antes de preguntarle al servidor.
        $this->personal = $queued;

        try {
            $households = app(HouseholdsService::class);
            $this->activeHouseholdId = $households->activeId();
            $this->activeHouseholdName = $households->name($this->activeHouseholdId);

            $service = new RecipesService;
            $images = new RecipeImageCache;

            // Las recetas que esperan en la cola no están en el servidor todavía,
            // y no verlas acá es lo que hace dudar de si se guardaron. Se muestran
            // primero, sin id: no se abren hasta que el push las cree.
            $this->personal = array_merge(
                $queued,
                array_map(
                    fn (array $recipe): array => $this->normalize($recipe, $images),
                    $service->personal(),
                ),
            );

            // El alta de las pendientes se intenta DESPUÉS de pintar: si hay
            // recetas en la cola, cada una es una llamada más y no puede estar
            // en el camino de la primera pintura.
            try {
                (new RecipeUploader(new RecipesService))->run();
            } catch (\Throwable) {
                // El listado no puede romperse por el reintento.
            }

            $this->household = $this->activeHouseholdId !== null
                ? array_map(
                    fn (array $recipe): array => $this->normalize($recipe, $images),
                    $service->household($this->activeHouseholdId),
                )
                : [];
        } catch (HomesideException $exception) {
            $this->needsLogin = $exception->requiresLogin();
            $this->error = $exception->getMessage();
            $this->personal = $queued;
        } finally {
            $this->loading = false;
        }
    }

    /**
     * Recetas escritas sin conexión que todavía no subieron.
     *
     * @return list<array<string, mixed>>
     */
    private function queuedRecipes(): array
    {
        $queued = [];

        $entries = OutboxEntry::query()
            ->where('entity', 'recipe')
            // También las fallidas: una receta que no pudo subir no puede
            // desaparecer del listado. El usuario la escribió y tiene que verla.
            ->whereIn('state', ['pending', 'failed'])
            ->orderByDesc('id')
            ->get();

        foreach ($entries as $entry) {
            $body = $entry->body();
            $name = trim((string) ($body['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            // Misma forma que normalize(): la fila se pinta con el mismo
            // componente, así que no puede tener menos claves.
            $queued[] = [
                'id' => null,
                'name' => $name,
                'description' => null,
                'image_url' => null,
                // La fila pinta `time` como la línea de meta: ahí se dice que
                // está esperando, que es lo único relevante de una receta que
                // todavía no existe en el servidor.
                'time' => $entry->state === 'failed'
                    ? __('app.recipes.upload_failed')
                    : __('app.recipes.queued'),
                'servings' => is_numeric($body['servings'] ?? null) ? (int) $body['servings'] : null,
                'difficulty' => is_string($body['difficulty'] ?? null) ? $body['difficulty'] : null,
            ];
        }

        return $queued;
    }

    /**
     * @param  array<string, mixed>  $recipe
     * @return array<string, mixed>
     */
    private function normalize(array $recipe, RecipeImageCache $images): array
    {
        $id = (string) ($recipe['id'] ?? '');
        $total = is_numeric($recipe['total_time_seconds'] ?? null) ? (int) $recipe['total_time_seconds'] : 0;
        $servings = is_numeric($recipe['servings'] ?? null) ? (int) $recipe['servings'] : 0;

        return [
            'id' => $id,
            'name' => is_string($recipe['name'] ?? null) ? $recipe['name'] : '—',
            'description' => is_string($recipe['description'] ?? null) ? $recipe['description'] : null,
            'image_url' => $images->cover($id, is_string($recipe['updated_at'] ?? null) ? $recipe['updated_at'] : null),
            'time' => $total > 0 ? $this->duration($total) : null,
            'servings' => $servings > 0 ? $servings : null,
            'difficulty' => is_string($recipe['difficulty'] ?? null) ? $recipe['difficulty'] : null,
        ];
    }

    private function duration(int $seconds): string
    {
        $minutes = (int) round($seconds / 60);

        if ($minutes < 60) {
            return $minutes.'′';
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest === 0 ? $hours.' h' : $hours.' h '.$rest.'′';
    }

    public function open(string $recipeId): void
    {
        $this->navigate('/recipes/'.$recipeId);
    }

    public function create(): void
    {
        $this->navigate('/recipes/create');
    }

    /**
     * La generación abre su propia pantalla: el alta manual no menciona la IA
     * y un fallo no deja al usuario mirando un formulario vacío.
     */
    public function generateWithAi(): void
    {
        $this->navigate('/recipes/generate');
    }

    public function import(): void
    {
        $this->navigate('/recipes/import');
    }

    public function goToLogin(): void
    {
        $this->navigate('/login');
    }

    public function render(): View
    {
        if (\App\Support\UiPilot::enabled('recipes')) {
            return view('native.recipes-pilot');
        }

        return view('native.recipes');
    }
}
