#pragma once

#include "../../../services/modules/Vault/VaultService.hpp"
#include "../../../common/HttpResponse.hpp"
#include "../../../common/HttpRequest.hpp"

#include <cstdint>
#include <optional>
#include <string>

namespace Aether::Api
{
    /**
     * @brief Controller do módulo Vault (senhas guardadas).
     *
     * Rotas (todas exigem o header "X-Aether-Internal-Token", ver
     * InternalAuthConfig -- é o único módulo da API hoje que exige isso,
     * porque é o único que guarda dado sensível de verdade):
     *
     *   GET    /api/vault/users/:id/key               -> getKey
     *   POST   /api/vault/users/:id/key                -> upsertKey
     *   GET    /api/vault/users/:id/entries[?search=x] -> listEntries
     *   POST   /api/vault/users/:id/entries            -> createEntry
     *   PUT    /api/vault/users/:id/entries/:entryId   -> updateEntry
     *   DELETE /api/vault/users/:id/entries/:entryId   -> deleteEntry
     *
     * O Core nunca cifra/decifra nada aqui -- só guarda e devolve os blobs
     * opacos (Base64 no JSON) que o Web manda. Toda query já é escopada por
     * usuarioId, então não existe caminho para um usuário mexer na Vault de
     * outro mesmo adivinhando um id de entrada.
     *
     * @see VaultService
     */
    class VaultController
    {
        public:
            HttpResponse handleGet(const HttpRequest& request);
            HttpResponse handlePost(const HttpRequest& request);
            HttpResponse handlePut(const HttpRequest& request);
            HttpResponse handleDelete(const HttpRequest& request);

        private:
            /// Instância própria do controller -- stateless entre
            /// requisições (toda conexão com o banco é aberta/fechada por
            /// chamada dentro do próprio VaultService, ver nota lá).
            VaultService m_service;

            /**
             * @brief Resultado estruturado de parsePath() -- evita que
             * handleGet/Post/Put/Delete repitam a lógica de extrair
             * usuarioId/entryId/busca do caminho cru da requisição.
             */
            struct ParsedPath
            {
                /// Id do usuário dono do recurso, extraído do segmento
                /// ".../users/{usuarioId}/..." da URL. -1 é só o valor
                /// inicial antes do parsing; parsePath() sempre preenche
                /// com um valor real antes de devolver um resultado válido.
                int usuarioId = -1;

                /// true quando o caminho é ".../key" (operações sobre o
                /// material de chave do usuário).
                bool isKey = false;

                /// true quando o caminho é ".../entries" ou
                /// ".../entries/{entryId}" (operações sobre senhas
                /// guardadas). Mutuamente exclusivo com isKey.
                bool isEntries = false;

                /// true quando o caminho inclui um id de entrada
                /// específico (".../entries/{entryId}") -- distingue
                /// "listar/criar" (hasEntryId = false) de
                /// "atualizar/remover uma entrada específica"
                /// (hasEntryId = true).
                bool hasEntryId = false;

                /// Id da entrada, só válido quando hasEntryId = true.
                int64_t entryId = 0;

                /// Valor de "?search=..." na query string, já decodificado
                /// (ver urlDecode). Vazio quando a query string não traz
                /// esse parâmetro -- único caso em que faz sentido usar é
                /// GET .../entries, mas o parsing não impõe essa regra.
                std::string busca;
            };

            static std::optional<ParsedPath> parsePath(const std::string& pathWithQuery);
            static std::string urlDecode(const std::string& valor);
            static bool isAuthorized(const HttpRequest& request);

            static HttpResponse unauthorized();
            static HttpResponse badRequest(const std::string& mensagem);
            static HttpResponse notFound(const std::string& mensagem);
            static HttpResponse serverError(const std::string& mensagem);
    };
}
