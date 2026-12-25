<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Policies;

use App\Domains\Takeoff\Models\Drawing;
use App\Domains\Takeoff\Models\DrawingWorkspace;
use App\Models\User;

class DrawingPolicy
{
    public function view(User $user, Drawing $drawing): bool
    {
        return ! $user->isClient() && $user->company_id === $drawing->company_id
            && $user->can('manage_takeoff_workspaces');
    }

    public function create(User $user, DrawingWorkspace $workspace): bool
    {
        return ! $user->isClient() && $user->company_id === $workspace->company_id
            && $user->can('manage_takeoff_workspaces');
    }

    public function retry(User $user, Drawing $drawing): bool
    {
        return $this->view($user, $drawing);
    }
}
