<?php

namespace Tests\Feature;

use App\Models\RecursoRemessa;
use App\Models\User;
use App\Services\Auditoria\ConferenciaDeRecursos;
use App\Services\Auditoria\ImportadorDeDemonstrativo;
use App\Services\Auditoria\ImportadorDeRecursos;
use Database\Seeders\ReferenciaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Etapa 3: Conferência de Pagamentos (recursos de glosa pagos, ligados pela guia à glosa original). */
class PagamentosTelaTest extends TestCase
{
    use RefreshDatabase;

    private const CAB_DEMO = 'Comp;Prestador;Dt item;Item;Conta;Guia;Carteira;Lote;Qt item;Taxa;Vl apresentado;Vl liberado;Vl glosa;Prorata;Acomodacao;Nome;Evento;Medico;Participante;V acesso;Glosas;Profissional Abrev';

    private const CAB_REC = 'Comp;Prestador;Secao;Dt item;Item;Conta;Guia;Qt item;Vl apresentado;Vl liberado;Vl glosa;Prorata;Nome';

    private const PRESTADOR = '38000104 - LIMEIRA E CARVALHO INTERVENCAO COMPORTAMENTAL LTDA';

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

    private function arquivo(string $conteudo): string
    {
        $caminho = sys_get_temp_dir().'/'.uniqid('pag-', true).'.csv';
        file_put_contents($caminho, $conteudo);
        $this->beforeApplicationDestroyed(fn () => @unlink($caminho));

        return $caminho;
    }

    /** @param list<array<string, string>> $linhas */
    private function demonstrativo(string $competencia, array $linhas): void
    {
        $texto = self::CAB_DEMO."\r\n";
        foreach ($linhas as $l) {
            $l += ['guia' => '1', 'apr' => '240,00', 'lib' => '240,00', 'glo' => '0,00', 'dt' => '2026-01-10', 'nome' => 'BIA TESTE LIMA', 'glosas' => '', 'conta' => null];
            $texto .= implode(';', [$competencia.'-01', self::PRESTADOR, $l['dt'], '50005529 - PSICOLOGIA - ABA - SESSAO - CLINICA', $l['conta'] ?? '900'.$l['guia'], $l['guia'], '0062004', '2076', '4,0000', '100', $l['apr'], $l['lib'], $l['glo'], '0,00', 'ENF', $l['nome'], '[PM] SP/SADT', 'CARLA MODELO', '', '', $l['glosas'], ''])."\r\n";
        }
        (new ImportadorDeDemonstrativo)->importar($this->arquivo($texto), 'demonstrativo.csv', null);
    }

    /** @param list<array<string, string>> $linhas */
    private function csvRecursos(array $linhas, string $competencia = '2026-09'): string
    {
        $texto = self::CAB_REC."\r\n";
        foreach ($linhas as $l) {
            $l += ['guia' => '102', 'apr' => '0,00', 'lib' => '120,00', 'nome' => 'BIA TESTE LIMA', 'conta' => null];
            $texto .= implode(';', [$competencia.'-01', self::PRESTADOR, 'PG RECURSO DE GLOSAS', '2026-04-27', 'PSICOLOGIA - ABA - SESSAO - CLINICA', $l['conta'] ?? '900'.$l['guia'], $l['guia'], '1', $l['apr'], $l['lib'], '0,00', '0,00', $l['nome']])."\r\n";
        }

        return $texto;
    }

    private function recursos(array $linhas, string $competencia = '2026-09'): RecursoRemessa
    {
        (new ImportadorDeRecursos)->importar($this->arquivo($this->csvRecursos($linhas, $competencia)), 'recursos.csv', null);

        return RecursoRemessa::where('competencia', $competencia)->where('vigente', true)->firstOrFail();
    }

