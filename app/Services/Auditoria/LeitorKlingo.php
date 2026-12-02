<?php

namespace App\Services\Auditoria;

/**
 * Relatório de atendimentos do Klingo. Colunas: Data Atend, Operadora, Paciente, ID Atend, Cod Tuss,
 * Procedimento, Categoria, Especialidade, Qtd, Valor, Profissional, Unidade. Não tem guia, carteira nem hora.
 */
final class LeitorKlingo
{
    private const OBRIGATORIAS = ['DATA ATEND', 'PACIENTE', 'PROCEDIMENTO', 'QTD', 'PROFISSIONAL', 'UNIDADE'];

    public function __construct(private readonly Classificador $classificador) {}

    /** @return array{linhas: list<array<string, mixed>>, avisos: list<string>} */
    public function ler(string $caminho): array
    {
        $tabela = LeitorTabular::ler($caminho);
        $faltam = array_values(array_diff(self::OBRIGATORIAS, $tabela['cabecalho']));
        if ($faltam !== []) {
            throw new ArquivoInvalido('Não parece um relatório de atendimentos do Klingo: faltam as colunas '.implode(', ', $faltam).'.');
        }

        $linhas = [];
        $avisos = [];
        foreach ($tabela['linhas'] as $l) {
            $data = Normalizador::data($l['DATA ATEND']);
            $qtd = Normalizador::inteiro($l['QTD']);
            $paciente = trim($l['PACIENTE']);
            if ($data === null || $qtd <= 0 || $paciente === '') {
                $avisos[] = 'Linha '.$l['_linha'].' ignorada: '.($data === null ? 'data inválida' : ($qtd <= 0 ? 'quantidade zerada' : 'sem paciente')).'.';

                continue;
            }
            $linhas[] = [
                'linha' => (int) $l['_linha'],
                'data' => $data,
                'id_atend' => ($l['ID ATEND'] ?? '') !== '' ? $l['ID ATEND'] : null,
                'operadora' => ($l['OPERADORA'] ?? '') !== '' ? $l['OPERADORA'] : null,
                'paciente' => $paciente,
                'profissional' => trim($l['PROFISSIONAL']),
                'procedimento_original' => $l['PROCEDIMENTO'],
                'classe' => $this->classificador->doKlingo($l['PROCEDIMENTO']),
                'especialidade' => ($l['ESPECIALIDADE'] ?? '') !== '' ? $l['ESPECIALIDADE'] : null,
                'qtd' => $qtd,
                'valor' => Normalizador::decimal($l['VALOR'] ?? ''),
                'unidade' => $l['UNIDADE'],
            ];
        }

        return ['linhas' => $linhas, 'avisos' => $avisos];
    }
}
