<?php

namespace App\Erp;

/**
 * "Completar pelo ERP" do admin do Horus (docs/165): um cliente do ERP pelo código, já com os nomes
 * de campo do `PUT /lojas` (docs/165 §5.1). Só leitura. Outro ERP = outra implementação, com o
 * vínculo trocado no AppServiceProvider, como a FonteErp.
 */
interface ConsultaLojaErp
{
    /**
     * @return array<string, mixed>|null os campos do §5.1 que o ERP tem (vazio fica fora); null = não encontrado
     */
    public function consultar(string $codigo): ?array;
}