    /** Glosas de março (CM107 e 3145) e o demonstrativo de setembro, onde os recursos são pagos. */
    private function cenario(): RecursoRemessa
    {
        $this->demonstrativo('2026-03', [
            ['guia' => '102', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'nome' => 'BIA TESTE LIMA', 'glosas' => 'CM107 - Tempo de execução insuficiente.'],
            ['guia' => '103', 'apr' => '136,00', 'lib' => '0,00', 'glo' => '136,00', 'nome' => 'CAIO PROVA SOUZA', 'glosas' => '3145 - NAO AUTORIZADO POR MOTIVO TECNICO'],
            ['guia' => '105', 'apr' => '68,00', 'lib' => '0,00', 'glo' => '68,00', 'nome' => 'ELIAS MODELO NUNES', 'glosas' => 'CM107 - Tempo de execução insuficiente.'],
        ]);
        $this->demonstrativo('2026-09', [['guia' => '501'], ['guia' => '502', 'apr' => '100,00', 'lib' => '60,00', 'glo' => '40,00', 'glosas' => 'CM100 - sem biometria']]);

        return $this->recursos([
            ['guia' => '102'],                                                                      // pago, tudo certo
            ['guia' => '103', 'apr' => '136,00', 'lib' => '0,00', 'nome' => 'CAIO PROVA SOUZA'],    // só apresentado
            ['guia' => '105', 'lib' => '68,00', 'nome' => 'FABIO OUTRO TOTALMENTE DIFERENTE'],      // outra pessoa
            ['guia' => '999', 'lib' => '68,00', 'nome' => 'GENI SEM ORIGEM'],                       // sem glosa original
        ]);
    }

    /** Conferência da etapa 1 já pronta (agosto, Mossoró): 1 sessão a mais no Klingo, 1 guia só na rastreabilidade, 1 quantidade diferente. */
    private function conferenciaDiaria(): \App\Models\Conferencia
    {
        $porStatus = array_fill_keys(array_column(\App\Enums\StatusItem::cases(), 'value'), ['itens' => 0, 'sessoes_klingo' => 0, 'valor_diferenca' => 0]);
        $porStatus['confirmado']['itens'] = 7;
        $porStatus['nao_registrado']['itens'] = 1;
        $porStatus['sem_klingo']['itens'] = 1;
        $porStatus['qtd_diverge']['itens'] = 1;
        $c = \App\Models\Conferencia::create([
            'unidade_id' => \App\Models\Unidade::where('slug', 'mossoro')->value('id'), 'operadora_id' => \App\Models\Operadora::value('id'),
            'competencia' => '2026-08', 'versao' => 1, 'prazo_dias' => 3, 'klingo_importacoes' => [], 'rastreabilidade_importacoes' => [1, 2],
            'resumo' => [
                'klingo' => ['linhas' => 9, 'sessoes' => 24, 'valor' => 1440], 'unimed' => ['guias' => 8, 'sessoes' => 21], 'por_status' => $porStatus,
                'dias' => [
                    ['data' => '2026-08-24', 'tem_arquivo' => true, 'klingo_sessoes' => 14, 'unimed_sessoes' => 11, 'problemas' => 2],
                    ['data' => '2026-08-26', 'tem_arquivo' => true, 'klingo_sessoes' => 10, 'unimed_sessoes' => 10, 'problemas' => 1],
                ],
            ],
        ]);
        $base = ['conferencia_id' => $c->id, 'data' => '2026-08-24', 'profissional' => 'MARIA BEATRIZ SILVA', 'classe' => 'ABA_CLINICA', 'classe_unimed' => null, 'qtd_klingo' => 0, 'qtd_unimed' => 0,
            'valor_klingo' => null, 'valor_diferenca' => null, 'id_atend' => null, 'guias' => null, 'nome_aproximado' => false, 'alerta_tempo' => false, 'motivo' => null];
        DB::table('conferencia_itens')->insert([
            ['status' => 'nao_registrado', 'paciente' => 'ICARO LEONARDO A OLIVEIRA', 'beneficiario' => null, 'qtd_klingo' => 3, 'id_atend' => '99290', 'valor_klingo' => 180] + $base,
            ['status' => 'sem_klingo', 'paciente' => null, 'beneficiario' => 'PEDRO NICOLAS T BRITO', 'qtd_unimed' => 1, 'data' => '2026-08-26', 'guias' => json_encode(['777'])] + $base,
            ['status' => 'qtd_diverge', 'paciente' => 'CAIO PROVA SOUZA', 'beneficiario' => 'CAIO PROVA SOUZA', 'qtd_klingo' => 2, 'qtd_unimed' => 1, 'data' => '2026-08-26'] + $base,
        ]);

        return $c;
    }

