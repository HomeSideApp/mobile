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
            ->tap('menu-list-1')
            ->assertSet('listMenuOpen', true)
            ->assertSet('menuListId', 'list-1')
            ->assertSet('renameDraft', 'Compra semanal')
            ->assertSee(__('app.list_detail.rename'))
            ->assertSee(__('app.list_detail.delete_list'));
    }

    public function test_renaming_the_list_from_the_sheet_sends_a_put(): void
    {
        $this->connect();
        $this->fakeLists();

        $component = Native::test(Lists::class)->tap('menu-list-1');
        $component->set('renameDraft', 'Compra del sábado');
        $component->call('renameList');

        Http::assertSent(fn ($request): bool => $request->method() === 'PUT'
            && str_contains($request->url(), '/api/v1/lists/list-1')
            && $request['name'] === 'Compra del sábado');
        $component->assertSet('listMenuOpen', false);
    }

    public function test_deleting_the_list_asks_for_confirmation_then_sends_a_delete(): void
    {
        $this->connect();
        $this->fakeLists();

        $component = Native::test(Lists::class)->tap('menu-list-1');
        $component->call('requestDeleteList');
        $component->assertSet('confirmDelete', true);

        Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');

        $component->call('deleteList');

        Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
            && str_contains($request->url(), '/api/v1/lists/list-1'));
        $component->assertSet('listMenuOpen', false);
    }
}
