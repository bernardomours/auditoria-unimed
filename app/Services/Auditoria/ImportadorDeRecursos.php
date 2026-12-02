<?php

namespace App\Services\Auditoria;

use App\Models\RecursoItem;
use App\Models\RecursoRemessa;
use App\Models\Unidade;
use App\Support\Formato;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Importa os recursos de glosa pagos: a seção «PG RECURSO DE GLOSAS» do demonstrativo em PDF (ou o CSV que
 * tools/recursos/extrair_recursos.py gera, caminho antigo). Mesmas regras do demonstrativo de produção: cada prestador e competência é uma
 * REMESSA; conteúdo igual a uma já importada é reconhecido e pulado; conteúdo diferente para a mesma unidade e
 * competência vira a versão seguinte e passa a ser a vigente, sem apagar a anterior. A unidade vem do código do
 * prestador dentro do arquivo, nunca de uma escolha na tela.
 *
 * O arquivo é pequeno (dezenas de linhas por mês), então é lido de uma vez. O limite abaixo existe para recusar, com
 * uma mensagem clara, quem enviar o demonstrativo inteiro no lugar deste.
 */
final class ImportadorDeRecursos
{
    private const MAX_LINHAS = 20000;

    /**
     * @return array{remessas: list<array<string, mixed>>, avisos: list<string>}
     */
    public function importar(string $caminho, string $nomeOriginal, ?int $usuarioId): array
    {
        $leitor = new LeitorDemonstrativo($caminho, recursos: true);
        $leitor->validar();

        $grupos = [];
        $total = 0;
        foreach ($leitor->percorrer() as $linha) {
            if (++$total > self::MAX_LINHAS) {
                throw new ArquivoInvalido('O arquivo tem mais de '.Formato::numero(self::MAX_LINHAS).' linhas: não parece o CSV de recursos (que tem dezenas por mês). O demonstrativo de produção é importado na etapa 2.');
            }
            $n = $this->normalizar($linha);
            $chave = $n['competencia'].'|'.$n['prestador'];
            $grupos[$chave]['competencia'] = $n['competencia'];
            $grupos[$chave]['prestador'] = $n['prestador'];
            $grupos[$chave]['prestador_nome'] = $n['prestador_nome'];
            $grupos[$chave]['linhas'][] = $n;
        }
        if ($grupos === []) {
            throw new ArquivoInvalido('O arquivo não tem nenhuma linha de recurso.');
        }
        $avisos = [];
        if ($leitor->ignoradas > 0) {
            $avisos[] = $leitor->ignoradas.' linha(s) fora do padrão foram ignoradas (por exemplo, as linhas '.implode(', ', $leitor->exemplosIgnoradas).').';
        }

        $unidades = Unidade::query()->whereIn('unimed_codigo', array_unique(array_column($grupos, 'prestador')))->get()->keyBy('unimed_codigo');
        ksort($grupos);
        $resultado = [];
        $novas = [];
        foreach ($grupos as $chave => &$g) {
            $g['resumo'] = $this->resumir($g['linhas']);
            $unidade = $unidades->get($g['prestador']);
            $base = ['competencia' => $g['competencia'], 'prestador' => $g['prestador'], 'itens' => $g['resumo']['itens'], 'vl_apresentado' => $g['resumo']['apr'] / 100, 'vl_liberado' => $g['resumo']['lib'] / 100];
            if (! $unidade) {
                $resultado[$chave] = $base + ['situacao' => 'sem_unidade', 'unidade' => null, 'versao' => null, 'remessa_id' => null];

                continue;
            }
            $existentes = RecursoRemessa::query()->where('unidade_id', $unidade->id)->where('competencia', $g['competencia'])->orderByDesc('versao')->get();
            $igual = $existentes->firstWhere('conteudo_sha256', $g['resumo']['sha']);
            if ($igual) {
                $resultado[$chave] = $base + ['situacao' => 'ja_importada', 'unidade' => $unidade->nome, 'versao' => $igual->versao, 'remessa_id' => $igual->id];

                continue;
            }
            $novas[$chave] = ['unidade' => $unidade, 'versao' => 1 + (int) $existentes->max('versao'), 'anterior' => $existentes->firstWhere('vigente', true)];
            $resultado[$chave] = $base + ['situacao' => $existentes->isEmpty() ? 'nova' : 'reemissao', 'unidade' => $unidade->nome, 'versao' => $novas[$chave]['versao'], 'remessa_id' => null];
        }
        unset($g);

        if ($novas !== []) {
            foreach ($this->gravar($caminho, $nomeOriginal, $usuarioId, $grupos, $novas) as $chave => $id) {
                $resultado[$chave]['remessa_id'] = $id;
            }
        }

        return ['remessas' => array_values($resultado), 'avisos' => $avisos];
    }

