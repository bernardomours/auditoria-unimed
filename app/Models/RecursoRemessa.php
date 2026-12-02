<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Seção «PG RECURSO DE GLOSAS» de um demonstrativo da Unimed (um prestador, uma competência, uma versão). */
class RecursoRemessa extends Model
{
    protected $table = 'recurso_remessas';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'vigente' => 'boolean',
            'dt_inicio' => 'date',
            'dt_fim' => 'date',
            'resumo' => 'array',
            'vl_apresentado' => 'float',
            'vl_liberado' => 'float',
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
        return $this->hasMany(RecursoItem::class, 'remessa_id');
    }
}
