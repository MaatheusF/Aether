#include "VaultController.hpp"
#include "../../../config/InternalAuthConfig.hpp"
#include "../../../../core/utils/Base64.hpp"
#include "../../../../include/external/json.hpp"

#include <algorithm>
#include <cctype>
#include <cstring>

// Implementação do VaultController -- ver VaultController.hpp para a tabela
// de rotas e a visão geral de segurança (header obrigatório, escopo por
// usuarioId). Este arquivo cuida só de HTTP <-> JSON <-> VaultService; a
// lógica de persistência vive inteiramente em VaultService/VaultService.cpp.
namespace Aether::Api
{
    namespace
    {
        using Aether::Core::Utils::Base64;

        constexpr const char* kUsersPrefix = "/api/vault/users/";
        constexpr const char* kEntriesSegment = "entries/";
        constexpr const char* kTokenHeader = "X-Aether-Internal-Token";

        std::string toLowerCopy(const std::string& texto)
        {
            std::string saida = texto;
            std::transform(saida.begin(), saida.end(), saida.begin(),
                [](unsigned char c) { return static_cast<char>(std::tolower(c)); });
            return saida;
        }

        /**
         * Busca um header por nome, ignorando maiúsculas/minúsculas -- o
         * unordered_map de HttpRequest::headers é case-sensitive, e não há
         * garantia de que todo cliente HTTP mande o header com a mesma
         * capitalização usada aqui.
         */
        std::optional<std::string> findHeaderCaseInsensitive(
            const std::unordered_map<std::string, std::string>& headers,
            const std::string& nome)
        {
            const std::string nomeLower = toLowerCopy(nome);

            for (const auto& [chave, valor] : headers)
            {
                if (toLowerCopy(chave) == nomeLower)
                {
                    return valor;
                }
            }

            return std::nullopt;
        }

        /**
         * Monta uma HttpResponse JSON padrão, com os headers comuns a toda
         * resposta deste controller (Content-Type + CORS liberado -- o
         * CORS aqui é seguro porque quem acessa esta API não é o browser
         * do usuário final diretamente, e sim o backend Web, que já
         * valida o token interno antes de repassar qualquer coisa).
         */
        HttpResponse buildJsonResponse(int status, const nlohmann::json& body)
        {
            HttpResponse response;
            response.status = status;
            response.body = body.dump();
            response.headers["Content-Type"] = "application/json";
            response.headers["Access-Control-Allow-Origin"] = "*";
            return response;
        }

        /**
         * Extrai um campo Base64 obrigatório do corpo da requisição (ex:
         * "salt_b64", "encrypted_password_b64") e já devolve os bytes
         * decodificados -- é assim que todo campo binário (chaves, nonces,
         * tags, senha cifrada) entra no Core: nunca como bytes crus no
         * JSON (JSON não tem esse tipo), sempre como texto Base64.
         * @throws std::invalid_argument se o campo faltar, não for string,
         * estiver vazio, ou não for Base64 válido -- os três casos viram
         * "400 Bad Request" para quem chamou (ver blocos try/catch em
         * handlePost/handlePut).
         */
        std::vector<uint8_t> requireBase64Field(const nlohmann::json& body, const std::string& campo)
        {
            if (!body.contains(campo) || !body[campo].is_string() || body[campo].get<std::string>().empty())
            {
                throw std::invalid_argument("Campo obrigatorio ausente ou invalido: " + campo);
            }

            return Base64::decode(body[campo].get<std::string>());
        }

        /**
         * Extrai um campo texto obrigatório e não-vazio (ex: "title").
         * @throws std::invalid_argument nas mesmas condições de requireBase64Field.
         */
        std::string requireStringField(const nlohmann::json& body, const std::string& campo)
        {
            if (!body.contains(campo) || !body[campo].is_string() || body[campo].get<std::string>().empty())
            {
                throw std::invalid_argument("Campo obrigatorio ausente ou invalido: " + campo);
            }

            return body[campo].get<std::string>();
        }

