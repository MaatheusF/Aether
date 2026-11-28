#pragma once

#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace Aether::Api::Dto
{
    /**
     * @brief Uma entrada (senha guardada) do módulo Vault -- espelha,
     * campo a campo, a tabela `vault.password_entry` (ver migration
     * 001_create_schema_vault.sql, que documenta cada coluna em detalhe).
     *
     * titulo/usuarioConta/emailConta ficam em texto puro de propósito (ver
     * nota em VaultService::listEntries) -- só a senha em si
     * (senhaCifrada) é, de fato, segredo e viaja cifrada ponta a ponta.
     *
     * @see VaultService
     */
    struct VaultEntryDto
    {
        /// Identificador da entrada (chave primária), usado na URL/API
        /// (ex: /api/vault/users/:usuarioId/entries/:id).
        int64_t id = 0;

        /// FK para aether_core.user_user.id -- dono desta senha guardada.
        /// Toda operação do VaultService é escopada por esse campo, então
        /// um usuário nunca enxerga nem altera a entrada de outro.
        int usuarioId = 0;

        /// Nome/identificação do serviço ou site guardado (ex: "Gmail
        /// pessoal"). Texto puro -- entra na busca por substring.
        std::string titulo;

        /// Usuário/login da conta no serviço guardado. Texto puro (não é
        /// segredo por si só) -- entra na busca. Ausente = não informado.
        std::optional<std::string> usuarioConta;

        /// E-mail vinculado à conta no serviço guardado. Texto puro --
        /// entra na busca. Ausente = não informado.
        std::optional<std::string> emailConta;

        /// A senha em si, cifrada com a VMK do usuário via AES-256-GCM.
        /// Nunca trafega nem é gravada em claro em nenhum ponto do Core.
        std::vector<uint8_t> senhaCifrada;

        /// Nonce/IV de 12 bytes usado na cifragem AES-256-GCM desta senha.
        /// Novo a cada vez que a senha é criada ou editada.
        std::vector<uint8_t> senhaNonce;

        /// Tag de autenticação (16 bytes) do AES-256-GCM desta senha --
        /// garante que senhaCifrada não foi adulterada.
        std::vector<uint8_t> senhaTag;

        /// Versão do esquema de cifragem usado para esta senha (começa em
        /// 1). Permite trocar o algoritmo no futuro sem quebrar dados já
        /// gravados.
        int16_t algoVersao = 1;

        /// Data/hora de criação, ISO8601 UTC, já formatado pelo Postgres
        /// (to_char) dentro de VaultService::listEntries -- evita lidar
        /// com fuso/formatos de timestamp aqui em C++.
        std::string criadoEm;

        /// Data/hora da última edição, mesmo formato de criadoEm. Vem
        /// vazio ("") se a entrada nunca foi editada (updated_at é NULL
        /// no banco).
        std::string atualizadoEm;
    };
}
