<?php

namespace App\NativeComponents;

use App\Exceptions\HomesideException;
use App\Services\Homeside\AuthService;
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

    /**
     * El servidor no manda la petición al proveedor porque todavía no hay
     * permiso. No es un error: es una pregunta, y se responde acá mismo.
     */
    public bool $consentRequired = false;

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

        $this->runGeneration($prompt);
    }

    /**
     * Permite que la generación use el proveedor de IA fuera del servidor y
     * reintenta una vez.
     *
     * El permiso se guarda en el perfil, así que vale para los próximos y se
     * puede revocar desde ahí. Nada se manda al proveedor antes de esto.
     */
    public function allowCloudAi(): void
    {
        if ($this->generating) {
            return;
        }

        $prompt = trim($this->prompt);

        if ($prompt === '') {
            $this->consentRequired = false;
            $this->error = __('app.recipes.prompt_required');

            return;
        }

        try {
            (new AuthService)->allowCloudAi(true);
        } catch (HomesideException $exception) {
            $this->error = $exception->getMessage();

            return;
        }

        $this->consentRequired = false;

        $this->runGeneration($prompt);
    }

    private function runGeneration(string $prompt): void
    {
        $this->generating = true;
        $this->error = '';
        $this->draft = null;

        try {
            // Cada llamada lleva su propia Idempotency-Key: reintentar después
            // del permiso es una generación nueva, no un replay de la que falló.
            $this->draft = (new RecipesService)->generate($prompt);
        } catch (HomesideException $exception) {
            $this->applyFailure($exception);
        } finally {
            $this->generating = false;
        }
    }

    private function applyFailure(HomesideException $exception): void
    {
        // El servidor corta antes de mandar nada al proveedor, así que esto se
        // resuelve con una pregunta y no con un mensaje de error rojo.
        $this->consentRequired = $exception->serverCode === 'ai_consent_required';

        // Los dos a la vez se contradicen: la tarjeta es la respuesta al fallo.
        $this->error = $this->consentRequired ? '' : $exception->getMessage();
    }

    /**
     * Descarta el resultado para pedir otra receta, conservando la petición.
     */
    public function regenerate(): void
    {
        $this->draft = null;
        $this->error = '';
        $this->consentRequired = false;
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
