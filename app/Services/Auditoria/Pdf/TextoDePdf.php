<?php

namespace App\Services\Auditoria\Pdf;

use App\Services\Auditoria\ArquivoInvalido;
use Generator;

/**
 * Lê o texto posicionado de um PDF simples, página por página, sem biblioteca externa. Serve para o que o
 * demonstrativo da Unimed é (JasperReports + OpenPDF): tabela de referências clássica, conteúdo em FlateDecode,
 * fontes WinAnsi e cada célula num comando de texto com posição absoluta. Qualquer coisa fora disso é recusada com
 * mensagem, nunca lida pela metade. Quem garante o resultado é a conferência dos totais em PdfDemonstrativo.
 */
final class TextoDePdf
{
    private string $pdf;

    /** @var array<int, int> número do objeto => posição no arquivo */
    private array $posicoes = [];

    private int $raiz = 0;

    public function __construct(string $caminho)
    {
        $conteudo = @file_get_contents($caminho);
        if ($conteudo === false || ! str_starts_with($conteudo, '%PDF')) {
            throw new ArquivoInvalido('O arquivo não é um PDF legível.');
        }
        $this->pdf = $conteudo;
        $this->lerReferencias();
    }

    /**
     * @return Generator<int, list<array{x: float, y: float, corpo: float, texto: string}>> número da página => células
     */
    public function paginas(): Generator
    {
        if (! preg_match('/\/Pages\s+(\d+)\s+\d+\s+R/', $this->dicionario($this->raiz), $m)) {
            throw $this->naoSeiLer('sem árvore de páginas');
        }
        $numero = 0;
        $fila = [(int) $m[1]];
        $vistos = [];
        while ($fila !== []) {
            $obj = array_shift($fila);
            if (isset($vistos[$obj])) {
                continue;
            }
            $vistos[$obj] = true;
            $dic = $this->dicionario($obj);
            if (preg_match('/\/Kids\s*\[(.*?)\]/s', $dic, $k)) {
                preg_match_all('/(\d+)\s+\d+\s+R/', $k[1], $filhos);
                array_unshift($fila, ...array_map('intval', $filhos[1]));

                continue;
            }
            if (! preg_match('/\/Type\s*\/Page(?![A-Za-z])/', $dic)) {
                continue;
            }
            $texto = '';
            if (preg_match('/\/Contents\s*\[(.*?)\]/s', $dic, $c) || preg_match('/\/Contents\s+(\d+\s+\d+\s+R)/', $dic, $c)) {
                preg_match_all('/(\d+)\s+\d+\s+R/', $c[1], $partes);
                foreach ($partes[1] as $parte) {
                    $texto .= $this->fluxo((int) $parte)."\n";
                }
            }

            yield ++$numero => $this->celulas($texto);
        }
        if ($numero === 0) {
            throw $this->naoSeiLer('nenhuma página encontrada');
        }
    }

    private function lerReferencias(): void
    {
        if (! preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', substr($this->pdf, -1200), $m)) {
            throw $this->naoSeiLer('fim do arquivo incompleto (download cortado?)');
        }
        $pos = (int) $m[1];
        $visitadas = [];
        while (! isset($visitadas[$pos])) {
            $visitadas[$pos] = true;
            $trailer = strpos($this->pdf, 'trailer', $pos);
            if (substr($this->pdf, $pos, 4) !== 'xref' || $trailer === false) {
                throw $this->naoSeiLer('tabela de referências comprimida ou deslocada');
            }
            preg_match_all('/^(\d+) (\d+)\s*?$|^(\d{10}) (\d{5}) ([nf])\s*?$/m', substr($this->pdf, $pos + 4, $trailer - $pos - 4), $linhas, PREG_SET_ORDER);
            $n = 0;
            foreach ($linhas as $l) {
                if (isset($l[5])) {
                    if ($l[5] === 'n') {
                        $this->posicoes[$n] ??= (int) $l[3]; // a tabela mais nova vale
                    }
                    $n++;
                } else {
                    $n = (int) $l[1];
                }
            }
            $fim = substr($this->pdf, $trailer, 2048);
            if (preg_match('/\/Encrypt\b/', $fim)) {
                throw new ArquivoInvalido('O PDF está protegido por senha.');
            }
            if ($this->raiz === 0 && preg_match('/\/Root\s+(\d+)\s+\d+\s+R/', $fim, $r)) {
                $this->raiz = (int) $r[1];
            }
            if (! preg_match('/\/Prev\s+(\d+)/', $fim, $p)) {
                break;
            }
            $pos = (int) $p[1];
        }
        if ($this->raiz === 0) {
            throw $this->naoSeiLer('sem objeto raiz');
        }
    }

