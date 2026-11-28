#include "VaultService.hpp"

#include "../../../config/VaultDatabaseConfig.hpp"
#include "../../../../core/database/include/ConnectionPool.hpp"
#include "../../../../core/utils/Hex.hpp"

#include <libpq-fe.h>
#include <iostream>
#include <string>

// Implementação do VaultService -- ver VaultService.hpp para a visão geral
// do contrato público. Este arquivo é o único lugar do Core que fala SQL
// com o schema `vault` (tabelas `vault.user_key` e `vault.password_entry`,
// ver aether-core/sql/migrations/001_create_schema_vault.sql para a
// documentação completa de cada coluna).
//
// Padrão repetido em todo método: abre um ConnectionPool/ConnectionHandle
// próprio por chamada (igual aos outros serviços do Core, ex: Poseidon) em
// vez de manter uma conexão persistente -- mais simples, ao custo de abrir
// uma conexão nova a cada requisição HTTP. Se isso virar gargalo de
// performance no futuro, o pool já existe para evoluir para conexões
// reaproveitadas.
//
// Todo parâmetro de query vai via queryParams (prepared statement
// parametrizado, nunca concatenação de string) -- é o que evita SQL
// injection mesmo em campos de texto livre como `titulo`/`busca`.
namespace Aether::Api
{
    namespace
    {
        using Aether::Core::Utils::Hex;

        /**
         * Converte um valor BYTEA retornado pelo Postgres (formato texto,
         * ex: "\xdeadbeef") para bytes crus. Linha/coluna assumidas não-nulas
         * -- o chamador já checou PQgetisnull antes.
         */
        std::vector<uint8_t> readBytea(PGresult* res, int row, int col)
        {
            return Hex::decodeBytea(PQgetvalue(res, row, col));
        }

        /**
         * Converte uma coluna texto (possivelmente NULL) em std::optional<std::string>.
         */
        std::optional<std::string> readNullableText(PGresult* res, int row, int col)
        {
            if (PQgetisnull(res, row, col))
            {
                return std::nullopt;
            }

            return std::string(PQgetvalue(res, row, col));
        }

        /**
         * Monta um VaultEntryDto a partir de uma linha do resultado de
         * listEntries(). A ordem dos índices (0..10) tem que bater
         * exatamente com a ordem das colunas na constante kColunas,
         * definida dentro de VaultService::listEntries -- se a ordem de
         * uma mudar sem mudar a outra, os campos viram silenciosamente
         * (ex: titulo virando usuario_conta) sem nenhum erro de compilação
         * ou de SQL.
         */
        Dto::VaultEntryDto rowToEntryDto(PGresult* res, int row)
        {
            Dto::VaultEntryDto dto;

            dto.id = std::stoll(PQgetvalue(res, row, 0));            // id
            dto.usuarioId = std::stoi(PQgetvalue(res, row, 1));      // user_id
            dto.titulo = PQgetvalue(res, row, 2);                    // title
            dto.usuarioConta = readNullableText(res, row, 3);        // account_username
            dto.emailConta = readNullableText(res, row, 4);          // account_email
            dto.senhaCifrada = readBytea(res, row, 5);                // encrypted_password
            dto.senhaNonce = readBytea(res, row, 6);                  // password_nonce
            dto.senhaTag = readBytea(res, row, 7);                    // password_tag
            dto.algoVersao = static_cast<int16_t>(std::stoi(PQgetvalue(res, row, 8))); // algo_version
            dto.criadoEm = PQgetvalue(res, row, 9);                   // created_at (já formatado em ISO8601, ver to_char no SQL)
            dto.atualizadoEm = PQgetisnull(res, row, 10) ? std::string() : PQgetvalue(res, row, 10); // updated_at (pode ser NULL)

            return dto;
        }
    }

