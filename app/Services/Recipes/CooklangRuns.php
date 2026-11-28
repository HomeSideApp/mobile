<?php

namespace App\Services\Recipes;

use HomeSide\Cooklang\CooklangParser;

/**
 * Convierte el texto Cooklang de un paso en tramos listos para pintar.
 *
 * La app nativa no tiene DOM ni JS: el detalle y el modo cocina componen un
 * solo texto con runs anidados, así que el trabajo de partir la frase en
 * "texto plano" y "chips" se hace acá y la vista sólo recorre.
 *
 * Las clases viven acá y no en el Blade porque un run anidado no admite lógica
 * propia sin romper el slot: cada tramo ya sale con lo que necesita para
 * pintarse.
 */
final class CooklangRuns
{
    private const CHIP_CLASSES = [
        'ingredient' => 'font-semibold text-theme-primary',
        'cookware' => 'italic text-theme-on-surface-variant',
        'timer' => 'font-semibold text-theme-on-surface',
        'recipe' => 'font-semibold text-theme-primary underline',
    ];

    public function __construct(private readonly CooklangParser $parser = new CooklangParser) {}

    /**
     * @return list<array{kind: string, text: string, class: string}>
     */
    public function forStep(string $text): array
    {
        if (! $this->parser->hasCooklangSyntax($text)) {
            return [['kind' => 'text', 'text' => $text, 'class' => '']];
        }

        $runs = [];
        $cursor = 0;

        foreach ($this->parser->parseSegments($text) as $segment) {
            $plain = substr($text, $cursor, $segment['start'] - $cursor);

            if ($plain !== '') {
                $runs[] = ['kind' => 'text', 'text' => $plain, 'class' => ''];
            }

            $runs[] = [
                'kind' => $segment['type'],
                'text' => $this->label($segment),
                'class' => self::CHIP_CLASSES[$segment['type']] ?? '',
            ];

            $cursor = $segment['end'];
        }

        $tail = substr($text, $cursor);

        if ($tail !== '') {
            $runs[] = ['kind' => 'text', 'text' => $tail, 'class' => ''];
        }

        return $runs;
    }

    /**
     * El nombre del paso, con la cantidad cuando el texto la trae y el tiempo
     * cuando se trata de un timer: es lo que el lector necesita ver, no la
     * sintaxis.
     *
     * @param  array{type: string, content: string, quantity: ?float, unit: ?string, duration_raw: ?string}  $segment
     */
    private function label(array $segment): string
    {
        if ($segment['type'] === 'timer') {
            // El tiempo puede venir como `{5 minutos}` o como `{4%minutos}`:
            // el `%` es el separador de Cooklang, no parte del texto.
            $duration = trim((string) preg_replace('/\s+/', ' ', str_replace('%', ' ', (string) ($segment['duration_raw'] ?? ''))));

            return $segment['content'] === ''
                ? $duration
                : trim($segment['content'].' '.$duration);
        }

        $amount = $this->amount($segment['quantity'], $segment['unit']);

        return $amount === '' ? $segment['content'] : $segment['content'].' '.$amount;
    }

    private function amount(?float $quantity, ?string $unit): string
    {
        if ($quantity === null) {
            return (string) ($unit ?? '');
        }

        $number = rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.');

        return trim($number.' '.($unit ?? ''));
    }
}
