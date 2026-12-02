<?php

namespace App\Console\Commands;

use App\Services\Auditoria\ArquivoInvalido;
use App\Services\Auditoria\ImportadorDeRecursos;
use App\Support\Formato;
use Illuminate\Console\Command;

class ImportarRecursos extends Command
{
    protected $signature = 'recursos:importar {arquivo : CSV de recursos de glosa (gerado do PDF do demonstrativo por tools/recursos/extrair_recursos.py)}';

    protected $description = 'Importa os recursos de glosa pagos pela Unimed (seção PG RECURSO DE GLOSAS do demonstrativo em PDF)';

    public function handle(ImportadorDeRecursos $importador): int
    {
        $caminho = (string) $this->argument('arquivo');
        if (! is_file($caminho)) {
            $this->error('Arquivo não encontrado: '.$caminho);

            return self::FAILURE;
        }

        try {
            $r = $importador->importar($caminho, basename($caminho), null);
        } catch (ArquivoInvalido $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $rotulos = ['nova' => 'importada', 'reemissao' => 'NOVA VERSÃO', 'ja_importada' => 'já existia', 'sem_unidade' => 'SEM UNIDADE'];
        $this->table(
            ['Competência', 'Prestador', 'Unidade', 'Versão', 'Itens', 'Apresentado', 'Liberado', 'Situação'],
            array_map(fn (array $x) => [
                $x['competencia'], $x['prestador'], $x['unidade'] ?? '—', $x['versao'] ?? '—', Formato::numero($x['itens']),
                Formato::moeda($x['vl_apresentado']), Formato::moeda($x['vl_liberado']), $rotulos[$x['situacao']],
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
