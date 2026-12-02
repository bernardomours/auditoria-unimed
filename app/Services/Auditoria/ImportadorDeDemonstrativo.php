<?php

namespace App\Services\Auditoria;

use App\Models\DemonstrativoItem;
use App\Models\DemonstrativoRemessa;
use App\Models\Unidade;
use App\Support\Formato;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Importa o demonstrativo de produção da Unimed. O arquivo pode trazer vários prestadores e competências (o
 * consolidado do pipeline); cada combinação vira uma REMESSA. Duas passadas pelo arquivo, ambas em fluxo:
 *
 *   1. resume cada remessa (contagem, totais em centavos, hash do conteúdo) sem guardar linhas, e decide o que é novo;
 *   2. grava só as remessas novas, em blocos, ligando cada guia à etapa 1 já na gravação.
 *
 * Nada é sobrescrito: conteúdo idêntico a uma remessa existente é reconhecido e pulado; conteúdo diferente para a
 * mesma unidade e competência (reemissão da Unimed) vira a versão seguinte e passa a ser a vigente. As anteriores ficam.
 * A unidade vem do código do prestador dentro do arquivo, nunca de uma escolha na tela.
 */
final class ImportadorDeDemonstrativo
{
    private const LOTE = 200;

    public function __construct(private readonly LigacaoPorGuia $ligacao = new LigacaoPorGuia) {}

    /**
     * @return array{remessas: list<array<string, mixed>>, avisos: list<string>}
     */
    public function importar(string $caminho, string $nomeOriginal, ?int $usuarioId, ?string $competencia = null): array
    {
        @set_time_limit(300);

        $filtro = null;
        if ($competencia !== null && trim($competencia) !== '') {
            $filtro = Normalizador::competencia($competencia) ?? throw new ArquivoInvalido("Competência inválida: «{$competencia}».");
        }

        $leitor = new LeitorDemonstrativo($caminho);
        $leitor->validar();

        $grupos = $this->resumir($leitor, $filtro);
        if ($grupos === []) {
            throw new ArquivoInvalido($filtro !== null
                ? 'O arquivo não tem nenhuma linha da competência '.Formato::competencia($filtro).'.'
                : 'O arquivo não tem nenhuma linha de dados.');
        }
        $avisos = [];
        if ($leitor->ignoradas > 0) {
            $avisos[] = $leitor->ignoradas.' linha(s) fora do padrão foram ignoradas (rodapé ou linha cortada; por exemplo, as linhas '.implode(', ', $leitor->exemplosIgnoradas).').';
        }

        $unidades = Unidade::query()->whereIn('unimed_codigo', array_unique(array_column($grupos, 'prestador')))->get()->keyBy('unimed_codigo');
        $resultado = [];
        $novas = [];
        ksort($grupos);
        foreach ($grupos as $chave => $g) {
            $unidade = $unidades->get($g['prestador']);
            $base = ['competencia' => $g['competencia'], 'prestador' => $g['prestador'], 'itens' => $g['itens'], 'vl_apresentado' => $g['apr'] / 100, 'vl_glosa' => $g['glo'] / 100];
            if (! $unidade) {
                $resultado[] = $base + ['situacao' => 'sem_unidade', 'unidade' => null, 'versao' => null, 'remessa_id' => null];

                continue;
            }
            $sha = hash_final($grupos[$chave]['hash']);
            $grupos[$chave]['sha'] = $sha;
            $existentes = DemonstrativoRemessa::query()->where('unidade_id', $unidade->id)->where('competencia', $g['competencia'])->orderByDesc('versao')->get();
            $igual = $existentes->firstWhere('conteudo_sha256', $sha);
            // Mesmos números, mas o que está guardado veio do PDF (sem profissional) e este arquivo traz: grava de novo.
            $completa = $igual && $g['com_medico'] > 0 && ! DemonstrativoItem::query()->where('remessa_id', $igual->id)->whereNotNull('medico')->exists();
            if ($igual && ! $completa) {
                $resultado[] = $base + ['situacao' => 'ja_importada', 'unidade' => $unidade->nome, 'versao' => $igual->versao, 'remessa_id' => $igual->id];

                continue;
            }
            $novas[$chave] = ['unidade' => $unidade, 'versao' => 1 + (int) $existentes->max('versao'), 'anterior' => $existentes->firstWhere('vigente', true)];
            $novas[$chave]['do_pdf'] = $leitor->ehPdf;
            $novas[$chave]['completa'] = $completa;
            $resultado[$chave] = $base + ['situacao' => $completa ? 'completada' : ($existentes->isEmpty() ? 'nova' : 'reemissao'), 'unidade' => $unidade->nome, 'versao' => $novas[$chave]['versao'], 'remessa_id' => null];
        }

        if ($novas !== []) {
            $ids = $this->gravar($leitor, $caminho, $nomeOriginal, $usuarioId, $grupos, $novas);
            foreach ($ids as $chave => $id) {
                $resultado[$chave]['remessa_id'] = $id;
            }
            // Todo código de glosa que apareceu ganha um registro para a gerência avaliar.
            (new CatalogoDeMotivos)->sincronizar();
        }

        return ['remessas' => array_values($resultado), 'avisos' => $avisos];
    }

