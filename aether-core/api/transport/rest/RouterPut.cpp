#include "Router.hpp"

namespace Aether::Api
{
    /**
     * Roteador de requisições PUT
     *
     * Routes:
     * - PUT /api/vault/users/:id/entries/:entryId -> VaultController::handlePut()
     *
     * @example
     * @code
     *   if (request.path.find("/api/users/") == 0) {
     *       return m_userController.update(request);
     *   }
     * @endcode
     */
    HttpResponse Router::dispatchPut(const HttpRequest& request)
    {
        if (request.path.find("/api/vault/") == 0)
        {
            return m_vaultController.handlePut(request);
        }

        return notFound();
    }

}