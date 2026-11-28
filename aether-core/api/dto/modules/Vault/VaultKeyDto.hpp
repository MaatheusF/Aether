#pragma once

#include <cstdint>
#include <string>
#include <vector>

namespace Aether::Api::Dto
{
    /**
     * @brief Material de chave de um usuário no módulo Vault -- espelha,
     * campo a campo, a tabela `vault.user_key` (ver migration
     * 001_create_schema_vault.sql, que documenta cada coluna em detalhe).
     *
     * Todos os campos binários (salt, vmkCifrada, vmkNonce, vmkTag) são
     * bytes crus aqui -- a conversão de/para Base64 (JSON, ao falar com o
     * Web) e hex BYTEA (texto, ao falar com o Postgres) acontece nas
     * bordas (VaultController e VaultService), não neste DTO. Isso mantém
     * o DTO como um transporte neutro de dados, sem conhecer o formato de
     * nenhum dos dois lados.
     *
     * O Core NUNCA decifra nada disso -- só guarda e devolve os blobs
     * opacos que o Web manda. Só o Web (que é onde a senha de login do
     * usuário chega) sabe derivar a KEK e decifrar a VMK.
     *
     * @see VaultService
     */
    struct VaultKeyDto
    {
        /// FK para aether_core.user_user.id -- dono deste material de chave.
        int usuarioId = 0;

        /// Salt (aleatório, único por usuário) usado para derivar a KEK a
        /// partir da senha de login do usuário via Argon2id (no Web).
        std::vector<uint8_t> salt;

        /// A VMK (Vault Master Key, 256 bits aleatórios) cifrada com a KEK
        /// via AES-256-GCM. É essa VMK -- nunca a KEK -- que cifra cada
        /// senha guardada (ver VaultEntryDto::senhaCifrada), para que uma
        /// futura troca de senha de login só precise re-embrulhar a VMK
        /// uma vez, em vez de recifrar todas as senhas já guardadas.
        std::vector<uint8_t> vmkCifrada;

        /// Nonce/IV de 12 bytes usado na cifragem AES-256-GCM da VMK. Novo
        /// a cada vez que a VMK é re-embrulhada.
        std::vector<uint8_t> vmkNonce;

        /// Tag de autenticação (16 bytes) do AES-256-GCM da VMK -- garante
        /// que vmkCifrada não foi adulterada.
        std::vector<uint8_t> vmkTag;

        /// Versão do esquema de cifragem usado (começa em 1). Permite
        /// trocar o algoritmo no futuro sem quebrar dados já gravados.
        int16_t algoVersao = 1;
    };
}
