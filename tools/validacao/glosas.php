<?php

// Validação da etapa 2 (demonstrativo x etapa 1) com dados reais: exports do Klingo + rastreabilidade do Drive
// -> conferências da etapa 1 -> importação do demonstrativo consolidado -> ligação por guia. Mede:
//   - integridade da importação (contas, memória, tempo, idempotência);
//   - cobertura da ligação;
//   - se a guia ligou a PESSOA certa (nome completo do demonstrativo x paciente do Klingo, fontes independentes);
//   - valor do Klingo x valor apresentado à Unimed;
//   - se o alerta de tempo da etapa 1 teria pegado as glosas CM107.
// Roda em banco e armazenamento DESCARTÁVEIS (contém nome de paciente: apague a pasta depois).
//
// uso: php -d memory_limit=3072M tools/validacao/glosas.php <pasta com os exports do Klingo> [pasta processed do Drive]

$scratch = sys_get_temp_dir().'/auditoria-validacao-glosas';
@mkdir($scratch.'/storage', 0777, true);
@unlink($scratch.'/eval.sqlite');
touch($scratch.'/eval.sqlite');
foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $scratch.'/eval.sqlite'] as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}

$raiz = dirname(__DIR__, 2);
chdir($raiz);
require $raiz.'/vendor/autoload.php';
$app = require $raiz.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['filesystems.disks.local.root' => $scratch.'/storage']);

use App\Models\DemonstrativoRemessa;
use App\Models\Importacao;
use App\Models\Operadora;
use App\Models\Unidade;
use App\Services\Auditoria\ArquivoInvalido;
use App\Services\Auditoria\ExecutorDeConferencia;
use App\Services\Auditoria\ImportadorDeArquivos;
use App\Services\Auditoria\ImportadorDeDemonstrativo;
use App\Services\Auditoria\Nomes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

if (! isset($argv[1])) {
    exit("uso: php -d memory_limit=3072M tools/validacao/glosas.php <pasta com os exports do Klingo> [pasta processed do Drive]\n");
}
$pastaKlingo = $argv[1];
$drive = $argv[2] ?? 'H:/Meu Drive/processed';
echo 'DB em uso: '.config('database.connections.sqlite.database')."\n";
Artisan::call('migrate:fresh', ['--force' => true]);
Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\ReferenciaSeeder', '--force' => true]);

// ---- 1. etapa 1 (igual à validação da etapa 1): Klingo + rastreabilidade + uma conferência por unidade e mês
$imp = new ImportadorDeArquivos;
$files = glob($pastaKlingo.'/*.xls');
natsort($files);
foreach ($files as $f) {
    if (str_contains(basename($f), 'RELATORIO_CPLS')) {
        continue; // demonstrativo original da Unimed, não é export do Klingo (entra na conferência cruzada, no fim)
    }
    try {
        $imp->importar($f, basename($f), Importacao::KLINGO, null);
    } catch (ArquivoInvalido $e) {
        echo basename($f).' RECUSADO: '.$e->getMessage()."\n";
    }
}
$indice = [];
foreach (glob($drive.'/unimed__rastreabilidade_cirurgica/*.csv') as $f) {
    if (preg_match('/^(MOS|NAT)_RASTREABILIDADE_(\d{2})(\d{2})(\d{4})/', basename($f), $m)) {
        $indice[$m[1]][$m[4].'-'.$m[3].'-'.$m[2]][] = $f;
    }
}
$executor = new ExecutorDeConferencia;
$operadora = Operadora::first();
$meses = DB::table('klingo_atendimentos')->join('importacoes', 'importacoes.id', '=', 'klingo_atendimentos.importacao_id')
    ->selectRaw('importacoes.unidade_id as u, substr(klingo_atendimentos.data,1,7) as m')->distinct()->orderBy('u')->orderBy('m')->get();
$conferencias = 0;
foreach ($meses as $mm) {
    $unidade = Unidade::find($mm->u);
    $prefixo = $unidade->slug === 'natal' ? 'NAT' : 'MOS';
    $ini = $mm->m.'-01';
    $fimMes = date('Y-m-t', strtotime($ini));
    $limite = date('Y-m-d', strtotime($fimMes.' +5 days'));
    $idsR = [];
    foreach ($indice[$prefixo] ?? [] as $dia => $arquivos) {
        if ($dia >= $ini && $dia <= $limite) {
            foreach ($arquivos as $arq) {
                try {
                    $idsR[] = $imp->importar($arq, basename($arq), Importacao::RASTREABILIDADE, null)['importacao']->id;
                } catch (ArquivoInvalido $e) {
                    echo '  rast recusado '.basename($arq)."\n";
                }
            }
        }
    }
    $idsK = Importacao::where('tipo', 'klingo')->where('unidade_id', $unidade->id)->where('periodo_fim', '>=', $ini)->where('periodo_inicio', '<=', $fimMes)->pluck('id')->all();
    if ($idsR === []) {
        continue;
    }
    try {
        $executor->executar($unidade, $operadora, $mm->m, null, $idsK, $idsR, 3, null);
        $conferencias++;
    } catch (ArquivoInvalido $e) {
        echo "  {$unidade->slug} {$mm->m}: não executou: ".$e->getMessage()."\n";
    }
}
echo "etapa 1: $conferencias conferências, ".DB::table('rastreabilidade_guias')->count().' guias de rastreabilidade, '.DB::table('conferencia_itens')->count()." itens\n\n";

