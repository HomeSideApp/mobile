<?php

namespace Tests\Unit;

use App\Services\Recipes\CooklangRuns;
use PHPUnit\Framework\TestCase;

/**
 * La app nativa no tiene DOM: el texto de un paso se pinta como un solo texto
 * con runs anidados. Si el parseo se equivoca, el usuario ve `@aceite{250%ml}`
 * — exactamente el bug que esta unidad viene a arreglar.
 */
class CooklangRunsTest extends TestCase
{
    public function test_a_step_without_syntax_is_one_plain_run(): void
    {
        $runs = (new CooklangRuns)->forStep('Mezclar todo y servir.');

        $this->assertCount(1, $runs);
        $this->assertSame('text', $runs[0]['kind']);
        $this->assertSame('Mezclar todo y servir.', $runs[0]['text']);
    }

    public function test_markup_becomes_chips_and_keeps_the_words_between_them(): void
    {
        $runs = (new CooklangRuns)->forStep(
            'Calentar @aceite{2%cucharadas} en la #sartén durante ~precalentar{5 minutos}.'
        );

        $this->assertSame(
            ['text', 'ingredient', 'text', 'cookware', 'text', 'timer', 'text'],
            array_column($runs, 'kind'),
        );

        $this->assertSame('Calentar ', $runs[0]['text']);
        $this->assertSame('aceite 2 cucharadas', $runs[1]['text']);
        $this->assertSame(' en la ', $runs[2]['text']);
        $this->assertSame('sartén', $runs[3]['text']);
        $this->assertSame(' durante ', $runs[4]['text']);
        $this->assertSame('precalentar 5 minutos', $runs[5]['text']);
        $this->assertSame('.', $runs[6]['text']);
    }

    public function test_markup_never_survives_into_the_visible_text(): void
    {
        $runs = (new CooklangRuns)->forStep(
            'Añadir @huevos{6%unidades}(batidos) a la #sartén antiadherente{} y cuajar ~{4%minutos}.'
        );

        $visible = implode('', array_column($runs, 'text'));

        $this->assertStringNotContainsString('{', $visible);
        $this->assertStringNotContainsString('@', $visible);
        $this->assertStringNotContainsString('#', $visible);
        $this->assertStringNotContainsString('~', $visible);
        $this->assertStringContainsString('huevos 6 unidades', $visible);
        $this->assertStringContainsString('cuajar 4 minutos', $visible);
    }

    public function test_fractions_and_missing_units_are_readable(): void
    {
        $runs = (new CooklangRuns)->forStep('Usar @azúcar{1/2%taza} y @sal.');

        $this->assertSame('azúcar 0.5 taza', $runs[1]['text']);
        $this->assertSame('sal', $runs[3]['text']);
    }
}
