<?php

// Avaliação de confiabilidade em escala: 15 exports reais do Klingo x rastreabilidade do Drive,
// com gabarito independente (nome completo por guia nas "guias não apresentadas").
// Roda em banco e armazenamento DESCARTÁVEIS; não toca no banco de desenvolvimento.

$scratch = sys_get_temp_dir().'/auditoria-validacao';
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

use App\Models\Conferencia;
use App\Models\Importacao;
use App\Models\Operadora;
use App\Models\Unidade;
use App\Services\Auditoria\ArquivoInvalido;
use App\Services\Auditoria\ExecutorDeConferencia;
use App\Services\Auditoria\ImportadorDeArquivos;
use App\Services\Auditoria\LeitorTabular;
use App\Services\Auditoria\MotorDeCruzamento;
use App\Services\Auditoria\Nomes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

if (! isset($argv[1])) {
    exit("uso: php tools/validacao/avaliar.php <pasta com os exports do Klingo> [pasta processed do Drive]\n");
}
$pastaKlingo = $argv[1];
$drive = $argv[2] ?? 'H:/Meu Drive/processed';
echo "DB em uso: ".config('database.connections.sqlite.database')."\n";
Artisan::call('migrate:fresh', ['--force' => true]);
Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\ReferenciaSeeder', '--force' => true]);

$imp = new ImportadorDeArquivos;

// ---- 1. importar os exports do Klingo
$files = glob($pastaKlingo.'/*.xls');
natsort($files);
foreach ($files as $f) {
    try {
        $r = $imp->importar($f, basename($f), Importacao::KLINGO, null);
        $i = $r['importacao'];
        echo sprintf("klingo %-14s -> %-8s %5d linhas %s\n", basename($f), Unidade::find($i->unidade_id)->slug, $i->linhas, $i->cobertura());
    } catch (ArquivoInvalido $e) {
        echo basename($f).' RECUSADO: '.$e->getMessage()."\n";
    }
}

// ---- 2. índice da rastreabilidade no Drive
$indice = [];
foreach (glob($drive.'/unimed__rastreabilidade_cirurgica/*.csv') as $f) {
    if (preg_match('/^(MOS|NAT)_RASTREABILIDADE_(\d{2})(\d{2})(\d{4})/', basename($f), $m)) {
        $indice[$m[1]][$m[4].'-'.$m[3].'-'.$m[2]][] = $f;
    }
}

// ---- 3. gabarito: guia -> nome completo
$oraculo = [];
foreach (glob($drive.'/unimed__guias_nao_apresentadas/*GUIAS_NAO_APRESENTADAS*.csv') as $f) {
    foreach (LeitorTabular::ler($f)['linhas'] as $l) {
        $g = trim($l['GUIA'] ?? '');
        if ($g !== '') {
            $oraculo[$g] = trim($l['BENEFICIARIO'] ?? '');
        }
    }
}
echo 'gabarito: '.count($oraculo)." guias\n";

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
    if ($pct >= 88) {
        return 'grafia';
    }

    return 'DIFERENTE';
}

// ---- 4. rodar uma conferência por unidade e mês do Klingo
$executor = new ExecutorDeConferencia;
$operadora = Operadora::first();
$meses = DB::table('klingo_atendimentos')->join('importacoes', 'importacoes.id', '=', 'klingo_atendimentos.importacao_id')
    ->selectRaw("importacoes.unidade_id as u, substr(klingo_atendimentos.data,1,7) as m")->distinct()->orderBy('u')->orderBy('m')->get();

