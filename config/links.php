<?php

/*
 * Sistema de vinculaciones con consentimiento (docs/arquitectura/global/13).
 *
 * Todos los interruptores nacen apagados: con un tipo apagado, los flujos
 * existentes se comportan exactamente como antes. Solo un valor explícitamente
 * verdadero (1, true, on, yes) enciende un tipo; cualquier otro valor lo deja apagado.
 */
return [

    'enabled' => [
        'supervisor_winery' => filter_var(env('LINKS_SUPERVISOR_WINERY_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'supervisor_viticulturist' => filter_var(env('LINKS_SUPERVISOR_VITICULTURIST_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'winery_viticulturist_own' => filter_var(env('LINKS_WINERY_VITICULTURIST_OWN_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'winery_viticulturist_self' => false,
        'winery_viticulturist_do' => filter_var(env('LINKS_WINERY_VITICULTURIST_DO_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'winery_viticulturist_pool' => filter_var(env('LINKS_WINERY_VITICULTURIST_POOL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'viticulturist_viticulturist' => filter_var(env('LINKS_VITICULTURIST_VITICULTURIST_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'expiry_days' => 30,

    'reminder_days' => 7,

    'resend_cooldown_days' => 30,
];