// ---- 2. importar o demonstrativo consolidado (todas as competências de uma vez, em fluxo)
$arquivo = $drive.'/unimed__demonstrativo_producao_xls/unimed__demonstrativo_producao_xls.csv';
$t0 = microtime(true);
$r = (new ImportadorDeDemonstrativo)->importar($arquivo, basename($arquivo), null);
$seg = round(microtime(true) - $t0, 1);
$pico = round(memory_get_peak_usage(true) / 1048576);
$novas = count(array_filter($r['remessas'], fn ($x) => $x['situacao'] === 'nova'));
echo "IMPORTAÇÃO DO DEMONSTRATIVO: {$novas} remessas novas de ".count($r['remessas'])." em {$seg}s, pico de memória {$pico} MB\n";
foreach ($r['avisos'] as $a) {
    echo "  aviso: $a\n";
}
$contasFalhas = DemonstrativoRemessa::all()->filter(fn ($x) => ! ($x->resumo['contas_ok'] ?? false))->count();
echo '  remessas com conta que não bate: '.$contasFalhas.' | itens gravados: '.DB::table('demonstrativo_itens')->count().' | motivos: '.DB::table('demonstrativo_motivos')->count()."\n";
echo '  totais: apresentado R$ '.number_format(DemonstrativoRemessa::sum('vl_apresentado'), 2, ',', '.').' | glosa R$ '.number_format(DemonstrativoRemessa::sum('vl_glosa'), 2, ',', '.')."\n";
$t0 = microtime(true);
$r2 = (new ImportadorDeDemonstrativo)->importar($arquivo, basename($arquivo), null);
echo '  reimportação: '.implode(',', array_unique(array_column($r2['remessas'], 'situacao'))).' ('.round(microtime(true) - $t0, 1)."s) | remessas no banco: ".DemonstrativoRemessa::count()."\n";

// ---- 3. cobertura da ligação, por remessa (só onde há conferência da etapa 1 daquele mês)
echo "\nLIGAÇÃO POR GUIA (itens do demonstrativo x etapa 1)\n";
$linhas = DB::table('demonstrativo_remessas as r')->join('unidades as u', 'u.id', '=', 'r.unidade_id')->orderBy('r.competencia')->orderBy('u.slug')
    ->get(['r.id', 'r.competencia', 'u.slug', 'r.itens', 'r.dt_inicio', 'r.dt_fim']);
$tot = ['completa' => 0, 'so_rast' => 0, 'sem_rast' => 0];
foreach ($linhas as $x) {
    $c = DB::table('demonstrativo_itens')->where('remessa_id', $x->id)->selectRaw('ligacao, count(*) n')->groupBy('ligacao')->pluck('n', 'ligacao');
    $temConf = DB::table('conferencias')->where('unidade_id', DB::table('unidades')->where('slug', $x->slug)->value('id'))->whereBetween('competencia', [substr($x->dt_inicio, 0, 7), substr($x->dt_fim, 0, 7)])->exists();
    if ($temConf) {
        foreach ($tot as $k => $_) {
            $tot[$k] += (int) ($c[$k] ?? 0);
        }
    }
    echo sprintf("  %s %-7s %5d itens  completa=%-5d so_rast=%-5d sem_rast=%-5d %s\n", $x->competencia, $x->slug, $x->itens, $c['completa'] ?? 0, $c['so_rast'] ?? 0, $c['sem_rast'] ?? 0, $temConf ? '' : '(sem conferência da etapa 1)');
}
$soma = array_sum($tot);
echo '  nas remessas com etapa 1: '.json_encode($tot).($soma ? ' -> completa '.round(100 * $tot['completa'] / $soma, 1).'%' : '')."\n";

