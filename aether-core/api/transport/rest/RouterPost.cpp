#include "Router.hpp"

namespace Aether::Api
{
    /**
     * Roteador de requisições POST
     *
     * Routes:
     * - POST /api/vault/users/:id/key -> VaultController::handlePost()
     * - POST /api/vault/users/:id/entries -> VaultController::handlePost()
     *
     * @example
     * @code
     *   if (request.path == "/api/users") {
     *       return m_userController.create(request);
     *   }
     * @endcode
     */
    HttpResponse Router::dispatchPost(const HttpRequest& request)
    {
        if (request.path.find("/api/vault/") == 0)
        {
            return m_vaultController.handlePost(request);
        }

        return notFound();
    }

}