        /**
         * Extrai um campo texto opcional (ex: "account_username", "account_email").
         * Ausente, null ou string vazia viram std::nullopt (ou seja, "campo
         * não informado" e "campo informado como string vazia" são tratados
         * como a mesma coisa) -- só um valor presente E não-string é
         * considerado erro de entrada.
         * @throws std::invalid_argument se o campo existir mas não for string.
         */
        std::optional<std::string> optionalStringField(const nlohmann::json& body, const std::string& campo)
        {
            if (!body.contains(campo) || body[campo].is_null())
            {
                return std::nullopt;
            }

            if (!body[campo].is_string())
            {
                throw std::invalid_argument("Campo invalido: " + campo);
            }

            const std::string valor = body[campo].get<std::string>();
            return valor.empty() ? std::nullopt : std::make_optional(valor);
        }

        /**
         * Lê "algo_version" do corpo, com 1 (versão atual do esquema de
         * cifragem) como padrão quando o campo não vem -- diferente dos
         * outros campos, a ausência aqui nunca é um erro: o Web sempre
         * manda 1 hoje, mas um cliente mais antigo que não conheça o campo
         * ainda consegue gravar uma entrada válida.
         */
        int16_t optionalAlgoVersao(const nlohmann::json& body)
        {
            if (body.contains("algo_version") && body["algo_version"].is_number_integer())
            {
                return static_cast<int16_t>(body["algo_version"].get<int>());
            }

            return 1;
        }

        /**
         * Serializa um VaultEntryDto para o JSON devolvido ao Web (GET
         * .../entries e POST .../entries). Os três campos binários saem
         * como Base64 (sufixo "_b64") -- o espelho exato de
         * requireBase64Field do lado da entrada.
         */
        nlohmann::json entryToJson(const Dto::VaultEntryDto& entrada)
        {
            nlohmann::json j;
            j["id"] = entrada.id;
            j["title"] = entrada.titulo;
            j["account_username"] = entrada.usuarioConta.has_value() ? nlohmann::json(*entrada.usuarioConta) : nlohmann::json(nullptr);
            j["account_email"] = entrada.emailConta.has_value() ? nlohmann::json(*entrada.emailConta) : nlohmann::json(nullptr);
            j["encrypted_password_b64"] = Base64::encode(entrada.senhaCifrada);
            j["password_nonce_b64"] = Base64::encode(entrada.senhaNonce);
            j["password_tag_b64"] = Base64::encode(entrada.senhaTag);
            j["algo_version"] = entrada.algoVersao;
            j["created_at"] = entrada.criadoEm;
            j["updated_at"] = entrada.atualizadoEm;
            return j;
        }
    }

    /**
     * @brief Confere se a requisição carrega o header X-Aether-Internal-Token
     * com o valor esperado (AETHER_INTERNAL_TOKEN no ambiente do Core).
     *
     * Fail-closed por design: sem AETHER_INTERNAL_TOKEN configurado no
     * ambiente do Core, NENHUMA requisição a /api/vault/* é aceita -- mesmo
     * que o header venha vazio dos dois lados (Core sem token configurado
     * E Web sem header mandado), o resultado é "não autorizado", nunca
     * "autorizado por coincidência". Isso evita que "esquecer de
     * configurar a variável de ambiente em produção" vire silenciosamente
     * "Vault sem autenticação nenhuma".
     */
    bool VaultController::isAuthorized(const HttpRequest& request)
    {
        if (!InternalAuthConfig::isConfigured())
        {
            return false;
        }

        const auto headerValor = findHeaderCaseInsensitive(request.headers, kTokenHeader);
        return headerValor.has_value() && *headerValor == InternalAuthConfig::token();
    }

    HttpResponse VaultController::unauthorized()
    {
        return buildJsonResponse(401, { {"success", false}, {"message", "Nao autorizado"} });
    }

    HttpResponse VaultController::badRequest(const std::string& mensagem)
    {
        return buildJsonResponse(400, { {"success", false}, {"message", mensagem} });
    }

    HttpResponse VaultController::notFound(const std::string& mensagem)
    {
        return buildJsonResponse(404, { {"success", false}, {"message", mensagem} });
    }

    HttpResponse VaultController::serverError(const std::string& mensagem)
    {
        return buildJsonResponse(500, { {"success", false}, {"message", mensagem} });
    }

