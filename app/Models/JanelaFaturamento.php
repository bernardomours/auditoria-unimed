<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JanelaFaturamento extends Model
{
    protected $table = 'janelas_faturamento';

    protected $guarded = [];

    public function operadora(): BelongsTo
    {
        return $this->belongsTo(Operadora::class);
    }

    protected function casts(): array
    {
        return [
            'inicio' => 'date',
            'fim' => 'date',
            'pagamento_previsto' => 'date',
        ];
    }
}
