<?php

namespace App\NativeComponents;

use App\Exceptions\HomesideException;
use App\Services\Homeside\RecipesService;
use App\Services\Media\GalleryPicker;
use App\Services\Media\RecipeImageCache;
use App\Services\Offline\ApiPath;
use App\Services\Offline\PhotoStore;
use App\Services\Recipes\CooklangRuns;
use App\Services\Settings\LocaleService;
use HomeSide\Outbox\Outbox;
use HomeSide\RecipeFormats\Cooklang\Parser;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Native\Mobile\Attributes\On;
use Native\Mobile\Edge\NativeComponent;
use Native\Mobile\Events\Gallery\MediaSelected;

/**
 * Alta y edición de una receta a mano, con IA o desde una importación.
 *
 * La IA y el importador sólo **rellenan** el formulario: guardar es siempre una
 * decisión de la persona que tiene la pantalla delante.
 */
final class RecipeForm extends NativeComponent
{
    public ?string $recipeId = null;

    public string $name = '';

    public string $description = '';

    public string $servings = '';

    public string $prepMinutes = '';

    public string $cookMinutes = '';

    public string $difficulty = 'easy';

    /** @var array<int, array{name: string, quantity: string, unit: string}> */
    public array $ingredients = [];

    /** @var array<int, array{description: string, section: string}> */
    public array $steps = [];

    /** @var array<int, array{client_id: string, name: string, quantity: string, unit: string}> */
    public array $cookware = [];

    /**
     * Secciones de la receta, en orden. Un paso puede pertenecer a una; sin
     * sección es el caso normal de una receta de una sola tanda.
     *
     * @var array<int, array{client_id: string, name: string}>
     */
    public array $sections = [];

    /**
     * Paso que se está mirando en modo lectura, y posición del cursor dentro de
     * él. La barra de inserción escribe donde está el cursor, igual que la web:
     * sin la posición, lo único honesto sería agregar al final.
     */
    /** @var array<int, bool> */
    public array $previewSteps = [];

    public ?int $caretStep = null;

    public int $caretStart = 0;

    public int $caretEnd = 0;

    /** Vacío, `ingredient`, `cookware` o `timer`: qué está eligiendo la barra. */
    public string $insertKind = '';

    public string $insertSearch = '';

    /** @var list<array{label: string, argument: string}> */
    public array $insertOptionList = [];

    public bool $saving = false;

    public ?string $error = null;

    public ?string $notice = null;

    /**
     * Copia local de la portada elegida antes de que la receta exista.
     *
     * @var array{id: string, path: string, mime: string, bytes: int}|null
     */
    public ?array $pendingCover = null;

    /**
     * Fotos elegidas para pasos que todavía no tienen id: índice del paso →
     * copia local. Se suben después del alta, como la portada.
     *
     * @var array<int, array{id: string, path: string, mime: string, bytes: int}>
     */
    public array $pendingStepPhotos = [];

    /** Paso cuyo picker está abierto, o null si se está eligiendo la portada. */
    public ?int $pickingStepPhoto = null;

    public ?string $imageUrl = null;

    public bool $uploading = false;

    public function mount(): void
    {
        (new LocaleService)->apply();

        $this->recipeId = $this->param('recipe');

        if ($this->recipeId !== null && $this->recipeId !== '') {
            $this->loadRecipe();

            return;
        }

        $this->ingredients = [['name' => '', 'quantity' => '', 'unit' => '']];
        $this->steps = [['description' => '', 'section' => '']];

        // Desde el importador o el generador llega un borrador ya normalizado,
        // pasado por `navigate()`: eso es navigation data, no un parámetro de
        // ruta (`param()`). Leerlo con `param()` deja el formulario vacío en el
        // dispositivo aunque el test lo vea lleno.
        $draft = $this->data('draft');

        if (is_string($draft) && $draft !== '') {
            $decoded = json_decode(base64_decode($draft), true);
            $this->applyDraft(is_array($decoded) ? $decoded : []);

            $this->notice = $this->data('source') === 'ai'
                ? __('app.recipes.ai_filled')
                : __('app.recipes.from_import');

            return;
        }
    }

