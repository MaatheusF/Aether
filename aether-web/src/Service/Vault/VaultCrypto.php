<?php

namespace App\Service\Vault;

/**
 * Criptografia do módulo Vault: duas camadas de chave.
 *
 *  1) KEK (Key Encryption Key) — derivada da senha de LOGIN do usuário via
 *     Argon2id (sodium_crypto_pwhash). Nunca é persistida; só existe em
 *     memória durante o fluxo de step-up auth (ver VaultController::authSubmit).
 *  2) VMK (Vault Master Key) — 256 bits aleatórios, gerada uma única vez por
 *     usuário, guardada cifrada pela KEK (AES-256-GCM) no Core
 *     (vault.chave_usuario). Cada senha de serviço é cifrada com a VMK, não
 *     direto com a KEK.
 *
 * Por quê duas camadas em vez de cifrar tudo direto com a KEK: se um dia
 * existir uma tela de troca de senha de login, só é preciso re-embrulhar a
 * VMK com a KEK nova (uma operação) — nenhuma entrada da Vault precisa ser
 * re-cifrada. Hoje o Aether não tem troca de senha, então isso é uma trava
 * de segurança para o futuro, não um problema atual.
 *
 * @see VaultController - orquestra o fluxo (nunca guarda a KEK, só a VMK
 * desembrulhada, e só durante a janela de step-up auth)
 * @see VaultApiClient - transporta os blobs cifrados de/para o Core
 */
final class VaultCrypto
{
    private const KEK_BYTES = 32;
    private const VMK_BYTES = 32;
    private const NONCE_BYTES = 12; // recomendado para AES-GCM
    private const TAG_BYTES = 16;

    public function __construct()
    {
        if (!extension_loaded('sodium')) {
            // sodium vem habilitada por padrão desde o PHP 7.2 -- isso só
            // dispara em builds customizados sem a extensão.
            throw new \RuntimeException(
                'A extensao "sodium" do PHP e necessaria para a Vault (derivacao de chave Argon2id).',
            );
        }
    }

    /**
     * Salt usado na derivação da KEK. Tamanho exigido pelo sodium_crypto_pwhash.
     */
    public function gerarSalt(): string
    {
        return random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
    }

    /**
     * Gera uma VMK nova e aleatória (primeiro acesso de um usuário à Vault).
     */
    public function gerarVmk(): string
    {
        return random_bytes(self::VMK_BYTES);
    }

    /**
     * Deriva a KEK a partir da senha de login (texto puro, como chega do
     * formulário de reautenticação) e do salt do usuário.
     *
     * Parâmetros INTERACTIVE do libsodium: ~tempo de login aceitável
     * (não é um hash para guardar — roda a cada reautenticação na Vault).
     */
    public function derivarKek(string $senhaLogin, string $salt): string
    {
        return sodium_crypto_pwhash(
            self::KEK_BYTES,
            $senhaLogin,
            $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13,
        );
    }

    /**
     * Cifra dados (a VMK, ou a senha de uma entrada) com uma chave de 256 bits.
     *
     * @return array{cifrado: string, nonce: string, tag: string} bytes crus (não Base64)
     */
    public function cifrarComChave(string $chave, string $dadosClaros): array
    {
        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';

        $cifrado = openssl_encrypt(
            $dadosClaros,
            'aes-256-gcm',
            $chave,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            self::TAG_BYTES,
        );

        if ($cifrado === false) {
            throw new \RuntimeException('Falha ao cifrar dados da Vault.');
        }

        return ['cifrado' => $cifrado, 'nonce' => $nonce, 'tag' => $tag];
    }

    /**
     * Decifra dados cifrados por cifrarComChave(). Lança se a chave estiver
     * errada ou o dado tiver sido adulterado (GCM é autenticado: qualquer
     * byte alterado faz isso falhar, nunca retorna lixo silenciosamente).
     */
    public function decifrarComChave(string $chave, string $cifrado, string $nonce, string $tag): string
    {
        $claro = openssl_decrypt($cifrado, 'aes-256-gcm', $chave, OPENSSL_RAW_DATA, $nonce, $tag);

        if ($claro === false) {
            throw new \RuntimeException('Falha ao decifrar dados da Vault (chave incorreta ou dado corrompido).');
        }

        return $claro;
    }
}
