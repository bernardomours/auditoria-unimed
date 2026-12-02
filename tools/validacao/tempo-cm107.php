<?php

// O alerta "tempo abaixo do esperado" acerta as glosas CM107 (tempo de execucao insuficiente) que a Unimed aplicou?
require dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Enums\Classe;

$db = new PDO('sqlite:'.sys_get_temp_dir().'/auditoria-validacao/eval.sqlite');
$drive = $argv[1] ?? 'H:/Meu Drive/processed';
$guias = [];
foreach ($db->query('select guia, classe, quant, checkin, checkout, data from rastreabilidade_guias') as $r) {
    $dur = ($r['checkin'] && $r['checkout'] && strtotime($r['checkout']) > strtotime($r['checkin'])) ? (strtotime($r['checkout']) - strtotime($r['checkin'])) / 60 : null;
    $esp = $r['quant'] * Classe::minutosPorSessao($r['classe']);
    $guias[$r['guia']] = ['dur' => $dur, 'esp' => $esp, 'data' => $r['data'], 'classe' => $r['classe']];
}
echo 'guias da rastreabilidade importada: '.count($guias)."\n";

$h = fopen($drive.'/unimed__demonstrativo_producao_xls/unimed__demonstrativo_producao_xls.csv', 'r');
$cab = array_map(fn ($c) => trim(iconv('Windows-1252', 'UTF-8//IGNORE', $c)), fgetcsv($h, null, ';', '"', ''));
$iG = array_search('Guia', $cab);
$iGl = array_search('Glosas', $cab);
$iVg = array_search('Vl glosa', $cab);
$iComp = array_search('Comp', $cab);
$dem = [];
$comps = [];
while (($l = fgetcsv($h, null, ';', '"', '')) !== false) {
    $g = trim($l[$iG] ?? '');
    if (isset($guias[$g])) {
        $dem[$g]['glosa'] = ($dem[$g]['glosa'] ?? '').' '.($l[$iGl] ?? '');
        $dem[$g]['vl'] = ($dem[$g]['vl'] ?? 0) + (float) str_replace(',', '.', $l[$iVg] ?? '0');
        $comps[$l[$iComp]] = true;
    }
}
fclose($h);
echo 'guias encontradas no demonstrativo: '.count($dem).' | competencias: '.implode(',', array_keys($comps))."\n";

$tp = $fp = $fn = $tn = 0;
$razoesCm107 = [];
$razoesOk = [];
$cm107 = 0;
foreach ($dem as $g => $d) {
    $isCm = str_contains($d['glosa'], 'CM107');
    $x = $guias[$g];
    $alerta = $x['dur'] === null || $x['dur'] < $x['esp'] * \App\Services\Auditoria\ExecutorDeConferencia::FRACAO_TEMPO_MINIMA;
    $cm107 += $isCm ? 1 : 0;
    if ($x['dur'] !== null) {
        if ($isCm) {
            $razoesCm107[] = $x['dur'] / max(1, $x['esp']);
        } else {
            $razoesOk[] = $x['dur'] / max(1, $x['esp']);
        }
    }
    if ($alerta && $isCm) {
        $tp++;
    } elseif ($alerta) {
        $fp++;
    } elseif ($isCm) {
        $fn++;
    } else {
        $tn++;
    }
}
echo "guias com CM107: $cm107 de ".count($dem)."\n";
$nulos = $nulosGlosa = $nulosCm = 0;
$maxCm = 0;
foreach ($dem as $g => $d) {
    $x = $guias[$g];
    if ($x['dur'] === null) {
        $nulos++;
        $nulosGlosa += $d['vl'] > 0 ? 1 : 0;
        $nulosCm += str_contains($d['glosa'], 'CM107') ? 1 : 0;
    } elseif (str_contains($d['glosa'], 'CM107')) {
        $maxCm = max($maxCm, $x['dur'] / max(1, $x['esp']));
    }
}
echo "guias SEM check-out valido: $nulos (com alguma glosa: $nulosGlosa; com CM107: $nulosCm) | maior razao duracao/esperado entre as CM107: ".round($maxCm, 3)."\n";
echo "alerta de tempo x CM107: acertos(TP)=$tp  alertas sem glosa(FP)=$fp  glosas sem alerta(FN)=$fn  sem alerta e sem glosa(TN)=$tn\n";
echo 'precisao='.($tp + $fp ? round($tp / ($tp + $fp), 3) : 'n/a').'  cobertura='.($tp + $fn ? round($tp / ($tp + $fn), 3) : 'n/a')."\n";
sort($razoesCm107);
sort($razoesOk);
$q = fn (array $a, float $p) => $a ? round($a[(int) (($p) * (count($a) - 1))], 3) : 'n/a';
echo "razao duracao/esperado — com CM107: n=".count($razoesCm107).' p10='.$q($razoesCm107, .1).' mediana='.$q($razoesCm107, .5).' p90='.$q($razoesCm107, .9)."\n";
echo "razao duracao/esperado — sem CM107: n=".count($razoesOk).' p10='.$q($razoesOk, .1).' mediana='.$q($razoesOk, .5).' p90='.$q($razoesOk, .9)."\n";
foreach ([0.5, 0.6, 0.7, 0.75, 0.8, 0.85, 0.9] as $lim) {
    $ptp = count(array_filter($razoesCm107, fn ($r) => $r < $lim));
    $pfp = count(array_filter($razoesOk, fn ($r) => $r < $lim));
    echo sprintf("  limiar razao < %.2f: pega %d/%d CM107, alerta %d sem glosa\n", $lim, $ptp, count($razoesCm107), $pfp);
}
