/**
 * Modal genérico, carregado em todas as telas via layout/app_base.html.twig
 * (ver #modal-root logo no início do <body> e public/css/components.css §
 * modal genérico).
 *
 * Convenção:
 *  - Qualquer link com o atributo `data-modal` abre seu href dentro do
 *    modal via fetch(), ao invés de navegar pra outra página.
 *  - O servidor detecta essa chamada pelo header `X-Modal: 1` e devolve só
 *    o fragmento (head + body do modal), não a página inteira com o layout
 *    (ver FinanceController::ehRequisicaoModal() e os templates
 *    *_modal.html.twig). Sem JS, o href normal continua funcionando e abre
 *    a página cheia de sempre -- é só um fallback, nada se perde.
 *  - Formulários dentro do modal são enviados via fetch() também, com o
 *    mesmo header. Em caso de erro de validação, o servidor devolve o
 *    fragmento de novo (com a mensagem de erro) e a gente substitui o
 *    conteúdo do modal. Em caso de sucesso, o servidor devolve 204 com o
 *    header `X-Modal-Redirect`, e a gente navega de verdade pra lá --
 *    assim a tela por trás do modal sempre recarrega com dado fresco.
 *  - `data-modal-close` (em qualquer elemento) ou clicar fora do card
 *    (no próprio overlay) ou Esc fecham o modal.
 */
(function () {
    const root = document.getElementById('modal-root');
    if (!root) {
        return;
    }

    function fecharModal() {
        root.classList.remove('open');
        window.setTimeout(function () {
            root.innerHTML = '';
        }, 150);
    }

    function renderizarModal(html) {
        root.innerHTML = '<div class="modal">' + html + '</div>';
        root.classList.add('open');
        const foco = root.querySelector('input, select, textarea, button');
        if (foco) {
            foco.focus({ preventScroll: true });
        }
    }

    function abrirModal(url) {
        fetch(url, {
            headers: { 'X-Modal': '1' },
            credentials: 'same-origin',
        })
            .then(function (resposta) {
                return resposta.text();
            })
            .then(renderizarModal)
            .catch(function () {
                window.location.href = url;
            });
    }

    function enviarFormularioModal(form) {
        const url = form.getAttribute('action') || window.location.href;

        fetch(url, {
            method: 'POST',
            headers: { 'X-Modal': '1' },
            credentials: 'same-origin',
            body: new FormData(form),
        })
            .then(function (resposta) {
                const redirecionarPara = resposta.headers.get('X-Modal-Redirect');
                if (redirecionarPara) {
                    window.location.href = redirecionarPara;
                    return null;
                }

                return resposta.text();
            })
            .then(function (html) {
                if (null !== html) {
                    renderizarModal(html);
                }
            })
            .catch(function () {
                // Sem rede/erro inesperado no fetch: cai pro envio normal
                // do próprio formulário (recarrega a página).
                form.submit();
            });
    }

    document.addEventListener('click', function (evento) {
        const gatilho = evento.target.closest('[data-modal]');
        if (gatilho) {
            evento.preventDefault();
            abrirModal(gatilho.href);
            return;
        }

        if (!root.classList.contains('open')) {
            return;
        }

        if (evento.target === root || evento.target.closest('[data-modal-close]')) {
            fecharModal();
        }
    });

    document.addEventListener('submit', function (evento) {
        if (evento.target.closest('#modal-root')) {
            evento.preventDefault();
            enviarFormularioModal(evento.target);
        }
    });

    document.addEventListener('keydown', function (evento) {
        if ('Escape' === evento.key && root.classList.contains('open')) {
            fecharModal();
        }
    });
})();
