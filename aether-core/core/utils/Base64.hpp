#pragma once

#include <string>
#include <vector>
#include <cstdint>

namespace Aether::Core::Utils
{
    /**
     * @brief Codificação/decodificação Base64 (RFC 4648, alfabeto padrão com '+'/'/').
     *
     * Usada pelo módulo Vault para transportar dados binários (chaves,
     * nonces, tags de autenticação, texto cifrado) dentro do JSON trocado
     * entre o Web e o Core -- JSON não tem um tipo binário nativo.
     *
     * @see VaultService - consome isso para ir/voltar de BYTEA no Postgres
     */
    class Base64
    {
    public:
        /**
         * @brief Codifica bytes crus para uma string Base64.
         */
        static std::string encode(const std::vector<uint8_t>& dados);

        /**
         * @brief Decodifica uma string Base64 para bytes crus.
         * @throws std::invalid_argument se a entrada não for Base64 válido.
         */
        static std::vector<uint8_t> decode(const std::string& texto);
    };
}
