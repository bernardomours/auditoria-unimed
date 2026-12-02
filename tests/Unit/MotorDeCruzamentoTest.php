<?php

namespace Tests\Unit;

use App\Enums\StatusItem;
use App\Services\Auditoria\MotorDeCruzamento;
use PHPUnit\Framework\TestCase;

class MotorDeCruzamentoTest extends TestCase
{
    private function k(array $o = []): array
    {
        return array_merge([
            'id' => 1, 'data' => '2026-10-20', 'id_atend' => '900', 'paciente' => 'ANA EXEMPLO DA SILVA SANTOS',
            'profissional' => 'CARLA MODELO PEREIRA DE SOUSA', 'classe' => 'ABA_CLINICA', 'qtd' => 3, 'valor' => 180.0,
        ], $o);
    }

    private function r(array $o = []): array
    {
        return array_merge([
            'id' => 1, 'data' => '2026-10-20', 'guia' => '5001', 'beneficiario' => 'ANA EXEMPLO DA SILVA',
            'profissional' => 'CARLA MODELO PEREIRA DE', 'classe' => 'ABA_CLINICA', 'qtd' => 3,
        ], $o);
    }

    /** @return list<array> */
    private function rodar(array $k, array $r, array $opcoes = [], int $prazo = 3): array
    {
        $opcoes += ['periodo_inicio' => '2026-10-01', 'periodo_fim' => '2026-10-31', 'dias_com_arquivo' => ['2026-10-20']];

        return (new MotorDeCruzamento($prazo))->executar($k, $r, $opcoes)['itens'];
    }

    private function statusDe(array $itens): array
    {
        return array_map(fn ($i) => $i['status'], $itens);
    }

    public function test_linha_igual_nos_dois_lados_e_confirmada_e_herda_a_guia(): void
    {
        $itens = $this->rodar([$this->k()], [$this->r()]);

        $this->assertCount(1, $itens);
        $this->assertSame('confirmado', $itens[0]['status']);
        $this->assertSame(['5001'], $itens[0]['guias']);
        $this->assertSame(3, $itens[0]['qtd_unimed']);
        $this->assertFalse($itens[0]['nome_aproximado']);
    }

    public function test_grafia_diferente_confirma_mas_marca_nome_aproximado(): void
    {
        $itens = $this->rodar(
            [$this->k(['paciente' => 'LUIS FELIPE ALVES NETO'])],
            [$this->r(['beneficiario' => 'LUIZ FELIPE ALVES'])],
        );

        $this->assertSame('confirmado', $itens[0]['status']);
        $this->assertTrue($itens[0]['nome_aproximado']);
        $this->assertStringContainsString('Paciente grafado diferente', $itens[0]['motivo']);
    }

    public function test_profissional_com_grafia_diferente_e_dito_no_motivo(): void
    {
        $itens = $this->rodar(
            [$this->k(['profissional' => 'ISABELLA MARTINHO E SILVA'])],
            [$this->r(['profissional' => 'ISABELA MARTINHO E'])],
        );

        $this->assertSame('confirmado', $itens[0]['status']);
        $this->assertTrue($itens[0]['nome_aproximado']);
        $this->assertStringContainsString('Profissional grafado diferente', $itens[0]['motivo']);
        $this->assertStringNotContainsString('Paciente', $itens[0]['motivo']);
    }

    public function test_klingo_sem_par_dentro_do_prazo_fica_pendente(): void
    {
        $itens = $this->rodar([$this->k()], []);

        $this->assertSame('pendente', $itens[0]['status']);
        $this->assertSame(180.0, $itens[0]['valor_diferenca']);
    }

    public function test_klingo_sem_par_depois_do_prazo_e_nao_registrado(): void
    {
        $itens = $this->rodar([$this->k()], [], ['dias_com_arquivo' => ['2026-10-20', '2026-10-23']]);

        $this->assertSame('nao_registrado', $itens[0]['status']);
    }

