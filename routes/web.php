<?php

use App\Http\Controllers\ConferenciaFaturamentoController;
use App\Http\Controllers\ConfiguracoesController;
use App\Http\Controllers\GlosaMotivosController;
use App\Http\Controllers\GlosasController;
use App\Http\Controllers\LoginController;
use App\Http\Controllers\PagamentosController;
use App\Http\Controllers\UsuariosController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'form'])->name('login');
    Route::post('/login', [LoginController::class, 'entrar'])->middleware('throttle:6,1');
});

Route::middleware('auth')->group(function () {
    Route::post('/sair', [LoginController::class, 'sair'])->name('sair');
    Route::redirect('/', '/conferencia-faturamento');

    Route::get('/conferencia-faturamento', [ConferenciaFaturamentoController::class, 'index'])->name('conferencia');
    Route::post('/importacoes', [ConferenciaFaturamentoController::class, 'importar'])->name('importacoes.store');
    Route::post('/conferencias', [ConferenciaFaturamentoController::class, 'executar'])->name('conferencias.store');
    Route::get('/conferencias/{conferencia}/exportar', [ConferenciaFaturamentoController::class, 'exportar'])->name('conferencias.exportar');

    Route::get('/auditoria-glosas', [GlosasController::class, 'index'])->name('etapa.glosas');
    Route::post('/auditoria-glosas/importar', [GlosasController::class, 'importar'])->name('glosas.importar');
    Route::post('/auditoria-glosas/religar', [GlosasController::class, 'religar'])->name('glosas.religar');
    Route::get('/auditoria-glosas/{remessa}/exportar', [GlosasController::class, 'exportar'])->name('glosas.exportar');
    Route::get('/auditoria-glosas/motivos', [GlosaMotivosController::class, 'index'])->name('glosas.motivos');
    Route::put('/auditoria-glosas/motivos/{motivo}', [GlosaMotivosController::class, 'update'])->name('glosas.motivos.update');

    Route::get('/conferencia-pagamentos', [PagamentosController::class, 'index'])->name('etapa.pagamentos');
    Route::post('/conferencia-pagamentos/importar', [PagamentosController::class, 'importar'])->name('pagamentos.importar');
    Route::get('/conferencia-pagamentos/{remessa}/exportar', [PagamentosController::class, 'exportar'])->name('pagamentos.exportar');

    Route::view('/consolidado', 'etapas.placeholder', [
        'ativa' => 4,
        'titulo' => 'Consolidado Geral',
        'resumo' => 'Etapa 4 · o caminho completo do dinheiro, por competência.',
        'faz' => [
            'Reúne faturado, registrado, apresentado, glosado, recursado e pago numa só leitura.',
            'Mostra em que ponto cada real se perde entre o atendimento e o pagamento.',
        ],
        'depende' => ['As etapas 1, 2 e 3 em funcionamento.'],
    ])->name('consolidado');

    Route::get('/configuracoes', [ConfiguracoesController::class, 'index'])->name('configuracoes');
    Route::post('/configuracoes/janelas', [ConfiguracoesController::class, 'salvarJanela'])->name('configuracoes.janelas.store');
    Route::delete('/configuracoes/janelas/{janela}', [ConfiguracoesController::class, 'removerJanela'])->name('configuracoes.janelas.destroy');

    // Só admin. O papel gerência abre todo o resto, menos esta gestão de usuários.
    Route::middleware('papel:admin')->prefix('/configuracoes/usuarios')->group(function () {
        Route::get('/', [UsuariosController::class, 'index'])->name('configuracoes.usuarios');
        Route::post('/', [UsuariosController::class, 'store'])->name('configuracoes.usuarios.store');
        Route::get('/{usuario}/editar', [UsuariosController::class, 'edit'])->name('configuracoes.usuarios.edit');
        Route::put('/{usuario}', [UsuariosController::class, 'update'])->name('configuracoes.usuarios.update');
        Route::delete('/{usuario}', [UsuariosController::class, 'destroy'])->name('configuracoes.usuarios.destroy');
    });
});
