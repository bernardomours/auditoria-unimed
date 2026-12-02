<?php

namespace Tests\Feature;

use App\Models\DemonstrativoRemessa;
use App\Models\Importacao;
use App\Models\RecursoRemessa;
use App\Models\User;
use App\Support\LimiteDeEnvio;
use Database\Seeders\ReferenciaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Cuidados de produção: vários arquivos por envio, cabeçalhos de segurança e limites do servidor. */
class ProducaoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(ReferenciaSeeder::class);
    }

    private function demonstrativo(string $competencia, string $guia): UploadedFile
    {
        $cab = 'Comp;Prestador;Dt item;Item;Conta;Guia;Carteira;Lote;Qt item;Taxa;Vl apresentado;Vl liberado;Vl glosa;Prorata;Acomodacao;Nome;Evento;Medico;Participante;V acesso;Glosas;Profissional Abrev';
        $linha = implode(';', [$competencia.'-01', '38000104 - LIMEIRA E CARVALHO', '2026-07-22', '50005529 - ABA', '900'.$guia, $guia, '1', '1', '4,0000', '100', '240,00', '240,00', '0,00', '0,00', 'ENF', 'PESSOA EXEMPLO', '[PM] SP/SADT', 'PROFISSIONAL EXEMPLO', '', '', '', '']);

        return UploadedFile::fake()->createWithContent("demo-$competencia.csv", $cab."\r\n".$linha."\r\n");
    }

    private function recursos(string $competencia, string $guia): UploadedFile
    {
        $texto = 'Comp;Prestador;Secao;Dt item;Item;Conta;Guia;Qt item;Vl apresentado;Vl liberado;Vl glosa;Prorata;Nome'."\r\n"
            ."$competencia-01;38000104 - LIMEIRA E CARVALHO;PG RECURSO DE GLOSAS;2026-04-27;ABA;900$guia;$guia;1;0,00;120,00;0,00;0,00;PESSOA EXEMPLO\r\n";

        return UploadedFile::fake()->createWithContent("rec-$competencia.csv", $texto);
    }

    public function test_importa_varios_demonstrativos_num_envio_e_um_arquivo_ruim_nao_derruba_os_outros(): void
    {
        $r = $this->actingAs(User::factory()->create())->post(route('glosas.importar'), ['demonstrativo' => [
            $this->demonstrativo('2026-08', '1'),
            UploadedFile::fake()->createWithContent('relatorio.pdf', '%PDF-1.7'),
            $this->demonstrativo('2026-09', '2'),
        ]]);

        $r->assertRedirect();
        $this->assertSame(['2026-08', '2026-09'], DemonstrativoRemessa::orderBy('competencia')->pluck('competencia')->all());
        $textos = implode(' | ', array_column(session('mensagens'), 'texto'));
        $this->assertStringContainsString('relatorio.pdf', $textos);
        $this->assertStringContainsString('Não consegui ler este PDF', $textos);
    }

    public function test_importa_varios_csv_de_recursos_num_envio(): void
    {
        $this->actingAs(User::factory()->create())->post(route('pagamentos.importar'), ['recursos' => [$this->recursos('2026-08', '1'), $this->recursos('2026-09', '2')]])->assertRedirect();

        $this->assertSame(2, RecursoRemessa::count());
    }

    public function test_importa_varios_arquivos_do_klingo_num_envio(): void
    {
        $klingo = fn (string $unidade, string $id) => UploadedFile::fake()->createWithContent("klingo-$id.csv",
            "Data Atend;Operadora;Paciente;ID Atend;Procedimento;Qtd;Valor;Profissional;Unidade\r\n22/07/2026;Unimed;PESSOA EXEMPLO;$id;PSICOLOGIA - ABA - SESSAO - CLINICA;1;60,00;PROFISSIONAL;NUCLEO DESENVOLVE - $unidade\r\n");

        $this->actingAs(User::factory()->create())->post(route('importacoes.store'), ['klingo' => [$klingo('MOSSORO', '1'), $klingo('NATAL', '2')]])->assertRedirect();

        $this->assertSame(2, Importacao::where('tipo', 'klingo')->count());
    }

    public function test_telas_saem_com_cabecalhos_de_seguranca_e_limites_de_envio(): void
    {
        $r = $this->actingAs(User::factory()->create())->get(route('etapa.glosas'));

        $r->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('limites-de-envio', false)
            ->assertSee('name="demonstrativo[]" multiple', false);
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
    }

    public function test_envio_maior_que_o_servidor_aceita_tem_mensagem_clara(): void
    {
        $maximo = LimiteDeEnvio::bytesDoPedido();
        if ($maximo === 0) {
            $this->markTestSkipped('PHP sem post_max_size.');
        }

        $this->call('POST', route('glosas.importar'), [], [], [], ['CONTENT_LENGTH' => (string) ($maximo + 1)])
            ->assertStatus(413)->assertSee('grandes demais');
    }

    public function test_le_os_limites_no_formato_do_php(): void
    {
        $this->assertSame(8 * 1048576, LimiteDeEnvio::bytes('8M'));
        $this->assertSame(512 * 1024, LimiteDeEnvio::bytes('512K'));
        $this->assertSame(1073741824, LimiteDeEnvio::bytes('1G'));
        $this->assertSame(1000, LimiteDeEnvio::bytes('1000'));
        $this->assertSame(0, LimiteDeEnvio::bytes(''));
    }
}