    public function test_prazo_olha_a_rastreabilidade_posterior_ao_periodo_do_klingo(): void
    {
        $itens = $this->rodar([$this->k()], [], [
            'periodo_fim' => '2026-10-20', 'dias_com_arquivo' => ['2026-10-20'], 'ultimo_dia_rast' => '2026-10-25',
        ]);

        $this->assertSame('nao_registrado', $itens[0]['status']);
    }

    public function test_um_dia_antes_do_fim_do_prazo_ainda_e_pendente(): void
    {
        $itens = $this->rodar([$this->k()], [], ['dias_com_arquivo' => ['2026-10-20', '2026-10-22']]);

        $this->assertSame('pendente', $itens[0]['status']);
    }

    public function test_dia_sem_arquivo_de_rastreabilidade_nao_e_acusado(): void
    {
        $itens = $this->rodar([$this->k(['data' => '2026-10-21'])], [], ['dias_com_arquivo' => ['2026-10-20', '2026-10-25']]);

        $this->assertSame('sem_arquivo', $itens[0]['status']);
    }

    public function test_guia_da_unimed_sem_atendimento_no_klingo(): void
    {
        $itens = $this->rodar([], [$this->r()]);

        $this->assertSame('sem_klingo', $itens[0]['status']);
        $this->assertSame(['5001'], $itens[0]['guias']);
        $this->assertNull($itens[0]['valor_diferenca'], 'sem Klingo no período não há preço de referência');
    }

    public function test_guia_sem_klingo_estima_valor_pelo_preco_da_classe_no_proprio_klingo(): void
    {
        $k = $this->k(['paciente' => 'BIA OUTRA PESSOA', 'qtd' => 2, 'valor' => 120.0, 'profissional' => 'DAVI TESTE', 'id' => 2]);
        $r = $this->r(['qtd' => 4, 'id' => 3, 'guia' => '5003']);
        $itens = $this->rodar([$k], [$this->r(['beneficiario' => 'BIA OUTRA PESSOA', 'profissional' => 'DAVI TESTE', 'qtd' => 2]), $r]);

        $semKlingo = array_values(array_filter($itens, fn ($i) => $i['status'] === 'sem_klingo'));
        $this->assertCount(1, $semKlingo);
        $this->assertSame(-240.0, $semKlingo[0]['valor_diferenca']);
    }

    public function test_quantidade_diferente_gera_diferenca_em_reais(): void
    {
        $itens = $this->rodar([$this->k(['qtd' => 4, 'valor' => 240.0])], [$this->r(['qtd' => 3])]);

        $this->assertSame('qtd_diverge', $itens[0]['status']);
        $this->assertSame(60.0, $itens[0]['valor_diferenca']);
        $this->assertSame(['5001'], $itens[0]['guias']);
    }

    public function test_profissional_diferente(): void
    {
        $itens = $this->rodar([$this->k()], [$this->r(['profissional' => 'EDU OUTRO PROFISSIONAL'])]);

        $this->assertSame('profissional_diferente', $itens[0]['status']);
        $this->assertSame(0.0, $itens[0]['valor_diferenca']);
    }

    public function test_procedimento_diferente_compara_preco_pela_classe(): void
    {
        $k1 = $this->k(['classe' => 'ABA_ESCOLAR', 'qtd' => 4, 'valor' => 272.0]);
        $k2 = $this->k(['id' => 2, 'paciente' => 'FABIO REFERENCIA', 'profissional' => 'GABI REFERENCIA', 'classe' => 'ABA_CLINICA', 'qtd' => 1, 'valor' => 60.0]);
        $r1 = $this->r(['classe' => 'ABA_CLINICA', 'qtd' => 4]);
        $r2 = $this->r(['id' => 2, 'guia' => '5002', 'beneficiario' => 'FABIO REFERENCIA', 'profissional' => 'GABI REFERENCIA', 'classe' => 'ABA_CLINICA', 'qtd' => 1]);
        $itens = $this->rodar([$k1, $k2], [$r1, $r2]);

        $item = array_values(array_filter($itens, fn ($i) => $i['status'] === 'procedimento_diferente'))[0];
        $this->assertSame(272.0 - 4 * 60.0, $item['valor_diferenca']);
    }

