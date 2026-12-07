<?php

namespace App\Erp\Winthor;

use RuntimeException;

/** Cliente novo do Horus sem um dado que a fila do Winthor exige. Volta ao Horus como ERRO. */
class ClienteIncompleto extends RuntimeException {}
