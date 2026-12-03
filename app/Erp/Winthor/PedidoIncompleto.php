<?php

namespace App\Erp\Winthor;

use RuntimeException;

/** Pedido do Horus sem um dado que o Winthor exige. Volta ao Horus como ERRO, com a mensagem. */
class PedidoIncompleto extends RuntimeException {}