    public function test_guias_fracionadas_confirmam_pela_soma(): void
    {
        $itens = $this->rodar(
            [$this->k(['qtd' => 3])],
            [$this->r(['qtd' => 2, 'guia' => '5001']), $this->r(['id' => 2, 'qtd' => 1, 'guia' => '5002'])],
        );

        $this->assertCount(1, $itens);
        $this->assertSame('confirmado', $itens[0]['status']);
        $this->assertSame(['5001', '5002'], $itens[0]['guias']);
        $this->assertSame(3, $itens[0]['qtd_unimed']);
    }

    public function test_duas_linhas_iguais_de_um_paciente_pareiam_um_a_um(): void
    {
        $itens = $this->rodar(
            [$this->k(['id' => 1, 'qtd' => 2, 'valor' => 120.0]), $this->k(['id' => 2, 'qtd' => 2, 'valor' => 120.0])],
            [$this->r(['id' => 1, 'qtd' => 2, 'guia' => '5001']), $this->r(['id' => 2, 'qtd' => 2, 'guia' => '5002'])],
        );

        $this->assertSame(['confirmado', 'confirmado'], $this->statusDe($itens));
        $this->assertSame([['5001'], ['5002']], array_column($itens, 'guias'));
    }

    public function test_nome_truncado_que_serve_a_dois_pacientes_e_indeterminado_nunca_escolhido(): void
    {
        $k1 = $this->k(['id' => 1, 'paciente' => 'GABRIEL DOS SANTOS ARAUJO']);
        $k2 = $this->k(['id' => 2, 'paciente' => 'GABRIEL DOS SANTOS MATA']);
        $r = $this->r(['beneficiario' => 'GABRIEL DOS SANTOS']);

        $itens = $this->rodar([$k1, $k2], [$r]);

        $this->assertSame(['indeterminado', 'indeterminado'], $this->statusDe($itens));
        $this->assertNotContains('confirmado', $this->statusDe($itens));
    }

    public function test_profissional_desempata_dois_pacientes_de_nome_parecido(): void
    {
        $k1 = $this->k(['id' => 1, 'paciente' => 'GABRIEL DOS SANTOS ARAUJO', 'profissional' => 'HELENA ALFA SOUZA']);
        $k2 = $this->k(['id' => 2, 'paciente' => 'GABRIEL DOS SANTOS MATA', 'profissional' => 'IGOR BETA LIMA']);
        $r1 = $this->r(['id' => 1, 'guia' => '5001', 'beneficiario' => 'GABRIEL DOS SANTOS', 'profissional' => 'HELENA ALFA']);
        $r2 = $this->r(['id' => 2, 'guia' => '5002', 'beneficiario' => 'GABRIEL DOS SANTOS', 'profissional' => 'IGOR BETA']);

        $itens = $this->rodar([$k1, $k2], [$r1, $r2]);

        $this->assertSame(['confirmado', 'confirmado'], $this->statusDe($itens));
        $this->assertSame([['5001'], ['5002']], array_column($itens, 'guias'));
    }

    public function test_guia_fora_do_periodo_do_klingo_e_ignorada(): void
    {
        $itens = $this->rodar([$this->k()], [$this->r(['id' => 2, 'data' => '2026-09-30', 'guia' => '4000'])]);

        $this->assertSame(['pendente'], $this->statusDe($itens));
    }

    public function test_classe_sem_mapeamento_nunca_casa(): void
    {
        $itens = $this->rodar(
            [$this->k(['classe' => 'DESC:FONO-NOVO'])],
            [$this->r(['classe' => 'DESC:50009999'])],
        );

        $this->assertNotContains('confirmado', $this->statusDe($itens));
    }

