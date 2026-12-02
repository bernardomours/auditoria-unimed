<?php

namespace App\Services\Auditoria\Pdf;

use App\Services\Auditoria\ArquivoInvalido;

/**
 * O «OPS - Demonstrativo de Produção Geral Glosas - Prestadores» da Unimed em PDF: seções («[PM] SP/SADT», os
 * atendimentos do ciclo, e quando há «[PM] PG RECURSO DE GLOSAS»), cada linha uma guia, e o RESUMO no fim.
 *
 * Traz data, procedimento, conta, guia, quantidade, valores, beneficiário e as glosas/ocorrências. NÃO traz o
 * profissional, a carteira nem o lote (só o .xls traz).
 *
 * Só devolve o que leu se bater, ao centavo, com o que o próprio PDF diz de si: o cabeçalho de cada seção, as linhas
 * «Total(N)» e a linha «Total» do RESUMO. Se não bater, lança ArquivoInvalido e nada é importado.
 */
final class PdfDemonstrativo
{
    /** Centro de cada coluna numérica, em pontos, medido no relatório (as colunas ficam a ~49 pt uma da outra). */
    private const COLUNAS = ['conta' => 298.5, 'guia' => 347.5, 'qtd' => 385.0, 'taxa' => 411.0, 'apr' => 445.5, 'lib' => 494.5, 'glo' => 543.5, 'pro' => 592.5];

    private const INICIO_DA_DESCRICAO = 70.0;

    private const INICIO_DO_NOME = 620.0;

    /** Acima disso é o cabeçalho que se repete em toda página. */
    private const TOPO = 520.0;

    private const VALOR = '/^-?(\d{1,3}(\.\d{3})*|\d+),\d{2}$/';

    private ?string $competencia = null;

    private ?string $prestadorCodigo = null;

    private ?string $prestadorNome = null;

    /** @var array<string, array{esperado: array<string, int>, total: ?array<string, int>, itens: list<array<string, mixed>>}> */
    private array $secoes = [];

    private ?string $secao = null;

    private bool $noResumo = false;

    /** @var ?array<string, int> */
    private ?array $totalDoResumo = null;

    /** @return array{competencia: string, prestador_codigo: string, prestador_nome: string, secoes: array<string, list<array<string, mixed>>>} */
    public static function ler(string $caminho): array
    {
        $leitor = new self;
        foreach ((new TextoDePdf($caminho))->paginas() as $pagina => $celulas) {
            foreach ($leitor->linhas($celulas) as $linha) {
                $leitor->processar($pagina, $linha);
            }
        }

        return $leitor->conferir();
    }

    /**
     * Agrupa as células em linhas (mesma altura, com 3 pt de folga), de cima para baixo.
     *
     * @return list<array{y: float, celulas: list<array{x: float, y: float, corpo: float, texto: string}>}>
     */
    private function linhas(array $celulas): array
    {
        usort($celulas, fn (array $a, array $b) => [$b['y'], $a['x']] <=> [$a['y'], $b['x']]);
        $linhas = [];
        foreach ($celulas as $c) {
            $ultima = count($linhas) - 1;
            if ($ultima >= 0 && abs($linhas[$ultima]['y'] - $c['y']) <= 3) {
                $linhas[$ultima]['celulas'][] = $c;
            } else {
                $linhas[] = ['y' => $c['y'], 'celulas' => [$c]];
            }
        }
        foreach ($linhas as &$l) {
            usort($l['celulas'], fn (array $a, array $b) => $a['x'] <=> $b['x']);
        }

        return $linhas;
    }

