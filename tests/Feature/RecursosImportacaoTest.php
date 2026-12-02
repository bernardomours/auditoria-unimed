<?php

namespace Tests\Feature;

use App\Models\RecursoItem;
use App\Models\RecursoRemessa;
use App\Services\Auditoria\ArquivoInvalido;
use App\Services\Auditoria\ImportadorDeDemonstrativo;
use App\Services\Auditoria\ImportadorDeRecursos;
use Database\Seeders\ReferenciaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** CSV de recursos de glosa (seção «PG RECURSO DE GLOSAS» do PDF, gerado por tools/recursos/extrair_recursos.py). */
class RecursosImportacaoTest extends TestCase
{
    use RefreshDatabase;

    private const CAB = 'Comp;Prestador;Secao;Dt item;Item;Conta;Guia;Qt item;Vl apresentado;Vl liberado;Vl glosa;Prorata;Nome';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(ReferenciaSeeder::class);
    }

    /** @param list<array<string, string>> $linhas */
    private function csv(array $linhas): string
    {
        $texto = self::CAB."\r\n";
        foreach ($linhas as $l) {
            $l += [
                'comp' => '2026-09-01', 'prest' => '38000104 - LIMEIRA E CARVALHO INTERVENCAO COMPORTAMENTAL LTDA', 'secao' => 'PG RECURSO DE GLOSAS', 'dt' => '2026-04-27',
                'item' => 'PSICOLOGIA - ABA - SESSAO - CLINICA', 'guia' => '102', 'apr' => '0,00', 'lib' => '120,00', 'nome' => 'BIA TESTE LIMA',
            ];
            $conta = $l['conta'] ?? '900'.$l['guia'];
            $texto .= implode(';', [$l['comp'], $l['prest'], $l['secao'], $l['dt'], $l['item'], $conta, $l['guia'], '1', $l['apr'], $l['lib'], '0,00', '0,00', $l['nome']])."\r\n";
        }

        return $texto;
    }

    private function arquivo(string $conteudo, string $nome = 'MOS_RECURSOS_202609.csv'): string
    {
        $caminho = sys_get_temp_dir().'/'.uniqid('rec-', true).'-'.$nome;
        file_put_contents($caminho, $conteudo);
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));

        return $caminho;
    }

    private function importar(string $conteudo): array
    {
        return (new ImportadorDeRecursos)->importar($this->arquivo($conteudo), 'MOS_RECURSOS_202609.csv', null);
    }

    /** @return list<array<string, string>> */
    private function tresRecursos(): array
    {
        return [
            ['guia' => '102'],                                            // pago
            ['guia' => '103', 'apr' => '136,00', 'lib' => '0,00'],        // só apresentado
            ['guia' => '104', 'apr' => '50,00', 'lib' => '70,00'],        // pago em parte
        ];
    }

    public function test_importa_a_remessa_com_totais_situacoes_e_a_conferencia_das_contas(): void
    {
        $r = $this->importar($this->csv($this->tresRecursos()));

        $this->assertSame('nova', $r['remessas'][0]['situacao']);
        $remessa = RecursoRemessa::firstOrFail();
        $this->assertSame('2026-09', $remessa->competencia);
        $this->assertSame('Mossoró', $remessa->unidade->nome);
        $this->assertSame(1, $remessa->versao);
        $this->assertTrue($remessa->vigente);
        $this->assertSame(3, $remessa->itens);
        $this->assertSame(3, $remessa->guias);
        $this->assertSame(186.0, $remessa->vl_apresentado);
        $this->assertSame(190.0, $remessa->vl_liberado);
        $this->assertSame('2026-04-27', $remessa->dt_inicio->toDateString());
        $this->assertTrue($remessa->resumo['contas_ok']);
        $this->assertCount(4, $remessa->resumo['contas']);

        $this->assertSame(
            ['102' => RecursoItem::PAGO, '103' => RecursoItem::SEM_LIBERACAO, '104' => RecursoItem::PARCIAL],
            RecursoItem::orderBy('guia')->pluck('situacao', 'guia')->all(),
        );
        $item = RecursoItem::where('guia', '104')->firstOrFail();
        $this->assertSame(120.0, $item->valorRecursado());
        $this->assertSame('PSICOLOGIA - ABA - SESSAO - CLINICA', $item->item_descricao);
        $this->assertSame('900104', $item->conta);
        $this->assertStringContainsString('só com valor apresentado, sem nada liberado', implode(' ', $remessa->resumo['avisos']));
    }

    public function test_guarda_o_original_pelo_sha_e_nao_duplica_ao_reimportar(): void
    {
        $conteudo = $this->csv($this->tresRecursos());
        $this->importar($conteudo);
        $r = $this->importar($conteudo);

        $this->assertSame('ja_importada', $r['remessas'][0]['situacao']);
        $this->assertSame(1, RecursoRemessa::count());
        $this->assertSame(3, RecursoItem::count());
        $this->assertCount(1, Storage::disk('local')->files('auditoria/originais/recurso'));
    }

    public function test_reemissao_vira_nova_versao_e_a_antiga_fica(): void
    {
        $this->importar($this->csv($this->tresRecursos()));
        $reemitida = $this->tresRecursos();
        $reemitida[1] = ['guia' => '103', 'apr' => '0,00', 'lib' => '136,00']; // a Unimed pagou o que estava sem liberação
        $r = $this->importar($this->csv($reemitida));

        $this->assertSame('reemissao', $r['remessas'][0]['situacao']);
        $this->assertSame(2, $r['remessas'][0]['versao']);
        $versoes = RecursoRemessa::orderBy('versao')->get();
        $this->assertSame([false, true], $versoes->pluck('vigente')->all());
        $this->assertSame(190.0, $versoes[0]->vl_liberado);
        $this->assertSame(326.0, $versoes[1]->vl_liberado);
        $this->assertStringContainsString('reemitiu', $versoes[1]->resumo['avisos'][0]);
        $this->assertSame(6, RecursoItem::count());
    }

    public function test_linhas_em_ordem_diferente_sao_o_mesmo_conteudo_mas_valor_diferente_nao(): void
    {
        $this->importar($this->csv($this->tresRecursos()));
        $alterado = $this->tresRecursos();
        $alterado[0]['lib'] = '121,00';
        $this->assertSame('reemissao', $this->importar($this->csv($alterado))['remessas'][0]['situacao']);
    }

    public function test_guia_repetida_na_remessa_gera_aviso(): void
    {
        $this->importar($this->csv([['guia' => '102'], ['guia' => '102', 'lib' => '68,00']]));

        $this->assertStringContainsString('1 guia(s) aparecem em mais de uma linha', implode(' ', RecursoRemessa::firstOrFail()->resumo['avisos']));
    }

    public function test_o_csv_de_recursos_nao_entra_como_demonstrativo_de_producao(): void
    {
        $this->expectException(ArquivoInvalido::class);
        $this->expectExceptionMessage('CSV de recursos de glosa');
        (new ImportadorDeDemonstrativo)->importar($this->arquivo($this->csv($this->tresRecursos())), 'recursos.csv', null);
    }

    public function test_o_demonstrativo_de_producao_nao_entra_como_recurso(): void
    {
        $cab = 'Comp;Prestador;Dt item;Item;Conta;Guia;Carteira;Lote;Qt item;Taxa;Vl apresentado;Vl liberado;Vl glosa;Prorata;Acomodacao;Nome;Evento;Medico;Participante;V acesso;Glosas;Profissional Abrev';
        $linha = '2026-08-01;38000104 - LIMEIRA E CARVALHO;2026-07-10;50005529 - PSICOLOGIA - ABA - SESSAO - CLINICA;900101;101;0062004;2076;4,0000;100;240,00;240,00;0,00;0,00;ENF;ANA EXEMPLO;[PM] SP/SADT;CARLA MODELO;;;;';

        $this->expectException(ArquivoInvalido::class);
        $this->expectExceptionMessage('falta a coluna «Secao»');
        (new ImportadorDeRecursos)->importar($this->arquivo($cab."\r\n".$linha."\r\n"), 'demonstrativo.csv', null);
    }

    public function test_recusa_linha_de_outra_secao_e_linha_sem_guia(): void
    {
        try {
            $this->importar($this->csv([['guia' => '102'], ['guia' => '103', 'secao' => 'SP/SADT']]));
            $this->fail('devia recusar a seção SP/SADT');
        } catch (ArquivoInvalido $e) {
            $this->assertStringContainsString('não é de recurso de glosa', $e->getMessage());
        }
        try {
            $this->importar($this->csv([['guia' => '']]));
            $this->fail('devia recusar a linha sem guia');
        } catch (ArquivoInvalido $e) {
            $this->assertStringContainsString('sem guia', $e->getMessage());
        }
        $this->assertSame(0, RecursoRemessa::count());
    }

    public function test_pdf_enviado_direto_orienta_a_usar_o_extrator(): void
    {
        $this->expectException(ArquivoInvalido::class);
        $this->expectExceptionMessage('tools/recursos/extrair_recursos.py');
        (new ImportadorDeRecursos)->importar($this->arquivo("%PDF-1.7\n1 0 obj\n", 'demonstrativo.pdf'), 'demonstrativo.pdf', null);
    }

    public function test_prestador_sem_unidade_nao_e_importado(): void
    {
        $r = $this->importar($this->csv([['prest' => '99999999 - OUTRO PRESTADOR']]));

        $this->assertSame('sem_unidade', $r['remessas'][0]['situacao']);
        $this->assertSame(0, RecursoRemessa::count());
        $this->assertSame(0, RecursoItem::count());
    }

    public function test_cada_prestador_e_competencia_vira_uma_remessa(): void
    {
        $r = $this->importar($this->csv([
            ['guia' => '102'],
            ['guia' => '103', 'comp' => '2026-10-01'],
            ['guia' => '104', 'prest' => '21000430 - MARTINS E LEAL PSICOLOGIA LTDA'],
        ]));

        $this->assertCount(3, $r['remessas']);
        $this->assertSame(3, RecursoRemessa::count());
        $pares = RecursoRemessa::get()->map(fn ($x) => $x->competencia.' '.$x->unidade->nome)->sort()->values()->all();
        $this->assertSame(['2026-09 Mossoró', '2026-09 Natal', '2026-10 Mossoró'], $pares);
    }
}