    public function test_conferencia_diaria_mostra_saldo_filtros_e_tabela_por_atendimento(): void
    {
        $this->conferenciaDiaria();
        $u = $this->usuario();

        $this->actingAs($u)->get(route('etapa.pagamentos', ['unidade' => \App\Models\Unidade::where('slug', 'mossoro')->value('id')]))
            ->assertOk()
            ->assertSee('Conferência diária')
            ->assertSee('Diferenças entre as sessões')
            ->assertSee('+3 sessões')                       // 24 do Klingo menos 21 da rastreabilidade
            ->assertSee('+1 registros')
            ->assertSee('Todas as pendências')->assertSee('Só no Klingo')->assertSee('Só na rastreabilidade')->assertSee('Quantidade diferente')->assertSee('Revisão necessária')
            ->assertSee('ICARO LEONARDO A OLIVEIRA')->assertSee('PEDRO NICOLAS T BRITO')->assertSee('CAIO PROVA SOUZA')
            ->assertSee('<strong>7</strong> atendimentos com quantidade igual nas duas fontes', false)
            ->assertSee('<strong>3</strong> ocorrências para conferir', false);
    }

    public function test_conferencia_diaria_filtra_so_no_klingo_so_na_rastreabilidade_e_dia(): void
    {
        $this->conferenciaDiaria();
        $u = $this->usuario();
        $base = ['unidade' => \App\Models\Unidade::where('slug', 'mossoro')->value('id'), 'competencia' => '2026-08'];

        $this->actingAs($u)->get(route('etapa.pagamentos', $base + ['grupo' => 'so_klingo']))
            ->assertOk()->assertSee('ICARO LEONARDO A OLIVEIRA')->assertDontSee('PEDRO NICOLAS T BRITO')->assertDontSee('CAIO PROVA SOUZA');
        $r = $this->actingAs($u)->get(route('etapa.pagamentos', $base + ['grupo' => 'so_rast']))
            ->assertOk()->assertSee('PEDRO NICOLAS T BRITO')->assertDontSee('ICARO LEONARDO A OLIVEIRA');
        $r->assertSee('Sem lançamento no Klingo');
        $this->actingAs($u)->get(route('etapa.pagamentos', $base + ['grupo' => 'qtd']))
            ->assertOk()->assertSee('CAIO PROVA SOUZA')->assertDontSee('ICARO LEONARDO A OLIVEIRA');
        $this->actingAs($u)->get(route('etapa.pagamentos', $base + ['dia' => '2026-08-24']))
            ->assertOk()->assertSee('ICARO LEONARDO A OLIVEIRA')->assertDontSee('CAIO PROVA SOUZA');
        $this->actingAs($u)->get(route('etapa.pagamentos', $base + ['q' => '777']))
            ->assertOk()->assertSee('PEDRO NICOLAS T BRITO')->assertDontSee('ICARO LEONARDO A OLIVEIRA');
    }

    public function test_conferencia_diaria_abrevia_os_nomes_quando_pedido(): void
    {
        $this->conferenciaDiaria();
        $base = ['unidade' => \App\Models\Unidade::where('slug', 'mossoro')->value('id'), 'competencia' => '2026-08'];

        $this->actingAs($this->usuario())->get(route('etapa.pagamentos', $base + ['nomes' => '0']))
            ->assertOk()->assertSee('ICARO L. A. O.')->assertDontSee('ICARO LEONARDO A OLIVEIRA');
        $this->assertSame('ANA M. S.', \App\Http\Controllers\PagamentosController::abreviar('ANA MARIA SOUZA'));
        $this->assertSame('ANA', \App\Http\Controllers\PagamentosController::abreviar('ANA'));
    }

