<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GlosaMotivo extends Model
{
    /** Valor gravado => rótulo. Em branco (nulo) é "a avaliar". */
    public const CABE_RECURSO = ['sim' => 'Cabe recurso', 'nao' => 'Não cabe (perda)', 'depende' => 'Depende do caso'];

    public const CAUSAS = [
        'profissional' => 'Profissional (registro ou tempo da sessão)',
        'biometria' => 'Biometria',
        'unimed' => 'Regra ou erro da Unimed',
        'cadastro' => 'Cadastro do beneficiário ou da guia',
        'faturamento' => 'Como a clínica apresentou',
        'outro' => 'Outra',
    ];

    protected $table = 'glosa_motivos';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['avaliado_em' => 'datetime'];
    }

    public function avaliador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'avaliado_por');
    }

    public function avaliado(): bool
    {
        return $this->cabe_recurso !== null;
    }

    public function rotuloCabeRecurso(): string
    {
        return self::CABE_RECURSO[$this->cabe_recurso] ?? 'A avaliar';
    }

    /** Sufixo da classe de cor do selo. */
    public function tomCabeRecurso(): string
    {
        return match ($this->cabe_recurso) {
            'sim' => 'ok',
            'nao' => 'erro',
            'depende' => 'aviso',
            default => 'neutro',
        };
    }
}
