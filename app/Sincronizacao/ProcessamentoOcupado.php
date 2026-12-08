<?php

namespace App\Sincronizacao;

use RuntimeException;

/** Outra execução (agendador, comando ou painel) está com a trava da etapa processar. */
class ProcessamentoOcupado extends RuntimeException {}
