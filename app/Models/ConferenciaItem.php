<?php

namespace App\Models;

use App\Enums\StatusItem;
use Illuminate\Database\Eloquent\Model;

class ConferenciaItem extends Model
{
    public $timestamps = false;

    protected $table = 'conferencia_itens';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'guias' => 'array',
            'nome_aproximado' => 'boolean',
            'alerta_tempo' => 'boolean',
            'valor_klingo' => 'float',
            'valor_diferenca' => 'float',
            'status' => StatusItem::class,
        ];
    }
}