    // ------------------------------------------------------------------ passada 1

    /** @return array<string, array<string, mixed>> */
    private function resumir(LeitorDemonstrativo $leitor, ?string $filtro): array
    {
        $grupos = [];
        foreach ($leitor->percorrer() as $linha) {
            $n = $this->normalizar($linha);
            if ($filtro !== null && $n['competencia'] !== $filtro) {
                continue;
            }
            $chave = $n['competencia'].'|'.$n['prestador'];
            if (! isset($grupos[$chave])) {
                $grupos[$chave] = [
                    'competencia' => $n['competencia'], 'prestador' => $n['prestador'], 'prestador_nome' => $n['prestador_nome'],
                    'itens' => 0, 'guias' => [], 'apr' => 0, 'lib' => 0, 'glo' => 0, 'dt_ini' => null, 'dt_fim' => null,
                    'hash' => hash_init('sha256'), 'sem_guia' => 0, 'sem_data' => 0, 'nao_fecha' => 0, 'glosa_sem_motivo' => 0, 'com_medico' => 0,
                ];
            }
            $g = &$grupos[$chave];
            $g['itens']++;
            $g['apr'] += $n['apr'];
            $g['lib'] += $n['lib'];
            $g['glo'] += $n['glo'];
            if ($n['guia'] !== null) {
                $g['guias'][$n['guia']] = ($g['guias'][$n['guia']] ?? 0) + 1; // quantas linhas cada guia tem
            } else {
                $g['sem_guia']++;
            }
            if ($n['dt_item'] !== null) {
                $g['dt_ini'] = $g['dt_ini'] === null ? $n['dt_item'] : min($g['dt_ini'], $n['dt_item']);
                $g['dt_fim'] = $g['dt_fim'] === null ? $n['dt_item'] : max($g['dt_fim'], $n['dt_item']);
            } else {
                $g['sem_data']++;
            }
            if ($n['medico'] !== null) {
                $g['com_medico']++;
            }
            if (abs($n['apr'] - $n['glo'] - $n['lib']) > 1) {
                $g['nao_fecha']++;
            }
            if ($n['glo'] > 0 && $n['glosas'] === '') {
                $g['glosa_sem_motivo']++;
            }
            hash_update($g['hash'], implode('|', [$n['guia'], $n['item_codigo'], $n['conta'], $n['dt_item'], number_format($n['qt'], 4, '.', ''), $n['apr'], $n['lib'], $n['glo']])."\n");
            unset($g);
        }

        return $grupos;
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
        [$codigo, $descricao] = preg_match('/^(\S+)\s*-\s*(.+)$/s', trim($l['ITEM'] ?? ''), $i) ? [trim($i[1]), trim($i[2])] : [null, trim($l['ITEM'] ?? '') ?: null];

        return [
            'linha' => (int) $linha,
            'competencia' => $competencia,
            'prestador' => trim($m[1]),
            'prestador_nome' => trim($m[2]),
            'guia' => trim($l['GUIA'] ?? '') !== '' ? trim($l['GUIA']) : null,
            'item_codigo' => $codigo,
            'item_descricao' => $descricao,
            'conta' => trim($l['CONTA'] ?? '') !== '' ? trim($l['CONTA']) : null,
            'lote' => trim($l['LOTE'] ?? '') !== '' ? trim($l['LOTE']) : null,
            'dt_item' => Normalizador::data($l['DT ITEM'] ?? ''),
            'qt' => Normalizador::decimal($l['QT ITEM'] ?? ''),
            'apr' => $this->centavos($l['VL APRESENTADO'] ?? ''),
            'lib' => $this->centavos($l['VL LIBERADO'] ?? ''),
            'glo' => $this->centavos($l['VL GLOSA'] ?? ''),
            'carteira' => trim($l['CARTEIRA'] ?? '') !== '' ? trim($l['CARTEIRA']) : null,
            'beneficiario' => trim($l['NOME'] ?? '') !== '' ? trim($l['NOME']) : null,
            'medico' => trim($l['MEDICO'] ?? '') !== '' ? trim($l['MEDICO']) : null,
            'glosas' => trim($l['GLOSAS'] ?? ''),
        ];
    }