    /**
     * Línea de resumen de la vista previa: lo que se lee debajo del nombre.
     */
    public function previewMeta(): string
    {
        $parts = [];

        $servings = trim($this->servings);
        if ($servings !== '') {
            $parts[] = __('app.recipes.servings_value', ['count' => $servings]);
        }

        $total = (int) trim($this->prepMinutes) + (int) trim($this->cookMinutes);
        if ($total > 0) {
            $parts[] = __('app.recipes.minutes_value', ['count' => $total]);
        }

        if ($this->difficulty !== '') {
            $parts[] = $this->difficulty;
        }

        return implode(' · ', $parts);
    }

    public function navTitle(): string
    {
        if ($this->recipeId !== null && $this->recipeId !== '') {
            return __('app.recipes.edit');
        }

        return __('app.recipes.new');
    }

    private function loadRecipe(): void
    {
        try {
            $recipe = (new RecipesService)->show((string) $this->recipeId);
        } catch (HomesideException $exception) {
            $this->error = $exception->getMessage();

            return;
        }

        $this->applyDraft($recipe);

        $this->imageUrl = (new RecipeImageCache)->cover(
            (string) $this->recipeId,
            is_string($recipe['updated_at'] ?? null) ? $recipe['updated_at'] : null,
        );
    }

    /**
     * Rellena el formulario con una receta del servidor, de la IA o del importador.
     *
     * @param  array<string, mixed>  $recipe
     */
    private function applyDraft(array $recipe): void
    {
        $this->name = is_string($recipe['name'] ?? null) ? $recipe['name'] : '';
        $this->description = is_string($recipe['description'] ?? null) ? $recipe['description'] : '';
        $this->servings = is_numeric($recipe['servings'] ?? null) ? (string) (int) $recipe['servings'] : '';

        $prep = is_numeric($recipe['prep_time_seconds'] ?? null) ? (int) $recipe['prep_time_seconds'] : 0;
        $cook = is_numeric($recipe['cook_time_seconds'] ?? null) ? (int) $recipe['cook_time_seconds'] : 0;

        $this->prepMinutes = $prep > 0 ? (string) intdiv($prep, 60) : '';
        $this->cookMinutes = $cook > 0 ? (string) intdiv($cook, 60) : '';
        $this->difficulty = is_string($recipe['difficulty'] ?? null) && $recipe['difficulty'] !== ''
            ? strtolower($recipe['difficulty'])
            : 'easy';

        $ingredients = is_array($recipe['ingredients'] ?? null) ? $recipe['ingredients'] : [];
        $this->ingredients = [];

        foreach ($ingredients as $ingredient) {
            if (! is_array($ingredient)) {
                continue;
            }

            $this->ingredients[] = [
                'name' => is_string($ingredient['name'] ?? null) ? $ingredient['name'] : '',
                'quantity' => is_numeric($ingredient['quantity'] ?? null) ? (string) $ingredient['quantity'] : '',
                'unit' => is_string($ingredient['unit'] ?? null) ? $ingredient['unit'] : '',
            ];
        }

        if ($this->ingredients === []) {
            $this->ingredients = [['name' => '', 'quantity' => '', 'unit' => '']];
        }

        $cookware = is_array($recipe['cookware'] ?? null) ? $recipe['cookware'] : [];
        $this->cookware = [];

        foreach ($cookware as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';

            if ($name === '') {
                continue;
            }

            $this->cookware[] = [
                'client_id' => is_string($item['client_id'] ?? null) && $item['client_id'] !== ''
                    ? $item['client_id']
                    : 'tool-'.($index + 1),
                'name' => $name,
                'quantity' => is_numeric($item['quantity'] ?? null) ? (string) $item['quantity'] : '',
                'unit' => is_string($item['unit'] ?? null) ? $item['unit'] : '',
            ];
        }

        $sections = is_array($recipe['sections'] ?? null) ? $recipe['sections'] : [];
        $this->sections = [];

        foreach ($sections as $index => $section) {
            if (! is_array($section)) {
                continue;
            }

            $name = is_string($section['name'] ?? null) ? trim($section['name']) : '';

            if ($name === '') {
                continue;
            }

            $this->sections[] = [
                'client_id' => is_string($section['client_id'] ?? null) && $section['client_id'] !== ''
                    ? $section['client_id']
                    : 'section-'.($index + 1),
                'name' => $name,
            ];
        }

        $steps = is_array($recipe['steps'] ?? null) ? $recipe['steps'] : [];
        $this->steps = [];

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }

