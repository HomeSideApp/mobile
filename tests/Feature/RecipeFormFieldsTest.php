<?php

namespace Tests\Feature;

use App\NativeComponents\RecipeForm;
use App\Services\Offline\PhotoStore;
use HomeSide\Outbox\OutboxEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Native\Mobile\Testing\TestableComponent;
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

    private function form(): TestableComponent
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

    public function test_typing_in_a_step_records_where_the_caret_is(): void
    {
        $form = $this->form();
        $form->set('step', 3);

        $form->call('trackSelection', 0, 'Pochar la cebolla', 7, 7);

        $this->assertSame(0, $form->get('caretStep'));
        $this->assertSame(7, $form->get('caretStart'));
    }

    public function test_the_preview_shows_the_step_as_prose(): void
    {
        $form = $this->form();

        $form->call('setStepDescription', 0, 'Pochar @cebolla{1%unidad} en la #sartén');
        $form->set('step', 3);
        $form->call('toggleStepPreview', 0);

        $this->assertTrue($form->get('previewSteps')[0]);
        $form->assertSee('cebolla 1 unidad');
        $form->assertSee('sartén');

        $runs = $form->call('stepRuns', 0)->get('steps')[0]['description'];
        $this->assertSame('Pochar @cebolla{1%unidad} en la #sartén', $runs);

        $form->call('toggleStepPreview', 0);
        $this->assertFalse($form->get('previewSteps')[0]);
    }

    public function test_an_ingredient_is_inserted_at_the_caret(): void
    {
        $form = $this->form();

        $form->call('setStepDescription', 0, 'Pochar la cebolla y servir');
        $form->call('trackSelection', 0, 'Pochar la cebolla y servir', 17, 17);
        $form->call('insertIngredient', 1);

        $this->assertSame(
            'Pochar la cebolla @cebolla{1%unidad} y servir',
            $form->get('steps')[0]['description'],
        );

        // El cursor queda después de lo insertado, listo para seguir escribiendo.
        $this->assertSame(17 + mb_strlen(' @cebolla{1%unidad}'), $form->get('caretStart'));
    }

    public function test_cookware_and_timer_markup_are_written_as_the_runtime_reads_them(): void
    {
        $form = $this->form();

        $form->call('setStepDescription', 0, 'Calentar todo');
        $form->call('trackSelection', 0, 'Calentar todo', 13, 13);
        $form->call('insertCookware', 'sartén grande');
        $form->call('insertTimer');

        $this->assertSame(
            'Calentar todo #sartén grande{} ~{5%minutos}',
            $form->get('steps')[0]['description'],
        );
    }

    public function test_the_picker_keeps_the_right_ingredient_after_filtering(): void
    {
        $form = $this->form();

        $form->call('openInsert', 'ingredient');
        $form->call('setInsertSearch', 'ceb');

        $options = $form->get('insertOptionList');

        $this->assertCount(1, $options);
        $this->assertSame('cebolla', $options[0]['label']);
        // El argumento es el índice real, no la posición en la lista filtrada.
        $this->assertSame('1', $options[0]['argument']);
    }

    public function test_a_name_with_markup_characters_cannot_break_the_step(): void
    {
        $form = $this->form();

        $form->call('setStepDescription', 0, 'Paso');
        $form->call('trackSelection', 0, 'Paso', 4, 4);
        $form->call('insertCookware', 'sartén@#~{}');

        $this->assertSame('Paso #sartén{}', $form->get('steps')[0]['description']);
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

    /** @return array<string, mixed> El cuerpo del POST /recipes que hizo save(). */
    private function savedPayload($form): array
    {
        $form->call('save');

        $sent = array_values(array_filter(
            Http::recorded()->all(),
            static fn (array $pair): bool => $pair[0]->method() === 'POST' && str_ends_with($pair[0]->url(), '/recipes'),
        ));

        $this->assertNotEmpty($sent, 'Guardar tiene que enviar la receta.');

        return $sent[0][0]->data();
    }

    public function test_sections_are_sent_with_their_steps(): void
    {
        $form = $this->form();

        $form->call('addSection');
        $form->call('setSectionName', 0, 'Relleno');
        $form->call('setStepSection', 0, 'Relleno');

        $payload = $this->savedPayload($form);

        $this->assertSame(['Relleno'], array_column($payload['sections'], 'name'));
        $this->assertSame($payload['sections'][0]['client_id'], $payload['steps'][0]['section_id']);
        $this->assertNull($payload['steps'][1]['section_id'] ?? null, 'Un paso sin sección no inventa una.');
    }

    public function test_removing_a_section_unassigns_its_steps(): void
    {
        $form = $this->form();

        $form->call('addSection');
        $form->call('setSectionName', 0, 'Relleno');
        $form->call('setStepSection', 0, 'Relleno');

        $form->call('removeSection', 0);

        $payload = $this->savedPayload($form);

        $this->assertSame([], $payload['sections']);
        $this->assertNull($payload['steps'][0]['section_id']);
        $this->assertSame('', $form->get('steps')[0]['section']);
    }

    public function test_an_existing_recipe_keeps_its_sections_when_edited(): void
    {
        $this->connect();
        $this->fakeHttp([
            '*/api/v1/recipes/recipe-1' => Http::response(['data' => [
                'id' => 'recipe-1',
                'name' => 'Empanadas',
                'sections' => [
                    ['id' => 'sec-1', 'client_id' => 'section-a', 'name' => 'Masa', 'order' => 1],
                ],
                'steps' => [
                    ['id' => 'step-1', 'description' => 'Amasar', 'section_id' => 'section-a', 'timers' => []],
                ],
                'ingredients' => [],
            ]]),
            '*/api/v1/*' => Http::response(['data' => []]),
        ]);

        $form = Native::test(RecipeForm::class, ['recipe' => 'recipe-1'], platform: 'android');

        $this->assertSame('Masa', $form->get('sections')[0]['name']);
        $this->assertSame('section-a', $form->get('steps')[0]['section']);
    }

    public function test_cookware_is_editable_and_sent(): void
    {
        $form = $this->form();

        $form->call('addCookware');
        $form->call('setCookwareName', 0, 'sartén');
        $form->call('setCookwareQuantity', 0, '2');
        $form->call('setCookwareUnit', 0, 'unidades');

        $payload = $this->savedPayload($form);

        $this->assertCount(1, $payload['cookware']);
        $this->assertSame('sartén', $payload['cookware'][0]['name']);
        $this->assertSame(2.0, $payload['cookware'][0]['quantity']);
        $this->assertSame('unidades', $payload['cookware'][0]['unit']);
        $this->assertSame('tool', $payload['cookware'][0]['type']);
    }

    public function test_a_nameless_utensil_is_not_sent(): void
    {
        $form = $this->form();

        $form->call('addCookware');
        $form->call('setCookwareQuantity', 0, '1');

        $this->assertSame([], $this->savedPayload($form)['cookware']);
    }

    public function test_editing_loads_the_utensils_already_saved(): void
    {
        $this->connect();
        $this->fakeHttp([
            '*/api/v1/recipes/recipe-1' => Http::response(['data' => [
                'id' => 'recipe-1',
                'name' => 'Tortilla',
                'cookware' => [
                    ['id' => 'cw-1', 'client_id' => 'tool-a', 'name' => 'sartén', 'quantity' => 1, 'unit' => null],
                ],
                'steps' => [],
                'ingredients' => [],
            ]]),
            '*/api/v1/*' => Http::response(['data' => []]),
        ]);

        $form = Native::test(RecipeForm::class, ['recipe' => 'recipe-1'], platform: 'android');

        $this->assertSame('sartén', $form->get('cookware')[0]['name']);
        $this->assertSame('1', $form->get('cookware')[0]['quantity']);
    }

    public function test_a_utensil_named_in_the_search_can_be_created_and_inserted(): void
    {
        $form = $this->form();

        $form->call('setStepDescription', 0, 'Calentar');
        $form->call('trackSelection', 0, 'Calentar', 8, 8);
        $form->call('openInsert', 'cookware');
        $form->call('setInsertSearch', 'sartén grande');
        $form->call('createFromSearch');

        // Queda declarado en la receta y escrito en el paso, en un solo gesto.
        $this->assertSame('sartén grande', $form->get('cookware')[0]['name']);
        $this->assertSame('Calentar #sartén grande{}', $form->get('steps')[0]['description']);
    }

    public function test_an_ingredient_named_in_the_search_is_created_with_the_recipe(): void
    {
        $form = $this->form();

        $form->call('setStepDescription', 0, 'Añadir');
        $form->call('trackSelection', 0, 'Añadir', 6, 6);
        $form->call('openInsert', 'ingredient');
        $form->call('setInsertSearch', 'pimentón');
        $form->call('createFromSearch');

        $count = count($form->get('ingredients'));
        $this->assertSame('pimentón', $form->get('ingredients')[$count - 1]['name']);
        $this->assertSame('Añadir @pimentón{}', $form->get('steps')[0]['description']);
    }

    public function test_the_cookware_picker_offers_what_the_recipe_already_declares(): void
    {
        $form = $this->form();

        $form->call('addCookware');
        $form->call('setCookwareName', 0, 'sartén');

        $form->call('openInsert', 'cookware');

        $this->assertSame(['sartén'], array_column($form->get('insertOptionList'), 'label'));
    }

    public function test_the_last_step_previews_the_whole_recipe(): void
    {
        $form = $this->form();

        $form->call('setStepDescription', 0, 'Pochar @cebolla{1%unidad}');
        $form->call('addCookware');
        $form->call('setCookwareName', 0, 'sartén');
        $form->call('addStep');
        $form->call('setStepDescription', 1, 'Reposar la masa');
        $form->set('step', 4);

        // La vista previa pinta los tramos como el detalle: el texto queda en
        // runs separados ("Pochar " + "cebolla 1 unidad"), no como sintaxis.
        $form->assertSee('Pochar');
        $form->assertSee('cebolla 1 unidad');
        $form->assertDontSee('@cebolla');
        $form->assertSee('sartén');
        $form->assertSee('Reposar la masa');
    }

    public function test_the_preview_meta_summarises_servings_time_and_difficulty(): void
    {
        $form = $this->form();

        $form->set('servings', '4');
        $form->set('prepMinutes', '10');
        $form->set('cookMinutes', '20');
        $form->set('difficulty', 'medium');

        $form->set('step', 4);

        $form->assertSee('4 porciones');
        $form->assertSee('30 min');
        $form->assertSee('medium');
    }

    public function test_a_recipe_written_without_network_is_queued_instead_of_lost(): void
    {
        $form = $this->form();

        $this->fakeHttp(['*/api/v1/recipes' => fn () => throw new ConnectionException('sin red')]);

        $form->call('save');

        $entry = OutboxEntry::query()->where('entity', 'recipe')->firstOrFail();

        $this->assertSame('post', $entry->op);
        // El outbox normaliza al contrato de `/sync/push`, que usa `/v1/...`.
        $this->assertSame('/v1/recipes', $entry->path);
        // Canal propio: la receta no puede llenar el corte del lote de `sync`
        // y tapar los ítems que sí viajan por `/sync/push`.
        $this->assertSame('recipe', (string) $entry->sender);
        $this->assertSame('Tortilla', $entry->body()['name']);
        $this->assertSame(['patatas', 'cebolla'], array_column($entry->body()['ingredients'], 'name'));
        $this->assertSame('', (string) $form->get('error'), 'Sin red no es un error del usuario.');
    }

    public function test_a_rejected_recipe_is_not_queued(): void
    {
        $form = $this->form();

        $this->fakeHttp(['*/api/v1/recipes' => Http::response(['code' => 'validation_failed', 'message' => 'Nombre inválido'], 422)]);

        $form->call('save');

        $this->assertSame(0, OutboxEntry::query()->count(), 'Un rechazo no se reintenta solo.');
        $this->assertNotSame('', (string) $form->get('error'));
    }

    public function test_a_cover_picked_before_the_recipe_exists_is_uploaded_after_creating_it(): void
    {
        $form = $this->form();

        $picked = storage_path('app/picked-cover.jpg');
        File::put($picked, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01");

        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);

        // El picker responde con la ruta elegida, sin id de receta todavía.
        $form->call('onMediaSelected', true, [$picked]);

        $this->assertNotNull($form->get('pendingCover'), 'Con la receta sin crear, la foto se guarda local.');
        $this->assertSame('', (string) $form->get('error'), 'Ya no se pide guardar primero.');

        $this->fakeHttp(['*/api/v1/recipes' => Http::response(['data' => ['id' => 'recipe-9']], 201), '*/api/v1/*' => Http::response(['data' => []])]);
        $form->call('save');

        $entry = OutboxEntry::query()->where('entity', 'recipe_photo')->firstOrFail();
        $this->assertSame('/v1/recipes/recipe-9/image', $entry->path);
        $this->assertSame('cover', $entry->body()['target']);
        // La foto va por su canal multipart: el lote JSON no la puede llevar.
        $this->assertSame('photo', $entry->sender);

        $store = new PhotoStore;
        $this->assertNotNull($store->path($entry->body()['photo_id']));

        $store->forget($entry->body()['photo_id']);
        File::delete($picked);
    }

    public function test_a_step_photo_is_kept_locally_and_queued_after_creating_the_recipe(): void
    {
        $form = $this->form();

        $picked = storage_path('app/picked-step.jpg');
        File::put($picked, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01");

        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);
        // El picker nativo no existe en el harness: se simula el paso previo
        // (que el componente sepa qué paso está esperando la foto).
        $form->set('pickingStepPhoto', 0);
        $form->call('onMediaSelected', true, [$picked]);

        $this->assertArrayHasKey(0, $form->get('pendingStepPhotos'));

        $this->fakeHttp([
            '*/api/v1/recipes' => Http::response(['data' => [
                'id' => 'recipe-9',
                'steps' => [['id' => 'step-1'], ['id' => 'step-2']],
            ]], 201),
            '*/api/v1/*' => Http::response(['data' => []]),
        ]);
        $form->call('save');

        $entry = OutboxEntry::query()->where('entity', 'recipe_photo')->firstOrFail();
        $this->assertSame('/v1/recipes/recipe-9/steps/step-1/image', $entry->path);
        $this->assertSame('step', $entry->body()['target']);

        (new PhotoStore)->forget($entry->body()['photo_id']);
        File::delete($picked);
    }

    public function test_a_step_photo_does_not_get_attached_to_the_wrong_step(): void
    {
        $form = $this->form();

        $picked = storage_path('app/picked-step2.jpg');
        File::put($picked, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01");

        // Paso 1 vacío (se descarta al guardar) y la foto en el paso 2: si el
        // mapeo usara el índice del formulario, la foto caería en el paso 1.
        $form->call('setStepDescription', 0, '');
        $form->call('addStep');
        $form->call('setStepDescription', 1, 'Paso con foto');

        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);
        $form->set('pickingStepPhoto', 1);
        $form->call('onMediaSelected', true, [$picked]);

        $this->fakeHttp([
            '*/api/v1/recipes' => Http::response(['data' => [
                'id' => 'recipe-9',
                'steps' => [['id' => 'step-only']],
            ]], 201),
            '*/api/v1/*' => Http::response(['data' => []]),
        ]);
        $form->call('save');

        $entry = OutboxEntry::query()->where('entity', 'recipe_photo')->firstOrFail();
        $this->assertSame('/v1/recipes/recipe-9/steps/step-only/image', $entry->path);

        (new PhotoStore)->forget($entry->body()['photo_id']);
        File::delete($picked);
    }

    public function test_a_picker_that_cannot_open_leaves_the_screen_usable(): void
    {
        $form = $this->form();

        // Sin el plugin nativo, `pickImage()` devuelve false: la pantalla no
        // puede quedarse en "subiendo" esperando un evento que nunca llega.
        $form->call('pickCover');

        $this->assertFalse((bool) $form->get('uploading'));
        $this->assertNotSame('', (string) $form->get('error'));
    }

    public function test_a_step_picker_that_cannot_open_does_not_keep_the_step_selected(): void
    {
        $form = $this->form();

        $form->call('pickStepPhoto', 0);

        $this->assertFalse((bool) $form->get('uploading'));
        $this->assertNull($form->get('pickingStepPhoto'));
    }

    public function test_the_picker_event_carries_objects_not_strings(): void
    {
        $form = $this->form();

        $picked = storage_path('app/picked-real-shape.png');
        File::put($picked, "\x89PNG\r\n\x1a\n");

        $this->fakeHttp(['*/api/v1/*' => Http::response(['data' => []])]);

        // La forma real del plugin, tal como llega en el dispositivo.
        $form->call('onMediaSelected', true, [[
            'path' => $picked,
            'mimeType' => 'image/png',
            'extension' => 'png',
            'type' => 'image',
        ]]);

        $this->assertNotNull($form->get('pendingCover'), 'La foto tiene que quedar guardada.');

        $cover = $form->get('pendingCover');
        (new PhotoStore)->forget($cover['id']);
        File::delete($picked);
    }

    public function test_adding_a_section_does_not_break_steps_without_one(): void
    {
        $form = $this->form();
        $form->set('step', 3);

        // El selector de sección recién aparece cuando hay más de una opción, y
        // ahí lee `$step['section']`: los pasos creados no traen esa clave.
        $form->call('addSection');
        $form->call('setSectionName', 0, 'Relleno');
        $form->call('addStep');

        $form->assertSee('Sin sección');
        $this->assertSame('', $form->get('steps')[0]['section']);
        $this->assertSame('', $form->get('steps')[1]['section']);
    }
}