    private function centavos(string $valor): int
    {
        return (int) round(Normalizador::decimal($valor) * 100);
    }

    // ------------------------------------------------------------------ passada 2

    /**
     * @param  array<string, array<string, mixed>>  $grupos
     * @param  array<string, array{unidade: Unidade, versao: int, anterior: ?DemonstrativoRemessa}>  $novas
     * @return array<string, int> id da remessa gravada por chave
     */
    private function gravar(LeitorDemonstrativo $leitor, string $caminho, string $nomeOriginal, ?int $usuarioId, array $grupos, array $novas): array
    {
        $shaArquivo = hash_file('sha256', $caminho);
        $extensao = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($nomeOriginal, PATHINFO_EXTENSION)));
        $destino = 'auditoria/originais/demonstrativo/'.$shaArquivo.'.'.($extensao !== '' ? substr($extensao, 0, 5) : 'dat');
        $criouArquivo = ! Storage::disk('local')->exists($destino);
        if ($criouArquivo) {
            Storage::disk('local')->putFileAs('auditoria/originais/demonstrativo', new File($caminho), basename($destino));
        }

        try {
            return DB::transaction(function () use ($leitor, $nomeOriginal, $usuarioId, $grupos, $novas, $shaArquivo, $destino) {
                $remessas = [];
                foreach ($novas as $chave => $n) {
                    $g = $grupos[$chave];
                    DemonstrativoRemessa::query()->where('unidade_id', $n['unidade']->id)->where('competencia', $g['competencia'])->update(['vigente' => false]);
                    $remessas[$chave] = DemonstrativoRemessa::create([
                        'unidade_id' => $n['unidade']->id, 'competencia' => $g['competencia'],
                        'prestador_codigo' => $g['prestador'], 'prestador_nome' => mb_substr($g['prestador_nome'], 0, 250),
                        'versao' => $n['versao'], 'vigente' => true,
                        'arquivo_nome' => mb_substr($nomeOriginal, 0, 250), 'arquivo_sha256' => $shaArquivo, 'arquivo_caminho' => $destino,
                        'conteudo_sha256' => $g['sha'], 'itens' => $g['itens'], 'guias' => count($g['guias']),
                        'vl_apresentado' => $g['apr'] / 100, 'vl_liberado' => $g['lib'] / 100, 'vl_glosa' => $g['glo'] / 100,
                        'dt_inicio' => $g['dt_ini'], 'dt_fim' => $g['dt_fim'], 'importado_por' => $usuarioId,
                    ]);
                }

                $buffers = [];
                $mapas = [];
                $conferencias = [];
                foreach ($leitor->percorrer() as $linha) {
                    $n = $this->normalizar($linha);
                    $chave = $n['competencia'].'|'.$n['prestador'];
                    if (! isset($remessas[$chave])) {
                        continue;
                    }
                    if (! isset($mapas[$chave])) {
                        $g = $grupos[$chave];
                        ['mapa' => $mapas[$chave], 'conferencias' => $conferencias[$chave]] = $this->ligacao->mapear($novas[$chave]['unidade']->id, array_keys($g['guias']), $g['dt_ini'], $g['dt_fim']);
                    }
                    $buffers[$chave][] = $n;
                    if (count($buffers[$chave]) >= self::LOTE) {
                        $this->gravarBloco($remessas[$chave]->id, $buffers[$chave], $mapas[$chave], $grupos[$chave]['guias']);
                        $buffers[$chave] = [];
                    }
                }
                foreach ($buffers as $chave => $bloco) {
                    if ($bloco !== []) {
                        $this->gravarBloco($remessas[$chave]->id, $bloco, $mapas[$chave], $grupos[$chave]['guias']);
                    }
                }

                $ids = [];
                foreach ($remessas as $chave => $remessa) {
                    $this->fechar($remessa, $grupos[$chave], $novas[$chave], $conferencias[$chave] ?? []);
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
     * @param  list<array<string, mixed>>  $bloco
     * @param  array<string, array<string, mixed>>  $mapa
     * @param  array<string, int>  $linhasPorGuia  quantas linhas cada guia tem na remessa
     */
    private function gravarBloco(int $remessaId, array $bloco, array $mapa, array $linhasPorGuia): void
    {
        $linhas = [];
        foreach ($bloco as $n) {
            $apr = $n['apr'] / 100;
            $glo = $n['glo'] / 100;
            $linhas[] = [
                'remessa_id' => $remessaId, 'linha' => $n['linha'],
                'guia' => $n['guia'] !== null ? mb_substr($n['guia'], 0, 30) : null,
                'item_codigo' => $n['item_codigo'] !== null ? mb_substr($n['item_codigo'], 0, 30) : null,
                'item_descricao' => $n['item_descricao'] !== null ? mb_substr($n['item_descricao'], 0, 250) : null,
                'conta' => $n['conta'] !== null ? mb_substr($n['conta'], 0, 30) : null,
                'lote' => $n['lote'] !== null ? mb_substr($n['lote'], 0, 30) : null,
                'dt_item' => $n['dt_item'], 'qt_item' => $n['qt'],
                'vl_apresentado' => $apr, 'vl_liberado' => $n['lib'] / 100, 'vl_glosa' => $glo,
                'situacao' => DemonstrativoItem::situacao($apr, $glo),
                'carteira' => $n['carteira'] !== null ? mb_substr($n['carteira'], 0, 30) : null,
                'beneficiario' => $n['beneficiario'] !== null ? mb_substr($n['beneficiario'], 0, 250) : null,
                'medico' => $n['medico'] !== null ? mb_substr($n['medico'], 0, 250) : null,
                'guia_repetida' => $n['guia'] !== null && ($linhasPorGuia[$n['guia']] ?? 0) > 1,
            ] + LigacaoPorGuia::colunas($n['guia'] !== null ? ($mapa[$n['guia']] ?? null) : null, $n['beneficiario']);
        }
        DB::table('demonstrativo_itens')->insert($linhas);

        // O id de cada item sai pelo número da linha no arquivo (único dentro da remessa), nunca pela posição.
        $comMotivo = array_filter($bloco, fn (array $n) => $n['glosas'] !== '');
        if ($comMotivo === []) {
            return;
        }
        $idsPorLinha = DB::table('demonstrativo_itens')->where('remessa_id', $remessaId)
            ->whereBetween('linha', [min(array_column($bloco, 'linha')), max(array_column($bloco, 'linha'))])->pluck('id', 'linha');
        $motivos = [];
        foreach ($comMotivo as $n) {
            foreach (MotivosDeGlosa::separar($n['glosas']) as $m) {
                $motivos[] = ['item_id' => $idsPorLinha[$n['linha']], 'tipo' => $m['tipo'], 'codigo' => $m['codigo'], 'descricao' => $m['descricao']];
            }
        }
        foreach (array_chunk($motivos, 300) as $parte) {
            DB::table('demonstrativo_motivos')->insert($parte);
        }
    }

    /**
     * Confere o que foi gravado contra o que o arquivo trouxe e guarda a prova na remessa. Se algo não bate, a
     * exceção desfaz a importação inteira: demonstrativo com número errado é pior do que nenhum.
     *
     * @param  array<string, mixed>  $g
     * @param  array{unidade: Unidade, versao: int, anterior: ?DemonstrativoRemessa}  $nova
     * @param  list<int>  $conferencias
     */
    private function fechar(DemonstrativoRemessa $remessa, array $g, array $nova, array $conferencias): void
    {
        $banco = DB::table('demonstrativo_itens')->where('remessa_id', $remessa->id)
            ->selectRaw('count(*) as n, count(distinct guia) as guias, sum(vl_apresentado) as a, sum(vl_liberado) as l, sum(vl_glosa) as g')->first();

        $contas = [
            $this->conta('Cada linha do arquivo foi gravada uma vez', 'Itens do demonstrativo', $g['itens'], (int) $banco->n, false),
            $this->conta('Nenhuma guia sumiu', 'Guias distintas', count($g['guias']), (int) $banco->guias, false),
            $this->conta('Valor apresentado confere', 'Soma de «Vl apresentado»', $g['apr'], (int) round((float) $banco->a * 100), true),
            $this->conta('Valor liberado confere', 'Soma de «Vl liberado»', $g['lib'], (int) round((float) $banco->l * 100), true),
            $this->conta('Valor glosado confere', 'Soma de «Vl glosa»', $g['glo'], (int) round((float) $banco->g * 100), true),
        ];
        if (in_array(false, array_column($contas, 'ok'), true)) {
            throw new RuntimeException('Importação desfeita: o que foi gravado não bate com o arquivo ('.$remessa->competencia.', prestador '.$remessa->prestador_codigo.').');
        }

        $avisos = [];
        if ($nova['do_pdf']) {
            $avisos[] = 'Importado do PDF, que não traz o profissional, a carteira nem o lote (e às vezes omite um dos motivos). Importe depois o .xls desta competência para completar.';
        }
        if ($nova['completa']) {
            $avisos[] = sprintf('Mesmos valores da versão %d, agora com o profissional que o .xls traz.', $nova['anterior']?->versao ?? $nova['versao'] - 1);
        } elseif ($nova['anterior']) {
            $a = $nova['anterior'];
            $avisos[] = sprintf('A Unimed reemitiu esta competência: a versão %d substitui a %d (itens %s → %s; glosa %s → %s). A anterior foi mantida.',
                $nova['versao'], $a->versao, Formato::numero($a->itens), Formato::numero($g['itens']), Formato::moeda($a->vl_glosa), Formato::moeda($g['glo'] / 100));
        }
        $repetidas = array_filter($g['guias'], fn (int $linhas) => $linhas > 1);
        if ($repetidas !== []) {
            $avisos[] = sprintf('%d guia(s) aparecem em mais de uma linha do demonstrativo (%d linhas): confira se não foram apresentadas em duplicidade.', count($repetidas), array_sum($repetidas));
        }
        foreach ([
            'nao_fecha' => '%d linha(s) em que apresentado − glosa não é igual ao liberado: erro do relatório da Unimed, mantido como veio.',
            'glosa_sem_motivo' => '%d item(ns) com glosa e sem motivo no relatório.',
            'sem_guia' => '%d linha(s) sem guia: não dá para ligar à etapa 1.',
            'sem_data' => '%d linha(s) sem data do item.',
        ] as $campo => $modelo) {
            if ($g[$campo] > 0) {
                $avisos[] = sprintf($modelo, $g[$campo]);
            }
        }

        $stats = $this->ligacao->contar($remessa->id);
        $remessa->forceFill([
            'resumo' => ['contas' => $contas, 'contas_ok' => true, 'avisos' => $avisos, 'ligacao' => $stats + ['conferencias' => $conferencias]],
            'ligado_em' => now(),
        ])->save();
    }

    /** @return array{nome: string, detalhe: string, esperado: string, obtido: string, ok: bool} */
    private function conta(string $nome, string $detalhe, int $esperado, int $obtido, bool $moeda): array
    {
        $fmt = fn (int $v) => $moeda ? Formato::moeda($v / 100) : Formato::numero($v);

        return ['nome' => $nome, 'detalhe' => $detalhe, 'esperado' => $fmt($esperado), 'obtido' => $fmt($obtido), 'ok' => $esperado === $obtido];
    }
}
