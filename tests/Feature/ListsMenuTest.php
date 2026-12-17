<?php

namespace Tests\Feature;

use App\NativeComponents\Lists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

/**
 * Pilot Lists: the card gear opens the list actions sheet and can rename or
 * delete the list through the existing ListsService endpoints.
 */
final class ListsMenuTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    private function fakeLists(): void
    {
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', ['lists']);

        Http::fake([
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
            '*/api/v1/households' => Http::response(['data' => []]),
            '*/api/v1/lists*' => Http::response(['data' => [
                ['id' => 'list-1', 'name' => 'Compra semanal', 'household_id' => null, 'household' => null],
            ]]),
        ]);
    }

    public function test_the_card_menu_button_opens_the_actions_sheet(): void
    {
        $this->connect();
        $this->fakeLists();

        Native::test(Lists::class)
            ->tap('edit-list-1')
            ->assertSet('listMenuOpen', true)
            ->assertSet('menuListId', 'list-1')
            ->assertSet('renameDraft', 'Compra semanal')
            ->assertSee(__('app.lists.edit_title'))
            ->assertSee(__('app.lists.icon'))
            ->assertSee(__('app.lists.delete'));
    }

    public function test_renaming_the_list_from_the_sheet_sends_a_put(): void
    {
        $this->connect();
        $this->fakeLists();

        $component = Native::test(Lists::class)->tap('edit-list-1');
        $component->set('renameDraft', 'Compra del sábado');
        $component->call('setMenuIcon', 'tent-tree');
        $component->call('renameList');

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/api/v1/lists/list-1')
            && $request['name'] === 'Compra del sábado'
            && $request['icon'] === 'tent-tree');
        $component->assertSet('listMenuOpen', false);
    }

    public function test_deleting_the_list_asks_for_confirmation_then_sends_a_delete(): void
    {
        $this->connect();
        $this->fakeLists();

        $component = Native::test(Lists::class)->tap('delete-list-1');
        $component->assertSet('confirmDelete', true);
        $component->assertSee(__('app.lists.delete_title'));

        Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');

        $component->call('deleteList');

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/v1/lists/list-1'));
        $component->assertSet('listMenuOpen', false);
    }

    public function test_list_filter_and_local_icon_preferences_work(): void
    {
        $this->connect();
        $this->fakeLists();

        $component = Native::test(Lists::class);
        self::assertCount(1, $component->get('personal'));

        $component->call('setListFilter', 'home');
        $component->assertSet('listFilter', 'home');
        self::assertCount(0, $component->instance()->visibleLists());

        $component->call('setListFilter', 'all');
        $component->call('openListMenu', 'list-1');
        $component->call('setMenuIcon', 'tent-tree');
        $component->call('renameList');

        self::assertSame('tent-tree', \App\Support\ListPreferences::icon('list-1', []));
        self::assertSame('tent-tree', \App\Support\ListPreferences::icon('list-1', ['household_id' => 'h1']));
    }

    public function test_server_list_details_drive_icon_descripcion_and_pending_count(): void
    {
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', ['lists']);
        $this->connect();
        Http::fake([
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
            '*/api/v1/households' => Http::response(['data' => []]),
            '*/api/v1/lists*' => Http::response(['data' => [
                [
                    'id' => 'list-9',
                    'name' => 'Barbacoa y desayunos',
                    'description' => 'Fin de semana',
                    'icon' => 'tent-tree',
                    'pending_items_count' => 4,
                    'household_id' => null,
                    'creator_name' => 'Ana',
                ],
            ]]),
        ]);

        Native::test(Lists::class)
            ->assertSee('Barbacoa y desayunos')
            ->assertSee('Fin de semana · 4 pendientes')
            ->assertSet('listFilter', 'all');
    }
}
