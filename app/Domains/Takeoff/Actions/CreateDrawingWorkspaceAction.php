<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Actions;

use App\Domains\Takeoff\Models\DrawingWorkspace;

final class CreateDrawingWorkspaceAction
{
    /**
     * @param  array{name: string, project_id?: int|null, client_id?: int|null, estimate_id?: int|null}  $data
     */
    public function execute(array $data, int $companyId, int $userId): DrawingWorkspace
    {
        return DrawingWorkspace::create([
            ...$data,
            'company_id' => $companyId,
            'created_by' => $userId,
        ]);
    }
}
