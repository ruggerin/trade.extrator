<?php

namespace App\Sincronizacao;

use RuntimeException;

/**
 * Etapa "acompanhamento" terminou com pedidos sem leitura no Winthor (docs/141). A mensagem já vem
 * sem os detalhes do driver (só o código ORA-), então pode ir inteira para a tela e o log.
 */
class AcompanhamentoIncompleto extends RuntimeException {}
