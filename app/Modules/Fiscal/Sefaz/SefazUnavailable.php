<?php

namespace App\Modules\Fiscal\Sefaz;

use RuntimeException;

/** A SEFAZ não respondeu (fora do ar, tempo esgotado, falha de rede/TLS): a nota não foi recusada, só não foi enviada. */
class SefazUnavailable extends RuntimeException {}
