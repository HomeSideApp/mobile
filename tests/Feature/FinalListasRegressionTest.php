<?php

namespace Tests\Feature;

use App\NativeComponents\Lists;
use App\Services\Offline\LocalStore;
use App\Support\ListPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

final class FinalListasRegressionTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    /** @param array<string, mixed> $node
     *  @param list<string> $out */
    private function texts(array $node, array &$out): void
    {
        foreach (['text', 'label', 'title', 'subtitle', 'message', 'body'] as $key) {
            if (isset($node['props'][$key]) && is_string($node['props'][$key])) {
                $out[] = $node['props'][$key];
            }
        }

        foreach ($node['children'] ?? [] as $child) {
            if (is_array($child)) {
                $this->texts($child, $out);
            }
        }
    }

    public function test_cover_card_renders_pending_label_once(): void
    {
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', ['lists']);
        $this->connect();
        Http::fake([
            '*/api/v1/sync/changes*' => Http::response(['data' => [
                'cursor' => 'c1', 'has_more' => false,
                'changes' => ['lists' => [], 'list_items' => []],
                'deleted' => ['lists' => [], 'list_items' => [], 'economy_transactions' => []],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
            '*/api/v1/households' => Http::response(['data' => []]),
            '*/api/v1/lists*' => Http::response(['data' => []]),
        ]);

        $store = app(LocalStore::class);
        $store->put(LocalStore::LISTS, ['id' => 'list-1', 'name' => 'Compra', 'household_id' => null]);
        $store->put(LocalStore::LIST_ITEMS, ['id' => 'i1', 'list_id' => 'list-1', 'is_checked' => false, 'product_id' => 'p1']);
        ListPreferences::put('list-1', ['cover' => 'file:///tmp/c.jpg']);

        $screen = Native::test(Lists::class);
        $texts = [];
        $this->texts($screen->tree(), $texts);
        $pending = array_values(array_filter($texts, fn (string $t): bool => str_contains($t, '1 pendiente')));

        self::assertCount(1, $pending, 'pending text duplicated: '.json_encode($pending));
    }

    public function test_prefs_entity_is_separate_and_forgotten(): void
    {
        $store = app(LocalStore::class);
        $store->put(LocalStore::LISTS, ['id' => 'l1', 'name' => 'X', 'household_id' => null]);
        ListPreferences::put('l1', ['icon' => 'tent-tree', 'cover' => 'file:///x.jpg']);

        self::assertSame('tent-tree', ListPreferences::icon('l1', []));
        self::assertCount(1, $store->all(ListPreferences::ENTITY));

        ListPreferences::forget('l1');

        self::assertSame([], ListPreferences::all());
        self::assertSame('home', ListPreferences::icon('l1', ['household_id' => 'h1']));
    }

    public function test_prune_cover_rejects_paths_outside_list_covers(): void
    {
        $dir = storage_path('app/list-covers');
        $siblingDir = storage_path('app/list-covers-sibling');
        $otherDir = storage_path('app/verifier-outside');
        File::ensureDirectoryExists($dir);
        File::ensureDirectoryExists($siblingDir);
        File::ensureDirectoryExists($otherDir);

        $sibling = $siblingDir.'/victim.jpg';
        $victim = $otherDir.'/victim2.jpg';
        file_put_contents($sibling, 's');
        file_put_contents($victim, 't');

        try {
            ListPreferences::put('e', ['cover' => 'file://'.$sibling]);
            ListPreferences::forget('e');
            self::assertFileExists($sibling, 'a sibling prefix directory must never be pruned');

            ListPreferences::put('f', ['cover' => 'file://'.$dir.'/../verifier-outside/victim2.jpg']);
            ListPreferences::forget('f');
            self::assertFileExists($victim, 'path traversal outside list-covers must never be pruned');

            $inside = $dir.'/inside.jpg';
            file_put_contents($inside, 'i');
            ListPreferences::put('g', ['cover' => 'file://'.$inside]);
            ListPreferences::forget('g');
            self::assertFileDoesNotExist($inside, 'a cover inside list-covers is pruned');
        } finally {
            @unlink($sibling);
            @unlink($victim);
            @rmdir($siblingDir);
            @rmdir($otherDir);
            @rmdir($dir);
        }
    }

    public function test_non_cover_card_keeps_pending_in_subtitle_only(): void
    {
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', ['lists']);
        $this->connect();
        Http::fake([
            '*/api/v1/sync/changes*' => Http::response(['data' => [
                'cursor' => 'c1', 'has_more' => false,
                'changes' => ['lists' => [], 'list_items' => []],
                'deleted' => ['lists' => [], 'list_items' => [], 'economy_transactions' => []],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
            '*/api/v1/households' => Http::response(['data' => []]),
            '*/api/v1/lists*' => Http::response(['data' => []]),
        ]);

        $store = app(LocalStore::class);
        $store->put(LocalStore::LISTS, ['id' => 'list-2', 'name' => 'Compra', 'household_id' => null]);
        $store->put(LocalStore::LIST_ITEMS, ['id' => 'i2', 'list_id' => 'list-2', 'is_checked' => false, 'product_id' => 'p2']);

        $screen = Native::test(Lists::class);
        $texts = [];
        $this->texts($screen->tree(), $texts);
        $pending = array_values(array_filter($texts, fn (string $t): bool => str_contains($t, '1 pendiente')));

        self::assertCount(1, $pending);
        self::assertStringContainsString('Solo para ti · 1 pendiente', $pending[0]);
    }

    public function test_cover_card_subtitle_shows_creator_and_relative_date(): void
    {
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', ['lists']);
        $this->connect();
        Http::fake([
            '*/api/v1/sync/changes*' => Http::response(['data' => [
                'cursor' => 'c1', 'has_more' => false,
                'changes' => ['lists' => [], 'list_items' => []],
                'deleted' => ['lists' => [], 'list_items' => [], 'economy_transactions' => []],
            ]]),
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
            '*/api/v1/households' => Http::response(['data' => []]),
            '*/api/v1/lists*' => Http::response(['data' => []]),
        ]);

        $store = app(LocalStore::class);
        $store->put(LocalStore::LISTS, [
            'id' => 'list-2', 'name' => 'Compra', 'household_id' => null,
            'creator_name' => 'Ana', 'updated_at' => now()->toIso8601String(),
        ]);
        ListPreferences::put('list-2', ['cover' => 'file:///tmp/c.jpg']);

        $screen = Native::test(Lists::class);
        $texts = [];
        $this->texts($screen->tree(), $texts);

        self::assertTrue(
            collect($texts)->contains(fn (string $t): bool => str_contains($t, 'Ana')),
            'cover card must show creator/relative date subtitle',
        );
    }

    public function test_removing_legacy_local_cover_clears_pref(): void
    {
        $this->connect();
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', ['lists']);
        Http::fake([
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
            '*/api/v1/households' => Http::response(['data' => []]),
            '*/api/v1/lists*' => Http::response(['data' => [
                ['id' => 'list-1', 'name' => 'Compra', 'household_id' => null],
            ]]),
        ]);

        ListPreferences::put('list-1', ['cover' => 'file:///tmp/legacy.jpg']);

        $component = Native::test(Lists::class)->tap('edit-list-1');
        $component->call('removeListCover')->call('renameList');

        self::assertSame('', ListPreferences::cover('list-1'));
    }

    public function test_list_create_upload_failure_keeps_local_cover(): void
    {
        $this->connect();
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', ['lists']);
        Http::fake([
            '*/api/v1/lists' => Http::response(['data' => ['id' => 'new-1', 'name' => 'Nueva', 'icon' => 'home']], 201),
            '*/api/v1/lists/new-1' => Http::response(['message' => 'error'], 500),
        ]);

        $directory = storage_path('app/list-covers');
        @mkdir($directory, 0777, true);
        $path = $directory.'/test-cover.jpg';
        file_put_contents($path, 'x');

        try {
            $component = Native::test(\App\NativeComponents\ListCreate::class);
            $component->set('name', 'Nueva')->set('cover', 'file://'.$path)->call('save');

            self::assertNotSame('', \App\Support\ListPreferences::cover('new-1'), 'failed cover upload must keep the local cover');
        } finally {
            @unlink($path);
        }
    }
}