    public function test_conferencia_diaria_sem_conferencia_do_mes_orienta_a_etapa_1_e_entrada_hostil_nao_quebra(): void
    {
        $this->conferenciaDiaria();
        $u = $this->usuario();
        $natal = \App\Models\Unidade::where('slug', 'natal')->value('id');

        $this->actingAs($u)->get(route('etapa.pagamentos', ['unidade' => $natal]))->assertOk()->assertDontSee('Conferência diária')->assertSee('Aguardando fonte');
        $this->actingAs($u)->get('/conferencia-pagamentos?unidade=1&competencia[]=x&grupo[]=a&dia[]=b&q[]=c&nomes[]=0&dp[]=2')->assertOk();
        $this->actingAs($u)->get(route('etapa.pagamentos', ['unidade' => 1, 'competencia' => '2026-08', 'grupo' => 'inexistente', 'dia' => 'x', 'dp' => 9999]))->assertOk()->assertSee('Conferência diária');
    }

    public function test_visitante_vai_para_o_login(): void
    {
        $this->get(route('etapa.pagamentos'))->assertRedirect(route('login'));
        $this->post(route('pagamentos.importar'))->assertRedirect(route('login'));
        $this->get(route('pagamentos.exportar', ['remessa' => 1]))->assertRedirect(route('login'));
    }

    public function test_tela_abre_vazia_com_orientacao_e_a_etapa_marcada(): void
    {
        $this->actingAs($this->usuario())->get(route('etapa.pagamentos'))
            ->assertOk()
            ->assertSee('Conferência de Pagamentos')
            ->assertSee('Nada importado para Mossoró')
            ->assertSee('PG RECURSO DE GLOSAS')
            ->assertSee('tools/recursos/extrair_recursos.py');
    }

    public function test_liga_cada_recurso_a_glosa_original_pela_guia(): void
    {
        $remessa = $this->cenario();
        $analise = collect((new ConferenciaDeRecursos)->analisar($remessa))->keyBy(fn ($a) => $a['item']->guia);

        $a = $analise['102'];
        $this->assertSame('unica', $a['ligacao']);
        $this->assertSame('2026-03', $a['competencia_glosa']);
        $this->assertSame(['CM107'], $a['motivos']);
        $this->assertSame(120.0, $a['valor_glosa']);
        $this->assertSame('igual', $a['valor']);
        $this->assertSame([], $a['alertas']);

        $this->assertSame(['3145'], $analise['103']['motivos']);
        $this->assertSame([], $analise['103']['alertas']);                  // 136 apresentado = glosa 136: tudo bate

        $this->assertSame(['pessoa_diferente'], $analise['105']['alertas']); // valor igual, nome não

        $this->assertSame('sem_glosa', $analise['999']['ligacao']);
        $this->assertNull($analise['999']['glosa']);
        $this->assertSame(['sem_glosa'], $analise['999']['alertas']);
    }

    public function test_valor_do_recurso_diferente_da_glosa_e_alertado(): void
    {
        $this->demonstrativo('2026-03', [['guia' => '102', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'glosas' => 'CM107 - Tempo']]);
        $maior = (new ConferenciaDeRecursos)->analisar($this->recursos([['guia' => '102', 'lib' => '150,00']]))[0];
        $this->assertSame(['valor_maior'], $maior['alertas']);
        $this->assertSame('maior', $maior['valor']);

        $menor = (new ConferenciaDeRecursos)->analisar($this->recursos([['guia' => '102', 'lib' => '60,00']], '2026-10'))[0];
        $this->assertSame(['valor_menor', 'repetida'], $menor['alertas']); // e a mesma guia já tinha recurso em 09
        $this->assertSame(['2026-09'], $menor['repetida_em']);
    }

    public function test_glosa_ambigua_nunca_e_decidida(): void
    {
        // A mesma guia glosada em duas competências com o mesmo valor, na mesma conta: nada desempata.
        $this->demonstrativo('2026-02', [['guia' => '102', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'conta' => '777', 'glosas' => 'CM107 - Tempo']]);
        $this->demonstrativo('2026-03', [['guia' => '102', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'conta' => '777', 'glosas' => 'CM107 - Tempo']]);

        $a = (new ConferenciaDeRecursos)->analisar($this->recursos([['guia' => '102', 'conta' => '777']]))[0];

        $this->assertSame('ambigua', $a['ligacao']);
        $this->assertNull($a['glosa']);
        $this->assertSame(2, $a['candidatas']);
        $this->assertSame(['ambigua'], $a['alertas']);
    }

