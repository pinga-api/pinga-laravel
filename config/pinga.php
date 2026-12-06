<?php

return [
    /*
    | API key da Pinga. Nunca commite a chave: defina PINGA_API_KEY no .env.
    | Sem valor aqui, o SDK também lê PINGA_API_KEY do ambiente.
    */
    'api_key' => env('PINGA_API_KEY'),

    /*
    | URL base da API. Troque só para apontar a uma stack local ou de testes.
    */
    'base_url' => env('PINGA_BASE_URL', 'https://api.pinga.api.br'),

    /*
    | Tempo máximo de cada tentativa (segundos) e número de retentativas automáticas
    | (429, 5xx e erro de rede, sempre com a mesma Idempotency-Key).
    */
    'timeout' => (float) env('PINGA_TIMEOUT', 30),
    'max_retries' => (int) env('PINGA_MAX_RETRIES', 2),
];
