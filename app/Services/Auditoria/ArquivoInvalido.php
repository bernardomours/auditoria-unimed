<?php

namespace App\Services\Auditoria;

use RuntimeException;

/** Erro que a pessoa consegue resolver (arquivo errado, coluna faltando): a mensagem vai direto para a tela. */
final class ArquivoInvalido extends RuntimeException {}
