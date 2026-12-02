<?php

namespace App\Services\Auditoria;

use App\Models\Importacao;
use App\Models\Unidade;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Guarda o arquivo original (disco privado, nome = SHA-256) e as linhas lidas. Nada é sobrescrito: o mesmo
 * conteúdo importado duas vezes reaproveita a importação existente, e um arquivo novo vira uma nova versão.
 * A unidade vem do PRÓPRIO arquivo (Klingo: nome da unidade; Unimed: código do prestador), nunca de uma escolha
 * na tela, para um arquivo de Natal não ser tratado como Mossoró.
 */
final class ImportadorDeArquivos
{
    /** @return array{importacao: Importacao, novo: bool} */
    public function importar(string $caminho, string $nomeOriginal, string $tipo, ?int $usuarioId): array
    {
        $sha = hash_file('sha256', $caminho);
        $existente = Importacao::query()->where('tipo', $tipo)->where('sha256', $sha)->first();
        if ($existente) {
            return ['importacao' => $existente, 'novo' => false];
        }

        $classificador = Classificador::doBanco();
        $lido = $tipo === Importacao::KLINGO
            ? (new LeitorKlingo($classificador))->ler($caminho)
            : (new LeitorRastreabilidade($classificador))->ler($caminho);
        $linhas = $lido['linhas'];
        if ($linhas === []) {
            throw new ArquivoInvalido('O arquivo não tem nenhuma linha válida.'.($lido['avisos'] ? ' '.$lido['avisos'][0] : ''));
        }

        $unidade = $tipo === Importacao::KLINGO ? $this->unidadeDoKlingo($linhas) : $this->unidadeDaUnimed($linhas);
        $datas = array_column($linhas, 'data');
        $avisos = array_slice($lido['avisos'], 0, 20);
        if ($tipo === Importacao::KLINGO) {
            $porOperadora = array_count_values(array_map(fn (array $l) => $l['operadora'] ?? '(sem operadora)', $linhas));
            $avisos[] = 'Operadoras no arquivo: '.implode(', ', array_map(fn ($o, $n) => "$o ($n)", array_keys($porOperadora), $porOperadora)).'.';
        }

        $extensao = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($nomeOriginal, PATHINFO_EXTENSION)));
        $destino = Storage::disk('local')->putFileAs('auditoria/originais/'.$tipo, new File($caminho), $sha.'.'.($extensao !== '' ? substr($extensao, 0, 5) : 'dat'));

        try {
            $importacao = DB::transaction(function () use ($tipo, $unidade, $nomeOriginal, $sha, $destino, $linhas, $datas, $avisos, $usuarioId) {
                $importacao = Importacao::create([
                    'tipo' => $tipo,
                    'unidade_id' => $unidade->id,
                    'nome_original' => mb_substr($nomeOriginal, 0, 250),
                    'sha256' => $sha,
                    'caminho' => $destino,
                    'linhas' => count($linhas),
                    'periodo_inicio' => min($datas),
                    'periodo_fim' => max($datas),
                    'data_referencia' => $tipo === Importacao::RASTREABILIDADE ? $this->diaDeReferencia($linhas) : null,
                    'avisos' => $avisos ?: null,
                    'importado_por' => $usuarioId,
                ]);

                $tabela = $tipo === Importacao::KLINGO ? 'klingo_atendimentos' : 'rastreabilidade_guias';
                foreach (array_chunk($linhas, 50) as $bloco) {
                    DB::table($tabela)->insert(array_map(fn (array $l) => $this->linhaParaBanco($tipo, $importacao->id, $l), $bloco));
                }

                return $importacao;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($destino);
            throw $e;
        }

        return ['importacao' => $importacao, 'novo' => true];
    }

    private function linhaParaBanco(string $tipo, int $importacaoId, array $l): array
    {
        if ($tipo === Importacao::KLINGO) {
            return [
                'importacao_id' => $importacaoId, 'linha' => $l['linha'], 'data' => $l['data'], 'id_atend' => $l['id_atend'],
                'operadora' => $l['operadora'], 'paciente' => $l['paciente'], 'profissional' => $l['profissional'],
                'procedimento_original' => $l['procedimento_original'], 'classe' => $l['classe'],
                'especialidade' => $l['especialidade'], 'qtd' => $l['qtd'], 'valor' => $l['valor'],
            ];
        }

        return [
            'importacao_id' => $importacaoId, 'linha' => $l['linha'], 'data' => $l['data'], 'guia' => $l['guia'],
            'carteira' => $l['carteira'], 'beneficiario' => $l['beneficiario'], 'nascimento' => $l['nascimento'],
            'cod_procedimento' => $l['cod_procedimento'], 'procedimento_original' => $l['procedimento_original'],
            'classe' => $l['classe'], 'quant' => $l['quant'], 'profissional' => $l['profissional'],
            'checkin' => $l['checkin'], 'checkout' => $l['checkout'],
        ];
    }

    /** Dia que o arquivo representa: o "Cadastro" mais comum (é sempre o dia do retrato), senão o último check-in. */
    private function diaDeReferencia(array $linhas): string
    {
        $cadastros = array_filter(array_column($linhas, 'cadastro'));
        if ($cadastros !== []) {
            $contagem = array_count_values($cadastros);
            arsort($contagem);

            return (string) array_key_first($contagem);
        }

        return max(array_column($linhas, 'data'));
    }

    private function unidadeDoKlingo(array $linhas): Unidade
    {
        $unidades = Unidade::all();
        $achadas = [];
        foreach (array_unique(array_column($linhas, 'unidade')) as $texto) {
            $normal = Normalizador::texto($texto);
            $unidade = $unidades->first(fn (Unidade $u) => str_contains($normal, Normalizador::texto($u->klingo_chave)));
            if (! $unidade) {
                throw new ArquivoInvalido('Unidade do Klingo não reconhecida: «'.$texto.'».');
            }
            $achadas[$unidade->id] = $unidade;
        }
        if (count($achadas) > 1) {
            throw new ArquivoInvalido('O arquivo mistura unidades ('.implode(', ', array_map(fn (Unidade $u) => $u->nome, $achadas)).'). Exporte uma unidade por vez.');
        }

        return array_values($achadas)[0];
    }

    private function unidadeDaUnimed(array $linhas): Unidade
    {
        $codigos = array_unique(array_column($linhas, 'prestador'));
        $unidades = Unidade::query()->whereIn('unimed_codigo', $codigos)->get();
        $desconhecidos = array_diff($codigos, $unidades->pluck('unimed_codigo')->all());
        if ($desconhecidos !== []) {
            throw new ArquivoInvalido('Código de prestador da Unimed não reconhecido: '.implode(', ', $desconhecidos).'.');
        }
        if ($unidades->count() > 1) {
            throw new ArquivoInvalido('O arquivo mistura prestadores ('.$unidades->pluck('nome')->implode(', ').'). Envie um arquivo por unidade.');
        }

        return $unidades->first();
    }
}
