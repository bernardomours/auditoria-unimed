<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Conferencia extends Model
{
    protected $table = 'conferencias';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'klingo_importacoes' => 'array',
            'rastreabilidade_importacoes' => 'array',
            'resumo' => 'array',
        ];
    }

    public function unidade(): BelongsTo
    {
        return $this->belongsTo(Unidade::class);
    }

    public function operadora(): BelongsTo
    {
        return $this->belongsTo(Operadora::class);
    }

    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executado_por');
    }

    public function itens(): HasMany
    {
        return $this->hasMany(ConferenciaItem::class);
    }
}