    /** @return array<string, mixed> valores em centavos (inteiros) e datas ISO */
    private function normalizar(array $l): array
    {
        $linha = $l['_linha'];
        $competencia = Normalizador::competencia($l['COMP'] ?? '');
        if ($competencia === null) {
            throw new ArquivoInvalido("Competência inválida na linha {$linha}: «".($l['COMP'] ?? '').'». Esperava AAAA-MM-DD ou MM/AAAA.');
        }
        if (! preg_match('/^(\S+)\s*-\s*(.+)$/', trim($l['PRESTADOR'] ?? ''), $m)) {
            throw new ArquivoInvalido("Prestador inválido na linha {$linha}: «".($l['PRESTADOR'] ?? '').'». Esperava «código - nome».');
        }
        if (stripos($l['SECAO'] ?? '', 'RECURSO') === false) {
            throw new ArquivoInvalido("Linha {$linha}: a seção «".($l['SECAO'] ?? '').'» não é de recurso de glosa. Este importador só aceita a seção PG RECURSO DE GLOSAS.');
        }
        $guia = trim($l['GUIA'] ?? '');
        if ($guia === '') {
            throw new ArquivoInvalido("Linha {$linha} sem guia: sem ela não há como ligar o recurso à glosa original.");
        }

        return [
            'linha' => (int) $linha,
            'competencia' => $competencia,
            'prestador' => trim($m[1]),
            'prestador_nome' => trim($m[2]),
            'guia' => $guia,
            'conta' => trim($l['CONTA'] ?? '') !== '' ? trim($l['CONTA']) : null,
            'descricao' => trim($l['ITEM'] ?? '') !== '' ? trim($l['ITEM']) : null,
            'dt_item' => Normalizador::data($l['DT ITEM'] ?? ''),
            'qt' => Normalizador::decimal($l['QT ITEM'] ?? ''),
            'apr' => $this->centavos($l['VL APRESENTADO'] ?? ''),
            'lib' => $this->centavos($l['VL LIBERADO'] ?? ''),
            'glo' => $this->centavos($l['VL GLOSA'] ?? ''),
            'pro' => $this->centavos($l['PRORATA'] ?? ''),
            'beneficiario' => trim($l['NOME'] ?? '') !== '' ? trim($l['NOME']) : null,
        ];
    }

    private function centavos(string $valor): int
    {
        return (int) round(Normalizador::decimal($valor) * 100);
    }

