<?php

namespace App\Domain\Validation\Library\Learning;

use App\Models\User;

/**
 * Who may manage learning assets (Strategy Library V2). Educational content is house-authored, so
 * only super admins write; everyone reads (published assets are shown to all viewers). Registered as
 * the `manage-learning-assets` gate in DomainServiceProvider; enforced at the route (super-admin
 * middleware) and again in the manager component (defence in depth).
 */
final class LearningAssetPolicy
{
    public function manage(User $user): bool
    {
        return $user->isSuperAdmin();
    }
}
