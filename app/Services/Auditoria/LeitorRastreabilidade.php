<?php

namespace App\Services\Auditoria;

/**
 * Rastreabilidade diária da Unimed (CSV do pipeline). Uma linha por guia, nomes truncados, sem valor.
 * "Codigo" é o código do prestador (identifica a unidade); "Cód." é o código do procedimento.
 */
final class LeitorRastreabilidade
{
    private const OBRIGATORIAS = ['GUIA', 'BENEFICIARIO', 'COD.', 'QUANT.', 'PROFISSIONAL', 'CODIGO', 'CHECKIN'];

    public function __construct(private readonly Classificador $classificador) {}

    /** @return array{linhas: list<array<string, mixed>>, avisos: list<string>} */
    public function ler(string $caminho): array
    {
        $tabela = LeitorTabular::ler($caminho);
        $faltam = array_values(array_diff(self::OBRIGATORIAS, $tabela['cabecalho']));
        if ($faltam !== []) {
            throw new ArquivoInvalido('Não parece uma rastreabilidade da Unimed: faltam as colunas '.implode(', ', $faltam).'.');
        }

        $linhas = [];
        $avisos = [];
        foreach ($tabela['linhas'] as $l) {
            $guia = trim($l['GUIA']);
            if ($guia === '') {
                continue;
            }
            $checkin = Normalizador::dataHora($l['CHECKIN']);
            $cadastro = Normalizador::data($l['CADASTRO'] ?? '');
            $data = $checkin !== null ? substr($checkin, 0, 10) : $cadastro;
            $quant = Normalizador::inteiro($l['QUANT.']);
            if ($data === null || $quant <= 0) {
                $avisos[] = 'Guia '.$guia.' ignorada: '.($data === null ? 'sem data de check-in' : 'quantidade zerada').'.';

                continue;
            }
            $linhas[] = [
                'linha' => (int) $l['_linha'],
                'data' => $data,
                'cadastro' => $cadastro,
                'guia' => $guia,
                'prestador' => trim($l['CODIGO']),
                'carteira' => ($l['CARTEIRA'] ?? '') !== '' ? $l['CARTEIRA'] : null,
                'beneficiario' => trim($l['BENEFICIARIO']),
                'nascimento' => Normalizador::data($l['DATA NASCIMENTO'] ?? ''),
                'cod_procedimento' => trim($l['COD.']),
                'procedimento_original' => ($l['PROCEDIMENTO'] ?? '') !== '' ? $l['PROCEDIMENTO'] : null,
                'classe' => $this->classificador->daUnimed($l['COD.']),
                'quant' => $quant,
                'profissional' => trim($l['PROFISSIONAL']),
                'checkin' => $checkin,
                'checkout' => Normalizador::dataHora($l['CHECKOUT'] ?? ''),
            ];
        }

        return ['linhas' => $linhas, 'avisos' => $avisos];
    }
}
