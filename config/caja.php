<?php

return [
    // URL de Caja, por ejemplo https://caja.swserver.link
    'url' => env('CAJA_URL'),

    // Slug del sistema en Caja y su secreto para firmar.
    'system' => env('CAJA_SYSTEM'),
    'secret' => env('CAJA_SECRET'),

    // Durante un cambio de secreto: el anterior, para seguir aceptando avisos
    // firmados con él. Se quita al terminar el cambio.
    'previous_secret' => env('CAJA_PREVIOUS_SECRET'),

    // Ruta (con query) del callback_url registrado en Caja. Solo hace falta si un
    // proxy reescribe la ruta antes de llegar a Laravel; si no, se usa la que llega.
    'callback_path' => env('CAJA_CALLBACK_PATH'),

    // IPs o rangos CIDR desde donde se aceptan avisos (la IP del VPS de Caja),
    // separados por coma. Vacío = cualquier IP (la firma se revisa siempre).
    'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('CAJA_ALLOWED_IPS', ''))))),

    'timeout' => (float) env('CAJA_TIMEOUT', 15),
];
