<?php

namespace App\Services\Auditoria;

use App\Enums\Classe;
use App\Enums\StatusItem;
use App\Models\Conferencia;
use App\Models\Importacao;
use App\Models\JanelaFaturamento;
use App\Models\Operadora;
use App\Models\Unidade;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Executa uma conferência: junta as versões escolhidas dos dois arquivos, roda o motor e GRAVA o resultado
 * como uma nova versão (as anteriores e os originais ficam intactos, como o layout promete).
 */
final class ExecutorDeConferencia
{
    /** A regra e a medição que a sustenta estão em Tempo. Com "esperado − 10 min" o alerta errava em 4.649 guias (precisão 4%). */
    public const FRACAO_TEMPO_MINIMA = Tempo::FRACAO_MINIMA;

    /**
     * @param  list<int>  $idsKlingo
     * @param  list<int>  $idsRast
     */
    public function executar(Unidade $unidade, Operadora $operadora, string $competencia, ?JanelaFaturamento $janela, array $idsKlingo, array $idsRast, int $prazoDias, ?int $usuarioId): Conferencia
    {
        $prazoDias = max(0, min(15, $prazoDias));
        $entrada = $this->preparar($unidade, $operadora, $competencia, $idsKlingo, $idsRast);
        ['klingo' => $klingo, 'rast' => $rast, 'opcoes' => $opcoes, 'importsK' => $importsK, 'importsR' => $importsR] = $entrada;
        $avisos = $entrada['avisos'];

        $itens = (new MotorDeCruzamento($prazoDias))->executar($klingo, $rast, $opcoes)['itens'];

        $contas = ConferenciaDeContas::verificar($klingo, $rast, $itens);
        $contasOk = ConferenciaDeContas::todasBatem($contas);
        if (! $contasOk) {
            array_unshift($avisos, 'A conferência das contas encontrou divergência: não use este resultado antes de revisar (detalhes abaixo).');
        }

        $semMapa = [];
        foreach ([['Klingo', $klingo], ['Unimed', $rast]] as [$quem, $linhas]) {
            foreach ($linhas as $l) {
                if (! Classe::mapeada($l['classe'])) {
                    $chave = $quem.': '.substr($l['classe'], 5);
                    $semMapa[$chave] = ($semMapa[$chave] ?? 0) + 1;
                }
            }
        }
        foreach ($semMapa as $quem => $n) {
            $avisos[] = "Procedimento sem mapeamento ($quem, $n linha(s)): não é pareado. Cadastre-o em Configurações.";
        }

        return DB::transaction(function () use ($unidade, $operadora, $competencia, $janela, $importsK, $importsR, $prazoDias, $usuarioId, $klingo, $rast, $itens, $opcoes, $avisos, $contas, $contasOk) {
            $versao = 1 + (int) Conferencia::query()->where('unidade_id', $unidade->id)->where('operadora_id', $operadora->id)->where('competencia', $competencia)->max('versao');
            $resumo = $this->resumir($itens, $klingo, $rast, $opcoes['periodo_inicio'], $opcoes['periodo_fim'], $opcoes['dias_com_arquivo'], $avisos);
            $resumo['contas'] = $contas;
            $resumo['contas_ok'] = $contasOk;

            $conferencia = Conferencia::create([
                'unidade_id' => $unidade->id,
                'operadora_id' => $operadora->id,
                'janela_id' => $janela?->id,
                'competencia' => $competencia,
                'versao' => $versao,
                'prazo_dias' => $prazoDias,
                'klingo_importacoes' => $importsK->pluck('id')->sort()->values()->all(),
                'rastreabilidade_importacoes' => $importsR->pluck('id')->sort()->values()->all(),
                'resumo' => $resumo,
                'executado_por' => $usuarioId,
            ]);

            foreach (array_chunk($itens, 40) as $bloco) {
                DB::table('conferencia_itens')->insert(array_map(fn (array $i) => [
                    'conferencia_id' => $conferencia->id,
                    'status' => $i['status'], 'data' => $i['data'], 'paciente' => $i['paciente'], 'beneficiario' => $i['beneficiario'],
                    'profissional' => $i['profissional'], 'classe' => $i['classe'], 'classe_unimed' => $i['classe_unimed'],
                    'qtd_klingo' => $i['qtd_klingo'], 'qtd_unimed' => $i['qtd_unimed'], 'valor_klingo' => $i['valor_klingo'],
                    'valor_diferenca' => $i['valor_diferenca'], 'klingo_atendimento_id' => $i['klingo_atendimento_id'],
                    'id_atend' => $i['id_atend'], 'guias' => json_encode($i['guias']), 'nome_aproximado' => $i['nome_aproximado'],
                    'alerta_tempo' => $i['alerta_tempo'], 'duracao_min' => $i['duracao_min'],
                    'duracao_esperada_min' => $i['duracao_esperada_min'], 'motivo' => $i['motivo'],
                ], $bloco));
            }

            return $conferencia;
        });
    }