    public function test_conta_ou_valor_desempatam_quando_a_guia_tem_duas_glosas(): void
    {
        $this->demonstrativo('2026-02', [['guia' => '102', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'conta' => '111', 'glosas' => 'CM107 - Tempo']]);
        $this->demonstrativo('2026-03', [['guia' => '102', 'apr' => '68,00', 'lib' => '0,00', 'glo' => '68,00', 'conta' => '222', 'glosas' => 'CM100 - Biometria']]);

        $porConta = (new ConferenciaDeRecursos)->analisar($this->recursos([['guia' => '102', 'lib' => '68,00', 'conta' => '111']]))[0];
        $this->assertSame('2026-02', $porConta['competencia_glosa']); // conta 111 manda, e aí o valor diverge (alerta)
        $this->assertContains('valor_menor', $porConta['alertas']);

        $porValor = (new ConferenciaDeRecursos)->analisar($this->recursos([['guia' => '102', 'lib' => '68,00', 'conta' => '999']], '2026-10'))[0];
        $this->assertSame('2026-03', $porValor['competencia_glosa']); // conta não casa com nenhuma; o valor casa só com a de março
        $this->assertSame([], array_diff($porValor['alertas'], ['conta_diferente', 'repetida']));
    }

    public function test_so_olha_a_glosa_da_mesma_unidade_e_da_remessa_vigente(): void
    {
        $this->demonstrativo('2026-03', [['guia' => '102', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'glosas' => 'CM107 - Tempo']]);
        // Reemissão: a Unimed desglosou a guia. A versão antiga deixa de valer como origem.
        $this->demonstrativo('2026-03', [['guia' => '102', 'apr' => '120,00', 'lib' => '120,00', 'glo' => '0,00']]);

        $a = (new ConferenciaDeRecursos)->analisar($this->recursos([['guia' => '102']]))[0];

        $this->assertSame('sem_glosa', $a['ligacao']);
    }

    public function test_tela_mostra_totais_origens_itens_e_alertas(): void
    {
        $remessa = $this->cenario();
        $resposta = $this->actingAs($this->usuario())->get(route('etapa.pagamentos', ['unidade' => $remessa->unidade_id, 'competencia' => '2026-09']));

        $resposta->assertOk()
            ->assertSee('Recursos pagos em setembro de 2026')
            ->assertSee('Conferência das contas')
            // ciclo: liberado do demonstrativo de setembro (240 + 60) + recursos pagos (120 + 68 + 68)
            ->assertSee('Total liberado no demonstrativo')
            ->assertSee('R$ 556,00')
            ->assertSee('R$ 256,00')   // recursos pagos
            ->assertSee('R$ 136,00')   // sem liberação
            ->assertSee('março de 2026')
            ->assertSee('CM107')
            ->assertSee('3145')
            ->assertSee('6 meses')
            ->assertSee('sem glosa original')
            ->assertSee('pessoa diferente')
            ->assertSee('Pago')
            ->assertSee('Sem liberação');
    }

    public function test_filtros_por_situacao_busca_e_alerta(): void
    {
        $remessa = $this->cenario();
        $base = ['unidade' => $remessa->unidade_id, 'competencia' => '2026-09'];
        $u = $this->usuario();

        $this->actingAs($u)->get(route('etapa.pagamentos', $base + ['situacao' => 'sem_liberacao']))
            ->assertOk()->assertSee('CAIO PROVA SOUZA')->assertDontSee('BIA TESTE LIMA');
        $this->actingAs($u)->get(route('etapa.pagamentos', $base + ['q' => '999']))
            ->assertOk()->assertSee('GENI SEM ORIGEM')->assertDontSee('CAIO PROVA SOUZA');
        $this->actingAs($u)->get(route('etapa.pagamentos', $base + ['alerta' => 1]))
            ->assertOk()->assertSee('GENI SEM ORIGEM')->assertSee('FABIO OUTRO')->assertDontSee('BIA TESTE LIMA');
    }

