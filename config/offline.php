<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enfriamiento del drenado que dispara la conexión
    |--------------------------------------------------------------------------
    |
    | Pasar a background y volver, o cambiar de red, puede disparar varios
    | eventos de "volvió la conexión" seguidos. Sin enfriamiento, cada uno
    | lanzaba un push completo contra la API para no cambiar nada: el
    | enfriamiento configurable evita esas sincronizaciones redundantes en
    | ciclos rápidos de background/foreground.
    |
    | Sólo aplica al drenado que dispara la conexión. Los gestos que encolan
    | (tildar un ítem, agregar un producto) drenan siempre: ahí la cola creció
    | por algo que el usuario acaba de hacer.
    |
    */

    'drain_cooldown_seconds' => (int) env('OFFLINE_DRAIN_COOLDOWN', 30),

];
