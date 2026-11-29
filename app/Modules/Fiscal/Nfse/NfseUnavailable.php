<?php

namespace App\Modules\Fiscal\Nfse;

use RuntimeException;

/** A API nacional da NFS-e não respondeu: a DPS não foi recusada, só não foi enviada. */
class NfseUnavailable extends RuntimeException {}
