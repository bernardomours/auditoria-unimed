<?php

// Validação da etapa 3 (recursos de glosa pagos x glosa original) com dados reais:
//   PDF do demonstrativo -> CSV de recursos (tools/recursos/extrair_recursos.py) -> importação -> ligação por guia.
// Mede, sem imprimir nome de paciente:
//   - integridade (contas da importação, idempotência, reemissão);
//   - quantos recursos ligam a UMA glosa original, e se o valor, o nome e a conta batem;
//   - se «liberado do ciclo + recursos pagos» fecha com o «Total» do RESUMO do PDF.
// Roda em banco e armazenamento DESCARTÁVEIS (contêm nome de paciente: apague a pasta depois).
//
// uso: php -d memory_limit=1024M tools/validacao/recursos.php <CSV de recursos> <demonstrativo .xls do ciclo>... \
//        --consolidado=<CSV consolidado do pipeline> --glosa=AAAA-MM [--total-pdf=497916,00]
//   Exemplo (Natal, 09/2026):
//   php -d memory_limit=1024M tools/validacao/recursos.php NAT_RECURSOS_202609.csv NAT_RELATORIO_CPLS_202609.xls \
//        --consolidado="H:/Meu Drive/processed/unimed__demonstrativo_producao_xls/unimed__demonstrativo_producao_xls.csv" --glosa=2026-03 --total-pdf=497916,00

$scratch = sys_get_temp_dir().'/auditoria-validacao-recursos';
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
use App\Models\RecursoRemessa;
use App\Models\User;
use App\Services\Auditoria\ConferenciaDeRecursos;
use App\Services\Auditoria\ImportadorDeDemonstrativo;
use App\Services\Auditoria\ImportadorDeRecursos;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

$args = [];
$opcoes = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) {
        $opcoes[$m[1]] = $m[2];
    } else {
        $args[] = $a;
    }
}
if (count($args) < 1 || empty($opcoes['consolidado']) || empty($opcoes['glosa'])) {
    exit("uso: php -d memory_limit=1024M tools/validacao/recursos.php <CSV de recursos> [demonstrativo .xls do ciclo ...] --consolidado=<CSV> --glosa=AAAA-MM [--total-pdf=497916,00]\n");
}
[$csvRecursos] = $args;
$demonstrativosDoCiclo = array_slice($args, 1);

echo 'DB em uso: '.config('database.connections.sqlite.database')."\n";
Artisan::call('migrate:fresh', ['--force' => true]);
Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\ReferenciaSeeder', '--force' => true]);
User::create(['name' => 'Validação', 'email' => 'validacao@exemplo.test', 'password' => Hash::make('validacao-descartavel-123')]);

$t0 = microtime(true);
$imp = new ImportadorDeDemonstrativo;
$r = $imp->importar($opcoes['consolidado'], basename($opcoes['consolidado']), null, $opcoes['glosa']);
echo sprintf("Glosas de %s importadas do consolidado: %d remessa(s) em %.1fs\n", $opcoes['glosa'], count($r['remessas']), microtime(true) - $t0);
foreach ($demonstrativosDoCiclo as $arquivo) {
    $r = $imp->importar($arquivo, basename($arquivo), null);
    foreach ($r['remessas'] as $x) {
        echo sprintf("Demonstrativo do ciclo: %s %s, %d itens, liberado R$ %s (%s)\n", $x['competencia'], $x['unidade'], $x['itens'], number_format($x['vl_apresentado'] - $x['vl_glosa'], 2, ',', '.'), $x['situacao']);
    }
}

$importador = new ImportadorDeRecursos;
$r = $importador->importar($csvRecursos, basename($csvRecursos), null);
foreach ($r['remessas'] as $x) {
    echo sprintf("Recursos: %s %s, %d itens, apresentado R$ %s, liberado R$ %s (%s)\n", $x['competencia'], $x['unidade'], $x['itens'], number_format($x['vl_apresentado'], 2, ',', '.'), number_format($x['vl_liberado'], 2, ',', '.'), $x['situacao']);
}
$again = $importador->importar($csvRecursos, basename($csvRecursos), null);
echo 'Reimportar o mesmo arquivo: '.$again['remessas'][0]['situacao']."\n";

$servico = new ConferenciaDeRecursos;
foreach (RecursoRemessa::with('unidade')->where('vigente', true)->get() as $remessa) {
    $analise = $servico->analisar($remessa);
    $resumo = $servico->resumir($remessa, $analise);
    $ligacoes = array_count_values(array_column($analise, 'ligacao'));
    $valores = array_count_values(array_map(fn ($a) => $a['valor'] ?? 'sem glosa', $analise));
    echo "\n== {$remessa->unidade->nome} {$remessa->competencia} ==\n";
    echo sprintf("itens %d, guias %d | recorrido R$ %s | pago R$ %s | apresentado sem liberação R$ %s\n", $resumo['itens'], $resumo['guias'], number_format($resumo['recursado'], 2, ',', '.'), number_format($resumo['liberado'], 2, ',', '.'), number_format($resumo['apresentado'], 2, ',', '.'));
    echo 'ligação: '.json_encode($ligacoes)."\n";
    echo 'valor do recurso x glosa original: '.json_encode($valores)."\n";
    echo 'alertas: '.json_encode(array_filter($resumo['alertas']))." | itens com alerta: {$resumo['com_alerta']}\n";
    echo sprintf("glosa original ligada R$ %s, paga R$ %s (%s%%)\n", number_format($resumo['glosa_ligada'], 2, ',', '.'), number_format($resumo['liberado_ligado'], 2, ',', '.'), $resumo['glosa_ligada'] > 0 ? number_format(100 * $resumo['liberado_ligado'] / $resumo['glosa_ligada'], 1, ',', '.') : '—');
    foreach ($resumo['origens'] as $o) {
        echo sprintf("  origem: glosa de %s, motivo %s: %d itens, glosa R$ %s, pago R$ %s, sem liberação R$ %s, demora %s mês(es)\n", $o['competencia'] ?? 'sem glosa original', $o['motivos'], $o['itens'], number_format($o['glosa'], 2, ',', '.'), number_format($o['liberado'], 2, ',', '.'), number_format($o['sem_liberacao'], 2, ',', '.'), $o['atraso'] ?? '—');
    }

    $demo = DemonstrativoRemessa::where('unidade_id', $remessa->unidade_id)->where('competencia', $remessa->competencia)->where('vigente', true)->first();
    if ($demo) {
        $total = round($demo->vl_liberado + $remessa->vl_liberado, 2);
        echo sprintf("liberado do ciclo R$ %s + recursos R$ %s = R$ %s", number_format($demo->vl_liberado, 2, ',', '.'), number_format($remessa->vl_liberado, 2, ',', '.'), number_format($total, 2, ',', '.'));
        if (! empty($opcoes['total-pdf'])) {
            $esperado = (float) str_replace(',', '.', str_replace('.', '', $opcoes['total-pdf']));
            echo ' | Total do RESUMO do PDF R$ '.$opcoes['total-pdf'].': '.(abs($esperado - $total) < 0.005 ? 'BATE' : 'NÃO BATE');
        }
        echo "\n";
    }
}
echo "\nBanco descartável em {$scratch}: contém nome de paciente, apague a pasta depois.\n";
