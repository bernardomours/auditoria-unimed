<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Importacao extends Model
{
    public const KLINGO = 'klingo';

    public const RASTREABILIDADE = 'rastreabilidade';

    protected $table = 'importacoes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'periodo_inicio' => 'date',
            'periodo_fim' => 'date',
            'data_referencia' => 'date',
            'avisos' => 'array',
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

    /** Descrição curta do que o arquivo cobre, para as listas de versões. */
    public function cobertura(): string
    {
        if ($this->tipo === self::RASTREABILIDADE) {
            return $this->data_referencia?->format('d/m/Y') ?? '—';
        }
        if (! $this->periodo_inicio) {
            return '—';
        }

        return $this->periodo_inicio->equalTo($this->periodo_fim)
            ? $this->periodo_inicio->format('d/m/Y')
            : $this->periodo_inicio->format('d/m/Y').' a '.$this->periodo_fim->format('d/m/Y');
    }
}
