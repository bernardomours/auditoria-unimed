<?php

namespace Tests\Unit;

use App\Services\Auditoria\Classificador;
use App\Services\Auditoria\LeitorKlingo;
use App\Services\Auditoria\LeitorTabular;
use PHPUnit\Framework\TestCase;

class LeitorTabularTest extends TestCase
{
    private function arquivo(string $conteudo): string
    {
        $caminho = sys_get_temp_dir().'/'.uniqid('tab-', true).'.csv';
        file_put_contents($caminho, $conteudo);

        return $caminho;
    }

    /** CSV do Klingo: separador vírgula e cada célula como ="texto" (fórmula de texto do Excel). */
    private function csvDoKlingo(): string
    {
        $cab = 'Data Atend,Operadora,Paciente,ID Atend,Cod Tuss,Procedimento,Categoria,Especialidade,Qtd,Valor,Profissional,Unidade';
        $linha = array_map(fn (string $v) => '"=""'.$v.'"""', ['06/07/2026', 'UNIMED NATAL', 'ANA EXEMPLO DA SILVA', '900001', '', 'PSICOLOGIA - ABA - SESSAO - CLINICA', 'TERAPIAS', 'PSICOLOGIA', '2', '120,00', 'CARLA MODELO', 'NUCLEO DESENVOLVE – NATAL']);

        return $cab."\r\n".implode(',', $linha)."\r\n";
    }

    public function test_tira_o_involuncro_de_formula_de_texto_do_csv_do_klingo(): void
    {
        $caminho = $this->arquivo($this->csvDoKlingo());
        $tabela = LeitorTabular::ler($caminho);
        @unlink($caminho);

        $l = $tabela['linhas'][0];
        $this->assertSame('06/07/2026', $l['DATA ATEND']);
        $this->assertSame('', $l['COD TUSS']);
        $this->assertSame('120,00', $l['VALOR']);
        $this->assertSame('NUCLEO DESENVOLVE – NATAL', $l['UNIDADE']);
    }

    public function test_o_leitor_do_klingo_entende_o_csv_com_involuncro(): void
    {
        $caminho = $this->arquivo($this->csvDoKlingo());
        $r = (new LeitorKlingo(new Classificador([], [])))->ler($caminho);
        @unlink($caminho);

        $this->assertSame([], $r['avisos']);
        $this->assertCount(1, $r['linhas']);
        $this->assertSame('2026-07-06', $r['linhas'][0]['data']);
        $this->assertSame(2, $r['linhas'][0]['qtd']);
        $this->assertSame(120.0, $r['linhas'][0]['valor']);
        $this->assertSame('900001', $r['linhas'][0]['id_atend']);
    }

    public function test_celula_que_nao_e_formula_de_texto_fica_como_esta(): void
    {
        $caminho = $this->arquivo("a;b\r\n=SOMA(A1);\"=texto\" e mais\r\n");
        $tabela = LeitorTabular::ler($caminho);
        @unlink($caminho);

        $this->assertSame('=SOMA(A1)', $tabela['linhas'][0]['A']);
        $this->assertSame('=texto e mais', $tabela['linhas'][0]['B']);
    }
}
