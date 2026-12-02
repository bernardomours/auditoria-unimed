<?php

namespace Tests\Unit;

use App\Services\Auditoria\ConferenciaDeContas;
use App\Services\Auditoria\MotorDeCruzamento;
use PHPUnit\Framework\TestCase;

class ConferenciaDeContasTest extends TestCase
{
    private function k(int $id, string $paciente, string $prof, int $qtd, string $classe = 'ABA_CLINICA'): array
    {
        return ['id' => $id, 'data' => '2026-10-20', 'id_atend' => (string) $id, 'paciente' => $paciente, 'profissional' => $prof, 'classe' => $classe, 'qtd' => $qtd, 'valor' => $qtd * 60.0];
    }

    private function r(int $id, string $guia, string $benef, string $prof, int $qtd, string $classe = 'ABA_CLINICA'): array
    {
        return ['id' => $id, 'data' => '2026-10-20', 'guia' => $guia, 'beneficiario' => $benef, 'profissional' => $prof, 'classe' => $classe, 'qtd' => $qtd];
    }

    /** Um dia misturando todos os desfechos possíveis, inclusive ambiguidade e guias fracionadas. */
    private function cenario(): array
    {
        $k = [
            $this->k(1, 'ANA EXEMPLO DA SILVA SIGMA', 'CARLA MODELO PEREIRA DE SOUSA', 3),
            $this->k(2, 'BIA TESTE LAMBDA', 'DUDA PROVA', 2),
            $this->k(3, 'CAIO FRACIONADO PEREIRA', 'ELZA BASE', 3),
            $this->k(4, 'HEITOR DOS SIGMA AMOSTRA', 'HELENA ALFA SOUZA', 1),
            $this->k(5, 'HEITOR DOS SIGMA MODELO', 'HELENA ALFA SOUZA', 1),
            $this->k(6, 'DANI SEM GUIA', 'FABIO NADA', 2),
            $this->k(7, 'EDU QUANTIDADE', 'GABI QTD', 4),
        ];
        $r = [
            $this->r(1, '5001', 'ANA EXEMPLO DA SILVA', 'CARLA MODELO PEREIRA DE', 3),
            $this->r(2, '5002', 'BIA TESTE LAMBDA', 'OUTRO PROFISSIONAL', 2),
            $this->r(3, '5003', 'CAIO FRACIONADO PEREIRA', 'ELZA BASE', 2),
            $this->r(4, '5004', 'CAIO FRACIONADO PEREIRA', 'ELZA BASE', 1),
            $this->r(5, '5005', 'HEITOR DOS SIGMA', 'HELENA ALFA', 1),
            $this->r(6, '5006', 'SO UNIMED PESSOA', 'QUALQUER UM', 2),
            $this->r(7, '5007', 'EDU QUANTIDADE', 'GABI QTD', 3),
        ];

        return [$k, $r];
    }

    private function itens(array $k, array $r): array
    {
        return (new MotorDeCruzamento(3))->executar($k, $r, ['periodo_inicio' => '2026-10-01', 'periodo_fim' => '2026-10-31', 'dias_com_arquivo' => ['2026-10-20']])['itens'];
    }

    public function test_motor_com_todos_os_desfechos_fecha_as_contas(): void
    {
        [$k, $r] = $this->cenario();
        $itens = $this->itens($k, $r);

        $status = array_unique(array_column($itens, 'status'));
        foreach (['confirmado', 'profissional_diferente', 'qtd_diverge', 'indeterminado', 'pendente', 'sem_klingo'] as $esperado) {
            $this->assertContains($esperado, $status, "o cenário precisa exercitar $esperado");
        }

        $contas = ConferenciaDeContas::verificar($k, $r, $itens);
        $this->assertCount(5, $contas);
        $this->assertTrue(ConferenciaDeContas::todasBatem($contas), json_encode($contas));
    }

    public function test_atendimento_que_sumiu_reprova(): void
    {
        [$k, $r] = $this->cenario();
        $itens = $this->itens($k, $r);
        array_shift($itens);

        $contas = ConferenciaDeContas::verificar($k, $r, $itens);

        $this->assertFalse(ConferenciaDeContas::todasBatem($contas));
        $this->assertFalse($contas[0]['ok']);
        $this->assertFalse($contas[1]['ok']);
    }

    public function test_atendimento_contado_duas_vezes_reprova(): void
    {
        [$k, $r] = $this->cenario();
        $itens = $this->itens($k, $r);
        $itens[] = $itens[0];

        $this->assertFalse(ConferenciaDeContas::todasBatem(ConferenciaDeContas::verificar($k, $r, $itens)));
    }

    public function test_guia_perdida_reprova_e_diz_qual(): void
    {
        [$k, $r] = $this->cenario();
        $itens = $this->itens($k, $r);
        $itens = array_values(array_filter($itens, fn ($i) => $i['status'] !== 'sem_klingo'));

        $contas = ConferenciaDeContas::verificar($k, $r, $itens);

        $this->assertFalse($contas[3]['ok']);
        $this->assertStringContainsString('5006', (string) $contas[3]['detalhe']);
        $this->assertFalse($contas[4]['ok']);
    }

    public function test_valor_adulterado_reprova(): void
    {
        [$k, $r] = $this->cenario();
        $itens = $this->itens($k, $r);
        $itens[0]['valor_klingo'] += 0.01;

        $contas = ConferenciaDeContas::verificar($k, $r, $itens);

        $this->assertFalse($contas[2]['ok']);
    }

    public function test_entrada_vazia_fecha(): void
    {
        $this->assertTrue(ConferenciaDeContas::todasBatem(ConferenciaDeContas::verificar([], [], [])));
    }
}