    /**
     * @brief Busca o material de chave (vault.user_key) de um usuário.
     *
     * Chamado pelo VaultController ao tratar GET /api/vault/users/:id/key
     * -- é a primeira coisa que o Web consulta ao abrir a tela de
     * reautenticação da Vault, para saber se o usuário já tem uma Vault
     * inicializada (já existe salt/VMK) ou se é o primeiro acesso dele
     * (nesse caso o Web gera tudo do zero e chama upsertKey).
     *
     * @return std::nullopt tanto em caso de "usuário sem Vault ainda"
     * quanto em caso de erro de conexão/SQL -- o chamador (VaultController)
     * trata os dois como "404: chave ainda não inicializada", já que não
     * há diferença prática de ação para o Web nos dois casos.
     */
    std::optional<Dto::VaultKeyDto> VaultService::getKey(int usuarioId)
    {
        ConnectionPool pool(Vault::VaultDatabaseConfig::connectionString(), 2);
        auto conn = pool.acquire();

        if (!conn)
        {
            std::cout << "[Vault] ERRO: acquire() retornou NULL (getKey)" << std::endl;
            return std::nullopt;
        }

        const std::string usuarioIdStr = std::to_string(usuarioId);
        const char* paramValues[1] = { usuarioIdStr.c_str() };

        // user_id é a chave primária de vault.user_key -- no máximo 1 linha.
        const auto* sql = R"(
            SELECT user_id, salt, wrapped_vmk, vmk_nonce, vmk_tag, algo_version
            FROM vault.user_key
            WHERE user_id = $1::integer
        )";

        PGresult* res = conn->queryParams(sql, 1, paramValues);

        if (!res || PQresultStatus(res) != PGRES_TUPLES_OK)
        {
            std::cout << "[Vault] ERRO ao buscar chave: " << PQerrorMessage(conn->get()) << std::endl;
            if (res) PostgresDriver::freeResult(res);
            return std::nullopt;
        }

        if (PQntuples(res) == 0)
        {
            // Usuário ainda não tem Vault inicializada -- não é um erro.
            PostgresDriver::freeResult(res);
            return std::nullopt;
        }

        Dto::VaultKeyDto dto;
        dto.usuarioId = std::stoi(PQgetvalue(res, 0, 0));   // user_id
        dto.salt = readBytea(res, 0, 1);                     // salt
        dto.vmkCifrada = readBytea(res, 0, 2);                // wrapped_vmk
        dto.vmkNonce = readBytea(res, 0, 3);                  // vmk_nonce
        dto.vmkTag = readBytea(res, 0, 4);                    // vmk_tag
        dto.algoVersao = static_cast<int16_t>(std::stoi(PQgetvalue(res, 0, 5))); // algo_version