    /**
     * @param  list<array<string, mixed>>  $linhas
     * @return array<string, mixed>
     */
    private function resumir(array $linhas): array
    {
        $r = ['itens' => count($linhas), 'guias' => [], 'apr' => 0, 'lib' => 0, 'dt_ini' => null, 'dt_fim' => null, 'sem_data' => 0, 'sem_liberacao' => 0, 'sem_liberacao_valor' => 0];
        $hash = hash_init('sha256');
        foreach ($linhas as $n) {
            $r['guias'][$n['guia']] = ($r['guias'][$n['guia']] ?? 0) + 1;
            $r['apr'] += $n['apr'];
            $r['lib'] += $n['lib'];
            if ($n['dt_item'] !== null) {
                $r['dt_ini'] = $r['dt_ini'] === null ? $n['dt_item'] : min($r['dt_ini'], $n['dt_item']);
                $r['dt_fim'] = $r['dt_fim'] === null ? $n['dt_item'] : max($r['dt_fim'], $n['dt_item']);
            } else {
                $r['sem_data']++;
            }
            if ($n['lib'] <= 0) {
                $r['sem_liberacao']++;
                $r['sem_liberacao_valor'] += $n['apr'];
            }
            hash_update($hash, implode('|', [$n['guia'], $n['conta'], $n['dt_item'], number_format($n['qt'], 4, '.', ''), $n['apr'], $n['lib'], $n['glo'], $n['pro']])."\n");
        }
        $r['sha'] = hash_final($hash);

        return $r;
    }