    /**
     * @brief Decodifica percent-encoding de URL (ex: "%20" -> espaço,
     * "+" -> espaço) -- usado só no valor de "busca" da query string
     * (ver parsePath), já que é o único dado que chega via query string
     * neste controller.
     *
     * Implementação manual (sem depender de biblioteca externa) igual ao
     * resto do Core: lê os 2 dígitos hex depois de cada '%' e monta o
     * byte correspondente; se a sequência "%XX" não for hex válido, trata
     * o '%' como caractere literal em vez de falhar a requisição inteira
     * por causa de um parâmetro de busca malformado.
     */
    std::string VaultController::urlDecode(const std::string& valor)
    {
        std::string saida;
        saida.reserve(valor.size());

        for (size_t i = 0; i < valor.size(); ++i)
        {
            if (valor[i] == '%' && i + 2 < valor.size())
            {
                const std::string hex = valor.substr(i + 1, 2);
                try
                {
                    saida += static_cast<char>(std::stoi(hex, nullptr, 16));
                    i += 2;
                    continue;
                }
                catch (const std::exception&)
                {
                    // Sequência "%XX" inválida -- trata o '%' como literal.
                }
            }

            saida += (valor[i] == '+') ? ' ' : valor[i];
        }

        return saida;
    }

    /**
     * @brief Faz o parsing manual do caminho da requisição (o Core não usa
     * um router com parâmetros nomeados, ver nota em Router.hpp) para as
     * rotas deste controller.
     *
     * Formatos aceitos, todos sob o prefixo "/api/vault/users/":
     *   .../{usuarioId}/key                 -> isKey = true
     *   .../{usuarioId}/entries             -> isEntries = true, hasEntryId = false
     *   .../{usuarioId}/entries/{entryId}   -> isEntries = true, hasEntryId = true
     * mais, opcionalmente, "?search=texto" na query string (só faz sentido
     * para GET .../entries, mas o parsing não distingue isso -- fica a
     * cargo de quem usa o resultado).
     *
     * @return std::nullopt se o caminho não bater com nenhum desses
     * formatos, ou se {usuarioId}/{entryId} não forem números válidos --
     * o chamador (handleGet/Post/Put/Delete) trata isso como "400 Bad
     * Request: caminho inválido".
     */
    std::optional<VaultController::ParsedPath> VaultController::parsePath(const std::string& pathWithQuery)
    {
        std::string path = pathWithQuery;
        std::string query;

        // Separa o caminho da query string ANTES de qualquer outro parsing
        // -- tudo que vem depois do '?' é tratado só como possível "busca=...".
        const auto queryPos = path.find('?');
        if (queryPos != std::string::npos)
        {
            query = path.substr(queryPos + 1);
            path = path.substr(0, queryPos);
        }

        const std::string prefix = kUsersPrefix;
        if (path.compare(0, prefix.size(), prefix) != 0)
        {
            return std::nullopt;
        }

        // rest é o que sobra depois do prefixo fixo, ex: "42/key",
        // "42/entries" ou "42/entries/7".
        const std::string rest = path.substr(prefix.size());
        const auto slashPos = rest.find('/');
        if (slashPos == std::string::npos)
        {
            // Sem nenhuma '/' depois do id não há como ser "key" nem
            // "entries" -- caminho incompleto.
            return std::nullopt;
        }

        const std::string usuarioIdStr = rest.substr(0, slashPos);
        const std::string tail = rest.substr(slashPos + 1); // "key" | "entries" | "entries/7"

        ParsedPath result;

        try
        {
            result.usuarioId = std::stoi(usuarioIdStr);
        }
        catch (const std::exception&)
        {
            // usuarioIdStr não é um número válido (ex: vazio, ou contém
            // letras) -- std::stoi lança, capturado aqui para virar
            // "caminho inválido" em vez de propagar a exceção.
            return std::nullopt;
        }

        if (tail == "key")
        {
            result.isKey = true;
        }
        else if (tail == "entries")
        {
            result.isEntries = true;
        }
        else if (tail.compare(0, std::strlen(kEntriesSegment), kEntriesSegment) == 0)
        {
            // tail começa com "entries/" -- o que sobra depois é o id da entrada.
            const std::string entryIdStr = tail.substr(std::strlen(kEntriesSegment));
            try
            {
                result.entryId = std::stoll(entryIdStr);
            }
            catch (const std::exception&)
            {
                return std::nullopt;
            }
            result.isEntries = true;
            result.hasEntryId = true;
        }
        else
        {
            // Nem "key" nem "entries"/"entries/N" -- rota desconhecida.
            return std::nullopt;
        }

        // "search" é o único parâmetro de query suportado; qualquer outra
        // coisa na query string é simplesmente ignorada.
        constexpr const char* kSearchPrefix = "search=";
        if (!query.empty() && query.compare(0, std::strlen(kSearchPrefix), kSearchPrefix) == 0)
        {
            result.busca = urlDecode(query.substr(std::strlen(kSearchPrefix)));
        }

        return result;
    }

