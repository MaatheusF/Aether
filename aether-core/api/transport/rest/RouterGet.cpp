#include "Router.hpp"

namespace Aether::Api
{
    /**
     * Roteador de requisições GET
     *
     * Faz roteamento simples por path string matching:
     *
     * Routes:
     * - GET /api/core/status -> StatusController::get()
     * - GET /api/horus/cameras/:channel/snapshot -> CameraController::getSnapshot()
     * - GET /api/vault/users/:id/key -> VaultController::handleGet()
     * - GET /api/vault/users/:id/entries[?busca=x] -> VaultController::handleGet()
     *
     * Para sistemas com muitas rotas, considere usar RouteRegistry
     * que permite registro de rotas de forma centralizada e legível.
     */
    HttpResponse Router::dispatchGet(const HttpRequest& request)
    {
        if (request.path == "/api/core/status")
        {
            return m_statusController.get(request);
        }

        if (request.path.find("/api/horus/cameras/") == 0)
        {
            return m_cameraController.getSnapshot(request);
        }

        if (request.path.find("/api/vault/") == 0)
        {
            return m_vaultController.handleGet(request);
        }

        return notFound();
    }

}