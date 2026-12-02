// Interações mínimas: menu no celular, filtros que se aplicam ao mudar e envio sem clique duplo.
document.addEventListener('click', (e) => {
    if (e.target.closest('[data-abrir-menu]')) {
        document.body.classList.add('menu-aberto');
    } else if (e.target.closest('[data-fechar-menu]')) {
        document.body.classList.remove('menu-aberto');
    }
});

document.addEventListener('change', (e) => {
    const campo = e.target.closest('[data-auto-envia]');
    if (campo && campo.form) {
        campo.form.requestSubmit();
    }
});

// Confirmação antes de apagar. O texto vem de data-confirmar (atributo escapado pelo Blade) e nunca
// de código JavaScript escrito no HTML: nome de usuário ou de janela com aspas não vira script.
document.addEventListener('submit', (e) => {
    const texto = e.target.dataset ? e.target.dataset.confirmar : undefined;
    if (texto && !window.confirm(texto)) {
        e.preventDefault();
        e.stopImmediatePropagation();
    }
});

document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!form.matches('[data-ocupado]')) {
        return;
    }
    const botao = form.querySelector('button[type="submit"], button:not([type])');
    if (botao) {
        botao.disabled = true;
        botao.dataset.rotuloOriginal = botao.textContent;
        botao.textContent = form.dataset.ocupado;
    }
});

// Voltar pelo histórico depois de enviar não pode deixar o botão travado.
window.addEventListener('pageshow', () => {
    document.querySelectorAll('button[data-rotulo-original]').forEach((b) => {
        b.disabled = false;
        b.textContent = b.dataset.rotuloOriginal;
    });
});
