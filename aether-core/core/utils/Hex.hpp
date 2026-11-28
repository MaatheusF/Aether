#pragma once

#include <string>
#include <vector>
#include <cstdint>

namespace Aether::Core::Utils
{
    /**
     * @brief Conversão de/para o formato hex do Postgres para colunas BYTEA
     * (ex: "\xdeadbeef"), usado pelo módulo Vault.
     *
     * O driver (PostgresDriver::queryParams) sempre manda/recebe os
     * parâmetros em formato texto (não binário), então todo valor BYTEA
     * trafega como essa representação hex -- é o formato de saída padrão
     * do Postgres (bytea_output = 'hex') desde a versão 9.0.
     *
     * @see VaultService - grava/lê colunas BYTEA (salt, vmk_*, senha_*)
     */
    class Hex
    {
    public:
        /**
         * @brief Converte bytes crus para o literal "\xHEXHEX..." aceito
         * pelo Postgres como entrada de uma coluna BYTEA.
         */
        static std::string encodeBytea(const std::vector<uint8_t>& dados);

        /**
         * @brief Converte o texto retornado pelo Postgres para uma coluna
         * BYTEA (ex: "\xdeadbeef") de volta para bytes crus.
         * @throws std::invalid_argument se o texto não tiver o prefixo "\x"
         * esperado ou contiver dígitos hex inválidos.
         */
        static std::vector<uint8_t> decodeBytea(const std::string& texto);
    };
}
