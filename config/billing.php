<?php

return [
    'engine_flows' => array_values(array_filter(array_map('trim', explode(',', (string) env('BILLING_ENGINE_FLOWS', ''))))),
];
