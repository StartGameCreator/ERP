<?php

/*
| Integração com o marketplace Lojas da Quebrada: o ERP é o sistema oficial de cada loja.
| Cada loja do marketplace vira uma empresa aqui, criada automaticamente pela chave de provisionamento.
*/
return [
    'name' => env('MARKETPLACE_NAME', 'Lojas da Quebrada'),

    // Chave compartilhada SÓ entre os dois servidores (nunca no navegador). Vazia = provisionamento desligado.
    'provision_key' => env('MARKETPLACE_PROVISION_KEY', ''),

    // Revendedor dono das empresas criadas pelo marketplace (precisa existir e estar ativo).
    'reseller_id' => env('MARKETPLACE_RESELLER_ID'),

    // Módulos liberados para as empresas do marketplace. O fiscal entra por empresa quando ela tiver o cadastro
    // fiscal pronto (regime, UF, certificado): com ele ligado, pedidos só confirmam com a tributação completa.
    'modules' => array_values(array_filter(array_map('trim', explode(',', (string) env('MARKETPLACE_MODULES', 'estoque,financeiro'))))),

    // Hosts aceitos para o webhook de volta ao marketplace (vazio = qualquer https).
    'webhook_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('MARKETPLACE_WEBHOOK_HOSTS', ''))))),

    // Só para testes locais entre os dois sistemas: aceita aviso em http (produção: sempre https).
    'allow_http_webhook' => (bool) env('MARKETPLACE_ALLOW_HTTP_WEBHOOK', false),

    // Espera antes de avisar o marketplace (junta várias alterações de estoque num único aviso).
    'notify_delay_seconds' => (int) env('MARKETPLACE_NOTIFY_DELAY', 15),
];
