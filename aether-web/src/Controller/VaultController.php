<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\Vault\VaultApiClient;
use App\Service\Vault\VaultCrypto;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Módulo Vault — senhas guardadas, separadas por usuário do Aether.
 *
 * Step-up auth: toda ação aqui (exceto auth/authSubmit) passa primeiro por
 * exigirDesbloqueio() ou vaultDesbloqueada(), que checam se a sessão tem a
 * VMK desembrulhada e ainda dentro da janela de validade (JANELA_SEGUNDOS).
 * Sem isso, mesmo um usuário já logado no Aether cai de volta em
 * /vault/auth -- é essa reautenticação extra que o usuário pediu.
 *
 * A VMK em si (bytes crus da chave, nunca a senha de login) fica só na
 * sessão do servidor (padrão: arquivo em var/sessions) durante a janela --
 * nunca é persistida em lugar nenhum nem volta pro navegador.
 *
 * @see VaultCrypto - deriva a KEK e cifra/decifra com a VMK
 * @see VaultApiClient - única via de acesso ao schema `vault` (via Core)
 */
#[Route('/vault')]
final class VaultController extends AbstractController
{
    private const SESSAO_VMK = 'vault_vmk';
    private const SESSAO_EXPIRA_EM = 'vault_desbloqueado_ate';
    private const JANELA_SEGUNDOS = 600; // 10 minutos de inatividade

    public function __construct(
        private readonly VaultApiClient $api,
        private readonly VaultCrypto $crypto,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
    }

    #[Route('/auth', name: 'app_vault_auth', methods: ['GET'])]
    public function auth(Request $request): Response
    {
        return $this->render('vault/auth.html.twig', [
            'error' => $request->query->get('error'),
            'next' => $request->query->get('next', $this->generateUrl('app_vault')),
        ]);
    }

    #[Route('/auth', name: 'app_vault_auth_submit', methods: ['POST'])]
    public function authSubmit(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalido.');
        }

        $senha = (string) $request->request->get('password');
        $next = (string) $request->request->get('next', $this->generateUrl('app_vault'));

        $user = $this->usuarioAtual();

        if ($senha === '' || !$this->passwordHasher->isPasswordValid($user, $senha)) {
            return $this->redirectToRoute('app_vault_auth', ['error' => 'password', 'next' => $next]);
        }

        $usuarioId = $user->getId();
        $chaveRemota = $this->api->getKey($usuarioId);

        if ($chaveRemota === null) {
            // Primeiro acesso deste usuário à Vault: gera o par salt+VMK e
            // já manda o material embrulhado pro Core.
            $salt = $this->crypto->gerarSalt();
            $vmk = $this->crypto->gerarVmk();
            $kek = $this->crypto->derivarKek($senha, $salt);
            $vmkEmbrulhada = $this->crypto->cifrarComChave($kek, $vmk);

            $ok = $this->api->upsertKey($usuarioId, [
                'salt_b64' => base64_encode($salt),
                'wrapped_vmk_b64' => base64_encode($vmkEmbrulhada['cifrado']),
                'vmk_nonce_b64' => base64_encode($vmkEmbrulhada['nonce']),
                'vmk_tag_b64' => base64_encode($vmkEmbrulhada['tag']),
            ]);

            if (!$ok) {
                return $this->render('vault/auth.html.twig', ['error' => 'core', 'next' => $next]);
            }
        } else {
            $salt = base64_decode($chaveRemota['salt_b64'], true);
            $kek = $this->crypto->derivarKek($senha, $salt);

            try {
                $vmk = $this->crypto->decifrarComChave(
                    $kek,
                    base64_decode($chaveRemota['wrapped_vmk_b64'], true),
                    base64_decode($chaveRemota['vmk_nonce_b64'], true),
                    base64_decode($chaveRemota['vmk_tag_b64'], true),
                );
            } catch (\RuntimeException) {
                // A senha confere no login (Symfony validou acima) mas a VMK
                // não abre com a KEK derivada dela -- só deveria acontecer
                // se a senha de login tiver mudado por fora do fluxo normal
                // (hoje o Aether nem tem tela de troca de senha; ver nota em
                // VaultCrypto sobre por que a chave é em duas camadas).
                return $this->render('vault/auth.html.twig', ['error' => 'key', 'next' => $next]);
            }
        }

        $session = $request->getSession();
        $session->set(self::SESSAO_VMK, $vmk);
        $session->set(self::SESSAO_EXPIRA_EM, time() + self::JANELA_SEGUNDOS);
        $session->migrate(); // novo ID de sessão após uma reautenticação, por boa prática

