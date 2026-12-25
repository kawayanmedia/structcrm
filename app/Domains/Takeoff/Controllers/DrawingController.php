<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Controllers;

use App\Domains\Takeoff\Actions\UploadDrawingAction;
use App\Domains\Takeoff\Jobs\ProcessDrawingImport;
use App\Domains\Takeoff\Models\Drawing;
use App\Domains\Takeoff\Models\DrawingWorkspace;
use App\Domains\Takeoff\Requests\ConfirmDrawingUnitsRequest;
use App\Domains\Takeoff\Requests\StoreDrawingRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class DrawingController extends Controller
{
    private const UNIT_LABELS = [
        'in' => 'Inches',
        'ft' => 'Feet',
        'mi' => 'Miles',
        'mm' => 'Millimeters',
        'cm' => 'Centimeters',
        'm' => 'Meters',
        'km' => 'Kilometers',
        'microin' => 'Microinches',
        'mil' => 'Mils',
        'yd' => 'Yards',
        'angstrom' => 'Angstroms',
        'nm' => 'Nanometers',
        'micron' => 'Microns',
        'dm' => 'Decimeters',
        'dam' => 'Decameters',
        'hm' => 'Hectometers',
        'gm' => 'Gigameters',
        'au' => 'Astronomical units',
        'ly' => 'Light years',
        'pc' => 'Parsecs',
    ];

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
        $drawing->setAttribute('inspector_url', route('takeoff-drawings.inspector', $drawing));

        return response()->json($drawing, $drawing->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    public function show(Drawing $drawing): JsonResponse
    {
        $this->authorize('view', $drawing);
        $drawing->setAttribute('inspector_url', route('takeoff-drawings.inspector', $drawing));

        return response()->json($drawing);
    }

    public function confirmUnits(ConfirmDrawingUnitsRequest $request, Drawing $drawing): JsonResponse
    {
        abort_unless(
            $drawing->format === 'dxf' && $drawing->parse_status === Drawing::STATUS_COMPLETE
                && is_array($drawing->metadata['inspection'] ?? null),
            Response::HTTP_CONFLICT,
        );

        $validated = $request->validated();
        $inspection = $drawing->metadata['inspection'];
        $inspection['unit'] = $validated['unit'];
        $inspection['unit_label'] = self::UNIT_LABELS[$validated['unit']] ?? $validated['unit_label'];
        $inspection['metres_per_unit'] = (float) $validated['metres_per_unit'];
        $inspection['unit_confirmed'] = true;
        $inspection['unit_confirmed_at'] = now()->toIso8601String();
        $inspection['warnings'] = array_values(array_filter(
            $inspection['warnings'] ?? [],
            static fn (string $warning): bool => ! str_starts_with($warning, 'Drawing units '),
        ));

        $metadata = $drawing->metadata ?? [];
        $metadata['inspection'] = $inspection;
        $drawing->update(['metadata' => $metadata]);

        return response()->json([
            'drawing_uuid' => $drawing->uuid,
            'revision_number' => $drawing->revision_number,
            'inspection' => $inspection,
        ]);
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

    public function preview(Drawing $drawing): BinaryFileResponse
    {
        $this->authorize('view', $drawing);

        $contentType = [
            'pdf' => 'application/pdf',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
        ][$drawing->format] ?? null;
        abort_unless($contentType !== null, Response::HTTP_NOT_FOUND);

        $disk = Storage::disk($drawing->storage_disk);
        abort_unless($disk->exists($drawing->storage_path), Response::HTTP_NOT_FOUND);

        return response()->file($disk->path($drawing->storage_path), [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'",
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
