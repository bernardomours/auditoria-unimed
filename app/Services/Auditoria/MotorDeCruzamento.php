<?php

namespace App\Services\Auditoria;

use App\Enums\Classe;
use App\Enums\StatusItem;
use DateTimeImmutable;

/**
 * Cruza os atendimentos do Klingo com as guias da rastreabilidade da Unimed, dia a dia.
 *
 * O Klingo não traz guia nem carteira, então o casamento é por nome (ver Nomes) + procedimento + profissional
 * + quantidade, relaxando UM critério por vez (do mais confiável ao menos):
 *   1. paciente + procedimento + profissional + quantidade           -> confirmado
 *   2. guias fracionadas: mesmas sessões somadas (3 no Klingo = 2+1)  -> confirmado
 *   3. paciente + procedimento + quantidade (profissional difere)     -> profissional_diferente
 *   4. paciente + procedimento (quantidade difere)                    -> qtd_diverge
 *   5. paciente + profissional + quantidade (procedimento difere)     -> procedimento_diferente
 * O que sobra do Klingo vira nao_registrado / pendente / sem_arquivo; o que sobra da Unimed, sem_klingo.
 *
 * Nome truncado que serve para mais de um paciente NUNCA é escolhido: vira indeterminado (o mesmo erro de
 * "GABRIEL DOS SANTOS" ARAUJO x MATA que o import de Terapias Realizadas já cometeu).
 *
 * Entrada (listas de arrays):
 *   klingo: id, data (Y-m-d), id_atend, paciente, profissional, classe, qtd, valor
 *   rast:   id, data, guia, beneficiario, profissional, classe, qtd, [alerta_tempo, duracao_min, duracao_esperada_min]
 */
final class MotorDeCruzamento
{
    public function __construct(private readonly int $prazoDias = 3) {}

    /**
     * @param  array{periodo_inicio: string, periodo_fim: string, dias_com_arquivo?: list<string>, ultimo_dia_rast?: ?string, intervalos?: list<array{0: string, 1: string}>}  $opcoes
     * @return array{itens: list<array<string, mixed>>, precos: array<string, float>}
     */
    public function executar(array $klingo, array $rast, array $opcoes): array
    {
        $ini = $opcoes['periodo_inicio'];
        $fim = $opcoes['periodo_fim'];
        // Cobertura do Klingo = união dos períodos exportados, não o intervalo do primeiro ao último: com exports
        // não contíguos (13/05 e 25/05), os dias do meio não têm Klingo e as guias deles não são "sem Klingo".
        $intervalos = $opcoes['intervalos'] ?? [[$ini, $fim]];
        $dentro = function (array $l) use ($ini, $fim, $intervalos): bool {
            if ($l['data'] < $ini || $l['data'] > $fim) {
                return false;
            }
            foreach ($intervalos as [$a, $b]) {
                if ($l['data'] >= $a && $l['data'] <= $b) {
                    return true;
                }
            }

            return false;
        };
        $klingo = array_values(array_filter($klingo, $dentro));
        $rast = array_values(array_filter($rast, $dentro));

        $precos = $this->precosDeReferencia($klingo);

        $dias = array_values(array_unique([...($opcoes['dias_com_arquivo'] ?? []), ...array_column($rast, 'data')]));
        sort($dias);
        // O prazo de espera olha a rastreabilidade mais recente que existe, mesmo depois do período do Klingo:
        // é nos arquivos dos dias seguintes que a Unimed registra o que atrasou.
        $ultimoDia = $opcoes['ultimo_dia_rast'] ?? ($dias === [] ? null : $dias[count($dias) - 1]);

        $porDia = [];
        foreach ($klingo as $k) {
            $porDia[$k['data']]['k'][] = $k;
        }
        foreach ($rast as $r) {
            $porDia[$r['data']]['r'][] = $r;
        }
        ksort($porDia);

        $itens = [];
        foreach ($porDia as $data => $grupo) {
            foreach ($this->cruzarDia((string) $data, $grupo['k'] ?? [], $grupo['r'] ?? [], $dias, $ultimoDia, $precos) as $item) {
                $itens[] = $item;
            }
        }

        return ['itens' => $itens, 'precos' => $precos];
    }

