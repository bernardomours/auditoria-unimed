<?php

namespace App\Services\Auditoria;

use Generator;

/**
 * Lê o demonstrativo de produção da Unimed linha a linha, sem carregar o arquivo na memória: o consolidado do
 * pipeline tem ~106 mil linhas (38 MB), e a hospedagem compartilhada não aguenta o arquivo inteiro em arrays.
 *
 * Dois formatos, detectados pelo separador do cabeçalho:
 *   - o .xls original da Unimed, que é TSV em Windows-1252, datas dd/mm/aaaa e competência mm/aaaa (um prestador, um mês);
 *   - o CSV consolidado do pipeline do Drive, com ";", datas ISO (vários prestadores e meses).
 * O encoding é decidido por linha (o consolidado mistura UTF-8 e texto já degradado), então uma linha em
 * Windows-1252 não estraga as vizinhas.
 */
final class LeitorDemonstrativo
{
    private const OBRIGATORIAS = ['COMP', 'PRESTADOR', 'DT ITEM', 'GUIA', 'VL APRESENTADO', 'VL GLOSA'];

    /** Linhas que não têm o número de colunas do cabeçalho (rodapé, RESUMO, linha cortada). */
    public int $ignoradas = 0;

    /** @var list<int> primeiras linhas ignoradas, para a mensagem */
    public array $exemplosIgnoradas = [];

    /** @var list<string> */
    private array $cabecalho = [];

    private string $separador = ';';

    /**
     * @param  bool  $recursos  lê o CSV de recursos de glosa (gerado do PDF por tools/recursos/extrair_recursos.py), que tem a
     *                          coluna «Secao». Os dois arquivos têm quase as mesmas colunas, então cada importador recusa o do outro:
     *                          sem isso o CSV de recursos entraria como se fosse uma reemissão do demonstrativo do mês.
     */
    public function __construct(private readonly string $caminho, private readonly bool $recursos = false) {}

    /** Confere o arquivo e o cabeçalho antes de qualquer gravação. */
    public function validar(): void
    {
        $f = @fopen($this->caminho, 'rb');
        if ($f === false) {
            throw new ArquivoInvalido('O arquivo não pôde ser lido.');
        }
        $inicio = (string) fread($f, 8);
        fclose($f);
        if (str_starts_with($inicio, "\xD0\xCF\x11\xE0")) {
            throw new ArquivoInvalido('Este é um .xls binário do Excel antigo. Exporte como CSV ou use o demonstrativo em texto (TSV).');
        }
        if (str_starts_with($inicio, 'PK')) {
            throw new ArquivoInvalido('Planilha .xlsx ainda não é lida. Salve como CSV ou use o demonstrativo em texto (TSV).');
        }
        if (str_starts_with($inicio, '%PDF')) {
            throw new ArquivoInvalido($this->recursos
                ? 'O PDF não é lido direto pelo sistema. Gere o CSV de recursos com o extrator (tools/recursos/extrair_recursos.py) e importe o CSV.'
                : 'PDF ainda não é lido. Use o CSV do demonstrativo.');
        }

        $this->lerCabecalho();
        $temSecao = in_array('SECAO', $this->cabecalho, true);
        if (! $this->recursos && $temSecao) {
            throw new ArquivoInvalido('Este é o CSV de recursos de glosa (tem a coluna «Secao»), não o demonstrativo de produção. Ele é importado na etapa 3, Conferência de Pagamentos.');
        }
        if ($this->recursos && ! $temSecao) {
            throw new ArquivoInvalido('Não parece o CSV de recursos de glosa: falta a coluna «Secao». Gere-o do PDF do demonstrativo com o extrator (tools/recursos/extrair_recursos.py). O demonstrativo de produção é importado na etapa 2.');
        }
        $faltam = array_values(array_diff($this->recursos ? [...self::OBRIGATORIAS, 'VL LIBERADO'] : self::OBRIGATORIAS, $this->cabecalho));
        if ($faltam !== []) {
            throw new ArquivoInvalido(($this->recursos ? 'Não parece o CSV de recursos de glosa' : 'Não parece o demonstrativo de produção da Unimed').': faltam as colunas '.implode(', ', $faltam).'.');
        }
    }

    /** @return Generator<int, array<string, string>> linhas pelo cabeçalho normalizado, com '_linha' (número no arquivo) */
    public function percorrer(): Generator
    {
        $this->ignoradas = 0;
        $this->exemplosIgnoradas = [];
        if ($this->cabecalho === []) {
            $this->lerCabecalho();
        }

        $f = fopen($this->caminho, 'rb');
        $n = 0;
        $quantas = count($this->cabecalho);
        try {
            while (($bruto = fgets($f)) !== false) {
                $n++;
                if ($n === 1) {
                    continue; // cabeçalho
                }
                $texto = rtrim($this->paraUtf8($bruto), "\r\n");
                if (trim($texto) === '') {
                    continue;
                }
                $campos = $this->separador === "\t" ? explode("\t", $texto) : str_getcsv($texto, ';', '"', '');
                // Separador sobrando no fim da linha não é coluna.
                while (count($campos) > $quantas && trim((string) end($campos)) === '') {
                    array_pop($campos);
                }
                if (count($campos) !== $quantas) {
                    $this->ignoradas++;
                    if (count($this->exemplosIgnoradas) < 5) {
                        $this->exemplosIgnoradas[] = $n;
                    }

                    continue;
                }
                $linha = array_combine($this->cabecalho, array_map(fn ($c) => trim((string) $c), $campos));
                $linha['_linha'] = (string) $n;

                yield $linha;
            }
        } finally {
            fclose($f);
        }
    }

    private function lerCabecalho(): void
    {
        $f = @fopen($this->caminho, 'rb');
        $primeira = $f ? fgets($f) : false;
        if ($f) {
            fclose($f);
        }
        if ($primeira === false || trim($primeira) === '') {
            throw new ArquivoInvalido('O arquivo está vazio ou não pôde ser lido.');
        }
        $primeira = rtrim($this->paraUtf8($primeira), "\r\n");
        $this->separador = substr_count($primeira, "\t") >= substr_count($primeira, ';') ? "\t" : ';';
        if (substr_count($primeira, $this->separador) === 0) {
            throw new ArquivoInvalido('Não encontrei colunas no arquivo (esperava ponto e vírgula ou tabulação).');
        }
        $campos = $this->separador === "\t" ? explode("\t", $primeira) : str_getcsv($primeira, ';', '"', '');
        $this->cabecalho = array_map([Normalizador::class, 'cabecalho'], $campos);
    }

    private function paraUtf8(string $linha): string
    {
        $linha = preg_replace('/^\xEF\xBB\xBF/', '', $linha);

        return mb_check_encoding($linha, 'UTF-8') ? $linha : mb_convert_encoding($linha, 'UTF-8', 'Windows-1252');
    }
}
