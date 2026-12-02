<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DemonstrativoItem extends Model
{
    public const LIBERADO = 'liberado';

    public const PARCIAL = 'parcial';

    public const GLOSADO = 'glosado';

    public $timestamps = false;

    protected $table = 'demonstrativo_itens';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'dt_item' => 'date',
            'vl_apresentado' => 'float',
            'vl_liberado' => 'float',
            'vl_glosa' => 'float',
            'qt_item' => 'float',
            'alerta_tempo' => 'boolean',
            'pessoa_diferente' => 'boolean',
            'guia_repetida' => 'boolean',
        ];
    }

    public function motivos(): HasMany
    {
        return $this->hasMany(DemonstrativoMotivo::class, 'item_id');
    }

    /** Liberado inteiro, glosado em parte ou glosado por inteiro. */
    public static function situacao(float $apresentado, float $glosa): string
    {
        if ($glosa < 0.005) {
            return self::LIBERADO;
        }

        return $glosa >= $apresentado - 0.005 ? self::GLOSADO : self::PARCIAL;
    }
}