    /**
     * @param  array<string, array<string, mixed>>  $grupos
     * @param  array<string, array{unidade: Unidade, versao: int, anterior: ?RecursoRemessa}>  $novas
     * @return array<string, int> id da remessa gravada por chave
     */
    private function gravar(string $caminho, string $nomeOriginal, ?int $usuarioId, array $grupos, array $novas): array
    {
        $shaArquivo = hash_file('sha256', $caminho);
        $extensao = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($nomeOriginal, PATHINFO_EXTENSION)));
        $destino = 'auditoria/originais/recurso/'.$shaArquivo.'.'.($extensao !== '' ? substr($extensao, 0, 5) : 'csv');
        $criouArquivo = ! Storage::disk('local')->exists($destino);
        if ($criouArquivo) {
            Storage::disk('local')->putFileAs('auditoria/originais/recurso', new File($caminho), basename($destino));
        }

        try {
            return DB::transaction(function () use ($nomeOriginal, $usuarioId, $grupos, $novas, $shaArquivo, $destino) {
                $ids = [];
                foreach ($novas as $chave => $nova) {
                    $g = $grupos[$chave];
                    $r = $g['resumo'];
                    RecursoRemessa::query()->where('unidade_id', $nova['unidade']->id)->where('competencia', $g['competencia'])->update(['vigente' => false]);
                    $remessa = RecursoRemessa::create([
                        'unidade_id' => $nova['unidade']->id, 'competencia' => $g['competencia'],
                        'prestador_codigo' => $g['prestador'], 'prestador_nome' => mb_substr($g['prestador_nome'], 0, 250),
                        'versao' => $nova['versao'], 'vigente' => true,
                        'arquivo_nome' => mb_substr($nomeOriginal, 0, 250), 'arquivo_sha256' => $shaArquivo, 'arquivo_caminho' => $destino,
                        'conteudo_sha256' => $r['sha'], 'itens' => $r['itens'], 'guias' => count($r['guias']),
                        'vl_apresentado' => $r['apr'] / 100, 'vl_liberado' => $r['lib'] / 100,
                        'dt_inicio' => $r['dt_ini'], 'dt_fim' => $r['dt_fim'], 'importado_por' => $usuarioId,
                    ]);

                    $linhas = [];
                    foreach ($g['linhas'] as $n) {
                        $apr = $n['apr'] / 100;
                        $lib = $n['lib'] / 100;
                        $linhas[] = [
                            'remessa_id' => $remessa->id, 'linha' => $n['linha'], 'guia' => mb_substr($n['guia'], 0, 30),
                            'conta' => $n['conta'] !== null ? mb_substr($n['conta'], 0, 30) : null,
                            'item_descricao' => $n['descricao'] !== null ? mb_substr($n['descricao'], 0, 250) : null,
                            'dt_item' => $n['dt_item'], 'qt_item' => $n['qt'],
                            'vl_apresentado' => $apr, 'vl_liberado' => $lib, 'vl_glosa' => $n['glo'] / 100, 'prorata' => $n['pro'] / 100,
                            'situacao' => RecursoItem::situacao($apr, $lib),
                            'beneficiario' => $n['beneficiario'] !== null ? mb_substr($n['beneficiario'], 0, 250) : null,
                        ];
                    }
                    foreach (array_chunk($linhas, 200) as $bloco) {
                        DB::table('recurso_itens')->insert($bloco);
                    }

                    $this->fechar($remessa, $r, $nova);
                    $ids[$chave] = $remessa->id;
                }

                return $ids;
            });
        } catch (Throwable $e) {
            if ($criouArquivo) {
                Storage::disk('local')->delete($destino);
            }
            throw $e;
        }
    }

    /**
     * Confere o que foi gravado contra o que o arquivo trouxe e guarda a prova na remessa. Se algo não bate, a
     * exceção desfaz a importação inteira.
     *
     * @param  array<string, mixed>  $r
     * @param  array{unidade: Unidade, versao: int, anterior: ?RecursoRemessa}  $nova
     */
    private function fechar(RecursoRemessa $remessa, array $r, array $nova): void
    {
        $banco = DB::table('recurso_itens')->where('remessa_id', $remessa->id)
            ->selectRaw('count(*) as n, count(distinct guia) as guias, sum(vl_apresentado) as a, sum(vl_liberado) as l')->first();
        $contas = [
            $this->conta('Cada linha do arquivo foi gravada uma vez', 'Itens de recurso', $r['itens'], (int) $banco->n, false),
            $this->conta('Nenhuma guia sumiu', 'Guias distintas', count($r['guias']), (int) $banco->guias, false),
            $this->conta('Valor apresentado confere', 'Soma de «Vl apresentado»', $r['apr'], (int) round((float) $banco->a * 100), true),
            $this->conta('Valor liberado confere', 'Soma de «Vl liberado»', $r['lib'], (int) round((float) $banco->l * 100), true),
        ];
        if (in_array(false, array_column($contas, 'ok'), true)) {
            throw new RuntimeException('Importação desfeita: o que foi gravado não bate com o arquivo (recursos '.$remessa->competencia.', prestador '.$remessa->prestador_codigo.').');
        }

        $avisos = [];
        if ($nova['anterior']) {
            $a = $nova['anterior'];
            $avisos[] = sprintf('A Unimed reemitiu esta competência: a versão %d substitui a %d (itens %s → %s; liberado %s → %s). A anterior foi mantida.',
                $nova['versao'], $a->versao, Formato::numero($a->itens), Formato::numero($r['itens']), Formato::moeda($a->vl_liberado), Formato::moeda($r['lib'] / 100));
        }
        $repetidas = array_filter($r['guias'], fn (int $linhas) => $linhas > 1);
        if ($repetidas !== []) {
            $avisos[] = sprintf('%d guia(s) aparecem em mais de uma linha de recurso (%d linhas): confira se não foram pagas em duplicidade.', count($repetidas), array_sum($repetidas));
        }
        if ($r['sem_liberacao'] > 0) {
            $avisos[] = sprintf('%d item(ns) de recurso (%s) vieram só com valor apresentado, sem nada liberado. O arquivo não diz se foram negados ou ainda estão em análise: confirme com a gerência.', $r['sem_liberacao'], Formato::moeda($r['sem_liberacao_valor'] / 100));
        }
        if ($r['sem_data'] > 0) {
            $avisos[] = sprintf('%d linha(s) sem data do recurso.', $r['sem_data']);
        }

        $remessa->forceFill(['resumo' => ['contas' => $contas, 'contas_ok' => true, 'avisos' => $avisos]])->save();
    }

    /** @return array{nome: string, detalhe: string, esperado: string, obtido: string, ok: bool} */
    private function conta(string $nome, string $detalhe, int $esperado, int $obtido, bool $moeda): array
    {
        $fmt = fn (int $v) => $moeda ? Formato::moeda($v / 100) : Formato::numero($v);

        return ['nome' => $nome, 'detalhe' => $detalhe, 'esperado' => $fmt($esperado), 'obtido' => $fmt($obtido), 'ok' => $esperado === $obtido];
    }
}
