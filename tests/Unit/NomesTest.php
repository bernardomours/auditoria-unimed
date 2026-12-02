<?php

namespace Tests\Unit;

use App\Services\Auditoria\Nomes;
use PHPUnit\Framework\TestCase;

class NomesTest extends TestCase
{
    public function test_nome_truncado_casa_com_o_completo(): void
    {
        $this->assertSame(Nomes::EXATO, Nomes::casaTruncado('ANA ZILDA PEREIRA DE', 'ANA ZILDA PEREIRA DE AMOSTRA LAMBDA'));
    }

    public function test_ignora_preposicoes_dos_dois_lados(): void
    {
        $this->assertSame(Nomes::EXATO, Nomes::casaTruncado('JOAO TESTINO DOS SIGMA', 'JOAO TESTINO SIGMA LAMBDA'));
    }

    public function test_ignora_acento_e_caixa(): void
    {
        $this->assertSame(Nomes::EXATO, Nomes::casaTruncado('Ana Júlia Sá', 'ANA JULIA SA OMEGA'));
    }

    public function test_ultima_palavra_pode_estar_cortada_no_meio(): void
    {
        $this->assertSame(Nomes::EXATO, Nomes::casaTruncado('ANA ZILDA FICTI', 'ANA ZILDA FICTICIO NETO'));
    }

    public function test_uma_letra_trocada_so_casa_como_aproximado(): void
    {
        $this->assertSame(Nomes::APROXIMADO, Nomes::casaTruncado('ELOIZ OTHON FICTICIO ALFA', 'ELOIS OTHON FICTICIO ALFA'));
    }

    public function test_nome_do_meio_abreviado_numa_inicial_casa_como_aproximado(): void
    {
        $this->assertSame(Nomes::APROXIMADO, Nomes::casaTruncado('TADEU AUGUSTO AMOSTRA', 'TADEU AUGUSTO A OMEGA'));
        $this->assertSame(Nomes::APROXIMADO, Nomes::casaTruncado('DAVI RAMIRO TETA BETA', 'DAVI RAMIRO T BETA'));
    }

    public function test_cada_inicial_serve_a_uma_palavra_so(): void
    {
        $this->assertNull(Nomes::casaTruncado('ANA ZULEIDE AMELIA', 'ANA A SILVA'));
    }

    public function test_inicial_de_outra_letra_nao_casa(): void
    {
        $this->assertNull(Nomes::casaTruncado('TADEU AUGUSTO BRAVO', 'TADEU AUGUSTO A OMEGA'));
    }

    public function test_palavra_diferente_nao_casa(): void
    {
        $this->assertNull(Nomes::casaTruncado('ANA ZILDA PEREIRA', 'ANA CAROLINA PEREIRA'));
    }

    public function test_palavra_curta_nao_ganha_tolerancia(): void
    {
        $this->assertNull(Nomes::casaTruncado('ANA LAMBDA', 'ANO LAMBDA'));
    }

    public function test_nome_vazio_nao_casa(): void
    {
        $this->assertNull(Nomes::casaTruncado('', 'ANA LAMBDA'));
        $this->assertNull(Nomes::casaTruncado('ANA LAMBDA', ''));
    }

    public function test_chave_ignora_ordem_de_preposicao_e_caixa(): void
    {
        $this->assertSame(Nomes::chave('Maria da Silva'), Nomes::chave('MARIA  SILVA'));
    }
}