$G = ['conferencias' => 0, 'klingo_linhas' => 0, 'klingo_sessoes' => 0, 'contas_falhas' => 0, 'pareados' => 0, 'ref' => [], 'status' => [], 'instavel' => 0, 'grupos' => 0];
$ruins = [];
$fn = [];
$indet = [];
$aprox = ['paciente' => [], 'profissional' => []];
$semRast = [];
$avisosTodos = [];
$div = [];
$dup = [];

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
                    $r = $imp->importar($arq, basename($arq), Importacao::RASTREABILIDADE, null);
                } catch (ArquivoInvalido $e) {
                    echo '  rast recusado '.basename($arq).': '.$e->getMessage()."\n";

                    continue;
                }
                if ($r['importacao']->unidade_id !== $unidade->id) {
                    echo '  !!! unidade do arquivo '.basename($arq)." difere do prefixo\n";
                }
                $idsR[] = $r['importacao']->id;
            }
        }
    }
    $idsK = Importacao::where('tipo', 'klingo')->where('unidade_id', $unidade->id)->where('periodo_fim', '>=', $ini)->where('periodo_inicio', '<=', $fimMes)->pluck('id')->all();
    if ($idsR === []) {
        $nk = DB::table('klingo_atendimentos')->whereIn('importacao_id', $idsK)->whereBetween('data', [$ini, $fimMes])->count();
        $semRast[] = "{$unidade->slug} {$mm->m}: $nk linhas do Klingo, nenhuma rastreabilidade no Drive";

        continue;
    }

    try {
        $c = $executor->executar($unidade, $operadora, $mm->m, null, $idsK, $idsR, 3, null);
    } catch (ArquivoInvalido $e) {
        echo "  {$unidade->slug} {$mm->m}: NAO EXECUTOU: ".$e->getMessage()."\n";

        continue;
    }
    $G['conferencias']++;
    $res = $c->resumo;
    $G['klingo_linhas'] += $res['klingo']['linhas'];
    $G['klingo_sessoes'] += $res['klingo']['sessoes'];
    if (! $res['contas_ok']) {
        $G['contas_falhas']++;
    }
    foreach ($res['avisos'] as $a) {
        $avisosTodos[] = "{$unidade->slug} {$mm->m}: $a";
    }
    $linha = [];
    foreach ($res['por_status'] as $s => $v) {
        if ($v['itens']) {
            $linha[] = "$s={$v['itens']}";
            $G['status'][$s] = ($G['status'][$s] ?? 0) + $v['itens'];
        }
    }
    echo sprintf("%-6s %s  %s a %s  K=%d linhas/%d sess  contas=%s  taxa=%s  | %s\n", $unidade->slug, $mm->m, $res['periodo'][0], $res['periodo'][1],
        $res['klingo']['linhas'], $res['klingo']['sessoes'], $res['contas_ok'] ? 'OK' : 'FALHA', $res['taxa_confirmacao'], implode(' ', $linha));

    // --- gabarito
    $itens = $c->itens()->get();
    $semKlingoPorDia = [];
    foreach ($itens as $it) {
        if ($it->status->value === 'sem_klingo') {
            $semKlingoPorDia[$it->data->toDateString()][] = $it;
        }
    }
    foreach ($itens as $it) {
        $st = $it->status->value;
        if (in_array($st, ['profissional_diferente', 'qtd_diverge', 'procedimento_diferente'], true)) {
            $div[$st][] = sprintf('%s %s %s | K: %s x%d %s | U: %s x%d guia %s | %s', $unidade->slug, $it->data->format('m-d'), $it->paciente, $it->classe, $it->qtd_klingo, $it->profissional, $it->classe_unimed, $it->qtd_unimed, implode(',', $it->guias ?? []), mb_substr((string) $it->motivo, 0, 120));
        }
        if ($st === 'sem_klingo') {
            $G['sem_klingo_total'] = ($G['sem_klingo_total'] ?? 0) + 1;
            if (str_contains((string) $it->motivo, 'duplicada')) {
                $dup[] = sprintf('%s %s %s guia %s (%s x%d)', $unidade->slug, $it->data->format('m-d'), $it->beneficiario, implode(',', $it->guias ?? []), $it->classe_unimed, $it->qtd_unimed);
            }
        }
        if ($st === 'indeterminado') {
            $indet[] = "{$unidade->slug} {$it->data->toDateString()} {$it->paciente} | guias ".implode(',', $it->guias ?? []);
        }
        if (in_array($st, ['confirmado', 'profissional_diferente', 'qtd_diverge', 'procedimento_diferente'], true)) {
            foreach ($it->guias ?? [] as $g) {
                $G['pareados']++;
                $ref = $oraculo[$g] ?? null;
                if ($ref === null) {
                    $G['ref']['sem_gabarito'] = ($G['ref']['sem_gabarito'] ?? 0) + 1;

                    continue;
                }
                $cat = comparar($ref, $it->paciente);
                $G['ref'][$cat] = ($G['ref'][$cat] ?? 0) + 1;
                if ($cat === 'DIFERENTE') {
                    $ruins[] = "{$unidade->slug} {$it->data->toDateString()} [$st] Klingo='{$it->paciente}' x Unimed(guia $g)='$ref'";
                }
            }
            if ($it->nome_aproximado) {
                $motivo = (string) $it->motivo;
                if (str_contains($motivo, 'Paciente grafado')) {
                    $aprox['paciente'][] = $motivo;
                }
                if (str_contains($motivo, 'Profissional grafado')) {
                    $aprox['profissional'][] = $motivo;
                }
            }
        } elseif (in_array($st, ['nao_registrado', 'pendente'], true)) {
            // falso negativo: o mesmo paciente existe, no mesmo dia, entre as guias que sobraram da Unimed
            foreach ($semKlingoPorDia[$it->data->toDateString()] ?? [] as $s) {
                $ref = $oraculo[$s->guias[0] ?? ''] ?? null;
                if ($ref === null) {
                    continue;
                }
                $cat = comparar($ref, $it->paciente);
                if ($cat !== 'DIFERENTE') {
                    $fn[] = "{$unidade->slug} {$it->data->toDateString()} Klingo='{$it->paciente}' ({$it->classe}, {$it->qtd_klingo}, {$it->profissional}) x guia {$s->guias[0]} ({$s->classe}, {$s->qtd_unimed}, {$s->profissional}) nome:$cat";
                }
            }
        }
    }

    // --- estabilidade: embaralhar as MESMAS linhas que o motor recebeu
    $e = $executor->preparar($unidade, $operadora, $mm->m, $idsK, $idsR);
    $assinatura = function (array $itensMotor): array {
        $g = [];
        foreach ($itensMotor as $i) {
            $chave = $i['klingo_atendimento_id'] === null ? 'R' : implode('|', [$i['data'], $i['paciente'], $i['profissional'], $i['classe'], $i['qtd_klingo']]);
            $g[$chave][] = $i['status'].':'.implode(',', array_map('strval', $i['guias'] ?? []));
        }
        foreach ($g as &$v) {
            sort($v);
        }
        unset($v);
        ksort($g);

        return $g;
    };
    $motor = new MotorDeCruzamento(3);
    $base = $assinatura($motor->executar($e['klingo'], $e['rast'], $e['opcoes'])['itens']);
    $G['grupos'] += count($base);
    mt_srand(11);
    for ($t = 0; $t < 3; $t++) {
        $k = $e['klingo'];
        $r = $e['rast'];
        shuffle($k);
        shuffle($r);
        $outro = $assinatura($motor->executar($k, $r, $e['opcoes'])['itens']);
        if ($outro !== $base) {
            $G['instavel']++;
            foreach ($base as $chave => $v) {
                if (($outro[$chave] ?? null) !== $v) {
                    echo "   instavel [$chave]: ".json_encode($v).' vs '.json_encode($outro[$chave] ?? null)."\n";
                    break;
                }
            }
        }
    }
}

