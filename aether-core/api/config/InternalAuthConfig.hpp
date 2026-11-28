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
     * .env).
     *
     * TEMPORÁRIO -- hardcoded por conveniência enquanto se roda só localmente
     * via CLion (evita ter que configurar Environment variables na run
     * config toda hora): se AETHER_INTERNAL_TOKEN não estiver definida no
     * ambiente, cai nesse valor fixo abaixo, que é o mesmo já colocado em
     * CORE_INTERNAL_TOKEN no .env do aether-web. Antes de ir pra produção
     * de verdade (fora do CLion, numa rede que não seja 100% confiável),
     * isso devia voltar a exigir a variável de ambiente e recusar a
     * requisição na ausência dela (fail-closed) -- um valor fixo no código
     * fonte não protege nada se o repositório vazar.
     */
    class InternalAuthConfig
    {
    public:
        static constexpr const char* FALLBACK_TOKEN =
            "71afa085b3cb8ba17385a66f09fb76e1e31466107f9ec9464e87101d285ab936";

        static std::string token()
        {
            const char* valor = std::getenv("AETHER_INTERNAL_TOKEN");
            return (valor != nullptr && valor[0] != '\0') ? std::string(valor) : std::string(FALLBACK_TOKEN);
        }

        /// Sempre true hoje, já que token() nunca volta vazio (ver nota
        /// TEMPORÁRIO acima) -- mantido só pra não mudar a chamada em
        /// VaultController::isAuthorized caso isso volte a ser fail-closed.
        static bool isConfigured()
        {
            return !token().empty();
        }
    };
}
