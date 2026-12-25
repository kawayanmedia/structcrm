<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Controllers;

use App\Domains\Takeoff\Actions\UploadDrawingAction;
use App\Domains\Takeoff\Jobs\ProcessDrawingImport;
use App\Domains\Takeoff\Models\Drawing;
use App\Domains\Takeoff\Models\DrawingWorkspace;
use App\Domains\Takeoff\Requests\StoreDrawingRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class DrawingController extends Controller
{
    public function __construct(private readonly UploadDrawingAction $uploadDrawingAction) {}

    public function index(Request $request, DrawingWorkspace $workspace): JsonResponse
    {
        $this->authorize('view', $workspace);

        $drawings = $workspace->drawings()
            ->where('company_id', $request->user()->company_id)
            ->latest()
            ->paginate(50);

        return response()->json($drawings);
    }

    public function store(StoreDrawingRequest $request, DrawingWorkspace $workspace): JsonResponse
    {
        $drawing = $this->uploadDrawingAction->execute(
            $workspace,
            $request->file('file'),
            $request->validated('title'),
            $request->user()->company_id,
            $request->user()->id,
            $request->validated('drawing_uuid'),
            $request->header('Idempotency-Key'),
        );

        return response()->json($drawing, $drawing->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    public function show(Drawing $drawing): JsonResponse
    {
        $this->authorize('view', $drawing);

        return response()->json($drawing);
    }

    public function download(Drawing $drawing): StreamedResponse
    {
        $this->authorize('view', $drawing);

        $disk = Storage::disk($drawing->storage_disk);
        abort_unless($disk->exists($drawing->storage_path), Response::HTTP_NOT_FOUND);

        return $disk->download($drawing->storage_path, $drawing->original_filename, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function retry(Request $request, Drawing $drawing): JsonResponse
    {
        $this->authorize('retry', $drawing);

        if ($drawing->format !== 'dxf' || $drawing->parse_status !== Drawing::STATUS_FAILED) {
            throw new ConflictHttpException('Only failed DXF imports can be retried.');
        }

        $drawing->update([
            'parse_status' => Drawing::STATUS_QUEUED,
            'parse_progress' => 0,
            'parse_error' => null,
        ]);

        try {
            ProcessDrawingImport::dispatch($drawing->id, $request->user()->company_id)->onQueue('cad-parsing');
        } catch (\Throwable) {
            $drawing->update([
                'parse_status' => Drawing::STATUS_FAILED,
                'parse_progress' => 100,
                'parse_error' => 'The original was saved but could not be queued. Retry the import.',
            ]);
        }

        return response()->json($drawing->refresh());
    }
}
