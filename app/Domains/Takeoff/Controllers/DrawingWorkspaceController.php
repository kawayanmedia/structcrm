<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Controllers;

use App\Domains\Takeoff\Actions\CreateDrawingWorkspaceAction;
use App\Domains\Takeoff\Models\DrawingWorkspace;
use App\Domains\Takeoff\Requests\StoreDrawingWorkspaceRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class DrawingWorkspaceController extends Controller
{
    public function __construct(private readonly CreateDrawingWorkspaceAction $createDrawingWorkspaceAction) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', DrawingWorkspace::class);

        $workspaces = DrawingWorkspace::query()
            ->where('company_id', $request->user()->company_id)
            ->withCount('drawings')
            ->latest()
            ->get();

        return response()->json(['data' => $workspaces]);
    }

    public function store(StoreDrawingWorkspaceRequest $request): JsonResponse
    {
        $workspace = $this->createDrawingWorkspaceAction->execute(
            $request->validated(),
            $request->user()->company_id,
            $request->user()->id,
        );

        return response()->json($workspace, Response::HTTP_CREATED);
    }

    public function show(DrawingWorkspace $workspace): JsonResponse
    {
        $this->authorize('view', $workspace);

        return response()->json($workspace);
    }
}
