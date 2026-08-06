<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Credenciais da API
    |--------------------------------------------------------------------------
    |
    | A appkey fica na tela de integração do app, em Apps → Integração.
    |
    */

    'authkey' => env('PAINELZAP_AUTHKEY'),

    'appkey' => env('PAINELZAP_APPKEY'),

    /*
    |--------------------------------------------------------------------------
    | Endereço da API
    |--------------------------------------------------------------------------
    |
    | Troque apenas se você roda uma instância própria do painel.
    |
    */

    'base_url' => env('PAINELZAP_BASE_URL', 'https://painelzap.com'),

    'timeout' => env('PAINELZAP_TIMEOUT', 30),

    /*
    |--------------------------------------------------------------------------
    | Segredo do webhook
    |--------------------------------------------------------------------------
    |
    | Mostrado na tela do dispositivo, depois de salvar a URL. É o que o
    | middleware `painelzap.webhook` usa para conferir a assinatura.
    |
    */

    'webhook_secret' => env('PAINELZAP_WEBHOOK_SECRET'),

];