    /** Preço por sessão de cada classe: mediana do valor/qtd do próprio Klingo do período. */
    private function precosDeReferencia(array $klingo): array
    {
        $porClasse = [];
        foreach ($klingo as $k) {
            if ($k['qtd'] > 0 && $k['valor'] > 0) {
                $porClasse[$k['classe']][] = $k['valor'] / $k['qtd'];
            }
        }
        $precos = [];
        foreach ($porClasse as $classe => $valores) {
            sort($valores);
            $meio = intdiv(count($valores), 2);
            $precos[$classe] = round(count($valores) % 2 ? $valores[$meio] : ($valores[$meio - 1] + $valores[$meio]) / 2, 2);
        }

        return $precos;
    }

    private function cruzarDia(string $data, array $ks, array $rs, array $dias, ?string $ultimoDia, array $precos): array
    {
        // Ordem fixa: o resultado não pode depender da ordem em que as linhas chegaram no arquivo. Linhas
        // idênticas (dois atendimentos iguais, ou duas guias iguais) casam sempre na mesma ordem.
        usort($ks, fn (array $a, array $b): int => [$a['paciente'], $a['profissional'], $a['classe'], $a['qtd'], (string) ($a['id_atend'] ?? ''), $a['id']]
            <=> [$b['paciente'], $b['profissional'], $b['classe'], $b['qtd'], (string) ($b['id_atend'] ?? ''), $b['id']]);
        usort($rs, fn (array $a, array $b): int => [(string) $a['guia'], $a['id']] <=> [(string) $b['guia'], $b['id']]);

        $nk = count($ks);
        $nr = count($rs);

        $pac = [];
        $prof = [];
        for ($i = 0; $i < $nk; $i++) {
            for ($j = 0; $j < $nr; $j++) {
                $pac[$i][$j] = Nomes::casaTruncado($rs[$j]['beneficiario'], $ks[$i]['paciente']);
                $prof[$i][$j] = Nomes::casaTruncado($rs[$j]['profissional'], $ks[$i]['profissional']);
            }
        }
        $chavePac = array_map(fn (array $k): string => Nomes::chave($k['paciente']), $ks);

        $livreK = array_fill(0, $nk, true);
        $livreR = array_fill(0, $nr, true);
        $itens = [];

        $mesmaClasse = fn (int $i, int $j): bool => $ks[$i]['classe'] === $rs[$j]['classe'];
        $mesmaQtd = fn (int $i, int $j): bool => $ks[$i]['qtd'] === $rs[$j]['qtd'];

        $registrarAmbiguo = function (array $is, array $js) use (&$livreK, &$livreR, &$itens, $ks, $rs, $data): void {
            $guias = array_map(fn (int $j) => $rs[$j]['guia'], $js);
            foreach ($is as $i) {
                $livreK[$i] = false;
                $itens[] = $this->item(StatusItem::Indeterminado, $data, $ks[$i], array_map(fn (int $j) => $rs[$j], $js),
                    'O nome truncado da Unimed serve para mais de um paciente. Guias candidatas: '.implode(', ', $guias).'.',
                    ['qtd_unimed' => 0]);
            }
            foreach ($js as $j) {
                $livreR[$j] = false;
            }
        };

        $parear = function (StatusItem $status, callable $casa) use (&$livreK, &$livreR, &$itens, $ks, $rs, $nk, $nr, $pac, $prof, $chavePac, $data, $precos, $registrarAmbiguo): void {
            for ($i = 0; $i < $nk; $i++) {
                if (! $livreK[$i]) {
                    continue;
                }
                $candidatos = [];
                for ($j = 0; $j < $nr; $j++) {
                    if ($livreR[$j] && $casa($i, $j)) {
                        $candidatos[] = $j;
                    }
                }
                if ($candidatos === []) {
                    continue;
                }

                $beneficiarios = array_unique(array_map(fn (int $j): string => Nomes::chave($rs[$j]['beneficiario']), $candidatos));
                if (count($beneficiarios) > 1) {
                    $registrarAmbiguo([$i], $candidatos);

                    continue;
                }

                usort($candidatos, function (int $a, int $b) use ($i, $ks, $rs, $prof): int {
                    return [$prof[$i][$a] === null ? 1 : 0, abs($ks[$i]['qtd'] - $rs[$a]['qtd']), $a]
                        <=> [$prof[$i][$b] === null ? 1 : 0, abs($ks[$i]['qtd'] - $rs[$b]['qtd']), $b];
                });
                $j = $candidatos[0];

                // O mesmo registro da Unimed também serve a OUTRO paciente do Klingo? Então não dá para escolher.
                $outros = [];
                for ($i2 = 0; $i2 < $nk; $i2++) {
                    if ($i2 !== $i && $livreK[$i2] && $chavePac[$i2] !== $chavePac[$i] && $casa($i2, $j)) {
                        $outros[] = $i2;
                    }
                }
                if ($outros !== []) {
                    $registrarAmbiguo([$i, ...$outros], [$j]);

                    continue;
                }

                $livreK[$i] = false;
                $livreR[$j] = false;
                [$diferenca, $motivo] = $this->diferenca($status, $ks[$i], $rs[$j], $precos);
                $notas = [];
                if ($pac[$i][$j] === Nomes::APROXIMADO) {
                    $notas[] = 'Paciente grafado diferente: Klingo «'.$ks[$i]['paciente'].'» × Unimed «'.$rs[$j]['beneficiario'].'».';
                }
                if ($prof[$i][$j] === Nomes::APROXIMADO) {
                    $notas[] = 'Profissional grafado diferente: Klingo «'.$ks[$i]['profissional'].'» × Unimed «'.$rs[$j]['profissional'].'».';
                }
                $motivo = trim(($motivo ?? '').' '.implode(' ', $notas)) ?: null;
                $itens[] = $this->item($status, $data, $ks[$i], [$rs[$j]], $motivo, [
                    'valor_diferenca' => $diferenca,
                    'nome_aproximado' => $pac[$i][$j] === Nomes::APROXIMADO || $prof[$i][$j] === Nomes::APROXIMADO,
                ]);
            }
        };

        $fracionadas = function () use (&$livreK, &$livreR, &$itens, $ks, $rs, $nk, $nr, $pac, $prof, $chavePac, $data, $mesmaClasse): void {
            $grupos = [];
            for ($i = 0; $i < $nk; $i++) {
                if ($livreK[$i]) {
                    $grupos[$chavePac[$i].'|'.$ks[$i]['classe']][] = $i;
                }
            }
            foreach ($grupos as $is) {
                $i0 = $is[0];
                $js = [];
                for ($j = 0; $j < $nr; $j++) {
                    if (! $livreR[$j] || $pac[$i0][$j] === null || ! $mesmaClasse($i0, $j)) {
                        continue;
                    }
                    foreach ($is as $i) {
                        if ($prof[$i][$j] !== null) {
                            $js[] = $j;
                            break;
                        }
                    }
                }
                if ($js === [] || (count($is) === 1 && count($js) === 1)) {
                    continue;
                }
                if (count(array_unique(array_map(fn (int $j): string => Nomes::chave($rs[$j]['beneficiario']), $js))) > 1) {
                    continue;
                }
                $somaK = array_sum(array_map(fn (int $i): int => $ks[$i]['qtd'], $is));
                $somaR = array_sum(array_map(fn (int $j): int => $rs[$j]['qtd'], $js));
                if ($somaK !== $somaR) {
                    continue;
                }

                $linhasR = array_map(fn (int $j): array => $rs[$j], $js);
                $aprox = false;
                foreach ($is as $i) {
                    foreach ($js as $j) {
                        $aprox = $aprox || $pac[$i][$j] === Nomes::APROXIMADO;
                    }
                }
                $motivo = 'Guias fracionadas: '.count($is).' lançamento(s) no Klingo × '.count($js).' guia(s) na Unimed, mesma soma de sessões.';
                foreach ($is as $n => $i) {
                    $livreK[$i] = false;
                    $itens[] = $this->item(StatusItem::Confirmado, $data, $ks[$i], $linhasR, $motivo, [
                        'qtd_unimed' => $ks[$i]['qtd'],
                        'valor_diferenca' => 0.0,
                        'nome_aproximado' => $aprox,
                        // tempo e alerta ficam só no primeiro lançamento, para não contar a mesma guia duas vezes
                        'alerta_tempo' => $n === 0 ? $this->algum($linhasR, 'alerta_tempo') : false,
                        'duracao_min' => $n === 0 ? $this->soma($linhasR, 'duracao_min') : null,
                        'duracao_esperada_min' => $n === 0 ? $this->soma($linhasR, 'duracao_esperada_min') : null,
                    ]);
                }
                foreach ($js as $j) {
                    $livreR[$j] = false;
                }
            }
        };

        $parear(StatusItem::Confirmado, fn (int $i, int $j): bool => $pac[$i][$j] !== null && $mesmaClasse($i, $j) && $prof[$i][$j] !== null && $mesmaQtd($i, $j));
        $fracionadas();
        $parear(StatusItem::ProfissionalDiferente, fn (int $i, int $j): bool => $pac[$i][$j] !== null && $mesmaClasse($i, $j) && $mesmaQtd($i, $j));
        $parear(StatusItem::QtdDiverge, fn (int $i, int $j): bool => $pac[$i][$j] !== null && $mesmaClasse($i, $j));
        $parear(StatusItem::ProcedimentoDiferente, fn (int $i, int $j): bool => $pac[$i][$j] !== null && $prof[$i][$j] !== null && $mesmaQtd($i, $j));

        // Sobras do Klingo: a Unimed não registrou (ou ainda pode registrar).
        $limite = (new DateTimeImmutable($data))->modify("+{$this->prazoDias} days")->format('Y-m-d');
        for ($i = 0; $i < $nk; $i++) {
            if (! $livreK[$i]) {
                continue;
            }
            if (! in_array($data, $dias, true)) {
                $status = StatusItem::SemArquivo;
                $motivo = 'Não há rastreabilidade importada para '.$this->br($data).'.';
            } elseif ($ultimoDia !== null && $ultimoDia < $limite) {
                $status = StatusItem::Pendente;
                $motivo = 'Aguardando a rastreabilidade até '.$this->br($limite).' (a última importada é de '.$this->br($ultimoDia).').';
            } else {
                $status = StatusItem::NaoRegistrado;
                $motivo = 'Nenhuma guia na rastreabilidade até '.$this->br($ultimoDia ?? $data).'.';
            }
            $itens[] = $this->item($status, $data, $ks[$i], [], $motivo, ['valor_diferenca' => round((float) $ks[$i]['valor'], 2)]);
        }

        // Sobras da Unimed: guia registrada sem atendimento no Klingo.
        for ($j = 0; $j < $nr; $j++) {
            if (! $livreR[$j]) {
                continue;
            }
            $preco = $precos[$rs[$j]['classe']] ?? null;
            $motivo = 'Guia registrada pela Unimed sem atendimento no Klingo.';
            // Mesmo paciente, procedimento e profissional já pareados a OUTRA guia no dia: o padrão de guia duplicada.
            for ($i = 0; $i < $nk; $i++) {
                if (! $livreK[$i] && $pac[$i][$j] !== null && $mesmaClasse($i, $j) && $prof[$i][$j] !== null) {
                    $motivo = 'Guia registrada pela Unimed sem atendimento no Klingo, mas o mesmo paciente, procedimento e profissional já têm outra guia pareada no dia: possível guia duplicada.';
                    break;
                }
            }
            $itens[] = $this->item(StatusItem::SemKlingo, $data, null, [$rs[$j]], $motivo,
                ['valor_diferenca' => $preco === null ? null : -round($preco * $rs[$j]['qtd'], 2)]);
        }

        return $itens;
    }

