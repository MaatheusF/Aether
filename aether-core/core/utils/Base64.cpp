#include "Base64.hpp"

#include <array>
#include <stdexcept>

namespace Aether::Core::Utils
{
    namespace
    {
        // Alfabeto padrão do RFC 4648 ("Base64 básico"), não o variante
        // "URL-safe" (que trocaria '+'/'/' por '-'/'_'). Precisa ser
        // exatamente este porque é o mesmo alfabeto usado pela função
        // base64_encode()/base64_decode() do PHP no lado Web (VaultCrypto) --
        // os dois lados têm que concordar byte a byte.
        constexpr char kAlphabet[] =
            "ABCDEFGHIJKLMNOPQRSTUVWXYZ"
            "abcdefghijklmnopqrstuvwxyz"
            "0123456789+/";

        /**
         * Tabela reversa (byte ASCII -> valor 0-63), construída uma única
         * vez. 255 marca um caractere que não faz parte do alfabeto Base64.
         *
         * Por que uma tabela e não uma busca linear em kAlphabet: decode()
         * roda para cada byte de entrada, então isso transforma um "achar a
         * posição no alfabeto" (até 64 comparações) em um acesso O(1) por
         * índice -- relevante porque esse código roda por requisição HTTP.
         */
        std::array<uint8_t, 256> buildDecodeTable()
        {
            std::array<uint8_t, 256> table{};
            table.fill(255);

            for (int i = 0; i < 64; ++i)
            {
                table[static_cast<unsigned char>(kAlphabet[i])] = static_cast<uint8_t>(i);
            }

            return table;
        }
    }

    /**
     * @brief Codifica bytes crus em texto Base64.
     *
     * Base64 trabalha em grupos de 3 bytes de entrada -> 4 caracteres de
     * saída: 3 bytes = 24 bits = exatamente 4 "dígitos" de 6 bits cada, e
     * cada dígito vira um caractere de kAlphabet. O laço principal processa
     * a entrada 3 bytes por vez; o que sobra no final (0, 1 ou 2 bytes) é
     * tratado separadamente logo abaixo, completando com '=' (padding) até
     * fechar múltiplo de 4 caracteres -- é assim que um decodificador sabe
     * quantos bytes de "lixo" (zeros de preenchimento) ignorar no final.
     */
    std::string Base64::encode(const std::vector<uint8_t>& dados)
    {
        std::string saida;
        // Toda saída Base64 tem tamanho múltiplo de 4; essa conta arredonda
        // o total de bytes de entrada para cima em grupos de 3 (daí o +2)
        // e multiplica por 4/3 para reservar a string de uma vez, evitando
        // realocações a cada 3 bytes processados.
        saida.reserve(((dados.size() + 2) / 3) * 4);

        size_t i = 0;
        while (i + 3 <= dados.size())
        {
            // Empacota 3 bytes (24 bits) num único inteiro para poder
            // fatiar em 4 pedaços de 6 bits com shifts/máscaras.
            const uint32_t bloco =
                (static_cast<uint32_t>(dados[i]) << 16) |
                (static_cast<uint32_t>(dados[i + 1]) << 8) |
                static_cast<uint32_t>(dados[i + 2]);

            // Cada >> isola um grupo de 6 bits diferente do bloco de 24
            // bits (bits 23-18, 17-12, 11-6, 5-0); 0x3F = 0b111111 mascara
            // qualquer bit fora desses 6.
            saida += kAlphabet[(bloco >> 18) & 0x3F];
            saida += kAlphabet[(bloco >> 12) & 0x3F];
            saida += kAlphabet[(bloco >> 6) & 0x3F];
            saida += kAlphabet[bloco & 0x3F];

            i += 3;
        }

        // Bytes finais que não completam um grupo de 3 -- precisam de
        // padding ('=') para a saída ficar múltiplo de 4. Os bits que
        // faltariam para completar o bloco de 24 bits são tratados como 0
        // (daí só dar shift, sem OR com nada no lugar deles).
        const size_t restante = dados.size() - i;
        if (restante == 1)
        {
            // 1 byte de entrada = 8 bits reais -> só os 2 primeiros
            // "dígitos" de 6 bits carregam dado de verdade; os outros 2
            // caracteres de saída viram '='.
            const uint32_t bloco = static_cast<uint32_t>(dados[i]) << 16;
            saida += kAlphabet[(bloco >> 18) & 0x3F];
            saida += kAlphabet[(bloco >> 12) & 0x3F];
            saida += '=';
            saida += '=';
        }
        else if (restante == 2)
        {
            // 2 bytes de entrada = 16 bits reais -> os 3 primeiros
            // "dígitos" carregam dado; o último caractere vira '='.
            const uint32_t bloco =
                (static_cast<uint32_t>(dados[i]) << 16) |
                (static_cast<uint32_t>(dados[i + 1]) << 8);

            saida += kAlphabet[(bloco >> 18) & 0x3F];
            saida += kAlphabet[(bloco >> 12) & 0x3F];
            saida += kAlphabet[(bloco >> 6) & 0x3F];
            saida += '=';
        }

        return saida;
    }

