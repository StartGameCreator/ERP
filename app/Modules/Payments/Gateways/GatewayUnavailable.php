<?php

namespace App\Modules\Payments\Gateways;

use RuntimeException;

/** O provedor não respondeu (rede, tempo, erro 5xx): nada foi recusado, tente de novo. */
class GatewayUnavailable extends RuntimeException {}
