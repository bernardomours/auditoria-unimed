<?php

namespace App\Http\Controllers;

use App\Enums\Papel;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Gestão de usuários. A rota inteira exige papel admin (middleware "papel:admin"); como não há
 * Livewire aqui, cada requisição passa por ele, então não é preciso repetir a checagem nos métodos.
 */
class UsuariosController extends Controller
{
    private const MENSAGENS = [
        'name.required' => 'Informe o nome.',
        'name.max' => 'O nome pode ter até 120 caracteres.',
        'email.required' => 'Informe o e-mail.',
        'email.email' => 'Esse e-mail não parece válido.',
        'email.max' => 'O e-mail pode ter até 190 caracteres.',
        'email.unique' => 'Já existe um usuário com esse e-mail.',
        'papel.required' => 'Escolha o papel.',
        'papel.*' => 'Escolha um papel da lista.',
        'password.required' => 'Defina a senha.',
        'password.min' => 'A senha precisa ter pelo menos 12 caracteres.',
        'password.max' => 'A senha pode ter até 200 caracteres.',
        'password.confirmed' => 'As senhas não conferem.',
    ];

    public function index(): View
    {
        return view('configuracoes.usuarios.index', [
            'usuarios' => User::query()->orderBy('name')->orderBy('id')->get(),
            'papeis' => Papel::cases(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->normalizarEmail($request);

        $dados = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'papel' => ['required', Rule::enum(Papel::class)],
            'password' => ['required', 'string', 'min:12', 'max:200', 'confirmed'],
        ], self::MENSAGENS);

        $usuario = new User;
        $usuario->name = trim($dados['name']);
        $usuario->email = $dados['email'];
        $usuario->password = $dados['password']; // o cast "hashed" grava o hash
        $usuario->papel = Papel::from($dados['papel']);
        $usuario->save();

        Log::info('Usuário criado', ['usuario' => $usuario->id, 'papel' => $usuario->papel->value, 'por' => $request->user()->id]);

        return redirect()->route('configuracoes.usuarios')->with('ok', 'Usuário cadastrado.');
    }

    public function edit(User $usuario): View
    {
        return view('configuracoes.usuarios.editar', [
            'usuario' => $usuario,
            'papeis' => Papel::cases(),
            'ehVoce' => $this->ehVoce($usuario),
        ]);
    }

    public function update(Request $request, User $usuario): RedirectResponse
    {
        $this->normalizarEmail($request);

        $regras = [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($usuario->id)],
            'password' => ['nullable', 'string', 'min:12', 'max:200', 'confirmed'],
        ];
        // Ninguém muda o próprio papel: tirar o admin de si mesmo trancaria a pessoa fora desta tela.
        $trocaPapel = ! $this->ehVoce($usuario);
        if ($trocaPapel) {
            $regras['papel'] = ['required', Rule::enum(Papel::class)];
        }

        $dados = $request->validate($regras, self::MENSAGENS);

        $usuario->name = trim($dados['name']);
        $usuario->email = $dados['email'];
        if ($trocaPapel) {
            $usuario->papel = Papel::from($dados['papel']);
        }
        if (! empty($dados['password'])) {
            $usuario->password = $dados['password'];
            // Cookie "lembrar de mim" antigo deixa de valer com a senha nova.
            $usuario->setRememberToken(Str::random(60));
        }
        $usuario->save();

        Log::info('Usuário alterado', [
            'usuario' => $usuario->id,
            'papel' => $usuario->papel->value,
            'senha_trocada' => ! empty($dados['password']),
            'por' => $request->user()->id,
        ]);

        return redirect()->route('configuracoes.usuarios')->with('ok', 'Usuário atualizado.');
    }

    public function destroy(Request $request, User $usuario): RedirectResponse
    {
        if ($this->ehVoce($usuario)) {
            return redirect()->route('configuracoes.usuarios')->with('erro', 'Você não pode remover o seu próprio usuário.');
        }

        $usuario->delete();

        Log::info('Usuário removido', ['usuario' => $usuario->id, 'por' => $request->user()->id]);

        return redirect()->route('configuracoes.usuarios')->with('ok', 'Usuário removido.');
    }

    private function ehVoce(User $usuario): bool
    {
        return (int) auth()->id() === (int) $usuario->id;
    }

    private function normalizarEmail(Request $request): void
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
    }
}
