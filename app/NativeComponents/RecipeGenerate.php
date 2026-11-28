<?php

namespace App\NativeComponents;

use App\Exceptions\HomesideException;
use App\Services\Homeside\RecipesService;
use App\Services\Settings\LocaleService;
use Illuminate\View\View;
use Native\Mobile\Edge\NativeComponent;

/**
 * Generar una receta con IA, fuera del formulario.
 *
 * La generación vive en su propia pantalla por dos razones: el alta manual no
 * tiene por qué mencionar la IA, y un fallo acá no puede dejar al usuario
 * mirando un formulario vacío sin saber qué pasó. Mientras se genera no se
 * navega: el error se muestra debajo del campo y el botón vuelve a habilitarse
 * con el texto intacto.
 *
 * Al terminar se muestra un resumen y recién ahí se pasa el borrador al
 * formulario, que es donde el usuario revisa y guarda.
 */
final class RecipeGenerate extends NativeComponent
{
    public string $prompt = '';

    public bool $generating = false;

    public string $error = '';

    /** @var array<string, mixed>|null */
    public ?array $draft = null;

    public function mount(): void
    {
        (new LocaleService)->apply();
    }

    public function navTitle(): string
    {
        return __('app.recipes.generate');
    }

    public function generate(): void
    {
        if ($this->generating) {
            return;
        }

        $prompt = trim($this->prompt);

        if ($prompt === '') {
            $this->error = __('app.recipes.prompt_required');

            return;
        }

        $this->generating = true;
        $this->error = '';
        $this->draft = null;

        try {
            $this->draft = (new RecipesService)->generate($prompt);
        } catch (HomesideException $exception) {
            // Se queda en esta pantalla: el usuario no pierde lo que escribió y
            // puede reintentar sin volver a tipear.
            $this->error = $exception->getMessage();
        } finally {
            $this->generating = false;
        }
    }

    /**
     * Descarta el resultado para pedir otra receta, conservando la petición.
     */
    /**
     * Volver sin generar. Sin este método, `@press="close"` no existe en el
     * runtime y el botón revienta en el dispositivo con InvalidHandlerException.
     */
    public function cancel(): void
    {
        $this->navigate('/recipes');
    }

    public function regenerate(): void
    {
        $this->draft = null;
        $this->error = '';
    }

    public function openForm(): void
    {
        if ($this->draft === null) {
            return;
        }

        // El formulario elige el aviso por `source`: sin esta marca, un borrador
        // de la IA se anuncia como importado.
        $this->navigate('/recipes/create', [
            'draft' => base64_encode((string) json_encode($this->draft)),
            'source' => 'ai',
        ]);
    }

    public function draftName(): string
    {
        $name = $this->draft['name'] ?? null;

        return is_string($name) && $name !== '' ? $name : __('app.recipes.untitled');
    }

    public function ingredientCount(): int
    {
        $ingredients = $this->draft['ingredients'] ?? null;

        return is_array($ingredients) ? count($ingredients) : 0;
    }

    public function stepCount(): int
    {
        $steps = $this->draft['steps'] ?? null;

        return is_array($steps) ? count($steps) : 0;
    }

    public function summary(): string
    {
        return __('app.recipes.generate_summary', [
            'ingredients' => $this->ingredientCount(),
            'steps' => $this->stepCount(),
        ]);
    }

    public function render(): View
    {
        return view('native.recipe-generate');
    }
}
