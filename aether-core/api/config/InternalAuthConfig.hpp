#pragma once

#include <cstdlib>
#include <string>

namespace Aether::Api
{
    /**
     * @brief Token compartilhado entre Web e Core, exigido nas rotas internas
     * sensíveis da API HTTP do Core (hoje: /api/vault/*).
     *
     * A API do Core hoje não tem autenticação nenhuma -- qualquer requisição
     * que alcance a porta 9001 é atendida. Isso é aceitável para rotas como
     * /api/core/status ou snapshot de câmera, mas não para dados de senhas.
     * Este token NÃO substitui uma rede isolada/firewall (o ideal continua
     * sendo a porta 9001 não ficar exposta pra fora da rede interna) -- é
     * uma segunda camada, simples de implementar agora.
     *
     * Configuração: variável de ambiente AETHER_INTERNAL_TOKEN, igual dos
     * dois lados (Core e Web, onde o Web lê de CORE_INTERNAL_TOKEN no seu
     * .env). Sem a variável definida em produção, o Core recusa TODAS as
     * requisições a /api/vault/* (ver InternalAuthConfig::isConfigured) --
     * fail-closed, não fail-open.
     */
    class InternalAuthConfig
    {
    public:
        static std::string token()
        {
            const char* valor = std::getenv("AETHER_INTERNAL_TOKEN");
            return valor != nullptr ? std::string(valor) : std::string();
        }

        /// true se um token foi configurado (ver nota acima sobre fail-closed).
        static bool isConfigured()
        {
            return !token().empty();
        }
    };
}
