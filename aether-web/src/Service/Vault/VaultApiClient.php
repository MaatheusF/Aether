<?php

namespace App\Service\Vault;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Único ponto de contato do Web com o módulo Vault do Core (API HTTP,
 * porta 9001). O Web nunca toca o schema `vault` do Postgres via Doctrine —
 * tudo passa por aqui, como pedido: o Core é a única porta de entrada para
 * esse dado.
 *
 * Nunca cifra/decifra nada -- só transporta os blobs opacos (Base64) que
 * VaultCrypto produz/consome. Toda chamada inclui o token interno exigido
 * pelo Core em /api/vault/* (ver InternalAuthConfig no aether-core).
 *
 * @see VaultCrypto
 * @see VaultController
 */
final class VaultApiClient
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly string $baseUrl,
        private readonly string $internalToken,
    ) {
    }

    /**
     * @return array{salt_b64: string, wrapped_vmk_b64: string, vmk_nonce_b64: string, vmk_tag_b64: string, algo_version: int}|null
     * null quando o usuário ainda não tem uma Vault inicializada (404 do Core).
     */
    public function getKey(int $usuarioId): ?array
    {
        $resposta = $this->request('GET', "/api/vault/users/{$usuarioId}/key");

        return $resposta['status'] === 200 ? ($resposta['data']['data'] ?? null) : null;
    }

    /**
     * @param array{salt_b64: string, wrapped_vmk_b64: string, vmk_nonce_b64: string, vmk_tag_b64: string} $payload
     */
    public function upsertKey(int $usuarioId, array $payload): bool
    {
        $resposta = $this->request('POST', "/api/vault/users/{$usuarioId}/key", $payload);

        return $resposta['status'] === 200;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listEntries(int $usuarioId, string $busca = ''): array
    {
        $path = "/api/vault/users/{$usuarioId}/entries";
        if ($busca !== '') {
            $path .= '?search=' . rawurlencode($busca);
        }

        $resposta = $this->request('GET', $path);

        return $resposta['status'] === 200 ? ($resposta['data']['data'] ?? []) : [];
    }

    /**
     * @param array{title: string, account_username: ?string, account_email: ?string, encrypted_password_b64: string, password_nonce_b64: string, password_tag_b64: string} $payload
     * @return int|null id da entrada criada, ou null em caso de falha
     */
    public function createEntry(int $usuarioId, array $payload): ?int
    {
        $resposta = $this->request('POST', "/api/vault/users/{$usuarioId}/entries", $payload);

        return $resposta['status'] === 201 ? ($resposta['data']['data']['id'] ?? null) : null;
    }

    public function updateEntry(int $usuarioId, int $id, array $payload): bool
    {
        $resposta = $this->request('PUT', "/api/vault/users/{$usuarioId}/entries/{$id}", $payload);

        return $resposta['status'] === 200;
    }

    public function deleteEntry(int $usuarioId, int $id): bool
    {
        $resposta = $this->request('DELETE', "/api/vault/users/{$usuarioId}/entries/{$id}");

        return $resposta['status'] === 200;
    }

    /**
     * @return array{status: int, data: array<string, mixed>}
     */
    private function request(string $method, string $path, ?array $jsonBody = null): array
    {
        try {
            $response = $this->httpClient->request($method, $this->baseUrl . $path, [
                'headers' => [
                    'X-Aether-Internal-Token' => $this->internalToken,
                ],
                'json' => $jsonBody,
                'timeout' => 5,
            ]);

            $status = $response->getStatusCode();

            // getContent(false): não lança em 4xx/5xx -- o status já diz o
            // que aconteceu, e o corpo (quando é JSON válido) ainda ajuda a
            // registrar a mensagem de erro que o Core mandou.
            $content = $response->getContent(false);
            $data = [];

            if ($content !== '') {
                $decoded = json_decode($content, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }

            if ($status >= 400) {
                $this->logger->warning('[Vault] API do Core respondeu com erro', [
                    'method' => $method,
                    'path' => $path,
                    'status' => $status,
                    'message' => $data['message'] ?? null,
                ]);
            }

            return ['status' => $status, 'data' => $data];
        } catch (ExceptionInterface $e) {
            // Falha de transporte (Core offline, timeout, DNS, etc) -- trata
            // como "não disponível" em vez de deixar a exceção subir e
            // quebrar a tela com um 500 cru.
            $this->logger->error('[Vault] Falha ao chamar a API do Core: {erro}', [
                'erro' => $e->getMessage(),
                'method' => $method,
                'path' => $path,
            ]);

            return ['status' => 503, 'data' => []];
        }
    }
}
