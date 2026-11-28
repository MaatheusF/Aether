#include "Hex.hpp"

#include <stdexcept>

namespace Aether::Core::Utils
{
    namespace
    {
        /**
         * @brief Valor numérico (0-15) de um dígito hexadecimal ASCII.
         * @return -1 se o caractere não for um dígito hex válido
         * (0-9, a-f, A-F) -- usado pelo chamador para detectar entrada
         * corrompida em vez de produzir um byte incorreto silenciosamente.
         */
        int hexDigitValue(char c)
        {
            if (c >= '0' && c <= '9') return c - '0';
            if (c >= 'a' && c <= 'f') return 10 + (c - 'a');
            if (c >= 'A' && c <= 'F') return 10 + (c - 'A');

            return -1;
        }
    }

    /**
     * @brief Converte bytes crus para o literal textual "\xHEXHEX..." que o
     * Postgres aceita como entrada de uma coluna BYTEA.
     *
     * Cada byte vira exatamente 2 dígitos hexadecimais (nibble alto depois
     * nibble baixo), prefixados uma única vez por "\x" -- é o formato de
     * texto padrão do Postgres para bytea (bytea_output = 'hex'), não uma
     * invenção deste projeto.
     */
    std::string Hex::encodeBytea(const std::vector<uint8_t>& dados)
    {
        static constexpr char kDigits[] = "0123456789abcdef";

        std::string saida;
        saida.reserve(2 + dados.size() * 2);
        saida += "\\x";

        for (const uint8_t byte : dados)
        {
            // (byte >> 4) isola os 4 bits mais significativos (nibble
            // alto); (byte & 0x0F) isola os 4 menos significativos (nibble
            // baixo). Cada nibble vale 0-15, que é exatamente o índice
            // válido em kDigits.
            saida += kDigits[(byte >> 4) & 0x0F];
            saida += kDigits[byte & 0x0F];
        }

        return saida;
    }

    /**
     * @brief Converte de volta um valor BYTEA retornado pelo Postgres em
     * formato texto (ex: "\xdeadbeef") para bytes crus.
     *
     * Processo inverso de encodeBytea: confere o prefixo "\x", depois lê
     * os dígitos hex 2 a 2 (cada par = 1 byte), remontando o nibble alto e
     * o nibble baixo com um shift e um OR.
     */
    std::vector<uint8_t> Hex::decodeBytea(const std::string& texto)
    {
        if (texto.size() < 2 || texto[0] != '\\' || texto[1] != 'x')
        {
            throw std::invalid_argument("Valor BYTEA sem o prefixo esperado '\\x'");
        }

        const size_t totalDigitos = texto.size() - 2;
        if (totalDigitos % 2 != 0)
        {
            // Todo byte vira exatamente 2 dígitos hex -- um número ímpar de
            // dígitos significa que o texto está truncado/corrompido.
            throw std::invalid_argument("Valor BYTEA com numero impar de digitos hex");
        }

        std::vector<uint8_t> saida;
        saida.reserve(totalDigitos / 2);

        for (size_t i = 2; i < texto.size(); i += 2)
        {
            const int alto = hexDigitValue(texto[i]);
            const int baixo = hexDigitValue(texto[i + 1]);

            if (alto < 0 || baixo < 0)
            {
                throw std::invalid_argument("Valor BYTEA com digito hex invalido");
            }

            // Reconstrói o byte original: o primeiro dígito do par vale os
            // 4 bits altos (por isso o <<4), o segundo os 4 bits baixos.
            saida.push_back(static_cast<uint8_t>((alto << 4) | baixo));
        }

        return saida;
    }
}