    /** @return array{0: ?float, 1: ?string} valor_diferenca (positivo = clínica faturou mais que a Unimed registrou) e motivo */
    private function diferenca(StatusItem $status, array $k, array $r, array $precos): array
    {
        switch ($status) {
            case StatusItem::ProfissionalDiferente:
                return [0.0, 'A Unimed registrou outro profissional: '.$r['profissional'].'.'];
            case StatusItem::QtdDiverge:
                $unitario = $k['qtd'] > 0 ? $k['valor'] / $k['qtd'] : 0.0;

                return [round(($k['qtd'] - $r['qtd']) * $unitario, 2), 'Klingo: '.$k['qtd'].' sessão(ões) · Unimed: '.$r['qtd'].'.'];
            case StatusItem::ProcedimentoDiferente:
                $ref = $precos[$r['classe']] ?? null;

                return [
                    $ref === null ? null : round($k['valor'] - $r['qtd'] * $ref, 2),
                    'Klingo: '.Classe::rotuloDe($k['classe']).' · Unimed: '.Classe::rotuloDe($r['classe']).'.',
                ];
            default:
                return [0.0, null];
        }
    }

    private function item(StatusItem $status, string $data, ?array $k, array $linhasR, ?string $motivo, array $sobrescrever = []): array
    {
        $primeira = $linhasR[0] ?? null;
        $duracoes = array_filter(array_map(fn (array $l) => $l['duracao_min'] ?? null, $linhasR), fn ($v) => $v !== null);

        return array_merge([
            'status' => $status->value,
            'data' => $data,
            'paciente' => $k['paciente'] ?? null,
            'beneficiario' => $primeira['beneficiario'] ?? null,
            'profissional' => $k['profissional'] ?? ($primeira['profissional'] ?? null),
            'classe' => $k['classe'] ?? ($primeira['classe'] ?? null),
            'classe_unimed' => $primeira['classe'] ?? null,
            'qtd_klingo' => $k['qtd'] ?? 0,
            'qtd_unimed' => array_sum(array_map(fn (array $l): int => $l['qtd'], $linhasR)),
            'valor_klingo' => isset($k['valor']) ? round((float) $k['valor'], 2) : null,
            'valor_diferenca' => null,
            'klingo_atendimento_id' => $k['id'] ?? null,
            'id_atend' => $k['id_atend'] ?? null,
            'guias' => array_values(array_unique(array_map(fn (array $l) => $l['guia'], $linhasR))),
            'nome_aproximado' => false,
            'alerta_tempo' => $this->algum($linhasR, 'alerta_tempo'),
            'duracao_min' => $duracoes === [] ? null : array_sum($duracoes),
            'duracao_esperada_min' => $linhasR === [] ? null : $this->soma($linhasR, 'duracao_esperada_min'),
            'motivo' => $motivo,
        ], $sobrescrever);
    }

    private function algum(array $linhas, string $campo): bool
    {
        foreach ($linhas as $l) {
            if (! empty($l[$campo])) {
                return true;
            }
        }

        return false;
    }

    private function soma(array $linhas, string $campo): ?int
    {
        $valores = array_filter(array_map(fn (array $l) => $l[$campo] ?? null, $linhas), fn ($v) => $v !== null);

        return $valores === [] ? null : (int) array_sum($valores);
    }

    private function br(string $iso): string
    {
        return (new DateTimeImmutable($iso))->format('d/m/Y');
    }
}