    private function processar(int $pagina, array $linha): void
    {
        $celulas = $linha['celulas'];
        $textos = array_column($celulas, 'texto');
        $junto = implode(' ', $textos);

        if ($pagina === 1 && $this->competencia === null && preg_match('/Compet\S*\s+(\d{2})\/(\d{4})/u', $junto, $m)) {
            $this->competencia = $m[2].'-'.$m[1];
        }
        if ($linha['y'] > self::TOPO || preg_match('/Desenvolvido por|Impresso em|P[áa]gina:/u', $junto)) {
            return;
        }
        if (in_array('RESUMO', $textos, true)) {
            $this->noResumo = true;
            $this->secao = null;

            return;
        }
        if ($this->noResumo) {
            if ($textos[0] === 'Total') {
                $numeros = array_values(array_filter($textos, fn (string $t) => preg_match(self::VALOR, $t) === 1));
                $quantos = array_values(array_filter($textos, fn (string $t) => ctype_digit($t)));
                if (count($numeros) === 4 && $quantos !== []) {
                    $this->totalDoResumo = ['itens' => (int) $quantos[0], 'apr' => $this->centavos($numeros[0]), 'lib' => $this->centavos($numeros[1]), 'glo' => $this->centavos($numeros[2]), 'pro' => $this->centavos($numeros[3])];
                }
            }

            return;
        }
        if ($this->secoes === [] && $this->prestadorCodigo === null && preg_match('/^(\d{6,10})\s+-\s+(.+)$/u', $textos[0], $m)) {
            [$this->prestadorCodigo, $this->prestadorNome] = [$m[1], trim($m[2])];

            return;
        }
        if ($this->cabecalhoDeSecao($celulas)) {
            return;
        }
        if (preg_match('/^Total\((\d+)\)$/', $textos[0], $m) && $this->secao !== null) {
            $numeros = array_values(array_filter($textos, fn (string $t) => preg_match(self::VALOR, $t) === 1));
            if (count($numeros) >= 2) {
                // Da direita para a esquerda: ..., apresentado, liberado, glosa, desconto/prorata.
                $n = count($numeros);
                $this->secoes[$this->secao]['total'] = ['itens' => (int) $m[1]] + ($n >= 4
                    ? ['apr' => $this->centavos($numeros[$n - 4]), 'lib' => $this->centavos($numeros[$n - 3]), 'glo' => $this->centavos($numeros[$n - 2])]
                    : []);
            }
            $this->secao = null;

            return;
        }
        if (in_array('Conta', $textos, true) && in_array('Guia', $textos, true)) {
            foreach ($celulas as $c) {
                if (($c['texto'] === 'Conta' && abs($c['x'] - 288.6) > 8) || ($c['texto'] === 'Guia' && abs($c['x'] - 339.7) > 8)) {
                    throw new ArquivoInvalido('O desenho das colunas deste PDF mudou. Use o .xls do demonstrativo e avise quem mantém o sistema.');
                }
            }

            return;
        }
        if ($this->secao === null) {
            return;
        }
        if ($celulas[0]['x'] < 60 && preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $celulas[0]['texto'])) {
            $this->secoes[$this->secao]['itens'][] = $this->item($pagina, $celulas);

            return;
        }
        $this->continuacao($pagina, $celulas);
    }

    private function cabecalhoDeSecao(array $celulas): bool
    {
        $itens = null;
        $nome = null;
        foreach ($celulas as $c) {
            if (preg_match('/^(\d+) itens$/', $c['texto'], $m)) {
                $itens = (int) $m[1];
            } elseif (preg_match('/^\[PM\]\s*(.+)$/u', $c['texto'], $m)) {
                $nome = trim($m[1]);
            }
        }
        if ($itens === null || $nome === null) {
            return false;
        }
        $esperado = ['itens' => $itens];
        $rotulo = null;
        foreach ($celulas as $c) {
            if (in_array($c['texto'], ['Apresentado:', 'Liberado:', 'Glosa:'], true)) {
                $rotulo = ['Apresentado:' => 'apr', 'Liberado:' => 'lib', 'Glosa:' => 'glo'][$c['texto']];
            } elseif ($rotulo !== null && preg_match(self::VALOR, $c['texto'])) {
                $esperado[$rotulo] = $this->centavos($c['texto']);
                $rotulo = null;
            }
        }
        $this->secao = $nome;
        $this->secoes[$nome] = ['esperado' => $esperado, 'total' => null, 'itens' => []];

        return true;
    }

    private function item(int $pagina, array $celulas): array
    {
        $campos = [];
        $descricao = [];
        $nome = [];
        foreach (array_slice($celulas, 1) as $c) {
            $t = $c['texto'];
            if ($c['x'] >= self::INICIO_DO_NOME) {
                $nome[] = $t;
            } elseif ($c['x'] >= self::INICIO_DA_DESCRICAO && $c['x'] < 200 && ! ctype_digit($t)) {
                $descricao[] = $t;
            } elseif (preg_match('/^-?[\d.,]+$/', $t)) {
                $centro = $c['x'] + $this->largura($t, $c['corpo']) / 2;
                $coluna = null;
                foreach (self::COLUNAS as $nomeColuna => $posicao) {
                    if ($coluna === null || abs($centro - $posicao) < abs($centro - self::COLUNAS[$coluna])) {
                        $coluna = $nomeColuna;
                    }
                }
                if (abs($centro - self::COLUNAS[$coluna]) > 22 || isset($campos[$coluna])) {
                    throw $this->linhaEstranha($pagina, 'número fora de coluna');
                }
                $campos[$coluna] = $t;
            } else {
                throw $this->linhaEstranha($pagina, 'texto fora do lugar');
            }
        }
        if (! isset($campos['guia']) || ! ctype_digit($campos['guia'])) {
            throw $this->linhaEstranha($pagina, 'linha com data e sem guia');
        }
        foreach (['apr', 'lib', 'glo', 'pro'] as $coluna) {
            $campos[$coluna] ??= '0,00'; // célula em branco no PDF; o total da seção confirma
            if (! preg_match(self::VALOR, $campos[$coluna])) {
                throw $this->linhaEstranha($pagina, 'valor inválido');
            }
        }

        return [
            'data' => $celulas[0]['texto'], 'item' => implode(' ', $descricao), 'conta' => $campos['conta'] ?? '', 'guia' => $campos['guia'],
            'qtd' => $campos['qtd'] ?? '0', 'apr' => $campos['apr'], 'lib' => $campos['lib'], 'glo' => $campos['glo'], 'pro' => $campos['pro'],
            'nome' => implode(' ', $nome), 'glosas' => '',
        ];
    }

    /** Linha sem data dentro de uma seção: glosas/ocorrências do item anterior, ou texto que quebrou de linha. */
    private function continuacao(int $pagina, array $celulas): void
    {
        $textos = array_column($celulas, 'texto');
        if ($textos === ['Item'] || $textos === ['Prorata'] || $textos === ['Item', 'Prorata'] || $textos[0] === 'Data do') {
            return;
        }
        $ultimo = count($this->secoes[$this->secao]['itens']) - 1;
        $temRotulo = (bool) array_filter($textos, fn (string $t) => str_starts_with($t, 'Glosas/Ocorr'));
        $item = $ultimo >= 0 ? $this->secoes[$this->secao]['itens'][$ultimo] : null;
        foreach ($celulas as $c) {
            // Um valor solto na faixa das colunas numéricas é uma linha de tabela que não reconheci: não ignorar.
            if (! $temRotulo && $c['x'] > 420 && $c['x'] < self::INICIO_DO_NOME && preg_match(self::VALOR, $c['texto']) && ($item === null || $item['glosas'] === '')) {
                throw $this->linhaEstranha($pagina, 'valores numa linha sem data');
            }
        }
        if ($item === null) {
            return;
        }
        foreach ($celulas as $c) {
            if (str_starts_with($c['texto'], 'Glosas/Ocorr')) {
                continue;
            }
            if ($temRotulo || ($item['glosas'] !== '' && $c['x'] >= 90)) {
                $item['glosas'] = trim($item['glosas'].' '.$c['texto']);
            } elseif ($c['x'] >= self::INICIO_DO_NOME) {
                $item['nome'] = trim($item['nome'].' '.$c['texto']);
            } elseif ($c['x'] >= self::INICIO_DA_DESCRICAO && $c['x'] < 95) {
                $item['item'] = trim($item['item'].' '.$c['texto']);
            }
        }
        $this->secoes[$this->secao]['itens'][$ultimo] = $item;
    }

    private function conferir(): array
    {
        if ($this->competencia === null || $this->prestadorCodigo === null || $this->secoes === []) {
            throw new ArquivoInvalido('Este PDF não parece o «Demonstrativo de Produção Geral Glosas» da Unimed.');
        }
        $problemas = [];
        $soma = ['itens' => 0, 'apr' => 0, 'lib' => 0, 'glo' => 0, 'pro' => 0];
        $secoes = [];
        foreach ($this->secoes as $nome => $secao) {
            $lido = ['itens' => count($secao['itens'])];
            foreach (['apr', 'lib', 'glo', 'pro'] as $c) {
                $lido[$c] = array_sum(array_map(fn (array $i) => $this->centavos($i[$c]), $secao['itens']));
            }
            foreach (['cabeçalho da seção' => $secao['esperado'], 'linha Total' => $secao['total'] ?? []] as $fonte => $valores) {
                foreach ($valores as $chave => $valor) {
                    if ($valor !== $lido[$chave]) {
                        $problemas[] = "{$nome}: {$this->rotulo($chave)} lido {$this->mostrar($chave, $lido[$chave])}, {$fonte} diz {$this->mostrar($chave, $valor)}";
                    }
                }
            }
            foreach ($soma as $chave => $_) {
                $soma[$chave] += $lido[$chave];
            }
            $secoes[$nome] = $secao['itens'];
        }
        if ($this->totalDoResumo === null) {
            $problemas[] = 'a linha Total do RESUMO não foi encontrada';
        } else {
            foreach ($this->totalDoResumo as $chave => $valor) {
                if ($valor !== $soma[$chave]) {
                    $problemas[] = "total: {$this->rotulo($chave)} lido {$this->mostrar($chave, $soma[$chave])}, o RESUMO diz {$this->mostrar($chave, $valor)}";
                }
            }
        }
        if ($problemas !== []) {
            throw new ArquivoInvalido('O que li não bate com os totais do próprio PDF, então nada foi importado: '.implode('; ', array_slice($problemas, 0, 4)).'. Use o .xls do demonstrativo.');
        }

        return ['competencia' => $this->competencia, 'prestador_codigo' => $this->prestadorCodigo, 'prestador_nome' => $this->prestadorNome, 'secoes' => $secoes];
    }

    /** Largura em Arial dos caracteres de um número (as colunas são centralizadas: o início varia com o tamanho). */
    private function largura(string $numero, float $corpo): float
    {
        $pontuacao = substr_count($numero, ',') + substr_count($numero, '.');

        return (0.556 * (strlen($numero) - $pontuacao) + 0.278 * $pontuacao) * $corpo;
    }

    private function centavos(string $valor): int
    {
        return (int) str_replace(['.', ','], '', $valor);
    }

    private function rotulo(string $chave): string
    {
        return ['itens' => 'itens', 'apr' => 'apresentado', 'lib' => 'liberado', 'glo' => 'glosa', 'pro' => 'desconto'][$chave];
    }

    private function mostrar(string $chave, int $valor): string
    {
        return $chave === 'itens' ? (string) $valor : 'R$ '.number_format($valor / 100, 2, ',', '.');
    }

    private function linhaEstranha(int $pagina, string $motivo): ArquivoInvalido
    {
        return new ArquivoInvalido("Página {$pagina} do PDF: {$motivo}. Nada foi importado; use o .xls do demonstrativo e avise quem mantém o sistema.");
    }
}
