#pragma once

#include "../../../dto/modules/Vault/VaultKeyDto.hpp"
#include "../../../dto/modules/Vault/VaultEntryDto.hpp"

#include <optional>
#include <string>
#include <vector>

namespace Aether::Api
{
    /**
     * @brief Service do VaultController -- único ponto que toca o schema
     * `vault` no Postgres.
     *
     * Trabalha só com bytes crus (std::vector<uint8_t>) para os campos
     * cifrados -- nunca decifra nada. A cifragem/decifragem em si acontece
     * inteiramente no Web (é lá que a senha de login do usuário chega); o
     * Core só guarda e devolve os blobs opacos que o Web manda.
     *
     * @see VaultController
     * @see VaultDatabaseConfig
     */
    class VaultService
    {
    public:
        /**
         * @brief Busca o material de chave de um usuário.
         * @return std::nullopt se o usuário ainda não tem uma Vault inicializada.
         */
        std::optional<Dto::VaultKeyDto> getKey(int usuarioId);

        /**
         * @brief Cria (primeira vez) ou substitui (re-wrap futuro, ex: troca
         * de senha de login) o material de chave de um usuário.
         * @return true se a operação teve sucesso.
         */
        bool upsertKey(const Dto::VaultKeyDto& chave);

        /**
         * @brief Lista as entradas de um usuário, opcionalmente filtradas.
         * @param busca Texto a procurar em titulo/usuario_conta/email_conta
         * (case-insensitive, substring). Vazio = lista tudo.
         */
        std::vector<Dto::VaultEntryDto> listEntries(int usuarioId, const std::string& busca);

        /**
         * @brief Cria uma nova entrada.
         * @return id da entrada criada, ou std::nullopt em caso de erro.
         */
        std::optional<int64_t> createEntry(const Dto::VaultEntryDto& entrada);

        /**
         * @brief Atualiza uma entrada existente (sempre escopada por usuarioId,
         * então um usuário nunca consegue editar a entrada de outro mesmo
         * adivinhando o id).
         * @return true se alguma linha foi afetada (ou seja, a entrada existia
         * e pertencia a esse usuário).
         */
        bool updateEntry(int usuarioId, int64_t id, const Dto::VaultEntryDto& entrada);

        /**
         * @brief Remove uma entrada (mesma regra de escopo por usuarioId do updateEntry).
         * @return true se alguma linha foi removida.
         */
        bool deleteEntry(int usuarioId, int64_t id);
    };
}
