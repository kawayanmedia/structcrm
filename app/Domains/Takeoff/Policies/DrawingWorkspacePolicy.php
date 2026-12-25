<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Policies;

use App\Domains\Takeoff\Models\DrawingWorkspace;
use App\Models\User;

class DrawingWorkspacePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->company_id !== null && ! $user->isClient()
            && $user->can('manage_takeoff_workspaces');
    }

    public function view(User $user, DrawingWorkspace $workspace): bool
    {
        return ! $user->isClient() && $user->company_id === $workspace->company_id
            && $user->can('manage_takeoff_workspaces');
    }

    public function create(User $user): bool
    {
        return $user->company_id !== null && ! $user->isClient()
            && $user->can('manage_takeoff_workspaces');
    }
}