    /**
     * Valida a escolha e monta exatamente o que o motor recebe. Público para o teste de estabilidade poder
     * embaralhar as mesmas linhas e comparar o resultado.
     *
     * @param  list<int>  $idsKlingo
     * @param  list<int>  $idsRast
     * @return array{klingo: list<array<string, mixed>>, rast: list<array<string, mixed>>, opcoes: array<string, mixed>, avisos: list<string>, importsK: \Illuminate\Support\Collection, importsR: \Illuminate\Support\Collection}
     */
    public function preparar(Unidade $unidade, Operadora $operadora, string $competencia, array $idsKlingo, array $idsRast): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $competencia)) {
            throw new ArquivoInvalido('Competência inválida.');
        }
        $idsKlingo = array_values(array_unique(array_map('intval', $idsKlingo)));
        $idsRast = array_values(array_unique(array_map('intval', $idsRast)));
        if ($idsKlingo === [] || $idsRast === []) {
            throw new ArquivoInvalido('Escolha ao menos uma versão do Klingo e uma da rastreabilidade.');
        }

        $importsK = Importacao::query()->where('tipo', Importacao::KLINGO)->where('unidade_id', $unidade->id)->whereIn('id', $idsKlingo)->get();
        $importsR = Importacao::query()->where('tipo', Importacao::RASTREABILIDADE)->where('unidade_id', $unidade->id)->whereIn('id', $idsRast)->get();
        if ($importsK->count() !== count($idsKlingo) || $importsR->count() !== count($idsRast)) {
            throw new ArquivoInvalido('Há arquivo selecionado que não pertence a '.$unidade->nome.'.');
        }

        // Período da competência pelo calendário da Unimed (setembro = 21/07 a 20/08); sem calendário, o mês.
        ['inicio' => $compIni, 'fim' => $compFim] = PeriodoDaCompetencia::de($competencia);
        $cobIni = $importsK->map(fn (Importacao $i) => $i->periodo_inicio->toDateString())->min();
        $cobFim = $importsK->map(fn (Importacao $i) => $i->periodo_fim->toDateString())->max();
        $ini = max($compIni, $cobIni);
        $fim = min($compFim, $cobFim);
        if ($ini > $fim) {
            throw new ArquivoInvalido('Os arquivos do Klingo escolhidos não têm atendimentos em '.$this->mesAno($competencia).'.');
        }

        $avisos = [];
        [$klingo, $ignoradosK] = $this->carregarKlingo($importsK->pluck('id')->all(), $operadora, $ini, $fim);
        if ($ignoradosK['operadora'] > 0) {
            $avisos[] = $ignoradosK['operadora'].' atendimento(s) do Klingo de outra operadora foram desconsiderados.';
        }
        if ($ignoradosK['repetidos'] > 0) {
            $avisos[] = $ignoradosK['repetidos'].' atendimento(s) repetido(s) entre versões do Klingo: vale o da versão mais recente.';
        }
        $foraDaCompetencia = DB::table('klingo_atendimentos')->whereIn('importacao_id', $importsK->pluck('id')->all())
            ->where(fn ($q) => $q->where('data', '<', $compIni)->orWhere('data', '>', $compFim))->count();
        if ($foraDaCompetencia > 0) {
            $avisos[] = $foraDaCompetencia.' atendimento(s) do Klingo estão fora de '.$this->mesAno($competencia).' e não entraram.';
        }
        if ($klingo === []) {
            throw new ArquivoInvalido('Não há atendimentos de '.$operadora->nome.' no Klingo para o período escolhido.');
        }

        [$rast, $repetidasR] = $this->carregarRastreabilidade($importsR->pluck('id')->all(), $ini, $fim);
        if ($repetidasR > 0) {
            $avisos[] = $repetidasR.' guia(s) repetida(s) entre arquivos da rastreabilidade: vale a do arquivo mais recente.';
        }

        // Só vale rastreabilidade dos dias que algum arquivo do Klingo cobre; entre um export e outro não há Klingo.
        $intervalos = $this->intervalosCobertos($importsK, $compIni, $compFim);
        $totalR = count($rast);
        $rast = array_values(array_filter($rast, fn (array $r) => $this->dentro($r['data'], $intervalos)));
        if ($totalR > count($rast)) {
            $avisos[] = ($totalR - count($rast)).' guia(s) da Unimed são de dias que o Klingo não cobre (entre um arquivo e outro) e não entraram.';
        }
        $diasComArquivo = $importsR->map(fn (Importacao $i) => $i->data_referencia?->toDateString())
            ->filter(fn ($d) => $d !== null && $this->dentro($d, $intervalos))->unique()->values()->all();
        $ultimoDiaRast = $importsR->map(fn (Importacao $i) => $i->data_referencia?->toDateString())->filter()->max();

        return [
            'klingo' => $klingo,
            'rast' => $rast,
            'opcoes' => ['periodo_inicio' => $ini, 'periodo_fim' => $fim, 'dias_com_arquivo' => $diasComArquivo, 'ultimo_dia_rast' => $ultimoDiaRast, 'intervalos' => $intervalos],
            'avisos' => $avisos,
            'importsK' => $importsK,
            'importsR' => $importsR,
        ];
    }

    /**
     * Períodos que os arquivos do Klingo escolhidos cobrem dentro da competência, fundidos quando se tocam.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function intervalosCobertos($importsK, string $compIni, string $compFim): array
    {
        $faixas = [];
        foreach ($importsK as $i) {
            $a = max($compIni, $i->periodo_inicio->toDateString());
            $b = min($compFim, $i->periodo_fim->toDateString());
            if ($a <= $b) {
                $faixas[] = [$a, $b];
            }
        }
        usort($faixas, fn (array $x, array $y) => $x[0] <=> $y[0]);

        $fundidas = [];
        foreach ($faixas as [$a, $b]) {
            $ultimo = count($fundidas) - 1;
            if ($ultimo >= 0 && $a <= (new DateTimeImmutable($fundidas[$ultimo][1]))->modify('+1 day')->format('Y-m-d')) {
                $fundidas[$ultimo][1] = max($fundidas[$ultimo][1], $b);
            } else {
                $fundidas[] = [$a, $b];
            }
        }

        return $fundidas;
    }

    /** @param  list<array{0: string, 1: string}>  $intervalos */
    private function dentro(string $dia, array $intervalos): bool
    {
        foreach ($intervalos as [$a, $b]) {
            if ($dia >= $a && $dia <= $b) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: list<array<string, mixed>>, 1: array{operadora: int, repetidos: int}} */
    private function carregarKlingo(array $importacaoIds, Operadora $operadora, string $ini, string $fim): array
    {
        $linhas = DB::table('klingo_atendimentos')->whereIn('importacao_id', $importacaoIds)->whereBetween('data', [$ini, $fim])
            ->orderBy('importacao_id')->orderBy('linha')->get();

        $aceitas = $operadora->nomesNoKlingo();
        $porChave = [];
        $outraOperadora = 0;
        $total = 0;
        foreach ($linhas as $l) {
            if ($l->operadora !== null && ! in_array(Normalizador::texto($l->operadora), $aceitas, true)) {
                $outraOperadora++;

                continue;
            }
            $total++;
            $chave = ($l->id_atend !== null && $l->id_atend !== '') ? 'id:'.$l->id_atend : 'linha:'.$l->id;
            $porChave[$chave] = [
                'id' => $l->id, 'data' => $l->data, 'id_atend' => $l->id_atend, 'paciente' => $l->paciente,
                'profissional' => $l->profissional, 'classe' => $l->classe, 'qtd' => (int) $l->qtd, 'valor' => (float) $l->valor,
            ];
        }

        return [array_values($porChave), ['operadora' => $outraOperadora, 'repetidos' => $total - count($porChave)]];
    }

    /** @return array{0: list<array<string, mixed>>, 1: int} */
    private function carregarRastreabilidade(array $importacaoIds, string $ini, string $fim): array
    {
        $linhas = DB::table('rastreabilidade_guias')->whereIn('importacao_id', $importacaoIds)->whereBetween('data', [$ini, $fim])
            ->orderBy('importacao_id')->orderBy('linha')->get();

        $porGuia = [];
        foreach ($linhas as $l) {
            $duracao = Tempo::duracaoMin($l->checkin, $l->checkout);
            $esperada = Tempo::esperadaMin((int) $l->quant, $l->classe);
            $porGuia[$l->guia] = [
                'id' => $l->id, 'data' => $l->data, 'guia' => $l->guia, 'beneficiario' => $l->beneficiario,
                'profissional' => $l->profissional, 'classe' => $l->classe, 'qtd' => (int) $l->quant,
                'duracao_min' => $duracao, 'duracao_esperada_min' => $esperada,
                // sem check-out válido também é alerta (rótulo próprio na tela)
                'alerta_tempo' => Tempo::alerta($duracao, $esperada),
            ];
        }

        return [array_values($porGuia), count($linhas) - count($porGuia)];
    }

    private function resumir(array $itens, array $klingo, array $rast, string $ini, string $fim, array $diasComArquivo, array $avisos): array
    {
        $porStatus = [];
        foreach (StatusItem::cases() as $s) {
            $porStatus[$s->value] = ['itens' => 0, 'sessoes_klingo' => 0, 'sessoes_unimed' => 0, 'valor_klingo' => 0.0, 'valor_diferenca' => 0.0];
        }
        $problemasPorDia = [];
        $alertaTempo = 0;
        foreach ($itens as $i) {
            $p = &$porStatus[$i['status']];
            $p['itens']++;
            $p['sessoes_klingo'] += $i['qtd_klingo'];
            $p['sessoes_unimed'] += $i['qtd_unimed'];
            $p['valor_klingo'] += (float) ($i['valor_klingo'] ?? 0);
            $p['valor_diferenca'] += (float) ($i['valor_diferenca'] ?? 0);
            unset($p);
            if ($i['status'] !== StatusItem::Confirmado->value) {
                $problemasPorDia[$i['data']] = ($problemasPorDia[$i['data']] ?? 0) + 1;
            }
            $alertaTempo += $i['alerta_tempo'] ? 1 : 0;
        }
        foreach ($porStatus as &$p) {
            $p['valor_klingo'] = round($p['valor_klingo'], 2);
            $p['valor_diferenca'] = round($p['valor_diferenca'], 2);
        }
        unset($p);

        $sessoesK = array_sum(array_column($klingo, 'qtd'));
        $dias = [];
        foreach ($klingo as $k) {
            $dias[$k['data']]['klingo'] = ($dias[$k['data']]['klingo'] ?? 0) + $k['qtd'];
        }
        foreach ($rast as $r) {
            $dias[$r['data']]['unimed'] = ($dias[$r['data']]['unimed'] ?? 0) + $r['qtd'];
        }
        foreach ($diasComArquivo as $d) {
            $dias[$d] ??= [];
        }
        ksort($dias);

        return [
            'periodo' => [$ini, $fim],
            'klingo' => ['linhas' => count($klingo), 'sessoes' => $sessoesK, 'valor' => round(array_sum(array_column($klingo, 'valor')), 2)],
            'unimed' => ['guias' => count($rast), 'sessoes' => array_sum(array_column($rast, 'qtd'))],
            'por_status' => $porStatus,
            'taxa_confirmacao' => $sessoesK > 0 ? round($porStatus[StatusItem::Confirmado->value]['sessoes_klingo'] / $sessoesK, 4) : null,
            'alerta_tempo' => $alertaTempo,
            'dias' => array_map(fn (string $d) => [
                'data' => $d,
                'tem_arquivo' => in_array($d, $diasComArquivo, true) || isset($dias[$d]['unimed']),
                'klingo_sessoes' => $dias[$d]['klingo'] ?? 0,
                'unimed_sessoes' => $dias[$d]['unimed'] ?? 0,
                'problemas' => $problemasPorDia[$d] ?? 0,
            ], array_keys($dias)),
            'avisos' => $avisos,
        ];
    }

    private function mesAno(string $competencia): string
    {
        [$a, $m] = explode('-', $competencia);
        ['inicio' => $ini, 'fim' => $fim] = PeriodoDaCompetencia::de($competencia);

        return $m.'/'.$a.' ('.date('d/m', strtotime($ini)).' a '.date('d/m', strtotime($fim)).')';
    }
}