    public function test_entrada_hostil_na_url_nao_quebra_a_tela(): void
    {
        $this->cenario();
        $u = $this->usuario();

        $this->actingAs($u)->get('/conferencia-pagamentos?unidade[]=1&competencia[]=x&v[]=2&situacao[]=a&q[]=b&page[]=3&alerta[]=1')->assertOk();
        $this->actingAs($u)->get(route('etapa.pagamentos', ['competencia' => "2026-09'; drop table recurso_itens;--", 'q' => str_repeat('%', 300)]))->assertOk();
        $this->actingAs($u)->get(route('etapa.pagamentos', ['competencia' => '2026-09', 'page' => 99999]))->assertOk();
    }

    public function test_importa_pela_tela_e_abre_na_competencia_certa(): void
    {
        $this->demonstrativo('2026-03', [['guia' => '102', 'apr' => '120,00', 'lib' => '0,00', 'glo' => '120,00', 'glosas' => 'CM107 - Tempo']]);
        $u = $this->usuario();

        $r = $this->actingAs($u)->post(route('pagamentos.importar'), ['recursos' => UploadedFile::fake()->createWithContent('NAT_RECURSOS_202609.csv', $this->csvRecursos([['guia' => '102']]))]);

        $r->assertRedirect();
        $this->assertSame(1, RecursoRemessa::count());
        $this->assertSame($u->id, RecursoRemessa::first()->importado_por);
        $this->followRedirects($r)->assertSee('recursos importados')->assertSee('Recursos pagos em setembro de 2026');
    }

    public function test_importacao_pela_tela_recusa_arquivo_errado_com_mensagem(): void
    {
        $u = $this->usuario();

        $this->actingAs($u)->post(route('pagamentos.importar'), ['recursos' => UploadedFile::fake()->createWithContent('demonstrativo.csv', "a;b;c\r\n1;2;3\r\n")])
            ->assertRedirect()->assertSessionHas('mensagens', fn ($m) => str_contains($m[0]['texto'], 'falta a coluna «Secao»'));
        $this->actingAs($u)->post(route('pagamentos.importar'), ['recursos' => UploadedFile::fake()->createWithContent('recursos.xls', $this->csvRecursos([['guia' => '1']]))])
            ->assertRedirect()->assertSessionHas('mensagens', fn ($m) => str_contains($m[0]['texto'], 'formato não aceito'));
        $this->actingAs($u)->post(route('pagamentos.importar'), [])->assertSessionHasErrors('recursos');
        $this->assertSame(0, RecursoRemessa::count());
    }

    public function test_exporta_csv_com_a_ligacao_e_os_alertas(): void
    {
        $remessa = $this->cenario();
        $resposta = $this->actingAs($this->usuario())->get(route('pagamentos.exportar', ['remessa' => $remessa->id]));

        $resposta->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $corpo = $resposta->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $corpo);
        $linhas = array_map(fn (string $l) => str_getcsv($l, ';', '"', ''), array_values(array_filter(preg_split('/\r?\n/', substr($corpo, 3)))));
        $this->assertSame(['Guia', 'Beneficiário', 'Procedimento', 'Data do recurso', 'Conta', 'Situação', 'Apresentado', 'Liberado', 'Ligação', 'Competência da glosa', 'Atendimento', 'Motivos', 'Glosa original', 'Alertas'], $linhas[0]);
        $porGuia = collect(array_slice($linhas, 1))->keyBy(0);
        $this->assertCount(4, $porGuia);
        $this->assertSame(['102', 'BIA TESTE LIMA', 'PSICOLOGIA - ABA - SESSAO - CLINICA', '27/04/2026', '900102', 'Pago', '0,00', '120,00', 'Ligada à glosa original', 'março de 2026', '10/01/2026', 'CM107', '120,00', ''], $porGuia['102']);
        $this->assertSame('Sem liberação', $porGuia['103'][5]);
        $this->assertSame('pessoa diferente', $porGuia['105'][13]);
        $this->assertSame(['Sem glosa original', '', '', '', '', 'sem glosa original'], array_slice($porGuia['999'], 8));
    }

    public function test_menu_aponta_para_a_tela_e_a_etapa_ja_nao_e_placeholder(): void
    {
        $this->actingAs($this->usuario())->get(route('etapa.pagamentos'))
            ->assertOk()->assertDontSee('ainda não construída')->assertSee('3. Conferência de Pagamentos');
    }
}
