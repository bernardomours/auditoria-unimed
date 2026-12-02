<?php

namespace App\Services\Auditoria;

use App\Models\ProcedimentoMapa;

/**
 * Traduz o procedimento de cada sistema para a classe comum (ver Classe).
 * Klingo: pelo texto (o Cod Tuss vem vazio). Unimed: pelo CÓDIGO do procedimento, nunca pela etiqueta,
 * que o pipeline às vezes perde (tudo vira "ABA"). Sem mapeamento vira "DESC:<chave>" e nunca casa.
 */
final class Classificador
{
    /**
     * @param  array<string, string>  $klingo  texto normalizado -> classe
     * @param  array<string, string>  $unimed  código -> classe
     */
    public function __construct(private readonly array $klingo, private readonly array $unimed) {}

    public static function doBanco(): self
    {
        $mapa = ProcedimentoMapa::query()->get(['origem', 'chave', 'classe']);

        return new self(
            $mapa->where('origem', 'klingo')->pluck('classe', 'chave')->all(),
            $mapa->where('origem', 'unimed')->pluck('classe', 'chave')->all(),
        );
    }

    public function doKlingo(?string $procedimento): string
    {
        $chave = Normalizador::procedimentoKlingo($procedimento);

        return $this->klingo[$chave] ?? 'DESC:'.($chave === '' ? '(vazio)' : $chave);
    }

    public function daUnimed(?string $codigo): string
    {
        $chave = trim((string) $codigo);

        return $this->unimed[$chave] ?? 'DESC:'.($chave === '' ? '(sem código)' : $chave);
    }
}
