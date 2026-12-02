<?php

namespace Tests\Unit;

use App\Services\Auditoria\Nomes;
use PHPUnit\Framework\TestCase;

class NomesTest extends TestCase
{
    public function test_nome_truncado_casa_com_o_completo(): void
    {
        $this->assertSame(Nomes::EXATO, Nomes::casaTruncado('ANA BEATRIZ PEREIRA DE', 'ANA BEATRIZ PEREIRA DE ALMEIDA LIMA'));
    }

    public function test_ignora_preposicoes_dos_dois_lados(): void
    {
        $this->assertSame(Nomes::EXATO, Nomes::casaTruncado('JOAO PEDRO DOS SANTOS', 'JOAO PEDRO SANTOS LIMA'));
    }

    public function test_ignora_acento_e_caixa(): void
    {
        $this->assertSame(Nomes::EXATO, Nomes::casaTruncado('Ana Júlia Sá', 'ANA JULIA SA OLIVEIRA'));
    }

    public function test_ultima_palavra_pode_estar_cortada_no_meio(): void
    {
        $this->assertSame(Nomes::EXATO, Nomes::casaTruncado('ANA BEATRIZ FEITO', 'ANA BEATRIZ FEITOSA NETO'));
    }

    public function test_uma_letra_trocada_so_casa_como_aproximado(): void
    {
        $this->assertSame(Nomes::APROXIMADO, Nomes::casaTruncado('LUIZ FELIPE FERREIRA ALVES', 'LUIS FELIPE FERREIRA ALVES'));
    }

    public function test_nome_do_meio_abreviado_numa_inicial_casa_como_aproximado(): void
    {
        $this->assertSame(Nomes::APROXIMADO, Nomes::casaTruncado('ICARO LEONARDO ARAUJO', 'ICARO LEONARDO A OLIVEIRA'));
        $this->assertSame(Nomes::APROXIMADO, Nomes::casaTruncado('PEDRO NICOLAS TORRES BRITO', 'PEDRO NICOLAS T BRITO'));
    }

    public function test_cada_inicial_serve_a_uma_palavra_so(): void
    {
        $this->assertNull(Nomes::casaTruncado('ANA ALICE AMELIA', 'ANA A SILVA'));
    }

    public function test_inicial_de_outra_letra_nao_casa(): void
    {
        $this->assertNull(Nomes::casaTruncado('ICARO LEONARDO BRANDAO', 'ICARO LEONARDO A OLIVEIRA'));
    }

    public function test_palavra_diferente_nao_casa(): void
    {
        $this->assertNull(Nomes::casaTruncado('ANA BEATRIZ PEREIRA', 'ANA CAROLINA PEREIRA'));
    }

    public function test_palavra_curta_nao_ganha_tolerancia(): void
    {
        $this->assertNull(Nomes::casaTruncado('ANA LIMA', 'ANO LIMA'));
    }

    public function test_nome_vazio_nao_casa(): void
    {
        $this->assertNull(Nomes::casaTruncado('', 'ANA LIMA'));
        $this->assertNull(Nomes::casaTruncado('ANA LIMA', ''));
    }

    public function test_chave_ignora_ordem_de_preposicao_e_caixa(): void
    {
        $this->assertSame(Nomes::chave('Maria da Silva'), Nomes::chave('MARIA  SILVA'));
    }
}