    /**
     * @brief Decodifica texto Base64 de volta para bytes crus.
     *
     * Processo inverso do encode: cada caractere de entrada vale 6 bits.
     * Em vez de montar blocos de 4 em 4 caracteres explicitamente, usa um
     * acumulador de bits (bitsAcumulados/acumulador) que vai enchendo 6
     * bits por caractere lido e "descarrega" 8 bits (1 byte) assim que tem
     * o suficiente -- é uma forma mais simples de lidar com entradas de
     * tamanho arbitrário (inclusive sem padding "=" correto) sem precisar
     * tratar separadamente o resto da divisão por 4.
     */
    std::vector<uint8_t> Base64::decode(const std::string& texto)
    {
        static const std::array<uint8_t, 256> kDecodeTable = buildDecodeTable();

        // Remove padding ('=') do final antes de processar -- simplifica a
        // contagem de bytes válidos sem afetar o conteúdo decodificado.
        size_t tamanhoUtil = texto.size();
        while (tamanhoUtil > 0 && texto[tamanhoUtil - 1] == '=')
        {
            --tamanhoUtil;
        }

        std::vector<uint8_t> saida;
        // Cada 4 caracteres de entrada rendem no máximo 3 bytes de saída;
        // o "+3" cobre a sobra de um grupo incompleto no final.
        saida.reserve((tamanhoUtil / 4) * 3 + 3);

        uint32_t acumulador = 0;
        int bitsAcumulados = 0;

        for (size_t i = 0; i < tamanhoUtil; ++i)
        {
            const unsigned char c = static_cast<unsigned char>(texto[i]);
            const uint8_t valor = kDecodeTable[c];

            if (valor == 255)
            {
                // Espaços/quebras de linha são tolerados (alguns clientes
                // formatam Base64 em múltiplas linhas); qualquer outro
                // caractere fora do alfabeto é um erro de entrada.
                if (c == '\n' || c == '\r' || c == ' ' || c == '\t')
                {
                    continue;
                }

                throw std::invalid_argument("Base64 invalido: caractere fora do alfabeto");
            }

            // Empilha mais 6 bits de dado na extremidade baixa do
            // acumulador, "empurrando" os bits já existentes para cima.
            acumulador = (acumulador << 6) | valor;
            bitsAcumulados += 6;

            // Assim que há 8 bits ou mais acumulados, um byte inteiro já
            // pode ser extraído: desce bitsAcumulados para o que sobrar
            // (0-5 bits, que ficam esperando o próximo caractere) e lê os
            // 8 bits mais significativos restantes como o byte de saída.
            if (bitsAcumulados >= 8)
            {
                bitsAcumulados -= 8;
                saida.push_back(static_cast<uint8_t>((acumulador >> bitsAcumulados) & 0xFF));
            }
        }

        return saida;
    }
}
