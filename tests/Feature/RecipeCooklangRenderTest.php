<?php

namespace Tests\Feature;

use App\NativeComponents\RecipeCook;
use App\NativeComponents\RecipeDetail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

/**
 * Un paso con Cooklang tiene que leerse como prosa con los datos a la vista,
 * no como sintaxis. El detalle y el modo cocina pintan el mismo texto, así que
 * los dos se prueban: si uno se olvida, el usuario ve `@aceite{250%ml}` justo
 * cuando está cocinando.
 */
class RecipeCooklangRenderTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    private const STEP = 'Calentar @aceite de oliva{250%ml} en la #sartén{} y cuajar ~{4%minutos}.';

    /** @return array<string, mixed> */
    private function recipe(): array
    {
        return [
            'id' => 'recipe-1',
            'name' => 'Tortilla',
            'description' => 'Clásica',
            'servings' => 4,
            'prep_time_seconds' => 600,
            'cook_time_seconds' => 1200,
            'difficulty' => 'easy',
            'ingredients' => [
                ['id' => 'ing-1', 'name' => 'aceite de oliva', 'quantity' => 250, 'unit' => 'ml', 'optional' => false],
            ],
            'cookware' => [],
            'steps' => [
                ['id' => 'step-1', 'description' => self::STEP, 'timers' => []],
            ],
            'sections' => [],
            'updated_at' => null,
        ];
    }

    private function fake(): void
    {
        $this->connect();
        $this->fakeHttp([
            '*/api/v1/recipes/recipe-1' => Http::response(['data' => $this->recipe()]),
            '*/api/v1/*' => Http::response(['data' => []]),
        ]);
    }

    public function test_the_detail_shows_the_step_as_readable_text(): void
    {
        $this->fake();

        $component = Native::test(RecipeDetail::class, ['recipe' => 'recipe-1'], platform: 'android');

        $component->assertSee('aceite de oliva 250 ml');
        $component->assertSee('sartén');
        $component->assertSee('4 minutos');

        $runs = $component->get('steps')[0]['runs'] ?? [];
        $this->assertNotEmpty($runs);

        $visible = implode('', array_column($runs, 'text'));
        $this->assertStringNotContainsString('{', $visible);
        $this->assertStringNotContainsString('@', $visible);
    }

    public function test_the_cook_mode_shows_the_same_readable_text(): void
    {
        $this->fake();

        $component = Native::test(RecipeCook::class, ['recipe' => 'recipe-1'], platform: 'android');

        $component->assertSee('aceite de oliva 250 ml');

        $runs = $component->get('steps')[0]['runs'] ?? [];
        $visible = implode('', array_column($runs, 'text'));
        $this->assertStringNotContainsString('{', $visible);
    }
}