    /**
     * @brief GET /api/vault/users/:id/key e GET /api/vault/users/:id/entries[?busca=].
     *
     * Toda rota deste controller começa pelos dois mesmos passos: checar
     * o token interno (isAuthorized) e fazer o parsing do caminho
     * (parsePath) -- se qualquer um falhar, nem chega a tocar o
     * VaultService.
     */
    HttpResponse VaultController::handleGet(const HttpRequest& request)
    {
        if (!isAuthorized(request))
        {
            return unauthorized();
        }

        const auto parsed = parsePath(request.path);
        if (!parsed)
        {
            return badRequest("Caminho invalido");
        }

        if (parsed->isKey)
        {
            const auto chave = m_service.getKey(parsed->usuarioId);
            if (!chave)
            {
                // Tanto "usuário sem Vault ainda" quanto erro de banco
                // chegam aqui como std::nullopt (ver VaultService::getKey)
                // -- do ponto de vista do Web, os dois significam "ainda
                // não há chave para usar", então os 404 é a resposta certa
                // para os dois casos.
                return notFound("Chave da Vault ainda nao inicializada para este usuario");
            }

            nlohmann::json data;
            data["salt_b64"] = Base64::encode(chave->salt);
            data["wrapped_vmk_b64"] = Base64::encode(chave->vmkCifrada);
            data["vmk_nonce_b64"] = Base64::encode(chave->vmkNonce);
            data["vmk_tag_b64"] = Base64::encode(chave->vmkTag);
            data["algo_version"] = chave->algoVersao;

            return buildJsonResponse(200, { {"success", true}, {"data", data} });
        }

        if (parsed->isEntries && !parsed->hasEntryId)
        {
            // Só existe "listar" para entries no GET -- não há uma rota de
            // "buscar 1 entrada por id" porque a tela do Web sempre
            // trabalha com a lista inteira (filtrada ou não) de uma vez.
            const auto entradas = m_service.listEntries(parsed->usuarioId, parsed->busca);

            nlohmann::json data = nlohmann::json::array();
            for (const auto& entrada : entradas)
            {
                data.push_back(entryToJson(entrada));
            }

            return buildJsonResponse(200, { {"success", true}, {"data", data} });
        }

        // Caiu aqui: isEntries && hasEntryId (GET .../entries/{id}), que
        // este controller não implementa -- não há necessidade de ler uma
        // entrada isolada fora do fluxo de edição (que já recebe os dados
        // completos ao listar).
        return badRequest("Caminho invalido");
    }

    /**
     * @brief POST /api/vault/users/:id/key (grava a chave) e
     * POST /api/vault/users/:id/entries (cria uma entrada).
     */
    HttpResponse VaultController::handlePost(const HttpRequest& request)
    {
        if (!isAuthorized(request))
        {
            return unauthorized();
        }

        const auto parsed = parsePath(request.path);
        if (!parsed)
        {
            return badRequest("Caminho invalido");
        }

        nlohmann::json body;
        try
        {
            body = nlohmann::json::parse(request.body);
        }
        catch (const std::exception&)
        {
            return badRequest("JSON invalido no corpo da requisicao");
        }

        if (parsed->isKey)
        {
            try
            {
                // Monta o DTO direto a partir do corpo; qualquer campo
                // ausente/inválido faz requireBase64Field lançar, pego no
                // catch abaixo e traduzido para 400.
                Dto::VaultKeyDto chave;
                chave.usuarioId = parsed->usuarioId;
                chave.salt = requireBase64Field(body, "salt_b64");
                chave.vmkCifrada = requireBase64Field(body, "wrapped_vmk_b64");
                chave.vmkNonce = requireBase64Field(body, "vmk_nonce_b64");
                chave.vmkTag = requireBase64Field(body, "vmk_tag_b64");
                chave.algoVersao = optionalAlgoVersao(body);

                if (!m_service.upsertKey(chave))
                {
                    return serverError("Falha ao gravar a chave da Vault");
                }

                return buildJsonResponse(200, { {"success", true} });
            }
            catch (const std::invalid_argument& e)
            {
                return badRequest(e.what());
            }
        }

        if (parsed->isEntries && !parsed->hasEntryId)
        {
            try
            {
                Dto::VaultEntryDto entrada;
                entrada.usuarioId = parsed->usuarioId;
                entrada.titulo = requireStringField(body, "title");
                entrada.usuarioConta = optionalStringField(body, "account_username");
                entrada.emailConta = optionalStringField(body, "account_email");
                entrada.senhaCifrada = requireBase64Field(body, "encrypted_password_b64");
                entrada.senhaNonce = requireBase64Field(body, "password_nonce_b64");
                entrada.senhaTag = requireBase64Field(body, "password_tag_b64");
                entrada.algoVersao = optionalAlgoVersao(body);

                const auto novoId = m_service.createEntry(entrada);
                if (!novoId)
                {
                    return serverError("Falha ao criar a entrada");
                }

                return buildJsonResponse(201, { {"success", true}, {"data", { {"id", *novoId} }} });
            }
            catch (const std::invalid_argument& e)
            {
                return badRequest(e.what());
            }
        }

        // POST .../entries/{id} não existe (criar sempre gera o id no
        // banco, nunca recebe um id do cliente) -- cai aqui como inválido.
        return badRequest("Caminho invalido");
    }

