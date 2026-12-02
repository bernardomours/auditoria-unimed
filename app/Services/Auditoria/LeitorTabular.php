<?php

namespace App\Services\Auditoria;

use DOMDocument;
use DOMElement;

/**
 * Lê o que o Klingo e o pipeline da Unimed entregam: tabela HTML com extensão .xls (Klingo), CSV ou TSV,
 * em UTF-8 ou Windows-1252. Devolve linhas associativas pelo cabeçalho normalizado (sem acento, maiúsculo).
 */
final class LeitorTabular
{
    /** @return array{cabecalho: list<string>, linhas: list<array<string, string>>} cada linha traz '_linha' (número no arquivo) */
    public static function ler(string $caminho): array
    {
        $bruto = @file_get_contents($caminho);
        if ($bruto === false || trim($bruto) === '') {
            throw new ArquivoInvalido('O arquivo está vazio ou não pôde ser lido.');
        }
        if (str_starts_with($bruto, "\xD0\xCF\x11\xE0")) {
            throw new ArquivoInvalido('Este é um .xls binário do Excel antigo. Exporte como CSV ou use a exportação em tabela (HTML) do Klingo.');
        }
        if (str_starts_with($bruto, 'PK')) {
            throw new ArquivoInvalido('Planilha .xlsx ainda não é lida. Salve como CSV ou use a exportação em tabela (HTML) do Klingo.');
        }
        if (str_starts_with($bruto, '%PDF')) {
            throw new ArquivoInvalido('PDF ainda não é lido. Use o CSV que o pipeline gera a partir do PDF.');
        }

        $texto = self::paraUtf8($bruto);

        return preg_match('/<table|<tr[\s>]/i', substr($texto, 0, 300000)) ? self::lerHtml($texto) : self::lerDelimitado($texto);
    }

    private static function paraUtf8(string $bruto): string
    {
        $bruto = preg_replace('/^\xEF\xBB\xBF/', '', $bruto);

        return mb_check_encoding($bruto, 'UTF-8') ? $bruto : mb_convert_encoding($bruto, 'UTF-8', 'Windows-1252');
    }

    private static function lerHtml(string $texto): array
    {
        $dom = new DOMDocument;
        $anterior = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$texto, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($anterior);

        $matriz = [];
        foreach ($dom->getElementsByTagName('tr') as $tr) {
            $celulas = [];
            foreach ($tr->childNodes as $no) {
                if ($no instanceof DOMElement && in_array(strtolower($no->tagName), ['td', 'th'], true)) {
                    $celulas[] = trim((string) preg_replace('/\s+/u', ' ', $no->textContent));
                }
            }
            $matriz[] = $celulas;
        }

        return self::comoLinhas($matriz);
    }

    private static function lerDelimitado(string $texto): array
    {
        $primeira = '';
        foreach (preg_split('/\R/u', $texto) as $linha) {
            if (trim($linha) !== '') {
                $primeira = $linha;
                break;
            }
        }
        $contagem = [';' => substr_count($primeira, ';'), "\t" => substr_count($primeira, "\t"), ',' => substr_count($primeira, ',')];
        arsort($contagem);
        $separador = array_key_first($contagem);
        if ($contagem[$separador] === 0) {
            throw new ArquivoInvalido('Não encontrei colunas no arquivo (esperava ponto e vírgula, tabulação ou vírgula).');
        }

        $fluxo = fopen('php://temp', 'r+');
        fwrite($fluxo, $texto);
        rewind($fluxo);
        $matriz = [];
        while (($campos = fgetcsv($fluxo, null, $separador, '"', '')) !== false) {
            $matriz[] = array_map(fn ($c) => self::semFormulaDeTexto(trim((string) $c)), $campos);
        }
        fclose($fluxo);

        return self::comoLinhas($matriz);
    }

    /**
     * O CSV do Klingo traz cada célula como ="texto" (fórmula de texto do Excel, para não perder zeros à esquerda). Lido
     * como CSV comum o valor fica com o invólucro e, por exemplo, a data «="06/07/2026"» deixa de ser data.
     */
    private static function semFormulaDeTexto(string $celula): string
    {
        return preg_match('/^="(.*)"$/s', $celula, $m) ? trim($m[1]) : $celula;
    }

    /** @param list<list<string>> $matriz */
    private static function comoLinhas(array $matriz): array
    {
        $cabecalho = null;
        $linhas = [];
        foreach ($matriz as $n => $celulas) {
            if (implode('', $celulas) === '') {
                continue;
            }
            if ($cabecalho === null) {
                $cabecalho = array_map([Normalizador::class, 'cabecalho'], $celulas);

                continue;
            }
            $linha = ['_linha' => (string) ($n + 1)];
            foreach ($cabecalho as $i => $nome) {
                $linha[$nome] = $celulas[$i] ?? '';
            }
            $linhas[] = $linha;
        }
        if ($cabecalho === null) {
            throw new ArquivoInvalido('Não encontrei uma tabela no arquivo.');
        }

        return ['cabecalho' => $cabecalho, 'linhas' => $linhas];
    }
}