    private function dicionario(int $obj): string
    {
        $pos = $this->posicoes[$obj] ?? throw $this->naoSeiLer("objeto {$obj} ausente");
        $fim = strpos($this->pdf, 'endobj', $pos);
        $fluxo = strpos($this->pdf, 'stream', $pos);
        if ($fluxo !== false && ($fim === false || $fluxo < $fim)) {
            $fim = $fluxo;
        }

        return substr($this->pdf, $pos, ($fim === false ? strlen($this->pdf) : $fim) - $pos);
    }

    private function fluxo(int $obj): string
    {
        $dic = $this->dicionario($obj);
        $inicio = $this->posicoes[$obj] + strlen($dic) + strlen('stream');
        if (substr($this->pdf, $this->posicoes[$obj] + strlen($dic), 6) !== 'stream') {
            throw $this->naoSeiLer('conteúdo de página sem fluxo');
        }
        $inicio += substr($this->pdf, $inicio, 2) === "\r\n" ? 2 : 1;
        if (! preg_match('/\/Length\s+(\d+)(?!\s+\d+\s+R)/', $dic, $l)) {
            if (! preg_match('/\/Length\s+(\d+)\s+\d+\s+R/', $dic, $ref) || ! preg_match('/obj\s+(\d+)/', $this->dicionario((int) $ref[1]), $l)) {
                throw $this->naoSeiLer('fluxo sem tamanho');
            }
        }
        $dados = substr($this->pdf, $inicio, (int) $l[1]);
        if (! str_contains($dic, '/Filter')) {
            return $dados;
        }
        if (! preg_match('/\/Filter\s*\[?\s*\/FlateDecode\s*\]?/', $dic)) {
            throw $this->naoSeiLer('compressão não suportada');
        }
        // Teto de descompressão: uma página deste relatório tem dezenas de KB.
        $texto = @gzuncompress($dados, 8 * 1048576);

        return $texto === false ? throw $this->naoSeiLer('página corrompida') : $texto;
    }

    /** @return list<array{x: float, y: float, corpo: float, texto: string}> */
    private function celulas(string $conteudo): array
    {
        $texto = '\((?:\\\\.|[^\\\\()])*+\)';
        $num = '(-?[\d.]+)';
        preg_match_all("~({$texto})\s*Tj|(\[(?:{$texto}|[^\]()])*+\])\s*TJ|{$num}\s+{$num}\s+{$num}\s+{$num}\s+{$num}\s+{$num}\s+Tm|{$num}\s+{$num}\s+Td|/[A-Za-z0-9]+\s+{$num}\s+Tf|\b(BT)\b~s", $conteudo, $tokens, PREG_SET_ORDER);

        $celulas = [];
        $x = 0.0;
        $y = 0.0;
        $corpo = 0.0;
        foreach ($tokens as $t) {
            if (isset($t[12]) && $t[12] === 'BT') {
                $x = $y = 0.0;
            } elseif (isset($t[11]) && $t[11] !== '') {
                $corpo = (float) $t[11];
            } elseif (isset($t[9]) && $t[9] !== '') {
                $x += (float) $t[9];
                $y += (float) $t[10];
            } elseif (isset($t[7]) && $t[7] !== '') {
                $x = (float) $t[7];
                $y = (float) $t[8];
            } else {
                $bruto = ($t[1] ?? '') !== '' ? [$t[1]] : [];
                if ($bruto === []) {
                    preg_match_all("~{$texto}~s", $t[2], $partes);
                    $bruto = $partes[0];
                }
                $valor = trim(implode('', array_map($this->decodificar(...), $bruto)));
                if ($valor !== '') {
                    $celulas[] = ['x' => $x, 'y' => $y, 'corpo' => $corpo, 'texto' => $valor];
                }
            }
        }

        return $celulas;
    }

    private function decodificar(string $literal): string
    {
        $s = preg_replace_callback('/\\\\([0-7]{1,3}|.)/s', function (array $m): string {
            if (ctype_digit($m[1])) {
                return chr(octdec($m[1]));
            }

            return ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0C", "\n" => '', "\r" => ''][$m[1]] ?? $m[1];
        }, substr($literal, 1, -1));

        return mb_convert_encoding((string) $s, 'UTF-8', 'Windows-1252');
    }

    private function naoSeiLer(string $motivo): ArquivoInvalido
    {
        return new ArquivoInvalido("Não consegui ler este PDF ({$motivo}). Use o .xls do demonstrativo ou avise quem mantém o sistema.");
    }
}
