<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecursoItem extends Model
{
    /** A Unimed liberou valor para o recurso e não ficou nada por liberar. */
    public const PAGO = 'pago';

    /** Há valor liberado e também valor apresentado sem liberação na mesma linha. */
    public const PARCIAL = 'parcial';

    /** Só valor apresentado, nada liberado. O arquivo não diz se foi negado ou ainda está em análise. */
    public const SEM_LIBERACAO = 'sem_liberacao';

    public $timestamps = false;

    protected $table = 'recurso_itens';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'dt_item' => 'date',
            'qt_item' => 'float',
            'vl_apresentado' => 'float',
            'vl_liberado' => 'float',
            'vl_glosa' => 'float',
            'prorata' => 'float',
        ];
    }

    public function remessa(): BelongsTo
    {
        return $this->belongsTo(RecursoRemessa::class, 'remessa_id');
    }

    public static function situacao(float $apresentado, float $liberado): string
    {
        if ($liberado < 0.005) {
            return self::SEM_LIBERACAO;
        }

        return $apresentado >= 0.005 ? self::PARCIAL : self::PAGO;
    }

    /** Quanto a clínica recorreu nesta linha: o que foi liberado mais o que ficou sem liberação. */
    public function valorRecursado(): float
    {
        return round($this->vl_apresentado + $this->vl_liberado, 2);
    }
}
