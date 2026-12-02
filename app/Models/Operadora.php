<?php

namespace App\Models;

use App\Services\Auditoria\Normalizador;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Operadora extends Model
{
    protected $table = 'operadoras';

    protected $guarded = [];

    public function janelas(): HasMany
    {
        return $this->hasMany(JanelaFaturamento::class, 'operadora_id');
    }

    /**
     * Nomes com que o Klingo identifica esta operadora, normalizados. O campo aceita vários separados por ";"
     * porque o Klingo de Mossoró grava "Unimed" e o de Natal grava "UNIMED NATAL".
     *
     * @return list<string>
     */
    public function nomesNoKlingo(): array
    {
        $nomes = array_map([Normalizador::class, 'texto'], explode(';', (string) $this->klingo_nome));

        return array_values(array_filter($nomes, fn (string $n) => $n !== ''));
    }
}