// ---- 4. a guia ligou a pessoa certa? (nome completo do demonstrativo x paciente do Klingo)
function comparar(string $gabarito, string $klingo): string
{
    $a = Nomes::tokens($gabarito);
    $b = Nomes::tokens($klingo);
    if ($a === [] || $b === []) {
        return 'SEM_NOME';
    }
    $sa = $a;
    $sb = $b;
    sort($sa);
    sort($sb);
    if ($sa === $sb) {
        return 'igual';
    }
    if (Nomes::casaTruncado($gabarito, $klingo) === Nomes::EXATO || Nomes::casaTruncado($klingo, $gabarito) === Nomes::EXATO) {
        return 'compativel';
    }
    if (Nomes::casaTruncado($gabarito, $klingo) !== null || Nomes::casaTruncado($klingo, $gabarito) !== null) {
        return 'grafia';
    }
    similar_text(implode(' ', $sa), implode(' ', $sb), $pct);

    return $pct >= 88 ? 'grafia' : 'DIFERENTE';
}
$pessoas = [];
$ruins = [];
$completas = DB::table('demonstrativo_itens as d')->join('conferencia_itens as c', 'c.id', '=', 'd.conferencia_item_id')
    ->where('d.ligacao', 'completa')->get(['d.guia', 'd.beneficiario', 'c.paciente', 'c.data']);
foreach ($completas as $x) {
    $cat = comparar((string) $x->beneficiario, (string) $x->paciente);
    $pessoas[$cat] = ($pessoas[$cat] ?? 0) + 1;
    if ($cat === 'DIFERENTE') {
        $ruins[] = "guia {$x->guia} {$x->data}: demonstrativo='{$x->beneficiario}' x Klingo='{$x->paciente}'";
    }
}
echo "\nPESSOA CERTA? ".count($completas).' itens ligados: '.json_encode($pessoas)."\n";
foreach (array_slice($ruins, 0, 15) as $x) {
    echo "   $x\n";
}
echo '  marcados pelo sistema como «pessoa diferente»: '.DB::table('demonstrativo_itens')->where('pessoa_diferente', true)->count()." (deve ser igual ao DIFERENTE acima)\n";

// ---- 4b. cobertura de verdade: itens com rastreabilidade cuja data está dentro de algum export do Klingo
$cob = [];
foreach (DB::table('importacoes')->where('tipo', 'klingo')->get(['unidade_id', 'periodo_inicio', 'periodo_fim']) as $x) {
    $cob[$x->unidade_id][] = [$x->periodo_inicio, $x->periodo_fim];
}
$dentro = ['completa' => 0, 'so_rast' => 0];
foreach (DB::table('demonstrativo_itens as d')->join('demonstrativo_remessas as r', 'r.id', '=', 'd.remessa_id')->whereIn('d.ligacao', ['completa', 'so_rast'])->get(['r.unidade_id', 'd.dt_item', 'd.ligacao']) as $x) {
    foreach ($cob[$x->unidade_id] ?? [] as [$a, $b]) {
        if ($x->dt_item >= $a && $x->dt_item <= $b) {
            $dentro[$x->ligacao]++;
            break;
        }
    }
}
echo "\nONDE O KLINGO COBRE O DIA: ".json_encode($dentro).' -> completa '.round(100 * $dentro['completa'] / max(1, array_sum($dentro)), 1)."%\n";
echo 'GUIAS REPETIDAS NO DEMONSTRATIVO: '.DB::table('demonstrativo_itens')->where('guia_repetida', true)->count().' linhas de '.DB::table('demonstrativo_itens')->whereNotNull('guia')->selectRaw('count(distinct guia) n')->value('n')." guias distintas\n";

// ---- 5. valor do Klingo x valor apresentado à Unimed (por atendimento do Klingo)
echo "\nVALOR: Klingo x apresentado à Unimed (atendimentos do Klingo ligados, um valor por atendimento)\n";
$por = DB::table('demonstrativo_itens as d')->join('conferencia_itens as c', 'c.id', '=', 'd.conferencia_item_id')
    ->where('d.ligacao', 'completa')->groupBy('d.conferencia_item_id', 'c.valor_klingo', 'c.classe', 'c.qtd_klingo')
    ->selectRaw('d.conferencia_item_id as id, c.valor_klingo as vk, c.classe, c.qtd_klingo as q, sum(d.vl_apresentado) as va')->get();
$cat = ['igual' => [0, 0.0], 'klingo_maior' => [0, 0.0], 'klingo_menor' => [0, 0.0]];
$porClasse = [];
foreach ($por as $x) {
    $dif = round((float) $x->vk - (float) $x->va, 2);
    $k = abs($dif) < 0.01 ? 'igual' : ($dif > 0 ? 'klingo_maior' : 'klingo_menor');
    $cat[$k][0]++;
    $cat[$k][1] += $dif;
    if ($k !== 'igual') {
        $porClasse[$x->classe][$k] = ($porClasse[$x->classe][$k] ?? 0) + 1;
    }
}
foreach ($cat as $k => [$n, $v]) {
    echo sprintf("  %-13s %6d atendimentos  diferença acumulada R$ %s\n", $k, $n, number_format($v, 2, ',', '.'));
}
foreach ($porClasse as $classe => $v) {
    echo "  divergem em $classe: ".json_encode($v)."\n";
}