        return $this->redirect($next);
    }

    #[Route('', name: 'app_vault', methods: ['GET'])]
    public function lista(Request $request): Response
    {
        if ($bloqueio = $this->exigirDesbloqueio($request)) {
            return $bloqueio;
        }

        $busca = trim((string) $request->query->get('search', ''));
        $entradas = $this->api->listEntries($this->usuarioAtual()->getId(), $busca);

        return $this->render('vault/lista.html.twig', [
            'entradas' => $entradas,
            'search' => $busca,
        ]);
    }

    #[Route('/novo', name: 'app_vault_novo', methods: ['GET', 'POST'])]
    public function novo(Request $request): Response
    {
        if ($bloqueio = $this->exigirDesbloqueio($request)) {
            return $bloqueio;
        }

        if ($request->isMethod('POST')) {
            $this->validarCsrfOuFalhar($request);

            $erro = $this->salvarEntradaDoFormulario($request, null);
            if ($erro === null) {
                return $this->redirectToRoute('app_vault');
            }

            return $this->render('vault/formulario.html.twig', [
                'entrada' => null,
                'error' => $erro,
                'valores' => $request->request->all(),
            ]);
        }

        return $this->render('vault/formulario.html.twig', ['entrada' => null, 'error' => null, 'valores' => []]);
    }

    #[Route('/{id<\d+>}/editar', name: 'app_vault_editar', methods: ['GET', 'POST'])]
    public function editar(Request $request, int $id): Response
    {
        if ($bloqueio = $this->exigirDesbloqueio($request)) {
            return $bloqueio;
        }

        $usuarioId = $this->usuarioAtual()->getId();
        $entrada = $this->buscarEntradaOuFalhar($usuarioId, $id);

        if ($request->isMethod('POST')) {
            $this->validarCsrfOuFalhar($request);

            $erro = $this->salvarEntradaDoFormulario($request, $id);
            if ($erro === null) {
                return $this->redirectToRoute('app_vault');
            }

            return $this->render('vault/formulario.html.twig', [
                'entrada' => $entrada,
                'error' => $erro,
                'valores' => $request->request->all(),
            ]);
        }

        return $this->render('vault/formulario.html.twig', [
            'entrada' => $entrada,
            'error' => null,
            // Chaves em inglês, iguais aos campos do form em
            // formulario.html.twig (name="title"/"account_username"/...) e
            // iguais ao payload que vai pro Core -- um único vocabulário em
            // toda a volta do dado, sem tradução no meio do caminho.
            'valores' => [
                'title' => $entrada['title'],
                'account_username' => $entrada['account_username'],
                'account_email' => $entrada['account_email'],
                'password' => $this->decifrarSenhaDaEntrada($request, $entrada),
            ],
        ]);
    }

    #[Route('/{id<\d+>}/excluir', name: 'app_vault_excluir', methods: ['POST'])]
    public function excluir(Request $request, int $id): Response
    {
        if ($bloqueio = $this->exigirDesbloqueio($request)) {
            return $bloqueio;
        }

        $this->validarCsrfOuFalhar($request);

        $this->api->deleteEntry($this->usuarioAtual()->getId(), $id);

        return $this->redirectToRoute('app_vault');
    }

    /**
     * Endpoint AJAX usado pelo botão "mostrar" na lista -- devolve a senha
     * decifrada em JSON. Nunca redireciona (uma tela de login no meio de um
     * fetch() quebraria silenciosamente): se a janela da Vault expirou,
     * responde 401 e o JS do lado do cliente manda o usuário pra /vault/auth.
     */
    #[Route('/{id<\d+>}/revelar', name: 'app_vault_revelar', methods: ['POST'])]
    public function revelar(Request $request, int $id): JsonResponse
    {
        if (!$this->vaultDesbloqueada($request)) {
            return new JsonResponse(['success' => false, 'message' => 'Sessao da Vault expirada.'], 401);
        }

        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['success' => false, 'message' => 'Token CSRF invalido.'], 403);
        }

        try {
            $entrada = $this->buscarEntradaOuFalhar($this->usuarioAtual()->getId(), $id);
            $senha = $this->decifrarSenhaDaEntrada($request, $entrada);
        } catch (NotFoundHttpException) {
            return new JsonResponse(['success' => false, 'message' => 'Entrada nao encontrada.'], 404);
        } catch (\RuntimeException) {
            return new JsonResponse(['success' => false, 'message' => 'Falha ao decifrar a senha.'], 500);
        }

        // Renova a janela a cada uso -- evita expirar no meio de uma sessão
        // de trabalho ativa na tela (olhando várias senhas em sequência).
        $request->getSession()->set(self::SESSAO_EXPIRA_EM, time() + self::JANELA_SEGUNDOS);

        return new JsonResponse(['success' => true, 'password' => $senha]);
    }

    // --- helpers privados ---

    private function usuarioAtual(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            // access_control (security.yaml) já exige ROLE_USER em toda
            // rota -- isso só dispara se a configuração de segurança mudar
            // e deixar de proteger /vault por engano.
            throw $this->createAccessDeniedException('Usuario nao autenticado.');
        }

        return $user;
    }

    private function validarCsrfOuFalhar(Request $request): void
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Token CSRF invalido.');
        }
    }

    private function exigirDesbloqueio(Request $request): ?RedirectResponse
    {
        if ($this->vaultDesbloqueada($request)) {
            return null;
        }

        return $this->redirectToRoute('app_vault_auth', ['next' => $request->getRequestUri()]);
    }

    private function vaultDesbloqueada(Request $request): bool
    {
        $session = $request->getSession();
        $expiraEm = $session->get(self::SESSAO_EXPIRA_EM);

        if (!$session->has(self::SESSAO_VMK) || $expiraEm === null || $expiraEm < time()) {
            $session->remove(self::SESSAO_VMK);
            $session->remove(self::SESSAO_EXPIRA_EM);

            return false;
        }

        return true;
    }

    private function vmkDaSessao(Request $request): string
    {
        return (string) $request->getSession()->get(self::SESSAO_VMK);
    }

    /**
     * @param array<string, mixed> $entrada
     */
    private function decifrarSenhaDaEntrada(Request $request, array $entrada): string
    {
        return $this->crypto->decifrarComChave(
            $this->vmkDaSessao($request),
            base64_decode($entrada['encrypted_password_b64'], true),
            base64_decode($entrada['password_nonce_b64'], true),
            base64_decode($entrada['password_tag_b64'], true),
        );
    }

    /**
     * A API do Core não tem um "GET entrada por id" dedicado -- lista (sem
     * filtro) e procura localmente. Com dezenas de entradas por usuário isso
     * é barato; se a lista crescer muito, vale adicionar essa rota no Core.
     *
     * @return array<string, mixed>
     */
    private function buscarEntradaOuFalhar(int $usuarioId, int $id): array
    {
        foreach ($this->api->listEntries($usuarioId) as $entrada) {
            if ((int) $entrada['id'] === $id) {
                return $entrada;
            }
        }

        throw new NotFoundHttpException('Entrada da Vault nao encontrada.');
    }

    /**
     * Lê o formulário de criar/editar, cifra a senha com a VMK da sessão e
     * manda pro Core. Retorna null em sucesso, ou uma mensagem de erro pro
     * template reexibir o formulário preenchido.
     */
    private function salvarEntradaDoFormulario(Request $request, ?int $idExistente): ?string
    {
        $titulo = trim((string) $request->request->get('title'));
        $usuarioConta = trim((string) $request->request->get('account_username'));
        $emailConta = trim((string) $request->request->get('account_email'));
        $senha = (string) $request->request->get('password');

        if ($titulo === '') {
            return 'Informe um titulo (ex: nome do site ou servico).';
        }

        if ($senha === '') {
            return 'Informe a senha a guardar.';
        }

        $cifra = $this->crypto->cifrarComChave($this->vmkDaSessao($request), $senha);

        // Mesmo vocabulário em inglês do formulário HTML (name="title" etc,
        // lido ali em cima) e do payload que vai pro Core via VaultApiClient
        // -- sem tradução no meio do caminho.
        $payload = [
            'title' => $titulo,
            'account_username' => $usuarioConta !== '' ? $usuarioConta : null,
            'account_email' => $emailConta !== '' ? $emailConta : null,
            'encrypted_password_b64' => base64_encode($cifra['cifrado']),
            'password_nonce_b64' => base64_encode($cifra['nonce']),
            'password_tag_b64' => base64_encode($cifra['tag']),
        ];

        $usuarioId = $this->usuarioAtual()->getId();

        $ok = $idExistente === null
            ? $this->api->createEntry($usuarioId, $payload) !== null
            : $this->api->updateEntry($usuarioId, $idExistente, $payload);

        return $ok ? null : 'Falha ao salvar na Vault (API do Core indisponivel ou recusou a operacao).';
    }
}
