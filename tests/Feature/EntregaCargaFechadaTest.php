<?php

namespace Tests\Feature;

use App\Erp\Winthor\WinthorFonte;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * Critério de entregue (ERP_ENTREGA_CRITERIO). Sem a variável (ou `previsao`), a rota entregas usa o
 * entregas.sql de antes (PCPEDC.DTENTREGA, a previsão). Com `carga_fechada`, usa o
 * entregas-carga-fechada.sql: só o pedido cuja carga fechou (PCCARREG.DTFECHA), com a data e hora do
 * fechamento. Caso do pedido 374011009, avisado como entregue com a carga ainda aberta.
 */
class EntregaCargaFechadaTest extends TestCase
{
    private const VARIAVEL = 'ERP_ENTREGA_CRITERIO';

    protected function tearDown(): void
    {
        $this->criterio(null);
        parent::tearDown();
    }

    private function criterio(?string $valor): void
    {
        if ($valor === null) {
            unset($_ENV[self::VARIAVEL], $_SERVER[self::VARIAVEL]);
            putenv(self::VARIAVEL);
        } else {
            $_ENV[self::VARIAVEL] = $_SERVER[self::VARIAVEL] = $valor;
            putenv(self::VARIAVEL.'='.$valor);
        }
        config(['extrator' => require config_path('extrator.php')]);
    }

    private function fonte(): WinthorFonte
    {
        return new WinthorFonte(resource_path('sql/winthor'), 'winthor', ['primeira_carga' => '2026-01-01']);
    }

    public function test_sem_a_variavel_continua_a_previsao(): void
    {
        $this->criterio(null);

        $this->assertSame('entregas', config('extrator.rotas.entregas.consulta'));
        $this->assertStringContainsString('C.DTENTREGA   AS DATA_ENTREGA', $this->fonte()->consulta('entregas'));
    }

    public function test_previsao_explicita_usa_a_consulta_de_antes(): void
    {
        $this->criterio('previsao');

        $this->assertSame('entregas', config('extrator.rotas.entregas.consulta'));
    }

    public function test_carga_fechada_so_da_entregue_com_a_carga_fechada(): void
    {
        $this->criterio('carga_fechada');

        $this->assertSame('entregas-carga-fechada', config('extrator.rotas.entregas.consulta'));
        $sql = $this->fonte()->consulta('entregas-carga-fechada');
        $this->assertStringContainsString('JOIN PCCARREG K ON K.NUMCAR = C.NUMCAR', $sql);
        $this->assertStringContainsString('K.DTFECHA IS NOT NULL', $sql);
        // A previsão não pode ser a data da entrega.
        $this->assertStringNotContainsString('C.DTENTREGA', $sql);
        // Comentários de linha saem antes de ir ao Oracle.
        $this->assertStringNotContainsString('--', $sql);
    }

    public function test_carga_fechada_recebe_a_marca_e_a_primeira_carga(): void
    {
        $fonte = $this->fonte();
        $sql = $fonte->consulta('entregas-carga-fechada');

        $binds = $fonte->binds($sql, Carbon::create(2026, 12, 23, 10, 0, 0));

        $this->assertSame(['desde' => '2026-12-23 10:00:00', 'primeira_carga' => '2026-01-01'], $binds);
    }
}