// ---- 6. os avisos de tempo da etapa 1 teriam pegado as glosas? Dois sinais, dois motivos.
echo "\nAVISOS DA ETAPA 1 x GLOSA (itens com guia na rastreabilidade)\n";
$tem = fn (string $c) => "exists (select 1 from demonstrativo_motivos m where m.item_id = d.id and m.codigo = '$c')";
$m = DB::table('demonstrativo_itens as d')->whereIn('d.ligacao', ['completa', 'so_rast'])
    ->selectRaw('d.alerta_tempo as alerta, (d.duracao_min is null) as sem_saida, ('.$tem('CM107').') as cm107, ('.$tem('CM100').') as cm100, count(*) as n, sum(d.vl_glosa) as glosa')
    ->groupBy('d.alerta_tempo', DB::raw('(d.duracao_min is null)'), DB::raw('('.$tem('CM107').')'), DB::raw('('.$tem('CM100').')'))->get();
$curta = ['tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0];
$semSaida = ['tp' => 0, 'fp' => 0, 'fn' => 0, 'tn' => 0];
$vlCurta = $vlSemSaida = 0.0;
foreach ($m as $x) {
    if (! $x->sem_saida) {
        $k = $x->alerta ? ($x->cm107 ? 'tp' : 'fp') : ($x->cm107 ? 'fn' : 'tn');
        $curta[$k] += (int) $x->n;
        $vlCurta += $k === 'tp' ? (float) $x->glosa : 0;
    }
    $k = $x->sem_saida ? ($x->cm100 ? 'tp' : 'fp') : ($x->cm100 ? 'fn' : 'tn');
    $semSaida[$k] += (int) $x->n;
    $vlSemSaida += $k === 'tp' ? (float) $x->glosa : 0;
}
$pr = fn (array $a) => sprintf('precisão %s | cobertura %s', $a['tp'] + $a['fp'] ? round($a['tp'] / ($a['tp'] + $a['fp']), 3) : 'n/a', $a['tp'] + $a['fn'] ? round($a['tp'] / ($a['tp'] + $a['fn']), 3) : 'n/a');
echo '  sessão curta (com check-out) x CM107: '.json_encode($curta).' | '.$pr($curta).' | glosa avisada R$ '.number_format($vlCurta, 2, ',', '.')."\n";
echo '  sem check-out x CM100 (biometria): '.json_encode($semSaida).' | '.$pr($semSaida).' | glosa avisada R$ '.number_format($vlSemSaida, 2, ',', '.')."\n";

// ---- 7. motivos mais caros no período com etapa 1
echo "\nMOTIVOS (itens e valor dos itens que carregam o motivo; um item com 2 motivos conta nos dois)\n";
foreach (DB::table('demonstrativo_motivos as m')->join('demonstrativo_itens as d', 'd.id', '=', 'm.item_id')->whereNotNull('m.codigo')
    ->groupBy('m.codigo')->orderByRaw('sum(d.vl_glosa) desc')->limit(8)->selectRaw('m.codigo, count(*) n, sum(d.vl_glosa) v')->get() as $x) {
    echo sprintf("  %-10s %6d itens  R$ %s\n", $x->codigo, $x->n, number_format((float) $x->v, 2, ',', '.'));
}

// ---- 8. conferência cruzada de formato: o .xls original da Unimed (TSV, datas dd/mm) deve dar a MESMA remessa do CSV do pipeline
echo "\nCONFERÊNCIA CRUZADA DE FORMATO (.xls original x CSV consolidado já importado)\n";
$originais = array_merge(glob($pastaKlingo.'/*RELATORIO_CPLS*.xls'), glob($pastaKlingo.'/*RELATORIO_CPLS*.XLS'));
natsort($originais);
$cont = ['ja_importada' => 0, 'nova' => 0, 'reemissao' => 0, 'sem_unidade' => 0, 'recusado' => 0];
foreach ($originais as $f) {
    try {
        $rr = (new ImportadorDeDemonstrativo)->importar($f, basename($f), null);
    } catch (ArquivoInvalido $e) {
        $cont['recusado']++;
        echo '  '.basename($f).' RECUSADO: '.$e->getMessage()."\n";

        continue;
    }
    foreach ($rr['remessas'] as $x) {
        $cont[$x['situacao']]++;
        echo sprintf("  %-34s %s %-8s %5d itens R$ %s glosa -> %s%s\n", basename($f), $x['competencia'], $x['unidade'] ?? '—', $x['itens'], number_format($x['vl_apresentado'], 2, ',', '.'), $x['situacao'], $x['situacao'] === 'ja_importada' ? '' : ' (conteúdo diferente do consolidado)');
    }
    foreach ($rr['avisos'] as $a) {
        echo "     aviso: $a\n";
    }
}
echo '  resumo: '.json_encode($cont)."\n";
