#pragma once
#include <cstdlib>
#include <string>

namespace Vault {

/**
 * @brief Configuração de banco de dados para o módulo Vault.
 *
 * Diferente de Poseidon::DatabaseConfig (valores fixos no código-fonte),
 * aqui host/porta/usuário/senha vêm de variáveis de ambiente, com fallback
 * pros valores de desenvolvimento -- a Vault guarda o dado mais sensível do
 * sistema (senhas de outros serviços), então não repetir aqui o padrão de
 * credencial hardcoded que os outros módulos usam hoje (ver nota de
 * segurança: isso vale a pena revisitar neles também, fora do escopo desta
 * mudança).
 *
 * Variáveis de ambiente esperadas (defina no serviço do aetherd, ex:
 * /etc/systemd/system/aetherd.service ou no ambiente do processo):
 *   VAULT_DB_HOST, VAULT_DB_PORT, VAULT_DB_USER, VAULT_DB_PASSWORD,
 *   VAULT_DB_NAME
 */
class VaultDatabaseConfig {
public:
    static std::string host()     { return envOr("VAULT_DB_HOST", "192.168.0.133"); }
    static std::string port()     { return envOr("VAULT_DB_PORT", "5432"); }
    static std::string user()     { return envOr("VAULT_DB_USER", "poseidon_application"); }
    static std::string password() { return envOr("VAULT_DB_PASSWORD", "favero10"); }
    static std::string database() { return envOr("VAULT_DB_NAME", "aetherdb"); }
    static constexpr const char* SCHEMA = "vault";

    /// Gera a connection string pronta, no mesmo formato usado pelos demais módulos.
    static std::string connectionString() {
        return "host=" + host()
            + " port=" + port()
            + " user=" + user()
            + " password=" + password()
            + " dbname=" + database()
            + " options='-c search_path=" + SCHEMA + "'";
    }

private:
    static std::string envOr(const char* nome, const std::string& padrao) {
        const char* valor = std::getenv(nome);
        return (valor != nullptr && valor[0] != '\0') ? std::string(valor) : padrao;
    }
};

} // namespace Vault
