@extends('layouts.app')

@section('titulo', 'Editar usuário')

@section('conteudo')
    <p class="eyebrow">ND / Auditoria Unimed</p>
    <h1 class="titulo">Configurações</h1>
    <p class="subtitulo">Quem pode entrar no sistema e o que cada pessoa enxerga.</p>

    @include('partials.config-abas', ['ativa' => 'usuarios'])

    <section class="cartao">
        <h2 class="cartao__titulo">Editar usuário</h2>
        <p class="cartao__texto">Deixe a senha em branco para manter a atual.</p>

        <form method="post" action="{{ route('configuracoes.usuarios.update', $usuario) }}" autocomplete="off">
            @csrf
            @method('put')
            <div class="campos">
                <div class="campo">
                    <label for="name">Nome</label>
                    <input class="entrada" id="name" name="name" value="{{ old('name', $usuario->name) }}" maxlength="120" required>
                    @error('name')<p class="erro-campo">{{ $message }}</p>@enderror
                </div>
                <div class="campo">
                    <label for="email">E-mail de acesso</label>
                    <input class="entrada" type="email" id="email" name="email" value="{{ old('email', $usuario->email) }}" maxlength="190" required autocomplete="off">
                    @error('email')<p class="erro-campo">{{ $message }}</p>@enderror
                </div>
                <div class="campo">
                    <label for="papel">Papel</label>
                    @if ($ehVoce)
                        <input class="entrada" id="papel" value="{{ $usuario->papel->rotulo() }}" disabled>
                        <span class="campo__dica">Você não pode mudar o seu próprio papel. Peça a outro admin.</span>
                    @else
                        <select class="selecao" id="papel" name="papel" required>
                            @foreach ($papeis as $p)
                                <option value="{{ $p->value }}" @selected(old('papel', $usuario->papel->value) === $p->value)>{{ $p->rotulo() }}</option>
                            @endforeach
                        </select>
                        <span class="campo__dica">Gerência acessa tudo, menos esta tela de usuários.</span>
                        @error('papel')<p class="erro-campo">{{ $message }}</p>@enderror
                    @endif
                </div>
                <div class="campo">
                    <label for="password">Nova senha</label>
                    <input class="entrada" type="password" id="password" name="password" minlength="12" maxlength="200" autocomplete="new-password">
                    <span class="campo__dica">Pelo menos 12 caracteres.</span>
                    @error('password')<p class="erro-campo">{{ $message }}</p>@enderror
                </div>
                <div class="campo">
                    <label for="password_confirmation">Repita a nova senha</label>
                    <input class="entrada" type="password" id="password_confirmation" name="password_confirmation" minlength="12" maxlength="200" autocomplete="new-password">
                </div>
            </div>
            <div class="acoes">
                <button class="botao" type="submit">Salvar alterações</button>
                <a class="botao botao--claro" href="{{ route('configuracoes.usuarios') }}">Cancelar</a>
            </div>
        </form>
    </section>
@endsection
