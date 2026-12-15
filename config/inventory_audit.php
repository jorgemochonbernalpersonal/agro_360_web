<?php

/*
| Perfil "isolated" de la auditoría histórica de existencias (AUD-STOCK-02A).
| Desactivado por defecto. La conexión dedicada se define en config/database.php
| (`inventory_audit`) con variables INVENTORY_AUDIT_DB_* propias: nunca hereda DB_*.
*/
return [
    'enabled' => (bool) env('INVENTORY_AUDIT_ENABLED', false),

    // Destinos autorizados, separados por comas, con el formato host:puerto/base_de_datos/usuario.
    'allowed_targets' => array_values(array_filter(array_map('trim', explode(',', (string) env('INVENTORY_AUDIT_ALLOWED_TARGETS', ''))))),
];
