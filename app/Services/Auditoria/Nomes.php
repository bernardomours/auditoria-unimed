<?php

namespace App\Services\Auditoria;

/**
 * Compara o nome truncado da Unimed (paciente ~24 caracteres, profissional ~20) com o nome
 * completo do Klingo. Não existe guia nem carteira no Klingo, então o nome é a única ponte.
 *
 * Regra: todas as palavras do nome truncado têm de estar no nome completo, ignorando DE/DO/DA/DOS/DAS/E
 * (o Klingo e a Unimed divergem em "PESSOA MODELO DOS TESTES" x "PESSOA MODELO TESTES LAMBDA").
 *  - a última palavra pode estar cortada no meio ("FICTI" casa "FICTICIO");
 *  - uma letra trocada ("ELOIZA" x "ELOISA") só vale como casamento APROXIMADO, que a tela sinaliza;
 *  - nome do meio abreviado numa inicial pelo Klingo ("A" x "AMOSTRA") também é APROXIMADO.
 */
final class Nomes
{
    public const EXATO = 'exato';

    public const APROXIMADO = 'aproximado';

    private const STOP = ['DE', 'DO', 'DA', 'DOS', 'DAS', 'E'];

    /**
     * O cruzamento compara cada atendimento com cada guia do dia: sem guardar o que já foi calculado, os mesmos nomes
     * eram normalizados milhões de vezes (20 s numa competência da Natal; a hospedagem corta antes disso). Os nomes se
     * repetem muito, então a memória usada é pequena. As funções são puras: o resultado não muda.
     */
    private static array $tokens = [];

    private static array $casamentos = [];

    /** @return list<string> */
    public static function tokens(?string $nome): array
    {
        return self::$tokens[(string) $nome] ??= array_values(array_filter(
            explode(' ', (string) preg_replace('/[^A-Z0-9 ]/', ' ', Normalizador::texto($nome))),
            fn (string $t) => $t !== '' && ! in_array($t, self::STOP, true),
        ));
    }

    /** Chave estável do nome, para comparar "é o mesmo paciente?" entre linhas. */
    public static function chave(?string $nome): string
    {
        return implode(' ', self::tokens($nome));
    }

    /**
     * Os dois nomes são da mesma pessoa? Usado na etapa 2, onde o demonstrativo traz o nome COMPLETO do beneficiário:
     * é a prova independente de que a guia ligou o paciente certo do Klingo. Mesmas palavras (em qualquer ordem),
     * um nome contido no outro, ou grafia parecida (≥ 88%) contam como a mesma pessoa. Nulo quando falta um dos nomes.
     */
    public static function mesmaPessoa(?string $a, ?string $b): ?bool
    {
        $ta = self::tokens($a);
        $tb = self::tokens($b);
        if ($ta === [] || $tb === []) {
            return null;
        }
        $sa = $ta;
        $sb = $tb;
        sort($sa);
        sort($sb);
        if ($sa === $sb || self::casaTruncado($a, $b) !== null || self::casaTruncado($b, $a) !== null) {
            return true;
        }
        similar_text(implode(' ', $sa), implode(' ', $sb), $pct);

        return $pct >= 88;
    }

    /** @return self::EXATO|self::APROXIMADO|null */
    public static function casaTruncado(?string $truncado, ?string $completo): ?string
    {
        $par = $truncado."\0".$completo;
        if (! array_key_exists($par, self::$casamentos)) {
            self::$casamentos[$par] = self::comparar($truncado, $completo);
        }

        return self::$casamentos[$par];
    }

    private static function comparar(?string $truncado, ?string $completo): ?string
    {
        $curto = self::tokens($truncado);
        $longo = self::tokens($completo);
        if ($curto === [] || $longo === []) {
            return null;
        }

        // Iniciais soltas no nome completo ("PESSOA MODELO A TESTE" x "PESSOA MODELO AMOSTRA"): cada uma serve a uma palavra só.
        $iniciais = [];
        foreach ($longo as $t) {
            if (strlen($t) === 1) {
                $iniciais[$t] = ($iniciais[$t] ?? 0) + 1;
            }
        }

        $aproximado = false;
        $ultimo = count($curto) - 1;
        foreach ($curto as $i => $token) {
            if (in_array($token, $longo, true)) {
                continue;
            }
            if ($i === $ultimo && strlen($token) >= 3 && self::prefixoDeAlgum($token, $longo)) {
                continue;
            }
            if (strlen($token) >= 2 && ($iniciais[$token[0]] ?? 0) > 0) {
                $iniciais[$token[0]]--;
                $aproximado = true;

                continue;
            }
            if (strlen($token) === 1 && self::prefixoDeAlgum($token, $longo)) {
                $aproximado = true;

                continue;
            }
            if (strlen($token) >= 4 && self::umaLetraDeDiferenca($token, $longo)) {
                $aproximado = true;

                continue;
            }

            return null;
        }

        return $aproximado ? self::APROXIMADO : self::EXATO;
    }

    /** @param list<string> $candidatos */
    private static function prefixoDeAlgum(string $token, array $candidatos): bool
    {
        foreach ($candidatos as $c) {
            if (str_starts_with($c, $token)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $candidatos */
    private static function umaLetraDeDiferenca(string $token, array $candidatos): bool
    {
        foreach ($candidatos as $c) {
            if (abs(strlen($c) - strlen($token)) <= 1 && levenshtein($token, $c) <= 1) {
                return true;
            }
        }

        return false;
    }
}
