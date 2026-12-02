<?php

namespace Tests\Feature;

use App\Models\DemonstrativoRemessa;
use App\Models\GlosaMotivo;
use App\Models\User;
use App\Services\Auditoria\CatalogoDeMotivos;
use Database\Seeders\ReferenciaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GlosaMotivosTest extends TestCase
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

    /** @param list<array{guia: string, apr?: string, glo?: string, glosas?: string}> $linhas */
    private function csv(array $linhas): string
    {
        $texto = self::CAB."\r\n";
        foreach ($linhas as $l) {
            $apr = $l['apr'] ?? '120,00';
            $glo = $l['glo'] ?? '0,00';
            $texto .= implode(';', ['2026-08-01', '38000104 - LIMEIRA E CARVALHO INTERVENCAO COMPORTAMENTAL LTDA ', '2026-07-10', '50005529 - PSICOLOGIA - ABA - SESSAO - CLINICA', '900'.$l['guia'], $l['guia'], '0062004', '2076', '0,0000', '100', $apr, '0,00', $glo, '0,00', 'ENF', 'ANA EXEMPLO', '[PM] SP/SADT', 'CARLA MODELO', '', '', $l['glosas'] ?? '', ''])."\r\n";
        }

        return $texto;
    }

    private function importar(User $u, array $linhas): void
    {
        $this->actingAs($u)->post(route('glosas.importar'), ['demonstrativo' => UploadedFile::fake()->createWithContent('d.csv', $this->csv($linhas))])->assertRedirect();
    }

    private function umDemonstrativo(User $u): void
    {
        $this->importar($u, [
            ['guia' => '1', 'glo' => '120,00', 'glosas' => 'CM107 - Tempo de execução insuficiente.'],
            ['guia' => '2', 'glo' => '120,00', 'glosas' => 'CM107 - Tempo de execução insuficiente., 3145 - NAO AUTORIZADO  POR MOTIVO TECNICO'],
            ['guia' => '3', 'apr' => '68,00', 'glo' => '68,00', 'glosas' => 'CM100 - Cobrança de item sem registro de biometria facial.'],
        ]);
    }

    public function test_visitante_vai_para_o_login(): void
    {
        $this->get(route('glosas.motivos'))->assertRedirect(route('login'));
        $motivo = GlosaMotivo::create(['codigo' => 'CM107']);
        $this->put(route('glosas.motivos.update', $motivo), ['cabe_recurso' => 'sim'])->assertRedirect(route('login'));
        $this->assertNull($motivo->fresh()->cabe_recurso);
    }

    public function test_importar_cria_um_registro_por_codigo_sem_avaliacao(): void
    {
        $this->umDemonstrativo($this->usuario());

        $this->assertEqualsCanonicalizing(['CM107', 'CM100', '3145'], GlosaMotivo::pluck('codigo')->map(fn ($c) => (string) $c)->all());
        $m = GlosaMotivo::where('codigo', 'CM107')->firstOrFail();
        $this->assertSame('Tempo de execução insuficiente.', $m->descricao);
        $this->assertNull($m->cabe_recurso);
        $this->assertNull($m->causa);
        $this->assertNull($m->avaliado_em);
        $this->assertFalse($m->avaliado());
        $this->assertSame('A avaliar', $m->rotuloCabeRecurso());
    }

    public function test_sincronizar_e_idempotente_e_nunca_mexe_na_avaliacao(): void
    {
        $this->umDemonstrativo($this->usuario());
        $m = GlosaMotivo::where('codigo', 'CM107')->firstOrFail();
        $m->forceFill(['cabe_recurso' => 'depende', 'causa' => 'profissional', 'orientacao' => 'Anexar o registro de ponto.'])->save();

        $this->assertSame(0, (new CatalogoDeMotivos)->sincronizar());

        $m->refresh();
        $this->assertSame(['depende', 'profissional', 'Anexar o registro de ponto.'], [$m->cabe_recurso, $m->causa, $m->orientacao]);
        $this->assertSame(3, GlosaMotivo::count());
    }

    public function test_descricao_vale_a_grafia_com_menos_perda_de_acento(): void
    {
        $u = $this->usuario();
        $this->importar($u, [
            ['guia' => '1', 'glo' => '120,00', 'glosas' => 'CM90 - Cobran?a de item sem registro.'],
            ['guia' => '2', 'glo' => '120,00', 'glosas' => 'CM90 - Cobrança de item sem registro.'],
            ['guia' => '3', 'glo' => '120,00', 'glosas' => 'CM90 - Cobran?a de item sem registro.'],
        ]);

        $this->assertSame('Cobrança de item sem registro.', GlosaMotivo::where('codigo', 'CM90')->value('descricao'));
    }

    public function test_pagina_lista_do_mais_caro_ao_mais_barato_com_a_contagem_a_avaliar(): void
    {
        $u = $this->usuario();
        $this->umDemonstrativo($u);

        $this->actingAs($u)->get(route('glosas.motivos'))->assertOk()
            ->assertSeeInOrder(['CM107', '3145', 'CM100']) // valor dos itens: CM107 R$ 240, 3145 R$ 120, CM100 R$ 68
            ->assertSee('3 códigos a avaliar')
            ->assertSee('não decide')
            ->assertSee('Tempo de execução insuficiente.');
    }

    public function test_gerencia_avalia_e_o_sistema_guarda_quem_e_quando(): void
    {
        $u = $this->usuario();
        $this->umDemonstrativo($u);
        $m = GlosaMotivo::where('codigo', 'CM100')->firstOrFail();

        $this->actingAs($u)->put(route('glosas.motivos.update', $m), ['cabe_recurso' => 'sim', 'causa' => 'biometria', 'orientacao' => '  Anexar o registro da biometria.  '])
            ->assertRedirect()->assertSessionHas('ok');

        $m->refresh();
        $this->assertSame('sim', $m->cabe_recurso);
        $this->assertSame('biometria', $m->causa);
        $this->assertSame('Anexar o registro da biometria.', $m->orientacao);
        $this->assertSame($u->id, $m->avaliado_por);
        $this->assertNotNull($m->avaliado_em);
        $this->assertTrue($m->avaliado());

        $this->actingAs($u)->get(route('glosas.motivos'))->assertSee('2 códigos a avaliar')->assertSee('Salvo por '.$u->name);
    }

    public function test_voltar_para_a_avaliar_apaga_a_decisao(): void
    {
        $u = $this->usuario();
        $this->umDemonstrativo($u);
        $m = GlosaMotivo::where('codigo', 'CM100')->firstOrFail();
        $m->forceFill(['cabe_recurso' => 'nao', 'causa' => 'unimed'])->save();

        $this->actingAs($u)->put(route('glosas.motivos.update', $m), ['cabe_recurso' => '', 'causa' => '', 'orientacao' => ''])->assertRedirect();

        $m->refresh();
        $this->assertNull($m->cabe_recurso);
        $this->assertNull($m->causa);
        $this->assertNull($m->orientacao);
    }

    public function test_recusa_valor_fora_da_lista_e_orientacao_longa(): void
    {
        $u = $this->usuario();
        $this->umDemonstrativo($u);
        $m = GlosaMotivo::where('codigo', 'CM100')->firstOrFail();

        $this->actingAs($u)->put(route('glosas.motivos.update', $m), ['cabe_recurso' => 'talvez'])->assertSessionHasErrors('cabe_recurso');
        $this->actingAs($u)->put(route('glosas.motivos.update', $m), ['causa' => 'o-vizinho'])->assertSessionHasErrors('causa');
        $this->actingAs($u)->put(route('glosas.motivos.update', $m), ['cabe_recurso' => ['sim']])->assertSessionHasErrors('cabe_recurso');
        $this->actingAs($u)->put(route('glosas.motivos.update', $m), ['orientacao' => str_repeat('a', 1001)])->assertSessionHasErrors('orientacao');
        $this->assertNull($m->fresh()->cabe_recurso);
    }

    public function test_a_etapa_2_mostra_a_avaliacao_ao_lado_do_motivo(): void
    {
        $u = $this->usuario();
        $this->umDemonstrativo($u);
        $r = DemonstrativoRemessa::firstOrFail();
        $url = route('etapa.glosas', ['unidade' => $r->unidade_id, 'competencia' => '2026-08']);

        $this->actingAs($u)->get($url)->assertOk()->assertSee('Cabe recurso?')->assertSee('A avaliar')->assertSee('Avaliar os motivos');

        GlosaMotivo::where('codigo', 'CM107')->firstOrFail()->forceFill(['cabe_recurso' => 'depende', 'causa' => 'profissional', 'orientacao' => 'Ver o registro de ponto.'])->save();

        $this->actingAs($u)->get($url)->assertOk()
            ->assertSee('Depende do caso')
            ->assertSee('Causa mais comum: Profissional (registro ou tempo da sessão)')
            ->assertSee('Ver o registro de ponto.');
    }
}
