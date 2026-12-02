<?php

namespace Tests\Feature;

use App\Models\DemonstrativoItem;
use App\Models\DemonstrativoRemessa;
use App\Models\RecursoItem;
use App\Models\RecursoRemessa;
use App\Models\User;
use App\Services\Auditoria\ArquivoInvalido;
use App\Services\Auditoria\Pdf\PdfDemonstrativo;
use Database\Seeders\ReferenciaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PdfDeTeste;
use Tests\TestCase;

/** Leitura do PDF do demonstrativo (produção e recursos pagos) e importação pelas telas. */
class PdfDemonstrativoTest extends TestCase
{
    use RefreshDatabase;

    private const CM107 = 'Ocorrencia - CM107 - Tempo de execução insuficiente.,';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(ReferenciaSeeder::class);
    }

    private function caminho(PdfDeTeste $pdf): string
    {
        $caminho = $pdf->salvar();
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));

        return $caminho;
    }

    private function envio(string $caminho, string $nome = 'MOS_RELATORIO_CPLS_202609.PDF'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nome, file_get_contents($caminho));
    }

    /** Duas páginas: produção (2 liberadas, 1 glosada com motivo que continua na página seguinte) e, se pedido, 2 recursos. */
    private function demonstrativo(bool $recursos = true, string $totalApr = '360,00'): PdfDeTeste
    {
        $pdf = (new PdfDeTeste)->pagina()->prestador()
            ->secao(3, 'SP/SADT', $totalApr, '240,00', '120,00')
            ->item('22/07/2026', '101', '120,00', '120,00', '0,00', 'ANA EXEMPLO SILVA', 2, glosas: ['Parecer - Em conformidade com as análises.,'])
            ->item('23/07/2026', '102', '120,00', '0,00', '120,00', 'BIA TESTE LIMA', 0, glosas: [self::CM107])
            ->pagina()
            ->continuacao('Ocorrencia - CM121 - Quantidade de sessões máxima excedida por dia.,')
            ->item('24/07/2026', '103', '120,00', '120,00', '0,00', 'CAIO PROVA (FILHO)', 2)
            ->totalDaSecao(3, $totalApr, '240,00', '120,00');
        if ($recursos) {
            $pdf->secao(2, 'PG RECURSO DE GLOSAS', '68,00', '120,00')
                ->item('27/04/2026', '201', '0,00', '120,00', '0,00', 'DUDA MODELO')
                ->item('27/04/2026', '202', '68,00', '0,00', '0,00', 'ELIAS FICTICIO')
                ->totalDaSecao(2, '68,00', '120,00');
        }

        return $pdf->resumo($recursos ? 5 : 3, $recursos ? '428,00' : $totalApr, $recursos ? '360,00' : '240,00', '120,00');
    }

    public function test_le_as_duas_secoes_com_os_totais_conferidos(): void
    {
        $r = PdfDemonstrativo::ler($this->caminho($this->demonstrativo()));

        $this->assertSame(['2026-09', '38000104'], [$r['competencia'], $r['prestador_codigo']]);
        $this->assertSame(['SP/SADT', 'PG RECURSO DE GLOSAS'], array_keys($r['secoes']));
        $this->assertSame(['101', '102', '103'], array_column($r['secoes']['SP/SADT'], 'guia'));
        $segundo = $r['secoes']['SP/SADT'][1];
        $this->assertSame(['23/07/2026', '900102', '0', '120,00', '0,00', '120,00', 'BIA TESTE LIMA'], [$segundo['data'], $segundo['conta'], $segundo['qtd'], $segundo['apr'], $segundo['lib'], $segundo['glo'], $segundo['nome']]);
        // o motivo que continua no topo da página seguinte fica no mesmo item
        $this->assertStringContainsString('CM107', $segundo['glosas']);
        $this->assertStringContainsString('CM121', $segundo['glosas']);
        $this->assertSame('CAIO PROVA (FILHO)', $r['secoes']['SP/SADT'][2]['nome']); // parênteses escapados no PDF
        $this->assertSame(['201', '202'], array_column($r['secoes']['PG RECURSO DE GLOSAS'], 'guia'));
    }

    public function test_nao_aceita_quando_a_soma_nao_bate_com_o_proprio_pdf(): void
    {
        $this->expectException(ArquivoInvalido::class);
        $this->expectExceptionMessage('nada foi importado');
        PdfDemonstrativo::ler($this->caminho($this->demonstrativo(totalApr: '999,00')));
    }

    public function test_pdf_que_nao_e_o_demonstrativo_ou_cortado_e_recusado(): void
    {
        $caminho = $this->caminho($this->demonstrativo());
        file_put_contents($caminho, substr(file_get_contents($caminho), 0, 600));
        try {
            PdfDemonstrativo::ler($caminho);
            $this->fail('devia recusar PDF cortado');
        } catch (ArquivoInvalido $e) {
            $this->assertStringContainsString('Não consegui ler este PDF', $e->getMessage());
        }
        $this->expectException(ArquivoInvalido::class);
        $this->expectExceptionMessage('não parece');
        PdfDemonstrativo::ler($this->caminho((new PdfDeTeste)->pagina()));
    }

    public function test_na_etapa_2_o_pdf_importa_o_demonstrativo_e_os_recursos_juntos(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('glosas.importar'), ['demonstrativo' => [$this->envio($this->caminho($this->demonstrativo()))]])
            ->assertRedirect();

        $remessa = DemonstrativoRemessa::firstOrFail();
        $this->assertSame([3, 360.0, 240.0, 120.0], [$remessa->itens, $remessa->vl_apresentado, $remessa->vl_liberado, $remessa->vl_glosa]);
        $this->assertSame(['CM107', 'CM121'], DB::table('demonstrativo_motivos')->where('tipo', 'ocorrencia')->orderBy('codigo')->pluck('codigo')->all());
        $this->assertSame(0, DemonstrativoItem::whereNotNull('medico')->count());
        $this->assertSame(2, RecursoItem::count());
        $textos = implode(' | ', array_column(session('mensagens'), 'texto'));
        $this->assertStringContainsString('recursos pagos também importados (2 itens', $textos);
        $this->assertStringContainsString('não traz o profissional', implode(' ', $remessa->resumo['avisos']));

        $this->actingAs(User::factory()->create())->get(route('etapa.glosas', ['unidade' => $remessa->unidade_id]))
            ->assertOk()->assertSee('veio do PDF, que não traz o profissional');
    }

    public function test_na_etapa_3_o_pdf_importa_so_os_recursos_e_pdf_sem_recursos_so_avisa(): void
    {
        $u = User::factory()->create();
        $this->actingAs($u)->post(route('pagamentos.importar'), ['recursos' => [$this->envio($this->caminho($this->demonstrativo()))]]);

        $this->assertSame(0, DemonstrativoRemessa::count());
        $this->assertSame(['201', '202'], RecursoItem::orderBy('guia')->pluck('guia')->all());
        $this->assertSame(120.0, RecursoRemessa::first()->vl_liberado);

        $this->actingAs($u)->post(route('pagamentos.importar'), ['recursos' => [$this->envio($this->caminho($this->demonstrativo(recursos: false)))]]);
        $this->assertSame('aviso', session('mensagens')[0]['nivel']);
        $this->assertStringContainsString('não tem a seção', session('mensagens')[0]['texto']);
        $this->assertSame(1, RecursoRemessa::count());
    }

    public function test_o_xls_depois_do_pdf_completa_o_profissional_sem_mudar_valores_e_o_inverso_nao_degrada(): void
    {
        $u = User::factory()->create();
        $pdf = fn () => $this->envio($this->caminho($this->demonstrativo(recursos: false)));
        $xls = function (): UploadedFile {
            $cab = ['Comp', 'Prestador', 'Dt item', 'Item', 'Conta', 'Guia', 'Carteira', 'Lote', 'Qt item', 'Taxa', 'Vl apresentado', 'Vl liberado', 'Vl glosa', 'Prorata', 'Acomodacao', 'Nome', 'Evento', 'Medico', 'Participante', 'V acesso', 'Glosas'];
            $linha = fn (string $dia, string $guia, string $qt, string $lib, string $glo) => ['09/2026', '38000104 - LIMEIRA E CARVALHO', "$dia/07/2026", '50005529 - PSICOLOGIA - ABA', '900'.$guia, $guia, '1', '1', $qt, '100', '120,00', $lib, $glo, '0,00', 'ENF', 'PESSOA', '[PM] SP/SADT', 'PROFISSIONAL EXEMPLO', '', '', ''];
            $linhas = [$cab, $linha('22', '101', '2,0000', '120,00', '0,00'), $linha('23', '102', '0,0000', '0,00', '120,00'), $linha('24', '103', '2,0000', '120,00', '0,00')];

            return UploadedFile::fake()->createWithContent('demonstrativo.xls', implode("\r\n", array_map(fn ($l) => implode("\t", $l), $linhas))."\r\n");
        };

        $this->actingAs($u)->post(route('glosas.importar'), ['demonstrativo' => [$pdf()]]);
        $this->actingAs($u)->post(route('glosas.importar'), ['demonstrativo' => [$xls()]]);

        $this->assertStringContainsString('completada com o profissional', session('mensagens')[0]['texto']);
        $vigente = DemonstrativoRemessa::where('vigente', true)->firstOrFail();
        $this->assertSame([2, 360.0, 120.0], [$vigente->versao, $vigente->vl_apresentado, $vigente->vl_glosa]);
        $this->assertSame(3, DemonstrativoItem::where('remessa_id', $vigente->id)->whereNotNull('medico')->count());

        // PDF de novo: mesmo conteúdo, não cria versão nem apaga o profissional.
        $this->actingAs($u)->post(route('glosas.importar'), ['demonstrativo' => [$pdf()]]);
        $this->assertStringContainsString('já estava importada', session('mensagens')[0]['texto']);
        $this->assertSame(2, DemonstrativoRemessa::count());
    }
}
