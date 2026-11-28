/**
 * Vault — handlers da tela de lista e do formulário.
 *
 * 1) Botão "Mostrar" (lista): revela a senha de uma entrada via fetch
 *    (POST /vault/{id}/revelar) sem o servidor nunca colocar a senha
 *    decifrada no HTML da página inteira -- só chega no DOM sob demanda,
 *    quando o usuário pede. Clicar de novo ("Ocultar") só limpa o texto do
 *    lado do cliente, sem nova chamada.
 *
 *    Contrato de atributos do botão:
 *      data-vault-reveal         marca o botão
 *      data-vault-id             id da entrada
 *      data-vault-csrf           token CSRF (token_id "submit", igual aos forms)
 *      data-vault-url-auth       rota de reautenticação, usada quando a API
 *                                 responde 401 (janela da Vault expirou)
 *    O <span data-vault-password-value> dentro do mesmo ".vault-senha" recebe
 *    o texto revelado/ocultado.
 *
 * 2) Botão "Mostrar/Ocultar" do campo de senha no formulário de criar/editar:
 *      data-vault-form-toggle="<id do input>"
 *
 * 3) Modal de criar/editar senha (abre em cima da lista, sem navegar pra
 *    outra página):
 *      data-vault-modal-url="<url de /vault/novo ou /vault/{id}/editar>"
 *      marca o link/botão que abre o modal. O conteúdo do modal é o próprio
 *      vault/formulario.html.twig, buscado via fetch() e com o miolo
 *      ([data-vault-modal-doc], ver esse template) injetado em
 *      #vault-modal-body -- o backend não sabe que está sendo aberto num
 *      modal, continua recebendo GET/POST normais em /vault/novo e
 *      /vault/{id}/editar.
 *    O <form class="vault-form"> de dentro do modal é interceptado no
 *    submit: em sucesso o Controller redireciona pra /vault (fetch segue o
 *    redirect sozinho, aí só navegamos de verdade pra lá); em erro de
 *    validação o Controller re-renderiza o mesmo formulário.html.twig com a
 *    mensagem de erro, que a gente extrai de novo e troca o conteúdo do
 *    modal, sem fechar.
 *
 * 4) Modal de confirmação antes de excluir uma entrada (substitui o
 *    window.confirm nativo, que não dá pra estilizar):
 *      data-vault-confirm-trigger        marca o botão (ícone de lixeira)
 *      data-vault-confirm-message        texto mostrado no modal
 *      data-vault-confirm-form           id do <form> de exclusão de
 *                                         verdade (só tem o CSRF token,
 *                                         escondido -- ver lista.html.twig),
 *                                         que é o form de fato submetido
 *                                         quando o usuário confirma.
 *
 * Os dois modais (formulário e confirmação) reusam a mesma peça de HTML
 * (#vault-modal-overlay em lista.html.twig) -- só o conteúdo de
 * #vault-modal-body muda, ver abrirModalComConteudo().
 */