        PostgresDriver::freeResult(res);
        return dto;
    }

    /**
     * @brief Cria (primeiro acesso) ou substitui (re-wrap, ex: futura troca
     * de senha de login) o material de chave de um usuário em vault.user_key.
     *
     * Usa INSERT ... ON CONFLICT (user_id) DO UPDATE -- um "upsert" atômico
     * do lado do Postgres, em vez de fazer um SELECT para decidir entre
     * INSERT e UPDATE em duas idas ao banco (o que teria uma janela de
     * corrida entre as duas chamadas). EXCLUDED é a palavra-chave do
     * Postgres que se refere à linha que *tentou* ser inserida, para reusar
     * os mesmos valores dos parâmetros no braço do UPDATE sem repeti-los.
     *
     * Note que updated_at só é tocado no braço UPDATE (fica NULL na
     * primeira inserção) -- combina com o significado documentado da
     * coluna: "última vez que a VMK foi re-embrulhada", não "quando foi
     * criada" (isso já é created_at, com seu próprio DEFAULT now()).
     *
     * @return true se a operação teve sucesso (sempre "sucesso" aqui
     * significa 1 linha afetada, já que é upsert por chave primária).
     */
    bool VaultService::upsertKey(const Dto::VaultKeyDto& chave)
    {
        ConnectionPool pool(Vault::VaultDatabaseConfig::connectionString(), 2);
        auto conn = pool.acquire();

        if (!conn)
        {
            std::cout << "[Vault] ERRO: acquire() retornou NULL (upsertKey)" << std::endl;
            return false;
        }

        const std::string usuarioIdStr = std::to_string(chave.usuarioId);
        // Todo campo BYTEA precisa virar o formato texto "\xHEX..." antes
        // de entrar em queryParams -- ver Hex::encodeBytea e o comentário
        // em Hex.hpp sobre por que o driver só aceita parâmetros em texto.
        const std::string saltHex = Hex::encodeBytea(chave.salt);
        const std::string vmkCifradaHex = Hex::encodeBytea(chave.vmkCifrada);
        const std::string vmkNonceHex = Hex::encodeBytea(chave.vmkNonce);
        const std::string vmkTagHex = Hex::encodeBytea(chave.vmkTag);
        const std::string algoVersaoStr = std::to_string(chave.algoVersao);

        const char* paramValues[6] = {
            usuarioIdStr.c_str(),
            saltHex.c_str(),
            vmkCifradaHex.c_str(),
            vmkNonceHex.c_str(),
            vmkTagHex.c_str(),
            algoVersaoStr.c_str(),
        };

        const auto* sql = R"(
            INSERT INTO vault.user_key
                (user_id, salt, wrapped_vmk, vmk_nonce, vmk_tag, algo_version)
            VALUES
                ($1::integer, $2::bytea, $3::bytea, $4::bytea, $5::bytea, $6::smallint)
            ON CONFLICT (user_id) DO UPDATE SET
                salt = EXCLUDED.salt,
                wrapped_vmk = EXCLUDED.wrapped_vmk,
                vmk_nonce = EXCLUDED.vmk_nonce,
                vmk_tag = EXCLUDED.vmk_tag,
                algo_version = EXCLUDED.algo_version,
                updated_at = now()
        )";

        PGresult* res = conn->queryParams(sql, 6, paramValues);

        if (!res || PQresultStatus(res) != PGRES_COMMAND_OK)
        {
            std::cout << "[Vault] ERRO ao gravar chave: " << PQerrorMessage(conn->get()) << std::endl;
            if (res) PostgresDriver::freeResult(res);
            return false;
        }

        PostgresDriver::freeResult(res);
        return true;
    }

    /**
     * @brief Lista as entradas (vault.password_entry) de um usuário,
     * opcionalmente filtradas por um termo de busca.
     *
     * @param usuarioId Dono das entradas -- toda query aqui é filtrada por
     * esse valor (WHERE user_id = $1), então essa função fisicamente não
     * consegue devolver a entrada de outro usuário: não existe um "if"
     * de autorização para esquecer, a própria query já restringe o
     * universo de linhas possíveis.
     * @param busca Texto a procurar em title/account_username/account_email
     * via ILIKE (case-insensitive, substring, com '%' nas duas pontas).
     * Vazio = lista tudo, sem filtro (ramo "if (busca.empty())" abaixo,
     * que usa uma query sem a cláusula AND/ILIKE em vez de rodar um ILIKE
     * '%%' desnecessário).
     */
    std::vector<Dto::VaultEntryDto> VaultService::listEntries(int usuarioId, const std::string& busca)
    {
        std::vector<Dto::VaultEntryDto> entradas;

        ConnectionPool pool(Vault::VaultDatabaseConfig::connectionString(), 2);
        auto conn = pool.acquire();

        if (!conn)
        {
            std::cout << "[Vault] ERRO: acquire() retornou NULL (listEntries)" << std::endl;
            return entradas;
        }

        const std::string usuarioIdStr = std::to_string(usuarioId);
        // Monta o padrão do ILIKE aqui (não dentro do SQL) porque o '%' é
        // dado, não sintaxe -- ele viaja como parte do valor do parâmetro
        // $2, nunca concatenado na string SQL.
        const std::string buscaLike = "%" + busca + "%";

        // Lista de colunas compartilhada pelos dois ramos (com/sem busca)
        // abaixo -- evita repetir (e poder desalinhar) a mesma lista duas
        // vezes. A ordem aqui tem que bater exatamente com os índices
        // usados em rowToEntryDto() logo no topo deste arquivo.
        //
        // As datas são formatadas em ISO8601 UTC já dentro do Postgres
        // (to_char ... AT TIME ZONE 'UTC') -- evita qualquer ambiguidade
        // de fuso horário ou formato ao converter TIMESTAMPTZ para string
        // em C++; o Core só recebe texto já pronto para ir direto ao JSON.
        constexpr const char* kColunas = R"(
            id, user_id, title, account_username, account_email,
            encrypted_password, password_nonce, password_tag, algo_version,
            to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"'),
            to_char(updated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"')
        )";

        PGresult* res = nullptr;

        if (busca.empty())
        {
            const char* paramValues[1] = { usuarioIdStr.c_str() };

            const std::string sql = std::string("SELECT ") + kColunas +
                " FROM vault.password_entry WHERE user_id = $1::integer ORDER BY title ASC";

            res = conn->queryParams(sql, 1, paramValues);
        }
        else
        {
            const char* paramValues[2] = { usuarioIdStr.c_str(), buscaLike.c_str() };

            // $2 é reusado 3 vezes (title/account_username/account_email)
            // -- é o mesmo valor de busca aplicado aos 3 campos, não 3
            // buscas independentes; basta UM deles bater (OR).
            const std::string sql = std::string("SELECT ") + kColunas +
                " FROM vault.password_entry"
                " WHERE user_id = $1::integer"
                " AND (title ILIKE $2 OR account_username ILIKE $2 OR account_email ILIKE $2)"
                " ORDER BY title ASC";

            res = conn->queryParams(sql, 2, paramValues);
        }

        if (!res || PQresultStatus(res) != PGRES_TUPLES_OK)
        {
            std::cout << "[Vault] ERRO ao listar entradas: " << PQerrorMessage(conn->get()) << std::endl;
            if (res) PostgresDriver::freeResult(res);
            return entradas;
        }

        const int total = PQntuples(res);
        entradas.reserve(total);

        for (int row = 0; row < total; ++row)
        {
            entradas.push_back(rowToEntryDto(res, row));
        }

        PostgresDriver::freeResult(res);
        return entradas;
    }

    /**
     * @brief Cria uma nova entrada (vault.password_entry) para um usuário.
     *
     * entrada.senhaCifrada/senhaNonce/senhaTag já chegam aqui prontos
     * (cifrados pelo Web com a VMK do usuário) -- este método só persiste
     * os bytes, nunca cifra nada.
     *
     * @return id da entrada criada (gerado pelo BIGSERIAL da tabela via
     * RETURNING id), ou std::nullopt em caso de erro de conexão/SQL.
     */
    std::optional<int64_t> VaultService::createEntry(const Dto::VaultEntryDto& entrada)
    {
        ConnectionPool pool(Vault::VaultDatabaseConfig::connectionString(), 2);
        auto conn = pool.acquire();

        if (!conn)
        {
            std::cout << "[Vault] ERRO: acquire() retornou NULL (createEntry)" << std::endl;
            return std::nullopt;
        }

        const std::string usuarioIdStr = std::to_string(entrada.usuarioId);
        const std::string senhaCifradaHex = Hex::encodeBytea(entrada.senhaCifrada);
        const std::string senhaNonceHex = Hex::encodeBytea(entrada.senhaNonce);
        const std::string senhaTagHex = Hex::encodeBytea(entrada.senhaTag);
        const std::string algoVersaoStr = std::to_string(entrada.algoVersao);

        // account_username/account_email são opcionais: paramValues[i] = nullptr
        // vira SQL NULL (é assim que PQexecParams interpreta um ponteiro nulo) --
        // entrada.usuarioConta/emailConta usam std::optional exatamente para
        // modelar essa ausência (ver VaultEntryDto).
        const char* paramValues[8] = {
            usuarioIdStr.c_str(),
            entrada.titulo.c_str(),
            entrada.usuarioConta.has_value() ? entrada.usuarioConta->c_str() : nullptr,
            entrada.emailConta.has_value() ? entrada.emailConta->c_str() : nullptr,
            senhaCifradaHex.c_str(),
            senhaNonceHex.c_str(),
            senhaTagHex.c_str(),
            algoVersaoStr.c_str(),
        };

        const auto* sql = R"(
            INSERT INTO vault.password_entry
                (user_id, title, account_username, account_email, encrypted_password, password_nonce, password_tag, algo_version)
            VALUES
                ($1::integer, $2, $3, $4, $5::bytea, $6::bytea, $7::bytea, $8::smallint)
            RETURNING id
        )";

        PGresult* res = conn->queryParams(sql, 8, paramValues);

        if (!res || PQresultStatus(res) != PGRES_TUPLES_OK || PQntuples(res) == 0)
        {
            std::cout << "[Vault] ERRO ao criar entrada: " << PQerrorMessage(conn->get()) << std::endl;
            if (res) PostgresDriver::freeResult(res);
            return std::nullopt;
        }

        const int64_t novoId = std::stoll(PQgetvalue(res, 0, 0));
        PostgresDriver::freeResult(res);
        return novoId;
    }

    /**
     * @brief Atualiza uma entrada existente.
     *
     * Nota de segurança central deste método: a cláusula WHERE filtra por
     * usuarioId E id ao mesmo tempo (ver SQL abaixo). Isso significa que
     * um usuário malicioso que tente editar a entrada de outro -- mandando
     * um `id` que não é dele, mas autenticado como ele mesmo -- não
     * recebe um erro "403 proibido": a query simplesmente não encontra
     * nenhuma linha que bata as duas condições ao mesmo tempo, então
     * PQcmdTuples() volta "0" e este método devolve false, que o
     * VaultController traduz em "404 não encontrado" -- do ponto de vista
     * de quem ataca, a entrada de outro usuário nem existe.
     *
     * @return true se exatamente uma linha foi afetada (a entrada existia
     * e pertencia a esse usuarioId); false se não existir tal linha, ou em
     * caso de erro de conexão/SQL.
     */
    bool VaultService::updateEntry(int usuarioId, int64_t id, const Dto::VaultEntryDto& entrada)
    {
        ConnectionPool pool(Vault::VaultDatabaseConfig::connectionString(), 2);
        auto conn = pool.acquire();

        if (!conn)
        {
            std::cout << "[Vault] ERRO: acquire() retornou NULL (updateEntry)" << std::endl;
            return false;
        }

        const std::string usuarioIdStr = std::to_string(usuarioId);
        const std::string idStr = std::to_string(id);
        const std::string senhaCifradaHex = Hex::encodeBytea(entrada.senhaCifrada);
        const std::string senhaNonceHex = Hex::encodeBytea(entrada.senhaNonce);
        const std::string senhaTagHex = Hex::encodeBytea(entrada.senhaTag);
        const std::string algoVersaoStr = std::to_string(entrada.algoVersao);

        const char* paramValues[9] = {
            usuarioIdStr.c_str(),
            idStr.c_str(),
            entrada.titulo.c_str(),
            entrada.usuarioConta.has_value() ? entrada.usuarioConta->c_str() : nullptr,
            entrada.emailConta.has_value() ? entrada.emailConta->c_str() : nullptr,
            senhaCifradaHex.c_str(),
            senhaNonceHex.c_str(),
            senhaTagHex.c_str(),
            algoVersaoStr.c_str(),
        };

        // WHERE user_id = $1 AND id = $2: ver nota de segurança no
        // comentário da função acima -- isso é o que garante que um
        // usuário nunca atualiza a entrada de outro, mesmo mandando um id
        // que não é dele.
        const auto* sql = R"(
            UPDATE vault.password_entry SET
                title = $3,
                account_username = $4,
                account_email = $5,
                encrypted_password = $6::bytea,
                password_nonce = $7::bytea,
                password_tag = $8::bytea,
                algo_version = $9::smallint,
                updated_at = now()
            WHERE user_id = $1::integer AND id = $2::bigint
        )";

        PGresult* res = conn->queryParams(sql, 9, paramValues);

        if (!res || PQresultStatus(res) != PGRES_COMMAND_OK)
        {
            std::cout << "[Vault] ERRO ao atualizar entrada: " << PQerrorMessage(conn->get()) << std::endl;
            if (res) PostgresDriver::freeResult(res);
            return false;
        }

        // PQcmdTuples() devolve, como string, quantas linhas o UPDATE
        // afetou -- "0" quando a cláusula WHERE não bateu em nenhuma linha
        // (entrada inexistente OU pertencente a outro usuário).
        const bool afetou = std::string(PQcmdTuples(res)) != "0";
        PostgresDriver::freeResult(res);
        return afetou;
    }

    /**
     * @brief Remove uma entrada.
     *
     * Mesma regra de escopo por usuarioId do updateEntry (ver comentário
     * lá) -- WHERE user_id = $1 AND id = $2 impede remover a entrada de
     * outro usuário.
     *
     * @return true se exatamente uma linha foi removida; false se não
     * existir tal linha, ou em caso de erro de conexão/SQL.
     */
    bool VaultService::deleteEntry(int usuarioId, int64_t id)
    {
        ConnectionPool pool(Vault::VaultDatabaseConfig::connectionString(), 2);
        auto conn = pool.acquire();

        if (!conn)
        {
            std::cout << "[Vault] ERRO: acquire() retornou NULL (deleteEntry)" << std::endl;
            return false;
        }

        const std::string usuarioIdStr = std::to_string(usuarioId);
        const std::string idStr = std::to_string(id);
        const char* paramValues[2] = { usuarioIdStr.c_str(), idStr.c_str() };

        const auto* sql = R"(
            DELETE FROM vault.password_entry
            WHERE user_id = $1::integer AND id = $2::bigint
        )";

        PGresult* res = conn->queryParams(sql, 2, paramValues);

        if (!res || PQresultStatus(res) != PGRES_COMMAND_OK)
        {
            std::cout << "[Vault] ERRO ao remover entrada: " << PQerrorMessage(conn->get()) << std::endl;
            if (res) PostgresDriver::freeResult(res);
            return false;
        }

        const bool afetou = std::string(PQcmdTuples(res)) != "0";
        PostgresDriver::freeResult(res);
        return afetou;
    }
}
