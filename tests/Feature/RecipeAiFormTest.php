<?php

namespace Tests\Feature;

use App\NativeComponents\RecipeForm;
use App\NativeComponents\RecipeGenerate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

/**
 * Generar con IA vive en su propia pantalla: la petición se escribe ahí, el
 * fallo no pierde lo escrito, y sólo al ver el resumen se pasa al formulario.
 * El alta manual, en cambio, no menciona la IA y avanza por pasos.
 */
class RecipeAiFormTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function draft(): array
    {
        return [
            'name' => 'Milanesas napolitanas',
            'description' => 'Clásico de domingo',
            'servings' => 4,
            'prep_time_seconds' => 2700,
            'cook_time_seconds' => 900,
            'difficulty' => 'medium',
            'ingredients' => [
                ['name' => 'carne de res', 'quantity' => 600, 'unit' => 'g'],
                ['name' => 'huevos', 'quantity' => 2, 'unit' => 'unidades'],
                ['name' => 'pan rallado', 'quantity' => 200, 'unit' => 'g'],
            ],
            'steps' => [
                ['description' => 'Empanar la carne'],
                ['description' => 'Freír hasta dorar'],
            ],
        ];
    }

    public function test_the_generation_screen_shows_a_summary_before_the_form(): void
    {
        $this->connect();

        $this->fakeHttp([
            '*/api/v1/recipes/ai-generate' => Http::response(['data' => $this->draft(), 'warnings' => []], 200),
            '*/api/v1/*' => Http::response(['data' => []]),
        ]);

        $component = Native::test(RecipeGenerate::class, platform: 'android');
        $component->set('prompt', 'milanesas napolitanas');
        $component->call('generate');

        $this->assertSame('', (string) $component->get('error'));
        $this->assertNotNull($component->get('draft'));

        // El resumen es lo que decide si vale la pena abrir el formulario.
        $component->assertSee('Milanesas napolitanas');
        $component->assertSee('3 ingredientes');
    }

    public function test_a_failure_stays_on_the_screen_and_keeps_the_prompt(): void
    {
        $this->connect();

        $this->fakeHttp([
            '*/api/v1/recipes/ai-generate' => Http::response([
                'message' => 'The AI provider could not produce a valid recipe draft.',
                'detail' => 'El proveedor no devolvió nada usable.',
            ], 422),
            '*/api/v1/*' => Http::response(['data' => []]),
        ]);

        $component = Native::test(RecipeGenerate::class, platform: 'android');
        $component->set('prompt', 'una receta imposible');
        $component->call('generate');

        $this->assertNull($component->get('draft'));
        $this->assertNotSame('', (string) $component->get('error'));
        // Lo escrito sobrevive al fallo: se puede reintentar sin volver a tipear.
        $this->assertSame('una receta imposible', $component->get('prompt'));
        $this->assertFalse((bool) $component->get('generating'));
    }

    public function test_an_empty_prompt_is_rejected_without_calling_the_api(): void
    {
        $this->connect();
        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);

        $component = Native::test(RecipeGenerate::class, platform: 'android');
        $component->set('prompt', '   ');
        $component->call('generate');

        $this->assertNull($component->get('draft'));
        $this->assertNotSame('', (string) $component->get('error'));
    }

    public function test_cancel_leaves_the_generator_without_generating(): void
    {
        $this->connect();
        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);

        $component = Native::visit('/recipes/generate', platform: 'android');

        $component->call('cancel');

        $component->assertNavigatedTo('/recipes');

        $generations = array_filter(
            Http::recorded()->all(),
            static fn (array $pair): bool => str_contains($pair[0]->url(), '/ai-generate'),
        );

        $this->assertSame([], array_values($generations), 'Cancelar no puede pedir una receta.');
    }

    public function test_the_form_fills_from_the_draft_and_renders_ingredients(): void
    {
        $this->connect();
        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);

        $component = Native::visit('/recipes/create', [
            'draft' => base64_encode((string) json_encode($this->draft())),
            'source' => 'ai',
        ], platform: 'android');

        $this->assertSame('Milanesas napolitanas', $component->get('name'));
        $this->assertCount(3, $component->get('ingredients'));
        $this->assertSame('carne de res', $component->get('ingredients')[0]['name']);
        $this->assertCount(2, $component->get('steps'));

        // El render es lo que se ve: el estado correcto con la vista vacía fue
        // exactamente el bug que esta prueba existe para evitar.
        $component->assertSee('Milanesas napolitanas');
        $component->assertSee('Paso 1 de 4');
    }

    public function test_the_form_announces_an_ai_draft_and_not_an_import(): void
    {
        $this->connect();
        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);

        $component = Native::visit('/recipes/create', [
            'draft' => base64_encode((string) json_encode($this->draft())),
            'source' => 'ai',
        ], platform: 'android');

        // Un borrador de la IA anunciado como importado confunde sobre de dónde
        // salió lo que se está revisando.
        $component->assertSee(__('app.recipes.ai_filled'));
        $component->assertDontSee(__('app.recipes.from_import'));
    }

    public function test_opening_the_form_from_the_generator_marks_the_draft_as_ai(): void
    {
        $this->connect();

        $this->fakeHttp([
            '*/api/v1/recipes/ai-generate' => Http::response(['data' => $this->draft(), 'warnings' => []], 200),
            '*/api/v1/*' => Http::response(['data' => []]),
        ]);

        $component = Native::test(RecipeGenerate::class, platform: 'android');
        $component->set('prompt', 'milanesas napolitanas');
        $component->call('generate');
        $component->call('openForm');

        $component->assertNavigatedTo('/recipes/create');

        // El formulario elige el aviso por `source`: si el generador no lo manda,
        // el alta por IA se anuncia como importada.
        $intent = $component->navigationIntent();
        $this->assertNotNull($intent);
        $this->assertSame('ai', $intent->data['source'] ?? null);
        $this->assertSame(
            $this->draft(),
            json_decode(base64_decode((string) ($intent->data['draft'] ?? '')), true),
        );
    }

    public function test_the_manual_form_has_no_ai_generation(): void
    {
        $this->connect();
        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);

        $component = Native::test(RecipeForm::class, platform: 'android');

        $component->assertDontSee('Generar con IA');
        $component->assertDontSee('Generar');
        $component->assertSee('Básicos');
    }

    public function test_the_wizard_moves_between_steps_and_requires_a_name(): void
    {
        $this->connect();
        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);

        $component = Native::test(RecipeForm::class, platform: 'android');

        $this->assertSame(1, $component->get('step'));

        // Sin nombre no se avanza: se corta al principio, no al final.
        $component->call('next');
        $this->assertSame(1, $component->get('step'));
        $this->assertNotSame('', (string) $component->get('error'));

        $component->set('name', 'Tortilla');
        $component->call('next');
        $this->assertSame(2, $component->get('step'));
        $this->assertSame('', (string) $component->get('error'));

        $component->call('next');
        $this->assertSame(3, $component->get('step'));

        $component->call('next');
        $this->assertSame(4, $component->get('step'));
        $component->assertSee('Vista previa');

        $component->call('previous');
        $this->assertSame(3, $component->get('step'));
    }
}
