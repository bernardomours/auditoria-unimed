<?php

namespace App\Console\Commands;

use App\Services\Auditoria\ArquivoInvalido;
use App\Services\Auditoria\ImportadorDeDemonstrativo;
use App\Support\Formato;
use Illuminate\Console\Command;

class ImportarDemonstrativo extends Command
{
    protected $signature = 'demonstrativo:importar {arquivo : Demonstrativo da Unimed (.xls em texto, CSV consolidado ou PDF)} {--competencia= : Só esta competência (AAAA-MM ou MM/AAAA)}';

    protected $description = 'Importa o demonstrativo de produção da Unimed (uma remessa por prestador e competência) e liga as guias à etapa 1';

    public function handle(ImportadorDeDemonstrativo $importador): int
    {
        $caminho = (string) $this->argument('arquivo');
        if (! is_file($caminho)) {
            $this->error('Arquivo não encontrado: '.$caminho);

            return self::FAILURE;
        }

        try {
            $r = $importador->importar($caminho, basename($caminho), null, $this->option('competencia'));
        } catch (ArquivoInvalido $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rotulos = ['nova' => 'importada', 'reemissao' => 'NOVA VERSÃO', 'ja_importada' => 'já existia', 'completada' => 'completada com o .xls', 'sem_unidade' => 'SEM UNIDADE'];
        $this->table(
            ['Competência', 'Prestador', 'Unidade', 'Versão', 'Itens', 'Apresentado', 'Glosa', 'Situação'],
            array_map(fn (array $x) => [
                $x['competencia'], $x['prestador'], $x['unidade'] ?? '—', $x['versao'] ?? '—', Formato::numero($x['itens']),
                Formato::moeda($x['vl_apresentado']), Formato::moeda($x['vl_glosa']), $rotulos[$x['situacao']],
            ], $r['remessas']),
        );
        foreach ($r['avisos'] as $aviso) {
            $this->warn($aviso);
        }
        $semUnidade = array_filter($r['remessas'], fn (array $x) => $x['situacao'] === 'sem_unidade');
        if ($semUnidade) {
            $this->error('Prestador sem unidade cadastrada: '.implode(', ', array_unique(array_column($semUnidade, 'prestador'))).'. Essas remessas não foram importadas.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