    public function test_alerta_de_tempo_da_guia_acompanha_o_item(): void
    {
        $itens = $this->rodar([$this->k()], [$this->r(['alerta_tempo' => true, 'duracao_min' => 100, 'duracao_esperada_min' => 180])]);

        $this->assertTrue($itens[0]['alerta_tempo']);
        $this->assertSame(100, $itens[0]['duracao_min']);
        $this->assertSame(180, $itens[0]['duracao_esperada_min']);
    }

    public function test_resultado_nao_depende_da_ordem_das_linhas(): void
    {
        $k = [$this->k(['id' => 1]), $this->k(['id' => 2, 'paciente' => 'BIA TESTE LIMA', 'profissional' => 'DUDA PROVA', 'qtd' => 1, 'valor' => 60.0])];
        $r = [$this->r(['id' => 1]), $this->r(['id' => 2, 'guia' => '5002', 'beneficiario' => 'BIA TESTE LIMA', 'profissional' => 'DUDA PROVA', 'qtd' => 1])];

        $a = $this->rodar($k, $r);
        $b = $this->rodar(array_reverse($k), array_reverse($r));

        $this->assertSame(['confirmado', 'confirmado'], $this->statusDe($a));
        $this->assertSame(['confirmado', 'confirmado'], $this->statusDe($b));
    }

    public function test_resultado_e_identico_com_as_linhas_embaralhadas_inclusive_guias_gemeas(): void
    {
        // Um atendimento no Klingo e DUAS guias iguais na Unimed: qual guia pareia não pode depender da ordem.
        $k = [$this->k(['id' => 1, 'qtd' => 1, 'valor' => 60.0])];
        $r = [$this->r(['id' => 1, 'guia' => '5002', 'qtd' => 1]), $this->r(['id' => 2, 'guia' => '5001', 'qtd' => 1])];

        $base = $this->rodar($k, $r);
        foreach ([[0, 1], [1, 0]] as [$a, $b]) {
            $outro = $this->rodar($k, [$r[$a], $r[$b]]);
            $this->assertSame(array_column($base, 'guias', 'status'), array_column($outro, 'guias', 'status'));
        }
        $this->assertSame(['confirmado', 'sem_klingo'], $this->statusDe($base));
        $this->assertSame(['5001'], $base[0]['guias'], 'pareia sempre a menor guia');
        $this->assertStringContainsString('possível guia duplicada', $base[1]['motivo']);
    }

    public function test_guia_de_dia_que_o_klingo_nao_cobre_entre_dois_exports_e_ignorada(): void
    {
        $k = [$this->k(['id' => 1]), $this->k(['id' => 2, 'data' => '2026-10-27', 'paciente' => 'BIA TESTE LIMA', 'profissional' => 'DUDA PROVA'])];
        $r = [
            $this->r(['id' => 1, 'guia' => '5001']),
            $this->r(['id' => 2, 'guia' => '5099', 'data' => '2026-10-22', 'beneficiario' => 'FULANO DE TAL', 'profissional' => 'QUALQUER UM']),
        ];

        $itens = $this->rodar($k, $r, [
            'dias_com_arquivo' => ['2026-10-20', '2026-10-22', '2026-10-27'],
            'intervalos' => [['2026-10-20', '2026-10-20'], ['2026-10-27', '2026-10-27']],
        ]);

        $this->assertNotContains('sem_klingo', $this->statusDe($itens), 'dia 22 não tem export do Klingo');
        $this->assertNotContains('5099', array_merge(...array_column($itens, 'guias')));
    }

    public function test_valor_klingo_do_item_e_preservado(): void
    {
        $this->assertSame(StatusItem::Confirmado->value, $this->rodar([$this->k()], [$this->r()])[0]['status']);
        $this->assertSame(180.0, $this->rodar([$this->k()], [$this->r()])[0]['valor_klingo']);
    }
}
