<?php

namespace App\Services\Auditoria;

/**
 * Separa o campo "Glosas" do demonstrativo. Uma linha pode ter vários motivos:
 * "3145 - NAO AUTORIZADO POR MOTIVO TECNICO, CM89 - Guia sem execução cirúrgica". Não dá para quebrar em toda
 * vírgula, porque a descrição também tem ("Conforme prescrição e autorização, evidencias em conformidade"). O corte
 * só acontece antes de um novo código (CM89, 3145, INTADM120) ou de um marcador "Ocorrencia -"/"Parecer -", que é
 * como o PDF anota. Mesma regra da plataforma (GlosaReportImporter).
 */
final class MotivosDeGlosa
{
    /** @return list<array{tipo: string, codigo: ?string, descricao: ?string}> */
    public static function separar(?string $texto): array
    {
        $texto = trim((string) $texto);
        if ($texto === '') {
            return [];
        }

        $partes = preg_split('/,\s*(?=(?:Ocorr[eê]ncia|Parecer)\s*-\s|[A-Z]{0,8}\d{2,6}\s*-\s)/ui', $texto, -1, PREG_SPLIT_NO_EMPTY);

        $saida = [];
        foreach ($partes as $parte) {
            $parte = trim($parte);
            $tipo = 'ocorrencia';
            if (preg_match('/^(Ocorr[eê]ncia|Parecer)\s*-\s*(.*)$/ui', $parte, $m)) {
                $tipo = mb_strtolower($m[1], 'UTF-8') === 'parecer' ? 'parecer' : 'ocorrencia';
                $parte = trim($m[2]);
            }
            if ($parte === '') {
                continue;
            }
            if (preg_match('/^(\S+)\s*-\s*(.+)$/s', $parte, $m)) {
                $saida[] = ['tipo' => $tipo, 'codigo' => mb_substr(trim($m[1]), 0, 20), 'descricao' => trim($m[2])];
            } else {
                $saida[] = ['tipo' => $tipo, 'codigo' => null, 'descricao' => $parte];
            }
        }

        return $saida;
    }

    /** Menos "?" e menos caractere de substituição = grafia melhor (o pipeline às vezes perde os acentos). */
    public static function qualidade(string $texto): int
    {
        return -(substr_count($texto, '?') + substr_count($texto, "\u{FFFD}"));
    }
}
