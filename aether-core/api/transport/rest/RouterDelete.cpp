#include "Router.hpp"

namespace Aether::Api
{
    /**
     * Roterador de requisições DELETE
     *
     * Routes:
     * - DELETE /api/vault/users/:id/entries/:entryId -> VaultController::handleDelete()
     *
     * @example
     * @code
     *   if (request.path.find("/api/users/") == 0) {
     *       return m_userController.delete_(request);
     *   }
     * @endcode
     */
    HttpResponse Router::dispatchDelete(const HttpRequest& request)
    {
        if (request.path.find("/api/vault/") == 0)
        {
            return m_vaultController.handleDelete(request);
        }

        return notFound();
    }

}