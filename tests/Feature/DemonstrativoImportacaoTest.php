<?php

namespace Tests\Feature;

use App\Models\DemonstrativoItem;
use App\Models\DemonstrativoRemessa;
use App\Models\Importacao;
use App\Models\Unidade;
use App\Services\Auditoria\ArquivoInvalido;
use App\Services\Auditoria\ImportadorDeDemonstrativo;
use App\Services\Auditoria\LigacaoPorGuia;
use Database\Seeders\ReferenciaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DemonstrativoImportacaoTest extends TestCase
{
    use RefreshDatabase;

    private const CAB = 'Comp;Prestador;Dt item;Item;Conta;Guia;Carteira;Lote;Qt item;Taxa;Vl apresentado;Vl liberado;Vl glosa;Prorata;Acomodacao;Nome;Evento;Medico;Participante;V acesso;Glosas;Profissional Abrev';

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
                'comp' => '2026-08-01', 'prest' => '38000104 - LIMEIRA E CARVALHO INTERVENCAO COMPORTAMENTAL LTDA ', 'dt' => '2026-07-10',
                'item' => '50005529 - PSICOLOGIA - ABA - SESSAO - CLINICA', 'guia' => '1', 'qt' => '4,0000', 'apr' => '240,00', 'lib' => '240,00', 'glo' => '0,00',
                'nome' => 'ANA EXEMPLO DA SILVA SANTOS', 'medico' => 'CARLA MODELO', 'glosas' => '',
            ];
            $texto .= implode(';', [$l['comp'], $l['prest'], $l['dt'], $l['item'], '900'.$l['guia'], $l['guia'], '0062004', '2076', $l['qt'], '100', $l['apr'], $l['lib'], $l['glo'], '0,00', 'ENF', $l['nome'], '[PM] SP/SADT', $l['medico'], '', '', $l['glosas'], ''])."\r\n";
        }

        return $texto;
    }

    private function arquivo(string $conteudo, string $nome = 'demonstrativo.csv'): string
    {
        $caminho = sys_get_temp_dir().'/'.uniqid('demo-', true).'-'.$nome;
        file_put_contents($caminho, $conteudo);
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));

        return $caminho;
    }

    private function importar(string $conteudo, ?string $competencia = null): array
    {
        return (new ImportadorDeDemonstrativo)->importar($this->arquivo($conteudo), 'demonstrativo.csv', null, $competencia);
    }

    private function umaRemessa(): array
    {
        return [
            ['guia' => '101'],
            ['guia' => '102', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'qt' => '0,0000', 'glosas' => 'CM107 - Tempo de execução insuficiente.'],
            ['guia' => '103', 'apr' => '272,00', 'lib' => '136,00', 'glo' => '136,00', 'glosas' => '2511 - Ausência de evolução, no prontuário, 3145 - NAO AUTORIZADO  POR MOTIVO TECNICO, CM121 - Quantidade máxima excedida.'],
        ];
    }

    public function test_importa_a_remessa_com_totais_situacoes_e_motivos(): void
    {
        $r = $this->importar($this->csv($this->umaRemessa()));

        $this->assertSame('nova', $r['remessas'][0]['situacao']);
        $remessa = DemonstrativoRemessa::firstOrFail();
        $this->assertSame('2026-08', $remessa->competencia);
        $this->assertSame('Mossoró', $remessa->unidade->nome);
        $this->assertSame(1, $remessa->versao);
        $this->assertTrue($remessa->vigente);
        $this->assertSame(3, $remessa->itens);
        $this->assertSame(632.0, $remessa->vl_apresentado);
        $this->assertSame(376.0, $remessa->vl_liberado);
        $this->assertSame(256.0, $remessa->vl_glosa);
        $this->assertSame('2026-07-10', $remessa->dt_inicio->toDateString());
        $this->assertTrue($remessa->resumo['contas_ok']);
        $this->assertCount(5, $remessa->resumo['contas']);

        $situacoes = DemonstrativoItem::orderBy('guia')->pluck('situacao', 'guia')->all();
        $this->assertSame(['101' => 'liberado', '102' => 'glosado', '103' => 'parcial'], $situacoes);

        // Motivo com vírgula na descrição não é quebrado; vírgula antes de novo código é.
        $motivos = DB::table('demonstrativo_motivos')->join('demonstrativo_itens as i', 'i.id', '=', 'item_id')->where('i.guia', '103')->orderBy('demonstrativo_motivos.id')->pluck('codigo')->all();
        $this->assertSame(['2511', '3145', 'CM121'], $motivos);
        $this->assertSame(['CM107'], DB::table('demonstrativo_motivos')->join('demonstrativo_itens as i', 'i.id', '=', 'item_id')->where('i.guia', '102')->pluck('codigo')->all());
        $this->assertSame(1, count(DB::table('demonstrativo_itens')->where('guia', '102')->get()));
    }

    public function test_guarda_o_original_pelo_sha_e_nao_duplica_ao_reimportar(): void
    {
        $conteudo = $this->csv($this->umaRemessa());
        $this->importar($conteudo);
        $r = $this->importar($conteudo);

        $this->assertSame('ja_importada', $r['remessas'][0]['situacao']);
        $this->assertSame(1, DemonstrativoRemessa::count());
        $this->assertSame(3, DemonstrativoItem::count());
        $this->assertCount(1, Storage::disk('local')->files('auditoria/originais/demonstrativo'));
    }

    public function test_reemissao_vira_nova_versao_e_a_antiga_fica(): void
    {
        $this->importar($this->csv($this->umaRemessa()));
        $reemitida = $this->umaRemessa();
        $reemitida[1] = ['guia' => '102', 'apr' => '120,00', 'lib' => '120,00', 'glo' => '0,00']; // a Unimed desglosou a guia
        $r = $this->importar($this->csv($reemitida));

        $this->assertSame('reemissao', $r['remessas'][0]['situacao']);
        $this->assertSame(2, $r['remessas'][0]['versao']);
        $versoes = DemonstrativoRemessa::orderBy('versao')->get();
        $this->assertSame([false, true], $versoes->pluck('vigente')->all());
        $this->assertSame(256.0, $versoes[0]->vl_glosa);
        $this->assertSame(136.0, $versoes[1]->vl_glosa);
        $this->assertStringContainsString('reemitiu', $versoes[1]->resumo['avisos'][0]);
        $this->assertSame(6, DemonstrativoItem::count());
    }

    public function test_o_mesmo_demonstrativo_em_tsv_do_xls_e_a_mesma_remessa(): void
    {
        $this->importar($this->csv($this->umaRemessa()));

        // .xls original da Unimed: TSV, Windows-1252, data dd/mm/aaaa, competência mm/aaaa, carteira com zeros, nome acentuado.
        $linhas = $this->umaRemessa();
        $tsv = str_replace(';', "\t", $this->csv(array_map(fn ($l) => $l + ['comp' => '08/2026', 'dt' => '10/07/2026', 'nome' => 'JOÃO ÁVILA'], $linhas)));
        $r = (new ImportadorDeDemonstrativo)->importar($this->arquivo(mb_convert_encoding($tsv, 'Windows-1252', 'UTF-8'), 'original.xls'), 'original.xls', null);

        $this->assertSame('ja_importada', $r['remessas'][0]['situacao']);
        $this->assertSame(1, DemonstrativoRemessa::count());
    }

    public function test_arquivo_com_varias_competencias_e_prestadores_vira_uma_remessa_para_cada(): void
    {
        $natal = '21000430 - MARTINS E LEAL PSICOLOGIA LTDA';
        $r = $this->importar($this->csv([
            ['guia' => '1'],
            ['guia' => '2', 'comp' => '2026-09-01'],
            ['guia' => '3', 'prest' => $natal],
            ['guia' => '4', 'prest' => $natal, 'comp' => '2026-09-01'],
        ]));

        $this->assertCount(4, $r['remessas']);
        $this->assertSame(4, DemonstrativoRemessa::count());
        $this->assertSame([1, 1, 1, 1], DemonstrativoRemessa::pluck('itens')->all());
    }

    public function test_filtro_de_competencia_importa_so_aquela(): void
    {
        $r = $this->importar($this->csv([['guia' => '1'], ['guia' => '2', 'comp' => '2026-09-01']]), '09/2026');

        $this->assertCount(1, $r['remessas']);
        $this->assertSame('2026-09', DemonstrativoRemessa::firstOrFail()->competencia);

        $this->expectException(ArquivoInvalido::class);
        $this->importar($this->csv([['guia' => '1']]), '2025-01');
    }

    public function test_prestador_desconhecido_e_avisado_e_o_resto_entra(): void
    {
        $r = $this->importar($this->csv([['guia' => '1'], ['guia' => '2', 'prest' => '99999999 - OUTRO PRESTADOR']]));

        $this->assertSame(['nova', 'sem_unidade'], collect($r['remessas'])->sortBy('prestador')->pluck('situacao')->values()->all());
        $this->assertSame(1, DemonstrativoRemessa::count());
    }

    public function test_rejeita_arquivo_que_nao_e_o_demonstrativo(): void
    {
        $this->expectException(ArquivoInvalido::class);
        $this->expectExceptionMessage('faltam as colunas');
        $this->importar("Nome;Idade\r\nAna;7\r\n");
    }

    public function test_avisa_linha_que_nao_fecha_e_glosa_sem_motivo(): void
    {
        $this->importar($this->csv([
            ['guia' => '1', 'apr' => '100,00', 'lib' => '90,00', 'glo' => '0,00'],
            ['guia' => '2', 'apr' => '100,00', 'lib' => '0,00', 'glo' => '100,00'],
        ]));

        $avisos = implode(' | ', DemonstrativoRemessa::firstOrFail()->resumo['avisos']);
        $this->assertStringContainsString('1 linha(s) em que apresentado − glosa não é igual ao liberado', $avisos);
        $this->assertStringContainsString('1 item(ns) com glosa e sem motivo', $avisos);
    }

    public function test_linhas_fora_do_padrao_sao_ignoradas_e_contadas(): void
    {
        $r = $this->importar($this->csv([['guia' => '1']])."RESUMO;;;1\r\n");

        $this->assertStringContainsString('1 linha(s) fora do padrão', $r['avisos'][0]);
        $this->assertSame(1, DemonstrativoItem::count());
    }

    public function test_liga_a_guia_a_rastreabilidade_e_ao_atendimento_do_klingo_da_etapa_1(): void
    {
        $unidade = Unidade::where('slug', 'mossoro')->firstOrFail();
        $imp = Importacao::create(['tipo' => 'rastreabilidade', 'unidade_id' => $unidade->id, 'nome_original' => 'r.csv', 'sha256' => str_repeat('a', 64), 'caminho' => 'x', 'linhas' => 2, 'periodo_inicio' => '2026-07-10', 'periodo_fim' => '2026-07-10', 'data_referencia' => '2026-07-10']);
        // 101: sessão normal de 4 sessões (esperado 240 min, ficou 240); 102: 1 minuto numa sessão de ABA.
        DB::table('rastreabilidade_guias')->insert([
            ['importacao_id' => $imp->id, 'linha' => 2, 'data' => '2026-07-10', 'guia' => '101', 'beneficiario' => 'ANA', 'classe' => 'ABA_CLINICA', 'quant' => 4, 'profissional' => 'CARLA', 'checkin' => '2026-07-10 08:00:00', 'checkout' => '2026-07-10 12:00:00'],
            ['importacao_id' => $imp->id, 'linha' => 3, 'data' => '2026-07-10', 'guia' => '102', 'beneficiario' => 'ANA', 'classe' => 'ABA_CLINICA', 'quant' => 2, 'profissional' => 'CARLA', 'checkin' => '2026-07-10 13:00:00', 'checkout' => '2026-07-10 13:01:00'],
        ]);
        $conf = DB::table('conferencias')->insertGetId([
            'unidade_id' => $unidade->id, 'operadora_id' => 1, 'competencia' => '2026-07', 'versao' => 1, 'prazo_dias' => 3,
            'klingo_importacoes' => '[]', 'rastreabilidade_importacoes' => '[]', 'resumo' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $itemConf = DB::table('conferencia_itens')->insertGetId([
            'conferencia_id' => $conf, 'status' => 'confirmado', 'data' => '2026-07-10', 'paciente' => 'ANA EXEMPLO', 'klingo_atendimento_id' => 7, 'guias' => json_encode(['101']),
        ]);

        $this->importar($this->csv($this->umaRemessa()));

        $itens = DemonstrativoItem::orderBy('guia')->get()->keyBy('guia');
        $this->assertSame('completa', $itens['101']->ligacao);
        $this->assertSame($itemConf, (int) $itens['101']->conferencia_item_id);
        $this->assertFalse($itens['101']->alerta_tempo);
        $this->assertSame(240, $itens['101']->duracao_min);
        $this->assertSame('so_rast', $itens['102']->ligacao);
        $this->assertTrue($itens['102']->alerta_tempo);
        $this->assertSame(1, $itens['102']->duracao_min);
        $this->assertSame(120, $itens['102']->duracao_esperada_min);
        $this->assertSame('sem_rast', $itens['103']->ligacao);
        $this->assertSame(['completa' => 1, 'so_rast' => 1, 'sem_rast' => 1, 'itens' => 3], collect(DemonstrativoRemessa::firstOrFail()->resumo['ligacao'])->only(['completa', 'so_rast', 'sem_rast', 'itens'])->all());

        // Religar depois de a etapa 1 ganhar a guia 103 muda só a ligação, nunca os valores.
        DB::table('conferencia_itens')->where('id', $itemConf)->update(['guias' => json_encode(['101', '103'])]);
        $stats = (new LigacaoPorGuia)->religar(DemonstrativoRemessa::firstOrFail());
        $this->assertSame(2, $stats['completa']);
        $this->assertSame(632.0, DemonstrativoRemessa::firstOrFail()->vl_apresentado);
    }

    public function test_so_a_conferencia_mais_recente_de_cada_competencia_vale(): void
    {
        $unidade = Unidade::where('slug', 'mossoro')->firstOrFail();
        foreach ([1, 2] as $versao) {
            $conf = DB::table('conferencias')->insertGetId([
                'unidade_id' => $unidade->id, 'operadora_id' => 1, 'competencia' => '2026-07', 'versao' => $versao, 'prazo_dias' => 3,
                'klingo_importacoes' => '[]', 'rastreabilidade_importacoes' => '[]', 'resumo' => '{}', 'created_at' => now(), 'updated_at' => now(),
            ]);
            // a versão 1 pareou a guia 101; a 2 (mais recente) deixou de pareá-la
            DB::table('conferencia_itens')->insert([
                'conferencia_id' => $conf, 'status' => $versao === 1 ? 'confirmado' : 'nao_registrado', 'data' => '2026-07-10',
                'klingo_atendimento_id' => 7, 'guias' => json_encode(['101']),
            ]);
        }

        $mapa = (new LigacaoPorGuia)->mapear($unidade->id, ['101'], '2026-07-01', '2026-07-31')['mapa'];

        $this->assertArrayNotHasKey('101', $mapa);
    }
}
