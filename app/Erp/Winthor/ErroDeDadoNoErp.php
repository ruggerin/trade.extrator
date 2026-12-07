<?php

namespace App\Erp\Winthor;

use RuntimeException;

/**
 * O Winthor recusou o dado de um registro (coluna obrigatória vazia, valor grande demais...). Só
 * aquele registro volta ao Horus como ERRO; a etapa segue com os outros.
 */
class ErroDeDadoNoErp extends RuntimeException {}
