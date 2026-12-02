<?php

namespace Tests\Feature;

use App\Models\JanelaFaturamento;
use App\Services\Auditoria\PeriodoDaCompetencia;
use Database\Seeders\ReferenciaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Calendário oficial de produção médica 2026 da Unimed: competência, período dos atendimentos e pagamento. */
class PeriodoDaCompetenciaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenciaSeeder::class);
    }

    /** Linhas conferidas contra o calendário enviado: competência => [início, fim, pagamento] dos atendimentos (portal e XML/TISS). */
    public function test_o_calendario_de_2026_bate_com_o_documento_da_unimed(): void
    {
        $esperado = [
            '2026-01' => ['2025-11-21', '2025-12-20', '2026-03-02'],
            '2026-02' => ['2025-12-21', '2026-01-20', '2026-04-02'],
            '2026-03' => ['2026-01-21', '2026-02-20', '2026-05-02'],
            '2026-05' => ['2026-03-21', '2026-04-20', '2026-07-02'],
            '2026-08' => ['2026-06-21', '2026-07-20', '2026-10-02'],
            '2026-09' => ['2026-07-21', '2026-08-20', '2026-11-02'],
            '2026-10' => ['2026-08-21', '2026-09-20', '2026-12-02'],
            '2026-11' => ['2026-09-21', '2026-10-20', '2027-01-02'],
            '2026-12' => ['2026-10-21', '2026-11-20', '2027-02-02'],
        ];
        foreach ($esperado as $competencia => [$inicio, $fim, $pagamento]) {
            $p = PeriodoDaCompetencia::de($competencia);
            $this->assertSame([$inicio, $fim, $pagamento, true], [$p['inicio'], $p['fim'], $p['pagamento'], $p['calendario']], $competencia);
        }
        $this->assertSame(48, JanelaFaturamento::count()); // 12 competências x 4 origens
    }

    public function test_envio_automatico_e_complemento_ficam_em_outra_janela_que_o_periodo_dos_atendimentos(): void
    {
        $auto = JanelaFaturamento::where('competencia', '2026-09')->where('nome', 'like', 'On Line%')->firstOrFail();
        $this->assertSame(['2026-08-11', '2026-09-10', '2026-11-02'], [$auto->inicio->toDateString(), $auto->fim->toDateString(), $auto->pagamento_previsto->toDateString()]);
        // O período dos atendimentos não usa essa janela.
        $this->assertSame('2026-07-21', PeriodoDaCompetencia::de('2026-09')['inicio']);
    }

    public function test_dia_de_atendimento_pertence_a_competencia_da_janela_do_portal(): void
    {
        $this->assertSame('2026-09', PeriodoDaCompetencia::competenciaDe('2026-07-21'));
        $this->assertSame('2026-09', PeriodoDaCompetencia::competenciaDe('2026-08-20'));
        $this->assertSame('2026-10', PeriodoDaCompetencia::competenciaDe('2026-08-21'));
        $this->assertSame('2026-11', PeriodoDaCompetencia::competenciaDe('2026-10-20'));
    }

    public function test_sem_calendario_vale_a_regra_e_nao_o_mes_de_calendario(): void
    {
        $p = PeriodoDaCompetencia::de('2027-01');
        $this->assertSame(['2026-11-21', '2026-12-20', '2027-03-02', false], [$p['inicio'], $p['fim'], $p['pagamento'], $p['calendario']]);
        // Depois da última janela cadastrada (20/11/2026), o atendimento é da competência de 2027, não de novembro.
        $this->assertSame('2027-01', PeriodoDaCompetencia::competenciaDe('2026-11-21'));
        $this->assertSame('2027-01', PeriodoDaCompetencia::competenciaDe('2026-12-02'));
        $this->assertSame('2027-02', PeriodoDaCompetencia::competenciaDe('2026-12-31'));
        $this->assertSame('2027-03', PeriodoDaCompetencia::competenciaDe('2027-01-31'));
    }

    /** A regra usada na falta do calendário dá exatamente o que o calendário de 2026 cadastrado diz. */
    public function test_a_regra_reproduz_o_calendario_cadastrado(): void
    {
        $cadastrado = collect(range(1, 12))->map(fn (int $m) => array_slice(PeriodoDaCompetencia::de(sprintf('2026-%02d', $m)), 0, 3));
        JanelaFaturamento::query()->delete();
        $pelaRegra = collect(range(1, 12))->map(fn (int $m) => array_slice(PeriodoDaCompetencia::de(sprintf('2026-%02d', $m)), 0, 3));

        $this->assertSame($cadastrado->all(), $pelaRegra->all());
    }

    public function test_rodar_o_seeder_de_novo_nao_duplica_nem_deixa_as_janelas_antigas(): void
    {
        $this->seed(ReferenciaSeeder::class);

        $this->assertSame(48, JanelaFaturamento::count());
        $this->assertSame(4, JanelaFaturamento::where('competencia', '2026-09')->count());
    }
}
