<?php

namespace App\Services\Auditoria;

use App\Models\GlosaMotivo;
use Illuminate\Support\Facades\DB;

/**
 * Mantém um registro em `glosa_motivos` para cada código de glosa que já apareceu em algum demonstrativo. O código é
 * ASCII e nunca corrompe; a descrição às vezes perde os acentos no pipeline ("Cobran?a"), então vale a grafia com
 * menos "?". Só código e descrição são escritos aqui: a avaliação da gerência nunca é tocada.
 */
final class CatalogoDeMotivos
{
    /** @return int quantos códigos novos entraram */
    public function sincronizar(): int
    {
        $melhor = [];
        $linhas = DB::table('demonstrativo_motivos')->where('tipo', 'ocorrencia')->whereNotNull('codigo')->groupBy('codigo', 'descricao')->get(['codigo', 'descricao']);
        foreach ($linhas as $l) {
            $codigo = (string) $l->codigo; // chave numérica ("3145") viraria inteiro como índice de array
            $descricao = (string) $l->descricao;
            if (! isset($melhor[$codigo]) || MotivosDeGlosa::qualidade($descricao) > MotivosDeGlosa::qualidade($melhor[$codigo])) {
                $melhor[$codigo] = $descricao;
            }
        }

        $existentes = GlosaMotivo::query()->pluck('descricao', 'codigo');
        $novos = 0;
        foreach ($melhor as $codigo => $descricao) {
            $codigo = (string) $codigo;
            if (! $existentes->has($codigo)) {
                GlosaMotivo::create(['codigo' => $codigo, 'descricao' => $descricao !== '' ? $descricao : null]);
                $novos++;
            } elseif (MotivosDeGlosa::qualidade($descricao) > MotivosDeGlosa::qualidade((string) $existentes->get($codigo))) {
                GlosaMotivo::query()->where('codigo', $codigo)->update(['descricao' => $descricao]);
            }
        }

        return $novos;
    }
}
