<?php

namespace Tests\Feature;

use App\NativeComponents\RecipeForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

/**
 * Los handlers de una vista nativa sólo pueden nombrar un método, asignar un
 * literal (`$flag = true`) o alternar un bool (`$flag = !$flag`). La forma
 * `$prop = $event` no existe en el runtime: revienta en el dispositivo con
 * InvalidHandlerException y ningún test de comportamiento la ve, porque el
 * harness despacha por método y nunca compila la expresión.
 *
 * Estas pruebas cubren lo que el harness sí puede ver: que los campos del
 * formulario actualizan estado por el camino que la vista usa de verdad, y que
 * ninguna vista vuelve a escribir la expresión que el runtime rechaza.
 */
class RecipeFormFieldsTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function draft(): array
    {
        return [
            'name' => 'Tortilla',
            'servings' => 4,
            'ingredients' => [
                ['name' => 'patatas', 'quantity' => 600, 'unit' => 'g'],
                ['name' => 'cebolla', 'quantity' => 1, 'unit' => 'unidad'],
            ],
            'steps' => [['description' => 'Pochar la cebolla']],
        ];
    }

    private function form(): \Native\Mobile\Testing\TestableComponent
    {
        $this->connect();
        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);

        return Native::visit('/recipes/create', [
            'draft' => base64_encode((string) json_encode($this->draft())),
            'source' => 'ai',
        ], platform: 'android');
    }

    public function test_an_ingredient_field_updates_the_row_it_belongs_to(): void
    {
        $form = $this->form();

        $form->call('setIngredientName', 1, 'cebolla morada');
        $form->call('setIngredientQuantity', 1, '2');
        $form->call('setIngredientUnit', 1, 'unidades');

        $this->assertSame('cebolla morada', $form->get('ingredients')[1]['name']);
        $this->assertSame('2', $form->get('ingredients')[1]['quantity']);
        $this->assertSame('unidades', $form->get('ingredients')[1]['unit']);

        // La fila 0 no se toca: el índice es el del campo, no "el primero".
        $this->assertSame('patatas', $form->get('ingredients')[0]['name']);
    }

    public function test_a_step_description_updates_its_own_step(): void
    {
        $form = $this->form();

        $form->call('setStepDescription', 0, 'Pochar la cebolla sin dorarla');

        $this->assertSame('Pochar la cebolla sin dorarla', $form->get('steps')[0]['description']);
    }

    public function test_a_field_for_a_row_that_no_longer_exists_is_ignored(): void
    {
        $form = $this->form();

        $form->call('removeIngredient', 1);
        $form->call('setIngredientName', 5, 'fantasma');

        $this->assertCount(1, $form->get('ingredients'));
        $this->assertSame('patatas', $form->get('ingredients')[0]['name']);
    }

    public function test_the_difficulty_select_sets_the_difficulty(): void
    {
        $form = $this->form();

        $form->call('setDifficulty', 'hard');

        $this->assertSame('hard', $form->get('difficulty'));
    }

    public function test_no_native_view_uses_the_event_assignment_the_runtime_rejects(): void
    {
        $offenders = [];

        foreach (glob(resource_path('views/native/*.blade.php')) ?: [] as $view) {
            $contents = (string) file_get_contents($view);

            if (preg_match_all('/@(change|submit|press|select)="[^"]*=\s*\$event/', $contents, $matches) === 0) {
                continue;
            }

            $offenders[] = basename($view).': '.implode(', ', $matches[0]);
        }

        $this->assertSame([], $offenders, 'A native view uses `$prop = $event`, which the runtime rejects. '
            .'Name a method instead: the event value arrives as its last argument.');
    }
}
