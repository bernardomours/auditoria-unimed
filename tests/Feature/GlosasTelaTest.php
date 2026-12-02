<?php

namespace Tests\Feature;

use App\Models\DemonstrativoItem;
use App\Models\DemonstrativoRemessa;
use App\Models\Importacao;
use App\Models\Unidade;
use App\Models\User;
use Database\Seeders\ReferenciaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GlosasTelaTest extends TestCase
{
    use RefreshDatabase;

    private const CAB = 'Comp;Prestador;Dt item;Item;Conta;Guia;Carteira;Lote;Qt item;Taxa;Vl apresentado;Vl liberado;Vl glosa;Prorata;Acomodacao;Nome;Evento;Medico;Participante;V acesso;Glosas;Profissional Abrev';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(ReferenciaSeeder::class);
    }

    private function usuario(): User
    {
        return User::factory()->create();
    }

    /** @param list<array<string, string>> $linhas */
    private function csv(array $linhas): string
    {
        $texto = self::CAB."\r\n";
        foreach ($linhas as $l) {
            $l += [
                'guia' => '1', 'qt' => '4,0000', 'apr' => '240,00', 'lib' => '240,00', 'glo' => '0,00', 'dt' => '2026-07-10',
                'item' => '50005529 - PSICOLOGIA - ABA - SESSAO - CLINICA', 'nome' => 'ANA EXEMPLO DA SILVA SIGMA', 'medico' => 'CARLA MODELO', 'glosas' => '',
            ];
            $texto .= implode(';', ['2026-08-01', '38000104 - LIMEIRA E CARVALHO INTERVENCAO COMPORTAMENTAL LTDA ', $l['dt'], $l['item'], '900'.$l['guia'], $l['guia'], '0062004', '2076', $l['qt'], '100', $l['apr'], $l['lib'], $l['glo'], '0,00', 'ENF', $l['nome'], '[PM] SP/SADT', $l['medico'], '', '', $l['glosas'], ''])."\r\n";
        }

        return $texto;
    }

    private function remessa(): array
    {
        return [
            ['guia' => '101'],
            ['guia' => '102', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'qt' => '0,0000', 'nome' => 'BIA TESTE LAMBDA', 'medico' => 'DUDA PROVA', 'glosas' => 'CM107 - Tempo de execução insuficiente.'],
            ['guia' => '103', 'apr' => '272,00', 'lib' => '136,00', 'glo' => '136,00', 'nome' => 'CAIO PROVA', 'glosas' => '3145 - NAO AUTORIZADO POR MOTIVO TECNICO'],
            ['guia' => '104', 'apr' => '68,00', 'lib' => '0,00', 'glo' => '68,00', 'qt' => '0,0000', 'item' => '50005499 - PSICOLOGIA- PSICOPEDAGOGIA - SESSAO INDIVIDUAL', 'glosas' => 'CM107 - Tempo de execução insuficiente.'],
            ['guia' => '104', 'apr' => '68,00', 'lib' => '68,00', 'glo' => '0,00', 'item' => '50005499 - PSICOPEDAGOGIA'], // mesma guia em duas linhas
        ];
    }

    private function enviar(User $u, string $conteudo, array $extra = [])
    {
        return $this->actingAs($u)->post(route('glosas.importar'), $extra + ['demonstrativo' => UploadedFile::fake()->createWithContent('demonstrativo.csv', $conteudo)]);
    }

    public function test_visitante_vai_para_o_login(): void
    {
        $this->get(route('etapa.glosas'))->assertRedirect(route('login'));
        $this->post(route('glosas.importar'))->assertRedirect(route('login'));
        $this->post(route('glosas.religar'))->assertRedirect(route('login'));
    }

    public function test_tela_abre_vazia_com_orientacao_e_a_etapa_marcada(): void
    {
        $this->actingAs($this->usuario())->get(route('etapa.glosas'))
            ->assertOk()
            ->assertSee('Auditoria de Glosas e Recursos')
            ->assertSee('Nenhum demonstrativo importado para Mossoró')
            ->assertSee('Importar demonstrativo');
    }

    public function test_importa_pelo_upload_e_mostra_valores_motivos_e_itens(): void
    {
        $u = $this->usuario();
        $this->enviar($u, $this->csv($this->remessa()))->assertRedirect()->assertSessionHas('mensagens');

        $remessa = DemonstrativoRemessa::firstOrFail();
        $this->assertSame($u->id, $remessa->importado_por);

        $pagina = $this->actingAs($u)->get(route('etapa.glosas', ['unidade' => $remessa->unidade_id, 'competencia' => '2026-08']))->assertOk();
        $pagina->assertSee('agosto de 2026 · Mossoró')
            ->assertSee('Apresentado à Unimed')
            ->assertSee('R$ 768,00')            // 240 + 120 + 272 + 68 + 68
            ->assertSee('R$ 324,00')            // glosa: 120 + 136 + 68
            ->assertSee('Conferência das contas: as 5 verificações batem')
            ->assertSee('Por que a Unimed glosou')
            ->assertSee('CM107')
            ->assertSee('3145')
            ->assertSee('guias que aparecem mais de uma vez');
        $pagina->assertSee('BIA TESTE LAMBDA')->assertSee('DUDA PROVA');
    }

    public function test_reimportar_o_mesmo_arquivo_avisa_e_nao_duplica(): void
    {
        $u = $this->usuario();
        $conteudo = $this->csv($this->remessa());
        $this->enviar($u, $conteudo);
        $resposta = $this->enviar($u, $conteudo);

        $resposta->assertSessionHas('mensagens', fn (array $m) => str_contains(json_encode($m, JSON_UNESCAPED_UNICODE), 'já estava importada'));
        $this->assertSame(1, DemonstrativoRemessa::count());
        $this->assertSame(5, DemonstrativoItem::count());
    }

    public function test_recusa_arquivo_que_nao_e_o_demonstrativo_e_extensao_errada(): void
    {
        $u = $this->usuario();
        $this->enviar($u, "Nome;Idade\r\nAna;7\r\n")
            ->assertSessionHas('mensagens', fn (array $m) => str_contains($m[0]['texto'], 'faltam as colunas'));

        $this->actingAs($u)->post(route('glosas.importar'), ['demonstrativo' => UploadedFile::fake()->createWithContent('malicioso.php', '<?php echo 1;')])
            ->assertSessionHas('mensagens', fn (array $m) => str_contains($m[0]['texto'], 'formato não aceito'));
        $this->assertSame(0, DemonstrativoRemessa::count());

        $this->actingAs($u)->post(route('glosas.importar'), [])->assertSessionHasErrors('demonstrativo');
    }

    public function test_filtros_por_situacao_motivo_e_busca(): void
    {
        $u = $this->usuario();
        $this->enviar($u, $this->csv($this->remessa()));
        $r = DemonstrativoRemessa::firstOrFail();
        $base = ['unidade' => $r->unidade_id, 'competencia' => '2026-08'];

        $liberados = $this->actingAs($u)->get(route('etapa.glosas', $base + ['situacao' => 'liberado']))->assertOk();
        $liberados->assertSee('ANA EXEMPLO DA SILVA SIGMA')->assertDontSee('BIA TESTE LAMBDA')->assertDontSee('CAIO PROVA');

        $cm107 = $this->actingAs($u)->get(route('etapa.glosas', $base + ['motivo' => 'CM107']))->assertOk();
        $cm107->assertSee('BIA TESTE LAMBDA')->assertDontSee('CAIO PROVA');

        $busca = $this->actingAs($u)->get(route('etapa.glosas', $base + ['q' => 'CAIO']))->assertOk();
        $busca->assertSee('CAIO PROVA')->assertDontSee('BIA TESTE LAMBDA');

        $repetida = $this->actingAs($u)->get(route('etapa.glosas', $base + ['repetida' => 1]))->assertOk();
        $repetida->assertSee('guia repetida')->assertDontSee('CAIO PROVA');
    }

    public function test_valor_de_filtro_malicioso_e_ignorado_e_nao_quebra(): void
    {
        $u = $this->usuario();
        $this->enviar($u, $this->csv($this->remessa()));
        $r = DemonstrativoRemessa::firstOrFail();

        // Valor inválido ou em formato de lista volta ao padrão (sem filtro), em vez de quebrar ou virar SQL.
        $this->actingAs($u)->get(route('etapa.glosas', ['unidade' => $r->unidade_id, 'competencia' => '2026-08', 'motivo' => "CM107' OR 1=1 --", 'situacao' => 'x; drop table users', 'ligacao' => ['a'], 'proc' => ['b'], 'q' => ['c']]))
            ->assertOk()->assertSee('BIA TESTE LAMBDA')->assertSee('CAIO PROVA');

        // Coringa do LIKE digitado na busca é texto, não "qualquer coisa".
        $this->actingAs($u)->get(route('etapa.glosas', ['unidade' => $r->unidade_id, 'competencia' => '2026-08', 'q' => '%']))
            ->assertOk()->assertSee('Nenhum item com esses filtros')->assertDontSee('BIA TESTE LAMBDA');
        $this->actingAs($u)->get(route('etapa.glosas', ['unidade' => 999, 'competencia' => 'lixo', 'v' => 'x']))->assertOk();
        $this->assertDatabaseHas('users', ['id' => $u->id]);
    }

    public function test_exporta_csv_com_os_filtros_e_neutraliza_formula(): void
    {
        $u = $this->usuario();
        $this->enviar($u, $this->csv([['guia' => '1', 'nome' => '=CMD()', 'medico' => '+SOMA(1)'], ['guia' => '2', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'glosas' => 'CM107 - Tempo.']]));
        $r = DemonstrativoRemessa::firstOrFail();

        $tudo = $this->actingAs($u)->get(route('glosas.exportar', $r))->assertOk();
        $this->assertStringContainsString('text/csv', $tudo->headers->get('Content-Type'));
        $conteudo = $tudo->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $conteudo);
        $this->assertStringContainsString("'=CMD()", $conteudo);
        $this->assertStringContainsString("'+SOMA(1)", $conteudo);
        $this->assertStringContainsString('CM107', $conteudo);
        $this->assertSame(3, substr_count($conteudo, "\n")); // cabeçalho + 2 itens

        $glosados = $this->actingAs($u)->get(route('glosas.exportar', ['remessa' => $r->id, 'situacao' => 'glosado']))->streamedContent();
        $this->assertSame(2, substr_count($glosados, "\n"));
    }

    public function test_pessoa_diferente_do_klingo_aparece_como_alerta_e_filtro(): void
    {
        $u = $this->usuario();
        $unidade = Unidade::where('slug', 'mossoro')->firstOrFail();
        // A etapa 1 pareou a guia 101 ao paciente MARIA ZULEIDE EXEMPLAR QUARTZOVIX; o demonstrativo diz DE LAMBDA.
        $conf = DB::table('conferencias')->insertGetId([
            'unidade_id' => $unidade->id, 'operadora_id' => 1, 'competencia' => '2026-07', 'versao' => 1, 'prazo_dias' => 3,
            'klingo_importacoes' => '[]', 'rastreabilidade_importacoes' => '[]', 'resumo' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('conferencia_itens')->insert([
            ['conferencia_id' => $conf, 'status' => 'confirmado', 'data' => '2026-07-10', 'paciente' => 'MARIA ZULEIDE EXEMPLAR QUARTZOVIX', 'classe' => 'ABA_CLINICA', 'qtd_klingo' => 4, 'valor_klingo' => 240, 'klingo_atendimento_id' => 7, 'guias' => json_encode(['101'])],
            ['conferencia_id' => $conf, 'status' => 'confirmado', 'data' => '2026-07-10', 'paciente' => 'BIA TESTE LAMBDA', 'classe' => 'PSICOPEDAGOGIA', 'qtd_klingo' => 1, 'valor_klingo' => 120, 'klingo_atendimento_id' => 8, 'guias' => json_encode(['102'])],
        ]);

        $this->enviar($u, $this->csv([
            ['guia' => '101', 'nome' => 'MARIA ZULEIDE EXEMPLAR DE UM'],
            ['guia' => '102', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'nome' => 'BIA TESTE LAMBDA', 'glosas' => 'CM107 - Tempo.'],
        ]));

        $this->assertSame([true, false], DemonstrativoItem::orderBy('guia')->pluck('pessoa_diferente')->map(fn ($v) => (bool) $v)->all());

        $r = DemonstrativoRemessa::firstOrFail();
        $base = ['unidade' => $r->unidade_id, 'competencia' => '2026-08'];
        $this->actingAs($u)->get(route('etapa.glosas', $base))->assertOk()
            ->assertSee('o nome completo do demonstrativo não é o do paciente do Klingo');
        $so = $this->actingAs($u)->get(route('etapa.glosas', $base + ['pessoa' => 1]))->assertOk();
        $so->assertSee('MARIA ZULEIDE EXEMPLAR DE UM')->assertSee('pessoa diferente')->assertDontSee('BIA TESTE LAMBDA');
    }

    public function test_religar_refaz_a_ligacao_sem_mexer_nos_valores(): void
    {
        $u = $this->usuario();
        $this->enviar($u, $this->csv($this->remessa()));
        $r = DemonstrativoRemessa::firstOrFail();
        $this->assertSame(0, DemonstrativoItem::where('ligacao', '!=', 'sem_rast')->count());

        $unidade = Unidade::where('slug', 'mossoro')->firstOrFail();
        $imp = Importacao::create(['tipo' => 'rastreabilidade', 'unidade_id' => $unidade->id, 'nome_original' => 'r.csv', 'sha256' => str_repeat('b', 64), 'caminho' => 'x', 'linhas' => 1, 'periodo_inicio' => '2026-07-10', 'periodo_fim' => '2026-07-10', 'data_referencia' => '2026-07-10']);
        DB::table('rastreabilidade_guias')->insert(['importacao_id' => $imp->id, 'linha' => 2, 'data' => '2026-07-10', 'guia' => '102', 'beneficiario' => 'BIA', 'classe' => 'PSICOPEDAGOGIA', 'quant' => 1, 'profissional' => 'DUDA', 'checkin' => '2026-07-10 09:00:00', 'checkout' => '2026-07-10 09:01:00']);

        $this->actingAs($u)->post(route('glosas.religar'), ['remessa' => $r->id])->assertRedirect()->assertSessionHas('mensagens');

        $item = DemonstrativoItem::where('guia', '102')->firstOrFail();
        $this->assertSame('so_rast', $item->ligacao);
        $this->assertTrue($item->alerta_tempo);
        $this->assertSame(768.0, $r->fresh()->vl_apresentado);
        $this->assertNotNull($r->fresh()->ligado_em);

        $pagina = $this->actingAs($u)->get(route('etapa.glosas', ['unidade' => $r->unidade_id, 'competencia' => '2026-08']))->assertOk();
        $pagina->assertSee('Sessão muito curta × glosa por tempo (CM107)')->assertSee('Sem check-out × glosa por biometria (CM100)');
    }

    public function test_reemissao_mostra_as_versoes_e_abre_a_antiga(): void
    {
        $u = $this->usuario();
        $this->enviar($u, $this->csv($this->remessa()));
        $reemitida = $this->remessa();
        $reemitida[1]['glo'] = '0,00';
        $reemitida[1]['lib'] = '120,00';
        $reemitida[1]['glosas'] = '';
        $this->enviar($u, $this->csv($reemitida));

        $r = DemonstrativoRemessa::where('vigente', true)->firstOrFail();
        $this->assertSame(2, $r->versao);
        $pagina = $this->actingAs($u)->get(route('etapa.glosas', ['unidade' => $r->unidade_id, 'competencia' => '2026-08']))->assertOk();
        $pagina->assertSee('Versões desta competência')->assertSee('vigente');

        $antiga = $this->actingAs($u)->get(route('etapa.glosas', ['unidade' => $r->unidade_id, 'competencia' => '2026-08', 'v' => 1]))->assertOk();
        $antiga->assertSee('Versão 1 (anterior, já substituída)');
    }
}
