<?php

namespace App\Modules\Payments\Gateways;

use RuntimeException;

/** O provedor recusou o pedido (dados do pagador, valor, credencial): a mensagem vai para o usuário. */
class GatewayRejected extends RuntimeException {}
