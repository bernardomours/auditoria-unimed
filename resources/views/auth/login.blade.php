<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Entrar · Auditoria Unimed</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<main class="login">
    <div class="login__cartao">
        <div class="marca">
            @if (file_exists(public_path('images/logo.png')))
                <img src="{{ asset('images/logo.png') }}" alt="Núcleo Desenvolve" class="marca__logo">
            @else
                <span class="marca__nome"><span class="marca__nucleo">NÚCLEO</span><span class="marca__desenvolve">DESENVOLVE</span></span>
            @endif
            <span class="marca__rotulo">Auditoria Unimed</span>
        </div>
        <h1>Entrar</h1>
        <p class="campo__dica">Acesso privado: dados de pacientes e de faturamento.</p>

        <form method="post" action="{{ route('login') }}" data-ocupado="Entrando…">
            @csrf
            <div class="campo">
                <label for="email">E-mail</label>
                <input class="entrada" type="email" id="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username">
                @error('email')<p class="erro-campo">{{ $message }}</p>@enderror
            </div>
            <div class="campo">
                <label for="password">Senha</label>
                <input class="entrada" type="password" id="password" name="password" required autocomplete="current-password">
                @error('password')<p class="erro-campo">{{ $message }}</p>@enderror
            </div>
            <label style="display: flex; gap: 8px; align-items: center; font-size: 14px">
                <input type="checkbox" name="lembrar" value="1" style="accent-color: var(--teal-600)"> Manter conectado neste computador
            </label>
            <button class="botao" type="submit">Entrar</button>
        </form>
    </div>
</main>
</body>
</html>
