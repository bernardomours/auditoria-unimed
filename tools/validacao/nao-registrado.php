<?php

// Classifica cada "nao_registrado" contra o gabarito (guias solicitadas), lendo o banco descartável da avaliação.
// Incluído por avaliar.php; também roda sozinho depois dele (banco descartável em sys_get_temp_dir()).
require_once dirname(__DIR__, 2).'/vendor/autoload.php';

use App\Services\Auditoria\LeitorTabular;
use App\Services\Auditoria\Nomes;
use App\Services\Auditoria\Normalizador;

$db = new PDO('sqlite:'.sys_get_temp_dir().'/auditoria-validacao/eval.sqlite');
$drive = ($drive ?? 'H:/Meu Drive/processed').'/unimed__guias_nao_apresentadas';

if (! function_exists('compativel')) {
function compativel(string $a, string $b): bool
{
    $sa = Nomes::tokens($a);
    $sb = Nomes::tokens($b);
    sort($sa);
    sort($sb);
    if ($sa === $sb || Nomes::casaTruncado($a, $b) !== null || Nomes::casaTruncado($b, $a) !== null) {
        return true;
    }
    similar_text(implode(' ', $sa), implode(' ', $sb), $pct);

    return $pct >= 88;
}
}

$solic = [];
foreach (glob($drive.'/*GUIAS_NAO_APRESENTADAS*.csv') as $f) {
    foreach (LeitorTabular::ler($f)['linhas'] as $l) {
        $d = Normalizador::data($l['SOLICITACAO'] ?? '');
        $g = trim($l['GUIA'] ?? '');
        if ($d && $g !== '') {
            $solic[$d][$g] = trim($l['BENEFICIARIO'] ?? '');
        }
    }
}

$rastData = [];
foreach ($db->query('select guia, data from rastreabilidade_guias') as $r) {
    $rastData[$r['guia']] = $r['data'];
}
$usadaPor = []; // guia => status do item que a usa
foreach ($db->query("select status, guias from conferencia_itens where guias is not null and guias != '[]'") as $r) {
    foreach (json_decode($r['guias'], true) as $g) {
        $usadaPor[$g] = $r['status'];
    }
}

$cat = [];
$ex = [];
foreach ($db->query("select id, data, paciente, classe, qtd_klingo, profissional, conferencia_id from conferencia_itens where status = 'nao_registrado'") as $it) {
    $d = $it['data'];
    $cands = [];
    foreach ($solic[$d] ?? [] as $g => $nome) {
        if (compativel($nome, $it['paciente'])) {
            $cands[] = $g;
        }
    }
    if ($cands === []) {
        $k = 'B_nenhuma_guia_solicitada_no_dia';
    } else {
        $naoRegistradas = array_filter($cands, fn ($g) => ! isset($rastData[$g]));
        $outroDia = array_filter($cands, fn ($g) => isset($rastData[$g]) && $rastData[$g] !== $d);
        $semKlingo = array_filter($cands, fn ($g) => isset($rastData[$g]) && $rastData[$g] === $d && ($usadaPor[$g] ?? '') === 'sem_klingo');
        if ($semKlingo) {
            $k = 'A5_ENGINE_PERDEU: guia do dia ficou sobrando na Unimed';
        } elseif ($naoRegistradas) {
            $k = 'A1_guia_solicitada_e_nunca_registrada_pela_Unimed';
        } elseif ($outroDia) {
            $k = 'A4_guia_solicitada_registrada_em_OUTRO_dia';
        } else {
            $k = 'A3_guias_do_dia_ja_pareadas_a_outras_linhas';
        }
    }
    $cat[$k] = ($cat[$k] ?? 0) + 1;
    if (! str_starts_with($k, 'A1') && count($ex[$k] ?? []) < 6) {
        $ex[$k][] = "{$it['data']} {$it['paciente']} ({$it['classe']} x{$it['qtd_klingo']}) cands=".implode(',', $cands);
    }
}
ksort($cat);
echo "NAO REGISTRADO (".array_sum($cat).") classificado contra as guias solicitadas no MESMO dia:\n";
foreach ($cat as $k => $n) {
    echo sprintf("  %4d  %s\n", $n, $k);
}
foreach ($ex as $k => $linhas) {
    echo "\n  exemplos $k:\n";
    foreach ($linhas as $x) {
        echo "     $x\n";
    }
}
