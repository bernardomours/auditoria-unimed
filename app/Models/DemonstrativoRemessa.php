<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DemonstrativoRemessa extends Model
{
    protected $table = 'demonstrativo_remessas';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'vigente' => 'boolean',
            'dt_inicio' => 'date',
            'dt_fim' => 'date',
            'ligado_em' => 'datetime',
            'resumo' => 'array',
            'vl_apresentado' => 'float',
            'vl_liberado' => 'float',
            'vl_glosa' => 'float',
        ];
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function importadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'importado_por');
    }

    public function itens(): HasMany
    {
        return $this->hasMany(DemonstrativoItem::class, 'remessa_id');
    }

    /** Fração glosada do apresentado (0 a 1). */
    public function taxaGlosa(): ?float
    {
        return $this->vl_apresentado > 0 ? $this->vl_glosa / $this->vl_apresentado : null;
    }
}
