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

// Antes de enviar arquivos: o PHP aceita um número máximo por envio (padrão 20) e DESCARTA os demais sem avisar, e recusa
// o pedido inteiro acima de um tamanho. Melhor parar aqui e dizer o que fazer.
document.addEventListener('submit', (e) => {
    const limites = document.querySelector('meta[name="limites-de-envio"]');
    const campos = e.target.querySelectorAll ? e.target.querySelectorAll('input[type="file"]') : [];
    if (!limites || campos.length === 0) {
        return;
    }
    const arquivos = Array.from(campos).flatMap((c) => Array.from(c.files));
    const maximo = Number(limites.dataset.arquivos);
    const maximoPedido = Number(limites.dataset.bytes);
    const maximoArquivo = Number(limites.dataset.bytesPorArquivo);
    const mb = (b) => (b / 1048576).toFixed(0) + ' MB';
    const total = arquivos.reduce((soma, a) => soma + a.size, 0);
    const grande = arquivos.find((a) => maximoArquivo > 0 && a.size > maximoArquivo);

    let aviso = '';
    if (maximo > 0 && arquivos.length > maximo) {
        aviso = `Você escolheu ${arquivos.length} arquivos, mas o servidor aceita ${maximo} por envio. Envie em partes de até ${maximo}.`;
    } else if (grande) {
        aviso = `O arquivo «${grande.name}» tem mais que o limite do servidor (${mb(maximoArquivo)} por arquivo).`;
    } else if (maximoPedido > 0 && total > maximoPedido * 0.95) {
        aviso = `Os arquivos somam ${mb(total)} e o servidor aceita ${mb(maximoPedido)} por envio. Envie em partes menores.`;
    }
    if (aviso) {
        e.preventDefault();
        e.stopImmediatePropagation();
        window.alert(aviso);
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
