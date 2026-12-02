<?php

namespace Tests\Support;

/**
 * Monta um PDF de mentira com o mesmo desenho do demonstrativo da Unimed (posições medidas no relatório real), com
 * nomes inventados: tabela de referências clássica, uma página por fluxo FlateDecode e uma célula por comando de texto.
 */
final class PdfDeTeste
{
    private const CENTROS = ['conta' => 298.5, 'guia' => 347.5, 'qtd' => 385.0, 'apr' => 445.5, 'lib' => 494.5, 'glo' => 543.5, 'pro' => 592.5];

    /** @var list<list<string>> comandos de cada página */
    private array $paginas = [];

    private float $y = 0;

    public function __construct(private readonly string $competencia = '09/2026') {}

    public function pagina(): self
    {
        $this->paginas[] = [];
        $this->celula(125, 553.9, 'OPS - Demonstrativo de Produção Geral Glosas - Prestadores', 12);
        $this->celula(344, 533.6, 'Competência', 8);
        $this->celula(412, 533.6, $this->competencia, 8);
        $this->y = 505;

        return $this;
    }

    public function prestador(string $texto = '38000104 - LIMEIRA E CARVALHO INTERVENCAO'): self
    {
        $this->celula(65, 506.8, $texto, 10);
        $this->y = 470;

        return $this;
    }

    public function secao(int $itens, string $nome, string $apr, string $lib, ?string $glo = null): self
    {
        foreach ([[35, "$itens itens"], [103, "[PM] $nome"], [366, 'Apresentado:'], [430, $apr], [517, 'Liberado:'], [562, $lib]] as [$x, $t]) {
            $this->celula($x, $this->y, $t, 10);
        }
        if ($glo !== null) {
            $this->celula(653, $this->y, 'Glosa:', 10);
            $this->celula(687, $this->y, $glo, 10);
        }
        $this->y -= 16;
        foreach ([[36.7, 'Data do'], [165.3, 'Item'], [288.6, 'Conta'], [339.7, 'Guia'], [378, 'Qtd.'], [430, 'Vl Apresent'], [479.5, 'Vl Liberado'], [528, 'Valor Glosa'], [698, 'Beneficiário']] as [$x, $t]) {
            $this->celula($x, $this->y, $t, 7);
        }
        $this->y -= 17;

        return $this;
    }

    public function item(string $data, string $guia, string $apr, string $lib, string $glo, string $nome = 'PESSOA EXEMPLO', int $qtd = 1, string $descricao = '50005529 - PSICOLOGIA - ABA - SESSAO - CLINICA', array $glosas = []): self
    {
        $this->celula(32, $this->y, $data);
        $this->celula(80, $this->y, $descricao);
        $this->centrada('conta', '900'.$guia);
        $this->centrada('guia', $guia);
        $this->centrada('qtd', (string) $qtd);
        $this->celula(404.3, $this->y - 0.9, '100', 8);
        $this->centrada('apr', $apr);
        $this->centrada('lib', $lib);
        $this->centrada('glo', $glo);
        $this->centrada('pro', '0,00');
        $this->celula(626, $this->y, $nome);
        $this->y -= 12;
        foreach ($glosas as $n => $texto) {
            if ($n === 0) {
                $this->celula(95, $this->y, 'Glosas/Ocorrências:');
            }
            $this->celula(171, $this->y, $texto);
            $this->y -= 8;
        }
        $this->y -= 7;

        return $this;
    }

    /** Linha de texto solta, como a continuação de uma glosa no topo da página seguinte. */
    public function continuacao(string $texto): self
    {
        $this->celula(171, $this->y, $texto);
        $this->y -= 10;

        return $this;
    }

    public function totalDaSecao(int $itens, string $apr, string $lib, string $glo = '0,00'): self
    {
        $this->celula(330, $this->y, "Total($itens)");
        $this->centrada('qtd', (string) $itens);
        $this->centrada('apr', $apr);
        $this->centrada('lib', $lib);
        $this->centrada('glo', $glo);
        $this->centrada('pro', '0,00');
        $this->y -= 20;

        return $this;
    }

    public function resumo(int $itens, string $apr, string $lib, string $glo): self
    {
        $this->celula(35, $this->y, 'RESUMO', 10);
        $this->y -= 14;
        foreach ([[60, 'Total'], [330, (string) $itens], [430, $apr], [490, $lib], [560, $glo], [620, '0,00']] as [$x, $t]) {
            $this->celula($x, $this->y, $t, 8);
        }
        $this->y -= 14;

        return $this;
    }

    public function salvar(): string
    {
        $objetos = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $filhos = [];
        $n = 3;
        foreach ($this->paginas as $comandos) {
            $fluxo = gzcompress("BT\n".implode("\n", $comandos)."\nET");
            $objetos[$n] = '<< /Type /Page /Parent 2 0 R /Contents '.($n + 1).' 0 R /MediaBox [0 0 842 595] >>';
            $objetos[$n + 1] = '<< /Filter /FlateDecode /Length '.strlen($fluxo)." >>\nstream\n".$fluxo."\nendstream";
            $filhos[] = "$n 0 R";
            $n += 2;
        }
        $objetos[2] = '<< /Type /Pages /Kids ['.implode(' ', $filhos).'] /Count '.count($filhos).' >>';
        ksort($objetos);

        $pdf = "%PDF-1.5\n";
        $posicoes = [];
        foreach ($objetos as $i => $corpo) {
            $posicoes[$i] = strlen($pdf);
            $pdf .= "$i 0 obj\n$corpo\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 $n\n0000000000 65535 f \n";
        for ($i = 1; $i < $n; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $posicoes[$i]);
        }
        $pdf .= "trailer\n<< /Size $n /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";

        $caminho = sys_get_temp_dir().'/'.uniqid('demo-', true).'.pdf';
        file_put_contents($caminho, $pdf);

        return $caminho;
    }

    private function centrada(string $coluna, string $texto): void
    {
        $pontuacao = substr_count($texto, ',') + substr_count($texto, '.');
        $largura = (0.556 * (strlen($texto) - $pontuacao) + 0.278 * $pontuacao) * 7;
        $this->celula(self::CENTROS[$coluna] - $largura / 2, $this->y, $texto);
    }

    private function celula(float $x, float $y, string $texto, float $corpo = 7): void
    {
        $literal = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], mb_convert_encoding($texto, 'Windows-1252', 'UTF-8'));
        $this->paginas[count($this->paginas) - 1][] = sprintf('1 0 0 1 %.2F %.2F Tm /F1 %s Tf (%s)Tj', $x, $y, $corpo, $literal);
    }
}