echo "\n================ RESUMO ================\n";
echo "conferencias: {$G['conferencias']} | linhas Klingo: {$G['klingo_linhas']} | sessoes: {$G['klingo_sessoes']}\n";
echo "conferencia das contas que FALHARAM: {$G['contas_falhas']}\n";
echo 'status (linhas): '.json_encode($G['status'])."\n";
echo "guias pareadas verificadas contra o gabarito: {$G['pareados']} -> ".json_encode($G['ref'])."\n";
echo "estabilidade a embaralhamento: execucoes com resultado diferente = {$G['instavel']} (de ".($G['conferencias'] * 3).")\n";
echo 'indeterminados: '.count($indet)."\n";
foreach (array_slice($indet, 0, 12) as $x) {
    echo "   $x\n";
}
echo "\nPAREAMENTOS COM PESSOA DIFERENTE (erro): ".count($ruins)."\n";
foreach (array_slice($ruins, 0, 25) as $x) {
    echo "   $x\n";
}
echo "\nFALSOS NEGATIVOS CANDIDATOS (mesmo paciente no dia, nao pareado): ".count($fn)."\n";
foreach (array_slice($fn, 0, 25) as $x) {
    echo "   $x\n";
}
echo "\nNOMES APROXIMADOS: paciente=".count($aprox['paciente']).' profissional='.count($aprox['profissional'])."\n";
foreach (array_slice(array_unique($aprox['profissional']), 0, 14) as $x) {
    echo "   $x\n";
}
foreach (array_slice(array_unique($aprox['paciente']), 0, 8) as $x) {
    echo "   $x\n";
}
echo "\nGUIAS DUPLICADAS (sem Klingo, mas mesmo paciente/procedimento/profissional ja pareado): ".count($dup)." de ".($G['sem_klingo_total'] ?? 0)." sem_klingo\n";
foreach (array_slice($dup, 0, 10) as $x) {
    echo "   $x\n";
}
foreach (['profissional_diferente', 'procedimento_diferente', 'qtd_diverge'] as $tipo) {
    echo "\nDIVERGENCIAS $tipo: ".count($div[$tipo] ?? [])."\n";
    foreach (array_slice($div[$tipo] ?? [], 0, $tipo === 'qtd_diverge' ? 12 : 22) as $x) {
        echo "   $x\n";
    }
}
$pares = [];
foreach ($aprox['profissional'] as $m) {
    if (preg_match('/Profissional grafado diferente: Klingo «(.*?)» × Unimed «(.*?)»/u', $m, $x)) {
        $pares[$x[1].' | '.$x[2]] = ($pares[$x[1].' | '.$x[2]] ?? 0) + 1;
    }
}
arsort($pares);
echo "\nPROFISSIONAIS COM NOME DIFERENTE ENTRE KLINGO E UNIMED: ".count($pares)." pares distintos\n";
foreach (array_slice($pares, 0, 40, true) as $p => $n) {
    echo sprintf("   %4d  %s\n", $n, $p);
}
// ---- Consistência de identidade (independente do nome): um paciente do Klingo = uma pessoa (carteira + nascimento)
$ident = DB::table('rastreabilidade_guias')->get(['guia', 'carteira', 'nascimento'])->keyBy('guia');
$porNomeKlingo = [];
$porIdentidade = [];
foreach (DB::table('conferencia_itens')->whereIn('status', ['confirmado', 'profissional_diferente', 'qtd_diverge', 'procedimento_diferente'])->get(['paciente', 'guias']) as $it) {
    foreach (json_decode($it->guias, true) ?? [] as $g) {
        $r = $ident[$g] ?? null;
        if (! $r) {
            continue;
        }
        $id = ($r->carteira ?? '?').'|'.($r->nascimento ?? '?');
        $nome = implode(' ', Nomes::tokens($it->paciente));
        $porNomeKlingo[$nome][$id] = ($porNomeKlingo[$nome][$id] ?? 0) + 1;
        $porIdentidade[$id][$nome] = ($porIdentidade[$id][$nome] ?? 0) + 1;
    }
}
$multi = array_filter($porNomeKlingo, fn ($v) => count($v) > 1);
echo "\nCONSISTENCIA DE IDENTIDADE: ".count($porNomeKlingo)." pacientes do Klingo pareados; com MAIS DE UMA pessoa (carteira+nascimento): ".count($multi)."\n";
foreach (array_slice($multi, 0, 15, true) as $n => $v) {
    echo "   $n -> ".json_encode($v)."\n";
}
$multiId = array_filter($porIdentidade, fn ($v) => count($v) > 1);
echo 'pessoas (carteira+nascimento) ligadas a MAIS DE UM nome no Klingo: '.count($multiId)." de ".count($porIdentidade)."\n";
foreach (array_slice($multiId, 0, 12, true) as $id => $v) {
    echo "   $id -> ".implode(' / ', array_keys($v))."\n";
}
require __DIR__.'/nao-registrado.php';
echo "\nMeses sem rastreabilidade no Drive:\n";
foreach ($semRast as $x) {
    echo "   $x\n";
}
echo "\nAvisos das conferencias:\n";
foreach (array_slice($avisosTodos, 0, 20) as $x) {
    echo "   $x\n";
}