(function () {
    'use strict';

    function alternarRevelar(botao) {
        var container = botao.closest('.vault-senha');
        var valor = container ? container.querySelector('[data-vault-password-value]') : null;

        if (!valor) {
            return;
        }

        if (botao.dataset.vaultRevelado === '1') {
            valor.textContent = '••••••••';
            botao.textContent = 'Mostrar';
            botao.dataset.vaultRevelado = '0';
            return;
        }

        botao.disabled = true;
        botao.textContent = 'Carregando…';

        var corpo = new URLSearchParams();
        corpo.set('_csrf_token', botao.dataset.vaultCsrf);

        fetch('/vault/' + encodeURIComponent(botao.dataset.vaultId) + '/revelar', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: corpo.toString(),
        })
            .then(function (resposta) {
                if (resposta.status === 401) {
                    window.location.href = botao.dataset.vaultUrlAuth;
                    return null;
                }
                return resposta.json();
            })
            .then(function (dados) {
                if (!dados) {
                    return;
                }

                if (!dados.success) {
                    valor.textContent = 'Erro ao revelar';
                    botao.textContent = 'Mostrar';
                    return;
                }

                valor.textContent = dados.password;
                botao.textContent = 'Ocultar';
                botao.dataset.vaultRevelado = '1';
            })
            .catch(function () {
                valor.textContent = 'Erro de conexão';
                botao.textContent = 'Mostrar';
            })
            .finally(function () {
                botao.disabled = false;
            });
    }

    function alternarCampoSenha(botao) {
        var campo = document.getElementById(botao.dataset.vaultFormToggle);
        if (!campo) {
            return;
        }

        var revelado = campo.type === 'text';
        campo.type = revelado ? 'password' : 'text';
        botao.textContent = revelado ? 'Mostrar' : 'Ocultar';
    }

    // ---------- modal genérico ----------

    function overlayModal() {
        return document.getElementById('vault-modal-overlay');
    }

    function corpoModal() {
        return document.getElementById('vault-modal-body');
    }

    function fecharModal() {
        var overlay = overlayModal();
        var corpo = corpoModal();
        if (!overlay) {
            return;
        }
        overlay.hidden = true;
        if (corpo) {
            corpo.innerHTML = '';
        }
    }

    function abrirModalComConteudo(titulo, htmlConteudo) {
        var overlay = overlayModal();
        var corpo = corpoModal();
        var tituloEl = document.getElementById('vault-modal-title');
        if (!overlay || !corpo) {
            return;
        }

        if (tituloEl) {
            tituloEl.textContent = titulo || '';
        }
        corpo.innerHTML = htmlConteudo;
        overlay.hidden = false;

        var primeiroCampo = corpo.querySelector('input:not([type="hidden"])');
        if (primeiroCampo) {
            primeiroCampo.focus();
        }
    }

    // ---------- modal de criar/editar (formulário carregado via fetch) ----------

    function extrairDocModal(html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        return doc.querySelector('[data-vault-modal-doc]');
    }

    function abrirModalFormulario(url) {
        fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (resposta) { return resposta.text(); })
            .then(function (html) {
                var conteudo = extrairDocModal(html);
                if (!conteudo) {
                    // Resposta inesperada (ex: redirecionado pro login, ou o HTML
                    // não tem mais o marcador [data-vault-modal-doc]) -- melhor
                    // navegar de verdade do que mostrar um modal vazio/quebrado.
                    // O console.warn fica pra não mascarar silenciosamente um erro
                    // real aqui (já aconteceu de parecer "o modal não faz nada"
                    // quando na real a resposta vinha diferente do esperado).
                    console.warn('Vault: marcador [data-vault-modal-doc] não encontrado na resposta de', url, '-- navegando normalmente.');
                    window.location.href = url;
                    return;
                }
                abrirModalComConteudo(conteudo.dataset.vaultModalTitle, conteudo.innerHTML);
            })
            .catch(function (erro) {
                console.warn('Vault: falha ao buscar', url, 'via fetch -- navegando normalmente.', erro);
                window.location.href = url;
            });
    }

    function enviarFormularioModal(form) {
        var acao = form.getAttribute('action');
        var dados = new FormData(form);
        var botaoSalvar = form.querySelector('button[type="submit"]');

        if (botaoSalvar) {
            botaoSalvar.disabled = true;
        }

        fetch(acao, { method: 'POST', body: dados })
            .then(function (resposta) {
                if (resposta.redirected) {
                    // Controller::novo/editar só redireciona em caso de sucesso
                    // (ver salvarEntradaDoFormulario) -- segue pra lista de verdade.
                    window.location.href = resposta.url;
                    return null;
                }
                return resposta.text();
            })
            .then(function (html) {
                if (html === null) {
                    return;
                }
                // Erro de validação: o Controller re-renderiza o mesmo
                // formulario.html.twig com a mensagem -- troca o conteúdo do
                // modal sem fechar, pro usuário corrigir e reenviar.
                var conteudo = extrairDocModal(html);
                if (conteudo) {
                    abrirModalComConteudo(conteudo.dataset.vaultModalTitle, conteudo.innerHTML);
                }
            })
            .catch(function () {
                if (botaoSalvar) {
                    botaoSalvar.disabled = false;
                }
            });
    }

    // ---------- modal de confirmação (excluir) ----------

    function abrirModalConfirmacao(mensagem, idFormAlvo) {
        var html = ''
            + '<div class="vault-modal-confirm">'
            + '<p>' + mensagem + '</p>'
            + '<div class="vault-modal-confirm-actions">'
            + '<button type="button" class="btn" data-vault-modal-close>Cancelar</button>'
            + '<button type="button" class="btn btn-primary" data-vault-confirm-ok data-vault-confirm-form="' + idFormAlvo + '">Remover</button>'
            + '</div></div>';

        abrirModalComConteudo('Confirmar remoção', html);
    }

    // ---------- delegação de eventos ----------

    document.addEventListener('click', function (evento) {
        var botaoRevelar = evento.target.closest('[data-vault-reveal]');
        if (botaoRevelar) {
            alternarRevelar(botaoRevelar);
            return;
        }

        var botaoToggleForm = evento.target.closest('[data-vault-form-toggle]');
        if (botaoToggleForm) {
            alternarCampoSenha(botaoToggleForm);
            return;
        }

        var gatilhoFormulario = evento.target.closest('[data-vault-modal-url]');
        if (gatilhoFormulario) {
            evento.preventDefault();
            abrirModalFormulario(gatilhoFormulario.dataset.vaultModalUrl || gatilhoFormulario.getAttribute('href'));
            return;
        }

        var gatilhoConfirmacao = evento.target.closest('[data-vault-confirm-trigger]');
        if (gatilhoConfirmacao) {
            evento.preventDefault();
            abrirModalConfirmacao(gatilhoConfirmacao.dataset.vaultConfirmMessage, gatilhoConfirmacao.dataset.vaultConfirmForm);
            return;
        }

        var botaoConfirmarOk = evento.target.closest('[data-vault-confirm-ok]');
        if (botaoConfirmarOk) {
            var formAlvo = document.getElementById(botaoConfirmarOk.dataset.vaultConfirmForm);
            if (formAlvo) {
                formAlvo.submit();
            }
            return;
        }

        var botaoFechar = evento.target.closest('[data-vault-modal-close]');
        if (botaoFechar) {
            fecharModal();
            return;
        }

        // Clique no fundo escurecido (fora do cartão do modal) também fecha.
        if (evento.target.id === 'vault-modal-overlay') {
            fecharModal();
        }
    });

    document.addEventListener('submit', function (evento) {
        var form = evento.target;

        if (form.matches && form.matches('.vault-form') && form.closest('#vault-modal-body')) {
            evento.preventDefault();
            enviarFormularioModal(form);
            return;
        }

        if (form.matches && form.matches('[data-confirm]') && !window.confirm(form.dataset.confirm)) {
            evento.preventDefault();
        }
    });

    document.addEventListener('keydown', function (evento) {
        var overlay = overlayModal();
        if (evento.key === 'Escape' && overlay && !overlay.hidden) {
            fecharModal();
        }
    });
})();
