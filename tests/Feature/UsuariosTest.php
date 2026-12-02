<?php

namespace Tests\Feature;

use App\Enums\Papel;
use App\Models\User;
use Database\Seeders\ReferenciaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UsuariosTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenciaSeeder::class);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function gerencia(): User
    {
        return User::factory()->gerencia()->create();
    }

    private function dados(array $troca = []): array
    {
        return array_merge([
            'name' => 'Maria Teste',
            'email' => 'maria@exemplo.com',
            'papel' => 'gerencia',
            'password' => 'uma-senha-bem-longa',
            'password_confirmation' => 'uma-senha-bem-longa',
        ], $troca);
    }

    public function test_visitante_vai_para_o_login(): void
    {
        $this->get(route('configuracoes.usuarios'))->assertRedirect(route('login'));
        $this->post(route('configuracoes.usuarios.store'), $this->dados())->assertRedirect(route('login'));
    }

    public function test_gerencia_nao_acessa_nenhuma_rota_de_usuarios(): void
    {
        $g = $this->gerencia();
        $alvo = $this->admin();

        $this->actingAs($g)->get(route('configuracoes.usuarios'))->assertForbidden();
        $this->actingAs($g)->post(route('configuracoes.usuarios.store'), $this->dados())->assertForbidden();
        $this->actingAs($g)->get(route('configuracoes.usuarios.edit', $alvo))->assertForbidden();
        $this->actingAs($g)->put(route('configuracoes.usuarios.update', $alvo), $this->dados())->assertForbidden();
        $this->actingAs($g)->delete(route('configuracoes.usuarios.destroy', $alvo))->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'maria@exemplo.com']);
        $this->assertDatabaseHas('users', ['id' => $alvo->id, 'papel' => 'admin']);
    }

    public function test_gerencia_continua_com_o_resto_do_sistema_e_sem_a_aba_de_usuarios(): void
    {
        $g = $this->gerencia();

        foreach (['conferencia', 'configuracoes', 'etapa.glosas', 'etapa.pagamentos', 'consolidado'] as $rota) {
            $this->actingAs($g)->get(route($rota))->assertOk();
        }
        $this->actingAs($g)->get(route('configuracoes'))->assertDontSee(route('configuracoes.usuarios'));

        $this->actingAs($g)->post(route('configuracoes.janelas.store'), [
            'operadora_id' => 1, 'competencia' => '2026-10', 'nome' => 'Janela da gerência', 'inicio' => '2026-09-11', 'fim' => '2026-10-10',
        ])->assertRedirect(route('configuracoes'));
    }

    public function test_admin_ve_a_aba_de_usuarios_e_a_lista(): void
    {
        $a = $this->admin();
        $g = User::factory()->gerencia()->create(['name' => 'Gerente Fulana']);

        $this->actingAs($a)->get(route('configuracoes'))->assertOk()->assertSee(route('configuracoes.usuarios'));
        $this->actingAs($a)->get(route('configuracoes.usuarios'))
            ->assertOk()
            ->assertSee('Gerente Fulana')
            ->assertSee($g->email)
            ->assertSee('Gerência')
            ->assertSee('Você');
    }

    public function test_admin_cadastra_usuario_com_senha_em_hash_e_email_minusculo(): void
    {
        $this->actingAs($this->admin())
            ->post(route('configuracoes.usuarios.store'), $this->dados(['email' => '  Maria@Exemplo.COM ']))
            ->assertRedirect(route('configuracoes.usuarios'))
            ->assertSessionHas('ok');

        $u = User::where('email', 'maria@exemplo.com')->firstOrFail();
        $this->assertSame(Papel::Gerencia, $u->papel);
        $this->assertNotSame('uma-senha-bem-longa', $u->password);
        $this->assertTrue(Hash::check('uma-senha-bem-longa', $u->password));
    }

    public function test_cadastro_recusa_dado_invalido(): void
    {
        $a = $this->admin();
        $this->actingAs($a);

        $this->post(route('configuracoes.usuarios.store'), $this->dados(['papel' => 'dono']))->assertSessionHasErrors('papel');
        $this->post(route('configuracoes.usuarios.store'), $this->dados(['papel' => '']))->assertSessionHasErrors('papel');
        $this->post(route('configuracoes.usuarios.store'), $this->dados(['password' => 'curta', 'password_confirmation' => 'curta']))->assertSessionHasErrors('password');
        $this->post(route('configuracoes.usuarios.store'), $this->dados(['password_confirmation' => 'outra-senha-longa']))->assertSessionHasErrors('password');
        $this->post(route('configuracoes.usuarios.store'), $this->dados(['email' => 'nao-e-email']))->assertSessionHasErrors('email');
        $this->post(route('configuracoes.usuarios.store'), $this->dados(['name' => '']))->assertSessionHasErrors('name');
        $this->post(route('configuracoes.usuarios.store'), $this->dados(['email' => mb_strtoupper($a->email)]))->assertSessionHasErrors('email');

        $this->assertSame(1, User::count());
    }

    public function test_cadastro_nao_aceita_papel_em_formato_de_lista(): void
    {
        $this->actingAs($this->admin())
            ->post(route('configuracoes.usuarios.store'), $this->dados(['papel' => ['admin']]))
            ->assertSessionHasErrors('papel');
        $this->assertSame(1, User::count());
    }

    public function test_admin_edita_nome_email_e_papel_e_mantem_a_senha_em_branco(): void
    {
        $alvo = User::factory()->gerencia()->create(['password' => 'senha-original-123']);
        $hashAntes = $alvo->password;

        $this->actingAs($this->admin())
            ->put(route('configuracoes.usuarios.update', $alvo), ['name' => 'Novo Nome', 'email' => 'novo@exemplo.com', 'papel' => 'admin', 'password' => '', 'password_confirmation' => ''])
            ->assertRedirect(route('configuracoes.usuarios'));

        $alvo->refresh();
        $this->assertSame('Novo Nome', $alvo->name);
        $this->assertSame('novo@exemplo.com', $alvo->email);
        $this->assertSame(Papel::Admin, $alvo->papel);
        $this->assertSame($hashAntes, $alvo->password);
    }

    public function test_admin_troca_a_senha_de_outro_usuario(): void
    {
        $alvo = User::factory()->gerencia()->create(['password' => 'senha-original-123', 'remember_token' => 'antigo']);

        $this->actingAs($this->admin())
            ->put(route('configuracoes.usuarios.update', $alvo), ['name' => $alvo->name, 'email' => $alvo->email, 'papel' => 'gerencia', 'password' => 'senha-nova-bem-longa', 'password_confirmation' => 'senha-nova-bem-longa'])
            ->assertRedirect(route('configuracoes.usuarios'));

        $alvo->refresh();
        $this->assertTrue(Hash::check('senha-nova-bem-longa', $alvo->password));
        $this->assertNotSame('antigo', $alvo->remember_token);
    }

    public function test_edicao_aceita_o_proprio_email_e_recusa_o_de_outro(): void
    {
        $a = $this->admin();
        $outro = $this->gerencia();
        $this->actingAs($a);

        $this->put(route('configuracoes.usuarios.update', $outro), ['name' => $outro->name, 'email' => $outro->email, 'papel' => 'gerencia'])
            ->assertSessionHasNoErrors();
        $this->put(route('configuracoes.usuarios.update', $outro), ['name' => $outro->name, 'email' => $a->email, 'papel' => 'gerencia'])
            ->assertSessionHasErrors('email');
    }

    public function test_ninguem_muda_o_proprio_papel_mas_edita_o_resto(): void
    {
        $a = $this->admin();

        $this->actingAs($a)
            ->put(route('configuracoes.usuarios.update', $a), ['name' => 'Admin Renomeado', 'email' => $a->email, 'papel' => 'gerencia'])
            ->assertRedirect(route('configuracoes.usuarios'));

        $a->refresh();
        $this->assertSame('Admin Renomeado', $a->name);
        $this->assertSame(Papel::Admin, $a->papel);
    }

    public function test_ninguem_remove_a_si_mesmo(): void
    {
        $a = $this->admin();

        $this->actingAs($a)->delete(route('configuracoes.usuarios.destroy', $a))
            ->assertRedirect(route('configuracoes.usuarios'))
            ->assertSessionHas('erro');
        $this->assertDatabaseHas('users', ['id' => $a->id]);
    }

    public function test_admin_remove_outro_usuario(): void
    {
        $alvo = $this->gerencia();

        $this->actingAs($this->admin())->delete(route('configuracoes.usuarios.destroy', $alvo))
            ->assertRedirect(route('configuracoes.usuarios'))
            ->assertSessionHas('ok');
        $this->assertDatabaseMissing('users', ['id' => $alvo->id]);
    }

    public function test_nome_com_aspas_nao_vira_codigo_na_confirmacao_de_remover(): void
    {
        $this->gerencia();
        User::factory()->gerencia()->create(['name' => "x');alert(1);('"]);

        $html = $this->actingAs($this->admin())->get(route('configuracoes.usuarios'))->assertOk()->getContent();

        // O texto fica só num atributo data-*, escapado; nada de onsubmit com o nome dentro.
        $this->assertStringNotContainsString('onsubmit', $html);
        $this->assertStringNotContainsString("alert(1);('", $html);
    }

    public function test_cria_usuario_pelo_comando_e_mantem_o_papel_de_quem_ja_existe(): void
    {
        $this->artisan('auditoria:usuario', ['email' => 'novo@exemplo.com', '--nome' => 'Novo'])
            ->expectsQuestion('Senha (mínimo 12 caracteres)', 'senha-do-comando-123')
            ->expectsQuestion('Repita a senha', 'senha-do-comando-123')
            ->assertSuccessful();
        $this->assertSame(Papel::Admin, User::where('email', 'novo@exemplo.com')->first()->papel);

        $g = $this->gerencia();
        $this->artisan('auditoria:usuario', ['email' => $g->email])
            ->expectsQuestion('Senha (mínimo 12 caracteres)', 'outra-senha-longa-1')
            ->expectsQuestion('Repita a senha', 'outra-senha-longa-1')
            ->assertSuccessful();
        $this->assertSame(Papel::Gerencia, $g->fresh()->papel);

        $this->artisan('auditoria:usuario', ['email' => $g->email, '--papel' => 'dono'])->assertFailed();
    }
}
