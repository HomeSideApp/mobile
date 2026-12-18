<?php

namespace Tests\Feature;

use App\NativeComponents\Lists;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Native\Mobile\Testing\Native;
use Tests\Concerns\InteractsWithHomeside;
use Tests\TestCase;

final class ListsPilotProgressTest extends TestCase
{
    use InteractsWithHomeside;
    use RefreshDatabase;

    public function test_lists_pilot_hides_the_progress_block(): void
    {
        config()->set('homeside-ui.pilot.all', false);
        config()->set('homeside-ui.pilot.screens', ['lists']);

        $this->connect();
        Http::fake([
            '*/api/v1/me' => Http::response(['data' => $this->me(['active_household_id' => null])]),
            '*/api/v1/households' => Http::response(['data' => []]),
            '*/api/v1/lists*' => Http::response(['data' => [
                ['id' => 'list-1', 'name' => 'Compra piloto', 'household_id' => null, 'household' => null],
            ]]),
        ]);

        Native::test(Lists::class)
            ->assertSee('Compra piloto')
            ->assertDontSee('Lista vacía')
            ->assertDontSee('0%')
            ->assertDontSee('comprados');
    }
}
