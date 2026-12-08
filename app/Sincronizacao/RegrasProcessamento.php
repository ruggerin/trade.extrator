<?php

namespace App\Sincronizacao;

/**
 * Como a etapa processar chama a importação do Winthor (tarefa #529). Modo desligado = a etapa não
 * existe; automatico = roda a cada horus:enviar-pedidos; manual = só horus:processar-pedidos e o
 * botão do painel.
 */
final class RegrasProcessamento
{
    public const DESLIGADO = 'desligado';

    public const AUTOMATICO = 'automatico';

    public const MANUAL = 'manual';

    public function __construct(
        public readonly string $modo = self::DESLIGADO,
        public readonly int $carenciaMin = 2,
        public readonly int $lote = 20,
        public readonly int $tentativas = 3,
    ) {}

    public static function daConfiguracao(): self
    {
        $modo = mb_strtolower(trim((string) config('extrator.pedidos_venda.processar')));

        return new self(
            in_array($modo, [self::AUTOMATICO, self::MANUAL], true) ? $modo : self::DESLIGADO,
            max(0, (int) config('extrator.pedidos_venda.processar_carencia_min')),
            max(1, (int) config('extrator.pedidos_venda.processar_lote')),
            max(1, (int) config('extrator.pedidos_venda.processar_tentativas')),
        );
    }

    public function ligado(): bool
    {
        return $this->modo !== self::DESLIGADO;
    }

    public function automatico(): bool
    {
        return $this->modo === self::AUTOMATICO;
    }
}
