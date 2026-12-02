<?php

namespace Database\Seeders;

use App\Enums\Classe;
use App\Models\JanelaFaturamento;
use App\Models\Operadora;
use App\Models\ProcedimentoMapa;
use App\Models\Unidade;
use Illuminate\Database\Seeder;

/** Dados de referência. Idempotente: pode rodar de novo em produção (php artisan db:seed --class=ReferenciaSeeder). */
class ReferenciaSeeder extends Seeder
{
    public function run(): void
    {
        // Códigos de prestador conforme a plataforma: 21000430 Natal (Leal e Carvalho), 38000104 Mossoró (Limeira e Carvalho).
        $unidades = [
            ['slug' => 'mossoro', 'nome' => 'Mossoró', 'unimed_codigo' => '38000104', 'prestador_nome' => 'LIMEIRA E CARVALHO', 'klingo_chave' => 'MOSSORO'],
            ['slug' => 'natal', 'nome' => 'Natal', 'unimed_codigo' => '21000430', 'prestador_nome' => 'LEAL E CARVALHO', 'klingo_chave' => 'NATAL'],
        ];
        foreach ($unidades as $u) {
            Unidade::updateOrCreate(['slug' => $u['slug']], $u);
        }

        // O Klingo de Mossoró grava "Unimed" e o de Natal "UNIMED NATAL" (visto nos exports reais).
        $operadora = Operadora::updateOrCreate(['nome' => 'Unimed Natal'], ['klingo_nome' => 'Unimed;UNIMED NATAL']);

        // Texto do Klingo (normalizado) e código da Unimed, conferidos contra 15 exports reais (nov/2025 a out/2026)
        // e contra a etiqueta de cada guia nas "guias não apresentadas". ABA domiciliar tem dois códigos (sessão e ADM).
        $mapa = [
            ['klingo', 'PSICOLOGIA-ABA-SESSAO-CLINICA', Classe::AbaClinica],
            ['klingo', 'PSICOLOGIA-ABA-SESSAO-ESCOLAR', Classe::AbaEscolar],
            ['klingo', 'PSICOLOGIA-ABA-DOMICILIAR-ADM', Classe::AbaDomiciliar],
            ['klingo', 'PSICOLOGIA-ABA-SESSAO-DOMICILIAR', Classe::AbaDomiciliar],
            ['klingo', 'PSICOLOGIA DENVER-SESSAO-CLINICA', Classe::DenverClinica],
            ['klingo', 'PSICOLOGIA-DENVER-SESSAO-CLINICA', Classe::DenverClinica],
            ['klingo', 'PSICOLOGIA-DENVER-DOMICILIAR-ADM', Classe::DenverDomiciliar],
            ['klingo', 'PSICOLOGIA-PSICOMOTRICIDADE-SESSAO INDIVIDUAL', Classe::Psicomotricidade],
            ['klingo', 'PSICOMOTRICIDADE-SESSAO INDIVIDUAL', Classe::Psicomotricidade],
            ['klingo', 'PSICOLOGIA-PSICOPEDAGOGIA-SESSAO INDIVIDUAL', Classe::Psicopedagogia],
            ['klingo', 'FONOAUDIOLOGIA EM LINGUAGEM-SESSAO', Classe::Fonoaudiologia],
            ['unimed', '50005529', Classe::AbaClinica],
            ['unimed', '50005545', Classe::AbaEscolar],
            ['unimed', '50005537', Classe::AbaDomiciliar],
            ['unimed', '50005821', Classe::AbaDomiciliar],
            ['unimed', '50005464', Classe::DenverClinica],
            ['unimed', '50005822', Classe::DenverDomiciliar],
            ['unimed', '50005553', Classe::Psicomotricidade],
            ['unimed', '50005499', Classe::Psicopedagogia],
            ['unimed', '50005600', Classe::Fonoaudiologia],
        ];
        foreach ($mapa as [$origem, $chave, $classe]) {
            ProcedimentoMapa::updateOrCreate(['origem' => $origem, 'chave' => $chave], ['classe' => $classe->value]);
        }

        // Calendário oficial de produção médica 2026 da Unimed (conferido contra o calendário enviado em 01/12/2026).
        // A competência M reúne os atendimentos de 21/(M-2) a 20/(M-1) (portal e XML/TISS), o envio automático e o
        // complemento vão de 11/(M-1) a 10/M, e o pagamento é no dia 02 do mês M+2.
        JanelaFaturamento::query()->where('operadora_id', $operadora->id)->where('competencia', '2026-09')
            ->whereIn('nome', ['On-line / apresentação automática e complemento', 'Digitação no portal e importação XML/TISS'])->delete(); // semeadas à mão antes do calendário
        for ($m = 1; $m <= 12; $m++) {
            $competencia = sprintf('2026-%02d', $m);
            $base = new \DateTimeImmutable($competencia.'-01');
            $portalIni = $base->modify('-2 months')->format('Y-m-21');
            $portalFim = $base->modify('-1 month')->format('Y-m-20');
            $autoIni = $base->modify('-1 month')->format('Y-m-11');
            $autoFim = $base->format('Y-m-10');
            $pagamento = $base->modify('+2 months')->format('Y-m-02');
            foreach ([
                ['On Line / Apresentação automática', $autoIni, $autoFim], ['Complemento de Guia', $autoIni, $autoFim],
                ['Digitação de contas pelo portal', $portalIni, $portalFim], ['Importação XML/TISS', $portalIni, $portalFim],
            ] as [$nome, $inicio, $fim]) {
                JanelaFaturamento::updateOrCreate(
                    ['operadora_id' => $operadora->id, 'competencia' => $competencia, 'nome' => $nome],
                    ['inicio' => $inicio, 'fim' => $fim, 'pagamento_previsto' => $pagamento],
                );
            }
        }
    }
}