            $this->steps[] = [
                'description' => is_string($step['description'] ?? null) ? $step['description'] : '',
                'section' => is_string($step['section_id'] ?? null) ? $step['section_id'] : '',
            ];
        }

        if ($this->steps === []) {
            $this->steps = [['description' => '', 'section' => '']];
        }
    }

    /**
     * El alta manual avanza por cuatro pasos: básicos, ingredientes, pasos y
     * foto. Editando, el guardado está disponible en todos los pasos, porque
     * recorrer el asistente para cambiar un número no tiene sentido.
     */
    public const TOTAL_STEPS = 4;

    public int $step = 1;

    public function totalSteps(): int
    {
        return self::TOTAL_STEPS;
    }

    public function isFirstStep(): bool
    {
        return $this->step <= 1;
    }

    public function isLastStep(): bool
    {
        return $this->step >= self::TOTAL_STEPS;
    }

    public function isEditing(): bool
    {
        return $this->recipeId !== null && $this->recipeId !== '';
    }

    public function stepTitle(): string
    {
        return match ($this->step) {
            1 => __('app.recipes.basics'),
            2 => __('app.recipes.ingredients'),
            3 => __('app.recipes.steps'),
            default => __('app.recipes.review'),
        };
    }

    public function next(): void
    {
        if ($this->isLastStep()) {
            return;
        }

        // Sin nombre no hay receta: se corta acá y no al final del asistente.
        if ($this->step === 1 && trim($this->name) === '') {
            $this->error = __('app.recipes.name_required');

            return;
        }

        $this->error = '';
        $this->step = min(self::TOTAL_STEPS, $this->step + 1);
    }

    /**
     * Se llama `previous` y no `back`: `back()` es del framework (navegación) y
     * sobrescribirlo da un fatal por incompatibilidad de firma.
     */
    public function previous(): void
    {
        $this->error = '';
        $this->step = max(1, $this->step - 1);
    }

    public function addIngredient(): void
    {
        $this->ingredients[] = ['name' => '', 'quantity' => '', 'unit' => ''];
    }

    /**
     * Los handlers de vista sólo admiten método, `$prop = <literal>` o
     * `$prop = !$prop`: no existe `$prop = $event`, y el camino anidado
     * (`ingredients.0.name = $event`) revienta en el dispositivo. Por eso cada
     * campo tiene su método y el valor llega como último argumento del evento.
     */
    public function setDifficulty(?string $value = null): void
    {
        $this->difficulty = (string) $value;
    }

    public function setIngredientName(int $index, ?string $value = null): void
    {
        $this->setIngredientField($index, 'name', $value);
    }

    public function setIngredientQuantity(int $index, ?string $value = null): void
    {
        $this->setIngredientField($index, 'quantity', $value);
    }

    public function setIngredientUnit(int $index, ?string $value = null): void
    {
        $this->setIngredientField($index, 'unit', $value);
    }

    public function addCookware(): void
    {
        $this->cookware[] = ['client_id' => 'tool-'.count($this->cookware), 'name' => '', 'quantity' => '', 'unit' => ''];
    }

    public function removeCookware(int $index): void
    {
        if (! array_key_exists($index, $this->cookware)) {
            return;
        }

        unset($this->cookware[$index]);
        $this->cookware = array_values($this->cookware);
    }

    public function setCookwareName(int $index, ?string $value = null): void
    {
        $this->setCookwareField($index, 'name', $value);
    }

    public function setCookwareQuantity(int $index, ?string $value = null): void
    {
        $this->setCookwareField($index, 'quantity', $value);
    }

    public function setCookwareUnit(int $index, ?string $value = null): void
    {
        $this->setCookwareField($index, 'unit', $value);
    }

    private function setCookwareField(int $index, string $field, ?string $value): void
    {
        if (! array_key_exists($index, $this->cookware)) {
            return;
        }

        $this->cookware[$index][$field] = (string) $value;
    }

    /** @return array<int, array<string, mixed>> */
    private function cookwarePayload(): array
    {
        $payload = [];

        foreach ($this->cookware as $item) {
            $name = trim($item['name']);

            if ($name === '') {
                continue;
            }

            $quantity = trim($item['quantity']);

            $payload[] = [
                'client_id' => $item['client_id'],
                'name' => $name,
                'type' => 'tool',
                'quantity' => $quantity === '' ? null : (float) $quantity,
                'unit' => trim($item['unit']) === '' ? null : trim($item['unit']),
                'order' => count($payload) + 1,
            ];
        }

        return $payload;
    }

    public function addSection(): void
    {
        $this->sections[] = [
            'client_id' => 'section-'.count($this->sections).'-'.substr((string) Str::uuid(), 0, 8),
            'name' => '',
        ];
    }

    public function removeSection(int $index): void
    {
        if (! array_key_exists($index, $this->sections)) {
            return;
        }

        $removed = $this->sections[$index]['client_id'];
        unset($this->sections[$index]);
        $this->sections = array_values($this->sections);

        // Un paso no puede quedar apuntando a una sección que ya no existe.
        foreach ($this->steps as $stepIndex => $step) {
            if (($step['section'] ?? '') === $removed) {
                $this->steps[$stepIndex]['section'] = '';
            }
        }
    }

    public function setSectionName(int $index, ?string $value = null): void
    {
        if (! array_key_exists($index, $this->sections)) {
            return;
        }

        $this->sections[$index]['name'] = (string) $value;
    }

    /**
     * El select devuelve la etiqueta elegida; acá se vuelve al id de la sección.
     * Con nombres repetidos gana la primera, que es lo mismo que ve el usuario.
     */
    public function setStepSection(int $index, ?string $value = null): void
    {
        if (! array_key_exists($index, $this->steps)) {
            return;
        }

        $label = trim((string) $value);

        $this->steps[$index]['section'] = '';

        foreach ($this->sections as $section) {
            if (trim($section['name']) !== '' && trim($section['name']) === $label) {
                $this->steps[$index]['section'] = $section['client_id'];

                return;
            }
        }
    }

    /** @return list<string> Etiquetas para el select de sección de un paso. */
    public function sectionOptions(): array
    {
        $options = [__('app.recipes.no_section')];

        foreach ($this->sections as $section) {
            $name = trim($section['name']);

            if ($name !== '') {
                $options[] = $name;
            }
        }

        return $options;
    }

    public function sectionLabel(string $clientId): string
    {
        foreach ($this->sections as $section) {
            if ($section['client_id'] === $clientId) {
                return trim($section['name']) !== '' ? trim($section['name']) : __('app.recipes.no_section');
            }
        }

        return __('app.recipes.no_section');
    }

    /** @return array<int, array{client_id: string, name: string, order: int}> */
    public function sectionsPayload(): array
    {
        $payload = [];

        foreach ($this->sections as $section) {
            $name = trim($section['name']);

            if ($name === '') {
                continue;
            }

            $payload[] = [
                'client_id' => $section['client_id'],
                'name' => $name,
                'order' => count($payload) + 1,
            ];
        }

        return $payload;
    }

    public function setStepDescription(int $index, ?string $value = null): void
    {
        if (! array_key_exists($index, $this->steps)) {
            return;
        }

        $this->steps[$index]['description'] = (string) $value;
    }

    /**
     * Tramos del paso para la vista previa: el mismo parser que usan el
     * detalle y el modo cocina, así lo que se revisa acá es lo que se va a leer.
     *
     * @return list<array{kind: string, text: string, class: string}>
     */
    public function stepRuns(int $index): array
    {
        return (new CooklangRuns)->forStep((string) ($this->steps[$index]['description'] ?? ''));
    }

    public function toggleStepPreview(int $index): void
    {
        $this->previewSteps[$index] = ! ($this->previewSteps[$index] ?? false);
    }

    /**
     * El evento de selección llega como (texto, inicio, fin), en puntos de
     * código sobre el texto del campo.
     */
    public function trackSelection(int $index, ?string $text = null, ?int $start = null, ?int $end = null): void
    {
        if (! array_key_exists($index, $this->steps)) {
            return;
        }

        $this->caretStep = $index;
        $this->caretStart = $start ?? 0;
        $this->caretEnd = $end ?? $this->caretStart;
    }

    public function openInsert(string $kind): void
    {
        if (! in_array($kind, ['ingredient', 'cookware', 'timer'], true)) {
            return;
        }

        $this->insertKind = $this->insertKind === $kind ? '' : $kind;
        $this->insertSearch = '';
        $this->refreshInsertOptions();
    }

    public function closeInsert(): void
    {
        $this->insertKind = '';
        $this->insertSearch = '';
        $this->insertOptionList = [];
    }

    public function setInsertSearch(?string $value = null): void
    {
        $this->insertSearch = (string) $value;
        $this->refreshInsertOptions();
    }

    /**
     * Opciones de la barra para el tipo abierto: los ingredientes de la receta
     * y los utensilios que ya aparecen en los pasos. Un utensilio que el usuario
     * todavía no nombró no se puede ofrecer, pero se escribe a mano.
     *
     * El `argument` viaja ya resuelto porque el filtrado por búsqueda reindexa la
     * lista: usar la posición de la lista visible insertaría el ingrediente
     * equivocado.
     *
     * @return list<array{label: string, argument: string}>
     */
    private function refreshInsertOptions(): void
    {
        $options = [];

        foreach ($this->ingredients as $index => $ingredient) {
            $name = trim((string) ($ingredient['name'] ?? ''));

            if ($name !== '' && $this->insertKind === 'ingredient') {
                $options[] = ['label' => $name, 'argument' => (string) $index];
            }
        }

        if ($this->insertKind === 'cookware') {
            // Los declarados en la receta (F3) y los que ya aparecen escritos en
            // algún paso: el usuario no debería repetir el nombre para usarlo.
            $names = [];

            foreach ($this->cookware as $item) {
                $name = trim((string) ($item['name'] ?? ''));

                if ($name !== '') {
                    $names[$name] = true;
                }
            }

            foreach ($this->usedCookware() as $name) {
                $names[$name] = true;
            }

            foreach (array_keys($names) as $name) {
                $options[] = ['label' => $name, 'argument' => $name];
            }
        }

        $needle = mb_strtolower(trim($this->insertSearch));

        if ($needle !== '') {
            $options = array_values(array_filter(
                $options,
                static fn (array $option): bool => str_contains(mb_strtolower($option['label']), $needle),
            ));
        }

        $this->insertOptionList = $options;
    }

    /**
     * Alta en el momento: lo que el usuario escribió en el buscador no existe en
     * la receta, así que se crea y se inserta de una. Antes la barra sólo ofrecía
     * lo ya declarado, y desde el paso 3 no había forma de agregar el utensilio
     * que el paso recién menciona.
     */
    public function createFromSearch(): void
    {
        $name = $this->sanitize($this->insertSearch);

        if ($name === '') {
            return;
        }

        if ($this->insertKind === 'ingredient') {
            $this->ingredients[] = ['name' => $name, 'quantity' => '', 'unit' => ''];
            $this->insertIngredient(count($this->ingredients) - 1);

            return;
        }

        if ($this->insertKind === 'cookware') {
            $this->cookware[] = [
                'client_id' => 'tool-'.count($this->cookware),
                'name' => $name,
                'quantity' => '',
                'unit' => '',
            ];
            $this->insertCookware($name);
        }
    }

    public function insertOption(string $kind, string $argument): void
    {
        if ($kind === 'ingredient') {
            $this->insertIngredient((int) $argument);

            return;
        }

        if ($kind === 'cookware') {
            $this->insertCookware($argument);
        }
    }

    public function insertIngredient(int $index): void
    {
        $ingredient = $this->ingredients[$index] ?? null;

        if (! is_array($ingredient)) {
            return;
        }

        $name = $this->sanitize((string) ($ingredient['name'] ?? ''));

        if ($name === '') {
            return;
        }

        $quantity = trim((string) ($ingredient['quantity'] ?? ''));
        $unit = $this->sanitize((string) ($ingredient['unit'] ?? ''));
        $amount = $quantity === '' ? '' : $quantity.($unit !== '' ? '%'.$unit : '');

        $this->insertMarkup('@'.$name.'{'.$amount.'}');
    }

    public function insertCookware(string $name): void
    {
        $clean = $this->sanitize($name);

        if ($clean === '') {
            return;
        }

        $this->insertMarkup('#'.$clean.'{}');
    }

    public function insertTimer(): void
    {
        $this->insertMarkup('~{5%minutos}');
    }

    /**
     * Escribe en la posición del cursor y deja el cursor después de lo escrito.
     * Sin paso enfocado se agrega al final del primero: es el único lugar que no
     * inventa una posición.
     */
    private function insertMarkup(string $markup): void
    {
        $index = $this->caretStep ?? 0;

        if (! array_key_exists($index, $this->steps)) {
            return;
        }

        $description = (string) ($this->steps[$index]['description'] ?? '');
        $start = $this->caretStep === null ? mb_strlen($description) : min($this->caretStart, mb_strlen($description));
        $insert = $start > 0 && ! str_ends_with(mb_substr($description, 0, $start), ' ') ? ' '.$markup : $markup;

        $this->steps[$index]['description'] = mb_substr($description, 0, $start)
            .$insert
            .mb_substr($description, $start);

        $this->caretStep = $index;
        $this->caretStart = $this->caretEnd = $start + mb_strlen($insert);
        $this->insertKind = '';
        $this->insertSearch = '';
        $this->insertOptionList = [];
    }

    /**
     * Un nombre con `@`, `#`, `~`, `{` o `}` rompe el marcado que estamos
     * escribiendo: se limpian en vez de producir un paso ilegible.
     */
    private function sanitize(string $name): string
    {
        return trim(str_replace(['@', '#', '~', '{', '}'], '', $name));
    }

    /** @return list<string> */
    private function usedCookware(): array
    {
        $names = [];
        $parser = new Parser;

        foreach ($this->steps as $step) {
            foreach ($parser->parseCookware((string) ($step['description'] ?? '')) as $cookware) {
                $names[$cookware['name']] = true;
            }
        }

        return array_keys($names);
    }

    private function setIngredientField(int $index, string $field, ?string $value): void
    {
        if (! array_key_exists($index, $this->ingredients)) {
            return;
        }

        $this->ingredients[$index][$field] = (string) $value;
    }

    public function removeIngredient(int $index): void
    {
        unset($this->ingredients[$index]);
        $this->ingredients = array_values($this->ingredients);

        if ($this->ingredients === []) {
            $this->ingredients = [['name' => '', 'quantity' => '', 'unit' => '']];
        }
    }

    public function addStep(): void
    {
        $this->steps[] = ['description' => '', 'section' => ''];
    }

    public function removeStep(int $index): void
    {
        unset($this->steps[$index]);
        $this->steps = array_values($this->steps);

        if ($this->steps === []) {
            $this->steps = [['description' => '', 'section' => '']];
        }
    }

    /**
     * Crea la receta o guarda los cambios y abre la receta resultante.
     *
     * Sin id devuelto no hay pantalla a la que ir, así que se vuelve atrás.
     */
    public function save(): void
    {
        if ($this->saving) {
            return;
        }

        if (trim($this->name) === '') {
            $this->error = __('app.recipes.name_required');

            return;
        }

        $this->saving = true;
        $this->error = null;

        $prep = is_numeric($this->prepMinutes) ? (int) $this->prepMinutes * 60 : 0;
        $cook = is_numeric($this->cookMinutes) ? (int) $this->cookMinutes * 60 : 0;

        $payload = [
            'name' => trim($this->name),
            'description' => trim($this->description) !== '' ? trim($this->description) : null,
            'servings' => is_numeric($this->servings) ? (int) $this->servings : null,
            'prep_time_seconds' => $prep,
            'cook_time_seconds' => $cook,
            'total_time_seconds' => $prep + $cook,
            'difficulty' => $this->difficulty,
            'ingredients' => $this->ingredientsPayload(),
            'sections' => $this->sectionsPayload(),
            'cookware' => $this->cookwarePayload(),
            'steps' => $this->stepsPayload(),
        ];

        $service = new RecipesService;

        try {
            $saved = ($this->recipeId !== null && $this->recipeId !== '')
                ? $service->update((string) $this->recipeId, $payload)
                : $service->create($payload, (string) Str::uuid());
        } catch (HomesideException $exception) {
            $this->saving = false;

            // Crear una receta que el usuario acaba de escribir no puede
            // depender de tener red: si el fallo es de los que se arreglan
            // reintentando, la receta queda encolada con su payload completo y
            // el push la sube sola, con clave de idempotencia para no duplicar.
            if ($this->recipeId === null || $this->recipeId === '') {
                if ($exception->isRetryable()) {
                    $this->queueForLater($payload);
                    $this->notice = __('app.recipes.saved_offline');
                    $this->navigate('/recipes');

                    return;
                }
            }

            $this->error = $exception->getMessage();

            return;
        }

        $this->saving = false;

        $savedId = is_string($saved['id'] ?? null) ? $saved['id'] : $this->recipeId;

        // Con la receta creada recién ahora hay id: la portada sale de la copia
        // local y se encola, para que el reintento funcione igual que las demás
        // fotos y no perderla si el servidor no la acepta en este momento.
        if ($this->pendingCover !== null && $savedId !== null && $savedId !== '') {
            $this->queueCover((string) $savedId, $this->pendingCover);
            $this->pendingCover = null;
        }

        if ($this->pendingStepPhotos !== [] && $savedId !== null && $savedId !== '') {
            $this->queueStepPhotos((string) $savedId, is_array($saved['steps'] ?? null) ? $saved['steps'] : []);
            $this->pendingStepPhotos = [];
        }

        if ($savedId !== null && $savedId !== '') {
            $this->replace('/recipes/'.$savedId);
        } else {
            $this->back();
        }
    }

    /**
     * @param  array{id: string, path: string, mime: string, bytes: int}  $cover
     */
    /**
     * Las fotos de paso se guardan por índice de paso, pero el alta descarta los
     * pasos vacíos, así que el orden del payload no es el índice del formulario:
     * se mapea contra los pasos realmente guardados.
     *
     * @param  array<int, mixed>  $savedSteps
     */
    private function queueStepPhotos(string $recipeId, array $savedSteps): void
    {
        $order = 0;
        $outbox = new Outbox;

        foreach ($this->stepsPayload() as $payloadStep) {
            $formIndex = null;

            foreach (array_values($this->steps) as $index => $step) {
                if (trim((string) ($step['description'] ?? '')) === $payloadStep['description']) {
                    $formIndex = $index;
                    break;
                }
            }

            if ($formIndex !== null && isset($this->pendingStepPhotos[$formIndex])) {
                $photo = $this->pendingStepPhotos[$formIndex];
                $stepId = $savedSteps[$order]['id'] ?? null;

                if (is_string($stepId) && $stepId !== '') {
                    $outbox->enqueue(
                        'post',
                        ApiPath::forPush('/recipes/'.$recipeId.'/steps/'.$stepId.'/image'),
                        ['photo_id' => $photo['id'], 'target' => 'step'],
                        sender: 'photo',
                        entity: 'recipe_photo',
                        entityId: $photo['id'],
                    );
                }
            }

            $order++;
        }
    }

    private function queueCover(string $recipeId, array $cover): void
    {
        (new Outbox)->enqueue(
            'post',
            ApiPath::forPush('/recipes/'.$recipeId.'/image'),
            ['photo_id' => $cover['id'], 'target' => 'cover'],
            sender: 'photo',
            entity: 'recipe_photo',
            entityId: $cover['id'],
        );
    }

    /**
     * Deja la receta en la cola de escrituras pendientes. El payload entero vive
     * ahí, así que cerrar la app o perder la conexión no la borra; el push la
     * replaya con la misma clave de idempotencia si el servidor ya la había
     * creado antes del corte.
     *
     * @param  array<string, mixed>  $payload
     */
    private function queueForLater(array $payload): void
    {
        (new Outbox)->enqueue(
            'post',
            ApiPath::forPush('/recipes'),
            $payload,
            // Canal propio: las recetas las sube `RecipeUploader`, no el lote de
            // `/sync/push`. Si compartieran `sync`, un puñado de recetas
            // pendientes llenaría el corte del lote y taparía los ítems detrás.
            sender: 'recipe',
            entity: 'recipe',
            entityId: (string) Str::uuid(),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function ingredientsPayload(): array
    {
        $payload = [];

        foreach (array_values($this->ingredients) as $order => $ingredient) {
            $name = trim((string) ($ingredient['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $payload[] = [
                'client_id' => 'ing-'.($order + 1),
                'name' => $name,
                'quantity' => is_numeric($ingredient['quantity'] ?? null) && (float) $ingredient['quantity'] > 0
                    ? (float) $ingredient['quantity']
                    : null,
                'unit' => trim((string) ($ingredient['unit'] ?? '')) !== '' ? trim((string) $ingredient['unit']) : null,
                'order' => $order + 1,
            ];
        }

        return $payload;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stepsPayload(): array
    {
        $payload = [];

        foreach (array_values($this->steps) as $order => $step) {
            $description = trim((string) ($step['description'] ?? ''));

            if ($description === '') {
                continue;
            }

            $section = (string) ($step['section'] ?? '');
            $known = array_column($this->sections, 'client_id');

            $payload[] = [
                'client_id' => 'step-'.($order + 1),
                'description' => $description,
                'section_id' => in_array($section, $known, true) ? $section : null,
                'order' => $order + 1,
            ];
        }

        return $payload;
    }

    /**
     * Foto de portada desde el teléfono (galería o cámara).
     */
    public function pickStepPhoto(int $index): void
    {
        $this->uploading = true;
        $this->error = null;
        $this->pickingStepPhoto = $index;

        try {
            if (! (new GalleryPicker)->pickImage()) {
                $this->uploading = false;
                $this->pickingStepPhoto = null;
                $this->error = __('app.recipes.photo_unavailable');
            }
        } catch (HomesideException $exception) {
            $this->uploading = false;
            $this->pickingStepPhoto = null;
            $this->error = $exception->getMessage();
        }
    }

    public function pickCover(): void
    {
        $this->uploading = true;
        $this->error = null;
        $this->pickingStepPhoto = null;

        try {
            if (! (new GalleryPicker)->pickImage()) {
                $this->uploading = false;
                $this->error = __('app.recipes.photo_unavailable');

                return;
            }
        } catch (HomesideException $exception) {
            $this->uploading = false;
            $this->error = $exception->getMessage();
        }
    }

    #[On(MediaSelected::class)]
    public function onMediaSelected(bool $success = false, array $files = []): void
    {
        $this->uploading = false;

        if (! $success || $files === []) {
            return;
        }

        // El plugin entrega objetos, no strings:
        // { path, mimeType, extension, type, takenAt? } (ver ListDetail, que ya
        // lo hacía bien). Asumir `is_string($files[0])` descartaba toda foto
        // elegida sin ningún error visible.
        $first = $files[0] ?? null;
        $path = is_array($first) ? ($first['path'] ?? null) : $first;

        if (! is_string($path)) {
            $path = null;
        }

        if ($path === null || ! File::exists($path)) {
            return;
        }

        // Foto de un paso: si todavía no hay receta, se guarda para el alta.
        if ($this->pickingStepPhoto !== null) {
            $index = $this->pickingStepPhoto;
            $this->pickingStepPhoto = null;

            if (! array_key_exists($index, $this->steps)) {
                return;
            }

            try {
                $this->pendingStepPhotos[$index] = (new PhotoStore)->keep($path);
            } catch (\RuntimeException $exception) {
                $this->error = $exception->getMessage();

                return;
            }

            $this->notice = __('app.recipes.photo_saved');

            return;
        }

        if ($this->recipeId === null || $this->recipeId === '') {
            // La receta todavía no existe, así que no hay endpoint al que subir.
            // Se guarda la copia local y se sube al confirmar el alta: la pantalla
            // no puede pedirle al usuario que guarde primero cuando la portada
            // vive en el primer paso.
            try {
                $this->pendingCover = (new PhotoStore)->keep($path);
            } catch (\RuntimeException $exception) {
                $this->error = $exception->getMessage();

                return;
            }

            $this->notice = __('app.recipes.photo_saved');

            return;
        }

        $contents = File::get($path);
        $maxKb = (int) config('homeside.image_upload_max_kb', 12288);

        if (strlen($contents) / 1024 > $maxKb) {
            $this->error = __('app.recipes.photo_too_large');

            return;
        }

        try {
            (new RecipesService)->uploadCover((string) $this->recipeId, $contents, 'receta.jpg');
        } catch (HomesideException $exception) {
            $this->error = $exception->getMessage();

            return;
        }

        $this->imageUrl = null;
        $this->loadRecipe();
        $this->notice = __('app.recipes.photo_saved');
    }

    public function goToLogin(): void
    {
        $this->navigate('/login');
    }

    public function render(): View
    {
        if (\App\Support\UiPilot::enabled('recipe-form')) {
            return view('native.recipe-form-pilot');
        }

        return view('native.recipe-form');
    }
}