    /**
     * @brief PUT /api/vault/users/:id/entries/:entryId -- única operação
     * de atualização deste controller (não há PUT para a "key": ela só é
     * criada/re-embrulhada via POST .../key, que já é um upsert).
     */
    HttpResponse VaultController::handlePut(const HttpRequest& request)
    {
        if (!isAuthorized(request))
        {
            return unauthorized();
        }

        const auto parsed = parsePath(request.path);
        if (!parsed || !parsed->isEntries || !parsed->hasEntryId)
        {
            return badRequest("Caminho invalido");
        }

        nlohmann::json body;
        try
        {
            body = nlohmann::json::parse(request.body);
        }
        catch (const std::exception&)
        {
            return badRequest("JSON invalido no corpo da requisicao");
        }

        try
        {
            // PUT é uma substituição completa da entrada: o Web sempre
            // manda todos os campos de novo (inclusive a senha recifrada
            // com um novo nonce, mesmo que o valor da senha não tenha
            // mudado) -- não existe um PATCH parcial aqui.
            Dto::VaultEntryDto entrada;
            entrada.usuarioId = parsed->usuarioId;
            entrada.titulo = requireStringField(body, "title");
            entrada.usuarioConta = optionalStringField(body, "account_username");
            entrada.emailConta = optionalStringField(body, "account_email");
            entrada.senhaCifrada = requireBase64Field(body, "encrypted_password_b64");
            entrada.senhaNonce = requireBase64Field(body, "password_nonce_b64");
            entrada.senhaTag = requireBase64Field(body, "password_tag_b64");
            entrada.algoVersao = optionalAlgoVersao(body);

            if (!m_service.updateEntry(parsed->usuarioId, parsed->entryId, entrada))
            {
                // Cobre tanto "id não existe" quanto "id existe mas é de
                // outro usuário" (ver nota de segurança em
                // VaultService::updateEntry) -- os dois casos viram 404
                // aqui, sem distinção, de propósito.
                return notFound("Entrada nao encontrada");
            }

            return buildJsonResponse(200, { {"success", true} });
        }
        catch (const std::invalid_argument& e)
        {
            return badRequest(e.what());
        }
    }

    /**
     * @brief DELETE /api/vault/users/:id/entries/:entryId.
     */
    HttpResponse VaultController::handleDelete(const HttpRequest& request)
    {
        if (!isAuthorized(request))
        {
            return unauthorized();
        }

        const auto parsed = parsePath(request.path);
        if (!parsed || !parsed->isEntries || !parsed->hasEntryId)
        {
            return badRequest("Caminho invalido");
        }

        if (!m_service.deleteEntry(parsed->usuarioId, parsed->entryId))
        {
            // Mesma lógica de updateEntry: "não existe" e "é de outro
            // usuário" são indistinguíveis para quem chamou, de propósito.
            return notFound("Entrada nao encontrada");
        }

        return buildJsonResponse(200, { {"success", true} });
    }
}
