<?php

namespace App\Support;

/** Limites de upload do PHP do servidor, para a tela avisar antes de enviar o que ele recusaria ou descartaria. */
final class LimiteDeEnvio
{
    public static function arquivos(): int
    {
        return (int) ini_get('max_file_uploads') ?: 20;
    }

    /** Menor valor entre o limite do pedido inteiro e zero = sem limite. */
    public static function bytesDoPedido(): int
    {
        return self::bytes((string) ini_get('post_max_size'));
    }

    public static function bytesPorArquivo(): int
    {
        return self::bytes((string) ini_get('upload_max_filesize'));
    }

    /** "8M", "512K", "1G" ou número puro em bytes. */
    public static function bytes(string $valor): int
    {
        $valor = trim($valor);
        if ($valor === '') {
            return 0;
        }
        $fator = match (strtoupper(substr($valor, -1))) {
            'G' => 1024 ** 3,
            'M' => 1024 ** 2,
            'K' => 1024,
            default => 1,
        };

        return (int) $valor * $fator;
    }
}
