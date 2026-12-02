@extends('layouts.app')

@section('titulo', 'Usuários')

@section('conteudo')
    @use('App\Enums\Papel')

    <p class="eyebrow">ND / Auditoria Unimed</p>
    <h1 class="titulo">Configurações</h1>
    <p class="subtitulo">Quem pode entrar no sistema e o que cada pessoa enxerga.</p>

    @include('partials.config-abas', ['ativa' => 'usuarios'])

    @if (session('ok'))
        <ul class="mensagens" style="margin-bottom: 22px" role="status">
            <li class="mensagem mensagem--ok"><x-icone nome="check" :tam="18" /><span>{{ session('ok') }}</span></li>
        </ul>
    @endif
    @if (session('erro'))
        <ul class="mensagens" style="margin-bottom: 22px" role="alert">
            <li class="mensagem mensagem--erro"><x-icone nome="alert" :tam="18" /><span>{{ session('erro') }}</span></li>
        </ul>
    @endif

    <section class="cartao">
        <h2 class="cartao__titulo">Papéis</h2>
        <ul class="papeis">
            @foreach ($papeis as $p)
                <li><span class="selo selo--{{ $p->tom() }}">{{ $p->rotulo() }}</span> {{ $p->descricao() }}</li>
            @endforeach
        </ul>
    </section>

    <section class="cartao">
        <h2 class="cartao__titulo">Novo usuário</h2>
        <p class="cartao__texto">A senha é definida por você e repassada à pessoa. Ela pode ser trocada depois, em “Editar”.</p>

        <form method="post" action="{{ route('configuracoes.usuarios.store') }}" autocomplete="off">
            @csrf
            <div class="campos">
                <div class="campo">
                    <label for="name">Nome</label>
                    <input class="entrada" id="name" name="name" value="{{ old('name') }}" maxlength="120" required>
                    @error('name')<p class="erro-campo">{{ $message }}</p>@enderror
                </div>
                <div class="campo">
                    <label for="email">E-mail de acesso</label>
                    <input class="entrada" type="email" id="email" name="email" value="{{ old('email') }}" maxlength="190" required autocomplete="off">
                    @error('email')<p class="erro-campo">{{ $message }}</p>@enderror
                </div>
                <div class="campo">
                    <label for="papel">Papel</label>
                    <select class="selecao" id="papel" name="papel" required>
                        @foreach ($papeis as $p)
                            <option value="{{ $p->value }}" @selected(old('papel', Papel::Gerencia->value) === $p->value)>{{ $p->rotulo() }}</option>
                        @endforeach
                    </select>
                    @error('papel')<p class="erro-campo">{{ $message }}</p>@enderror
                </div>
                <div class="campo">
                    <label for="password">Senha</label>
                    <input class="entrada" type="password" id="password" name="password" minlength="12" maxlength="200" required autocomplete="new-password">
                    <span class="campo__dica">Pelo menos 12 caracteres.</span>
                    @error('password')<p class="erro-campo">{{ $message }}</p>@enderror
                </div>
                <div class="campo">
                    <label for="password_confirmation">Repita a senha</label>
                    <input class="entrada" type="password" id="password_confirmation" name="password_confirmation" minlength="12" maxlength="200" required autocomplete="new-password">
                </div>
            </div>
            <div class="acoes">
                <button class="botao" type="submit">Cadastrar usuário</button>
            </div>
        </form>
    </section>

    <section class="cartao">
        <h2 class="cartao__titulo">Usuários cadastrados <span class="contagem">{{ $usuarios->count() }}</span></h2>
        <div class="tabela-rolagem">
            <table class="tabela" style="min-width: 640px">
                <thead><tr><th>Nome</th><th>E-mail</th><th>Papel</th><th>Cadastrado em</th><th></th></tr></thead>
                <tbody>
                    @foreach ($usuarios as $u)
                        @php $ehVoce = (int) auth()->id() === (int) $u->id; @endphp
                        <tr>
                            <td>{{ $u->name }} @if ($ehVoce)<span class="selo selo--neutro">Você</span>@endif</td>
                            <td>{{ $u->email }}</td>
                            <td><span class="selo selo--{{ $u->papel->tom() }}">{{ $u->papel->rotulo() }}</span></td>
                            <td class="num">{{ $u->created_at?->format('d/m/Y') ?? '—' }}</td>
                            <td class="direita">
                                <div class="acoes-linha">
                                    <a class="botao botao--claro botao--pequeno" href="{{ route('configuracoes.usuarios.edit', $u) }}">Editar</a>
                                    @unless ($ehVoce)
                                        <form method="post" action="{{ route('configuracoes.usuarios.destroy', $u) }}" data-confirmar="Remover o usuário «{{ $u->name }}»? A pessoa deixa de conseguir entrar.">
                                            @csrf
                                            @method('delete')
                                            <button class="botao botao--claro botao--pequeno" type="submit">Remover</button>
                                        </form>
                                    @endunless
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
