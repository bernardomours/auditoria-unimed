<?php

namespace Tests\Feature;

use App\Models\Conferencia;
use App\Models\Importacao;
use App\Models\User;
use Database\Seeders\ReferenciaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConferenciaFaturamentoTest extends TestCase
{
    use RefreshDatabase;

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

    /** @param list<array<int, string>> $linhas */
    private function klingoHtml(array $linhas, string $unidade = 'NUCLEO DESENVOLVE – MOSSORÓ'): string
    {
        $cab = ['Data Atend', 'Operadora', 'Paciente', 'ID Atend', 'Cod Tuss', 'Procedimento', 'Categoria', 'Especialidade', 'Qtd', 'Valor', 'Profissional', 'Unidade'];
        $html = '<html><head><meta http-equiv="Content-Type" content="text/html; charset=UTF-8"></head><body><table><tr>'
            .implode('', array_map(fn ($c) => "<td>$c</td>", $cab)).'</tr>';
        foreach ($linhas as $l) {
            [$data, $paciente, $id, $proc, $qtd, $valor, $prof] = $l;
            $campos = [$data, 'Unimed', $paciente, $id, '', $proc, 'TERAPIAS', 'PSICOLOGIA', $qtd, $valor, $prof, $unidade];
            $html .= '<tr>'.implode('', array_map(fn ($c) => '<td>'.htmlspecialchars((string) $c).'</td>', $campos)).'</tr>';
        }

        return $html.'</table></body></html>';
    }

    private function rastCsv(array $linhas, string $prestador = '38000104'): string
    {
        $csv = "Status;Cadastro;Guia;Codigo;Prestador;Data Nascimento;Beneficiário;Carteira;Cód.;Quant.;Profissional;Cons.;Checkin;Checkout;Grau Part.;Qt.;Procedimento\r\n";
        foreach ($linhas as [$guia, $benef, $cod, $qtd, $prof, $entrada, $saida]) {
            $csv .= "Fechada;20/10/2026;$guia;$prestador;LIMEIRA E CARVALHO;01/01/2018;$benef;006200400000001;$cod;$qtd;$prof;1;20/10/2026 $entrada;20/10/2026 $saida;Clínico;$qtd;ABA - CLÍNICA\r\n";
        }

        return mb_convert_encoding($csv, 'Windows-1252', 'UTF-8');
    }

    private function arquivos(): array
    {
        $klingo = $this->klingoHtml([
            ['20/10/2026', 'ANA EXEMPLO DA SILVA SANTOS', '900', 'PSICOLOGIA - ABA - SESSAO - CLINICA', 3, '180,00', 'CARLA MODELO PEREIRA DE SOUSA'],
            ['20/10/2026', 'BIA TESTE LIMA', '901', 'PSICOLOGIA - PSICOMOTRICIDADE - SESSAO INDIVIDUAL', 1, '68,00', 'DUDA PROVA'],
        ]);
        $rast = $this->rastCsv([
            ['5001', 'ANA EXEMPLO DA SILVA', '50005529', 3, 'CARLA MODELO PEREIRA DE', '08:00:00', '11:00:00'],
            ['5002', 'CARLOS SO UNIMED', '50005553', 1, 'FULANO PROFISSIONAL', '09:00:00', '09:40:00'],
        ]);

        return [
            UploadedFile::fake()->createWithContent('data (14).xls', $klingo),
            UploadedFile::fake()->createWithContent('MOS_RASTREABILIDADE_20102026-1820.csv', $rast),
        ];
    }

    private function importarTudo(User $u): void
    {
        [$k, $r] = $this->arquivos();
        $this->actingAs($u)->post(route('importacoes.store'), ['klingo' => $k, 'rastreabilidade' => [$r]])->assertRedirect();
    }

    public function test_visitante_vai_para_o_login(): void
    {
        $this->get(route('conferencia'))->assertRedirect(route('login'));
        $this->post(route('conferencias.store'))->assertRedirect(route('login'));
    }

    public function test_login_com_senha_errada_e_certa(): void
    {
        $u = User::factory()->create(['password' => 'senha-de-teste-123']);

        $this->from(route('login'))->post('/login', ['email' => $u->email, 'password' => 'errada'])
            ->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/login', ['email' => $u->email, 'password' => 'senha-de-teste-123'])->assertRedirect(route('conferencia'));
        $this->assertAuthenticatedAs($u);
    }

    public function test_pagina_abre_vazia_com_orientacao(): void
    {
        $this->actingAs($this->usuario())->get(route('conferencia'))
            ->assertOk()
            ->assertSee('Conferência de Faturamento')
            ->assertSee('Nenhum arquivo do Klingo cobre esta competência')
            ->assertSee('Nenhuma conferência executada');
    }

    public function test_importa_os_dois_arquivos_e_leva_a_tela_para_a_unidade_e_o_mes_do_arquivo(): void
    {
        $u = $this->usuario();
        [$k, $r] = $this->arquivos();

        $resposta = $this->actingAs($u)->post(route('importacoes.store'), ['klingo' => $k, 'rastreabilidade' => [$r]]);

        $resposta->assertRedirect();
        $this->assertSame(2, Importacao::count());
        $this->assertSame(2, Importacao::first()->linhas);
        $this->assertStringContainsString('competencia=2026-11', $resposta->headers->get('Location'));
        $this->assertCount(1, Storage::disk('local')->allFiles('auditoria/originais/klingo'));
        $this->assertCount(1, Storage::disk('local')->allFiles('auditoria/originais/rastreabilidade'));
    }

    public function test_reimportar_o_mesmo_conteudo_reaproveita_a_importacao(): void
    {
        $u = $this->usuario();
        $this->importarTudo($u);
        $this->importarTudo($u);

        $this->assertSame(2, Importacao::count());
        $this->assertCount(1, Storage::disk('local')->allFiles('auditoria/originais/klingo'));
    }

    public function test_arquivo_de_outra_unidade_nao_e_tratado_como_a_unidade_escolhida(): void
    {
        $u = $this->usuario();
        $klingo = UploadedFile::fake()->createWithContent('klingo-natal.xls', $this->klingoHtml([
            ['20/10/2026', 'ANA EXEMPLO DA SILVA SANTOS', '900', 'PSICOLOGIA - ABA - SESSAO - CLINICA', 3, '180,00', 'CARLA MODELO'],
        ], 'NUCLEO DESENVOLVE – NATAL'));

        $this->actingAs($u)->post(route('importacoes.store'), ['klingo' => $klingo, 'unidade' => 1, 'competencia' => '2026-11']);

        $this->assertSame('natal', Importacao::first()->unidade->slug);
    }

    public function test_rejeita_xlsx_e_arquivo_sem_as_colunas_esperadas(): void
    {
        $u = $this->usuario();
        $this->actingAs($u)->post(route('importacoes.store'), [
            'klingo' => UploadedFile::fake()->createWithContent('planilha.xlsx', "PK\x03\x04conteudo"),
            'rastreabilidade' => [UploadedFile::fake()->createWithContent('lixo.csv', "a;b;c\r\n1;2;3\r\n")],
        ])->assertRedirect();

        $this->assertSame(0, Importacao::count());
        $mensagens = collect(session('mensagens'))->pluck('texto')->implode(' | ');
        $this->assertStringContainsString('xlsx', $mensagens);
        $this->assertStringContainsString('faltam as colunas', $mensagens);
    }

    public function test_executa_a_conferencia_e_mostra_o_resultado(): void
    {
        $u = $this->usuario();
        $this->importarTudo($u);

        $resposta = $this->actingAs($u)->post(route('conferencias.store'), [
            'unidade' => 1, 'operadora' => 1, 'competencia' => '2026-11',
            'klingo' => [1], 'rastreabilidade' => [2], 'prazo' => 3,
        ]);

        $conferencia = Conferencia::first();
        $resposta->assertRedirect();
        $this->assertSame(1, $conferencia->versao);
        $this->assertSame(['confirmado', 'pendente', 'sem_klingo'], $conferencia->itens()->orderBy('id')->pluck('status')->map->value->sort()->values()->all());

        $this->actingAs($u)->get(route('conferencia', ['unidade' => 1, 'operadora' => 1, 'competencia' => '2026-11', 'c' => $conferencia->id]))
            ->assertOk()
            ->assertSee('Resultado da conferência')
            ->assertSee('Confirmado')
            ->assertSee('Pendente')
            ->assertSee('Sem lançamento no Klingo')
            ->assertSee('5001')
            ->assertSee('R$ 68,00');
    }

    public function test_executar_de_novo_cria_nova_versao_sem_apagar_a_anterior(): void
    {
        $u = $this->usuario();
        $this->importarTudo($u);
        $dados = ['unidade' => 1, 'operadora' => 1, 'competencia' => '2026-11', 'klingo' => [1], 'rastreabilidade' => [2], 'prazo' => 3];

        $this->actingAs($u)->post(route('conferencias.store'), $dados);
        $this->actingAs($u)->post(route('conferencias.store'), $dados);

        $this->assertSame([1, 2], Conferencia::orderBy('versao')->pluck('versao')->all());
        $this->assertSame(3, Conferencia::find(1)->itens()->count());
        $this->assertSame(3, Conferencia::find(2)->itens()->count());
    }

    public function test_prazo_vencido_com_rastreabilidade_posterior_vira_nao_registrado(): void
    {
        $u = $this->usuario();
        $this->importarTudo($u);
        // rastreabilidade do dia 23, sem a guia da BIA: passou o prazo de 3 dias
        $csv = mb_convert_encoding("Status;Cadastro;Guia;Codigo;Prestador;Data Nascimento;Beneficiário;Carteira;Cód.;Quant.;Profissional;Cons.;Checkin;Checkout;Grau Part.;Qt.;Procedimento\r\n"
            ."Fechada;23/10/2026;7001;38000104;LIMEIRA E CARVALHO;01/01/2018;OUTRA PESSOA;1;50005529;1;ALGUEM;1;23/10/2026 08:00:00;23/10/2026 09:00:00;Clínico;1;ABA\r\n", 'Windows-1252', 'UTF-8');
        $this->actingAs($u)->post(route('importacoes.store'), ['rastreabilidade' => [UploadedFile::fake()->createWithContent('dia23.csv', $csv)]]);

        $this->actingAs($u)->post(route('conferencias.store'), [
            'unidade' => 1, 'operadora' => 1, 'competencia' => '2026-11', 'klingo' => [1], 'rastreabilidade' => [2, 3], 'prazo' => 3,
        ]);

        $status = Conferencia::first()->itens()->where('paciente', 'BIA TESTE LIMA')->first()->status->value;
        $this->assertSame('nao_registrado', $status);
    }

    public function test_execucao_sem_versoes_marcadas_explica_o_que_fazer(): void
    {
        $this->actingAs($this->usuario())->post(route('conferencias.store'), [
            'unidade' => 1, 'operadora' => 1, 'competencia' => '2026-11', 'prazo' => 3,
        ])->assertSessionHasErrors(['klingo', 'rastreabilidade']);
    }

    public function test_arquivo_de_outra_unidade_nao_entra_na_conferencia_escolhida(): void
    {
        $u = $this->usuario();
        $this->importarTudo($u);
        $natal = UploadedFile::fake()->createWithContent('klingo-natal.xls', $this->klingoHtml([
            ['20/10/2026', 'ANA EXEMPLO DA SILVA SANTOS', '900', 'PSICOLOGIA - ABA - SESSAO - CLINICA', 3, '180,00', 'CARLA MODELO'],
        ], 'NUCLEO DESENVOLVE – NATAL'));
        $this->actingAs($u)->post(route('importacoes.store'), ['klingo' => $natal]);

        $this->actingAs($u)->post(route('conferencias.store'), [
            'unidade' => 1, 'operadora' => 1, 'competencia' => '2026-11', 'klingo' => [3], 'rastreabilidade' => [2], 'prazo' => 3,
        ])->assertSessionHas('mensagens');

        $this->assertSame(0, Conferencia::count());
    }

    public function test_exporta_csv_com_bom_e_neutraliza_formula(): void
    {
        $u = $this->usuario();
        $klingo = UploadedFile::fake()->createWithContent('k.xls', $this->klingoHtml([
            ['20/10/2026', '=CMD ANA EXEMPLO', '900', 'PSICOLOGIA - ABA - SESSAO - CLINICA', 3, '180,00', 'CARLA MODELO'],
        ]));
        $this->actingAs($u)->post(route('importacoes.store'), ['klingo' => $klingo, 'rastreabilidade' => [$this->arquivos()[1]]]);
        $this->actingAs($u)->post(route('conferencias.store'), [
            'unidade' => 1, 'operadora' => 1, 'competencia' => '2026-11', 'klingo' => [1], 'rastreabilidade' => [2], 'prazo' => 3,
        ]);

        $resposta = $this->actingAs($u)->get(route('conferencias.exportar', Conferencia::first()));
        $corpo = $resposta->streamedContent();

        $resposta->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringStartsWith("\xEF\xBB\xBF", $corpo);
        $this->assertStringContainsString('Situação', $corpo);
        $this->assertStringContainsString("'=CMD ANA EXEMPLO", $corpo);
        $this->assertStringNotContainsString(';=CMD', $corpo);
    }

    public function test_klingo_de_natal_grava_operadora_unimed_natal_e_entra_na_conferencia(): void
    {
        $u = $this->usuario();
        $csv = $this->rastCsv([['6001', 'ANA EXEMPLO DA SILVA', '50005600', 2, 'CARLA MODELO PEREIRA DE', '08:00:00', '08:40:00']], '21000430');
        $html = str_replace('<td>Unimed</td>', '<td>UNIMED NATAL</td>', $this->klingoHtml([
            ['20/10/2026', 'ANA EXEMPLO DA SILVA SANTOS', '910', 'FONOAUDIOLOGIA EM LINGUAGEM - SESSAO', 2, '136,00', 'CARLA MODELO PEREIRA DE SOUSA'],
        ], 'NUCLEO DESENVOLVE – NATAL'));

        $this->actingAs($u)->post(route('importacoes.store'), [
            'klingo' => UploadedFile::fake()->createWithContent('klingo.xls', $html),
            'rastreabilidade' => [UploadedFile::fake()->createWithContent('NAT.csv', $csv)],
        ]);
        $this->actingAs($u)->post(route('conferencias.store'), [
            'unidade' => 2, 'operadora' => 1, 'competencia' => '2026-11', 'klingo' => [1], 'rastreabilidade' => [2], 'prazo' => 3,
        ])->assertSessionHasNoErrors();

        $conferencia = Conferencia::first();
        $this->assertNotNull($conferencia, 'a operadora "UNIMED NATAL" do Klingo de Natal precisa ser aceita');
        $this->assertSame(['confirmado'], $conferencia->itens->map(fn ($i) => $i->status->value)->all());
        $this->assertSame('FONOAUDIOLOGIA', $conferencia->itens->first()->classe);
        $this->assertTrue($conferencia->resumo['contas_ok']);
    }

    public function test_alerta_de_tempo_so_para_menos_da_metade_do_esperado_ou_sem_checkout(): void
    {
        $u = $this->usuario();
        $nomes = ['ANA UM', 'BIA DOIS', 'CAIO TRES', 'DUDA QUATRO', 'EDU CINCO'];
        $klingo = [];
        foreach ($nomes as $n => $nome) {
            $klingo[] = ['20/10/2026', $nome.' SOBRENOME', (string) (700 + $n), 'PSICOLOGIA - ABA - SESSAO - CLINICA', 3, '180,00', 'PROF TESTE'];
        }
        // esperado: 3 sessões x 60 = 180 min. Limite do alerta: 90 min.
        $linhas = [
            ['6001', 'ANA UM SOBRENOME', '50005529', 3, 'PROF TESTE', '08:00:00', '11:00:00'],   // 180 min: sem alerta
            ['6002', 'BIA DOIS SOBRENOME', '50005529', 3, 'PROF TESTE', '08:00:00', '09:35:00'], // 95 min: abaixo do esperado, mas sem alerta
            ['6003', 'CAIO TRES SOBRENOME', '50005529', 3, 'PROF TESTE', '08:00:00', '09:29:00'], // 89 min: alerta
            ['6004', 'DUDA QUATRO SOBRENOME', '50005529', 3, 'PROF TESTE', '08:00:00', '08:01:00'], // 1 min: alerta
        ];
        $csv = $this->rastCsv($linhas);
        // EDU CINCO sem check-out
        $csv .= mb_convert_encoding("Fechada;20/10/2026;6005;38000104;LIMEIRA E CARVALHO;01/01/2018;EDU CINCO SOBRENOME;1;50005529;3;PROF TESTE;1;20/10/2026 08:00:00;;Clínico;3;ABA\r\n", 'Windows-1252', 'UTF-8');

        $this->actingAs($u)->post(route('importacoes.store'), [
            'klingo' => UploadedFile::fake()->createWithContent('k.xls', $this->klingoHtml($klingo)),
            'rastreabilidade' => [UploadedFile::fake()->createWithContent('r.csv', $csv)],
        ]);
        $this->actingAs($u)->post(route('conferencias.store'), [
            'unidade' => 1, 'operadora' => 1, 'competencia' => '2026-11', 'klingo' => [1], 'rastreabilidade' => [2], 'prazo' => 3,
        ]);

        $alerta = Conferencia::first()->itens->mapWithKeys(fn ($i) => [$i->paciente => $i->alerta_tempo])->all();
        $this->assertFalse($alerta['ANA UM SOBRENOME']);
        $this->assertFalse($alerta['BIA DOIS SOBRENOME']);
        $this->assertTrue($alerta['CAIO TRES SOBRENOME']);
        $this->assertTrue($alerta['DUDA QUATRO SOBRENOME']);
        $this->assertTrue($alerta['EDU CINCO SOBRENOME']);
    }

    public function test_toda_execucao_grava_a_conferencia_das_contas_e_a_tela_mostra(): void
    {
        $u = $this->usuario();
        $this->importarTudo($u);
        $this->actingAs($u)->post(route('conferencias.store'), [
            'unidade' => 1, 'operadora' => 1, 'competencia' => '2026-11', 'klingo' => [1], 'rastreabilidade' => [2], 'prazo' => 3,
        ]);

        $conferencia = Conferencia::first();
        $this->assertTrue($conferencia->resumo['contas_ok']);
        $this->assertCount(5, $conferencia->resumo['contas']);

        $this->actingAs($u)->get(route('conferencia', ['unidade' => 1, 'operadora' => 1, 'competencia' => '2026-11', 'c' => $conferencia->id]))
            ->assertOk()
            ->assertSee('Conferência das contas: as 5 verificações batem');
    }

    public function test_telas_de_apoio_abrem(): void
    {
        $u = $this->usuario();
        foreach (['configuracoes', 'etapa.glosas', 'etapa.pagamentos', 'consolidado'] as $rota) {
            $this->actingAs($u)->get(route($rota))->assertOk();
        }
    }

    public function test_cadastra_e_remove_janela_de_faturamento(): void
    {
        $u = $this->usuario();
        $this->actingAs($u)->post(route('configuracoes.janelas.store'), [
            'operadora_id' => 1, 'competencia' => '2026-10', 'nome' => 'Janela de teste', 'inicio' => '2026-09-11', 'fim' => '2026-10-10', 'pagamento_previsto' => '2026-12-02',
        ])->assertRedirect(route('configuracoes'));

        $this->actingAs($u)->get(route('conferencia', ['competencia' => '2026-10']))->assertSee('Janela de teste')->assertSee('pagamento previsto 02/12/2026');

        $this->actingAs($u)->post(route('configuracoes.janelas.store'), [
            'operadora_id' => 1, 'competencia' => '2026-10', 'nome' => 'Invertida', 'inicio' => '2026-10-10', 'fim' => '2026-09-11',
        ])->assertSessionHasErrors('fim');
    }
}
