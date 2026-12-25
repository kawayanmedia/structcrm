<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Actions;

use App\Domains\Takeoff\Jobs\ProcessDrawingImport;
use App\Domains\Takeoff\Models\Drawing;
use App\Domains\Takeoff\Models\DrawingWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final class UploadDrawingAction
{
    public function execute(
        DrawingWorkspace $workspace,
        UploadedFile $file,
        string $title,
        int $companyId,
        int $userId,
        ?string $drawingUuid = null,
        ?string $idempotencyKey = null,
    ): Drawing {
        $checksum = hash_file('sha256', $file->getRealPath());
        if (! is_string($checksum)) {
            throw new \RuntimeException('The uploaded file could not be verified.');
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $format = $extension;
        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: 'application/octet-stream';
        $formatVersion = $this->pdfVersion($file, $format);
        $idempotencyHash = $idempotencyKey === null ? null : hash('sha256', $idempotencyKey);
        $storagePath = null;

        try {
            $drawing = DB::transaction(function () use (
                $workspace,
                $file,
                $title,
                $companyId,
                $userId,
                $drawingUuid,
                $checksum,
                $extension,
                $format,
                $formatVersion,
                $mimeType,
                $idempotencyHash,
                &$storagePath,
            ): Drawing {
                $workspace = DrawingWorkspace::query()
                    ->where('company_id', $companyId)
                    ->lockForUpdate()
                    ->findOrFail($workspace->id);

                if ($idempotencyHash !== null) {
                    $existing = Drawing::query()
                        ->where('workspace_id', $workspace->id)
                        ->where('idempotency_key', $idempotencyHash)
                        ->first();

                    if ($existing) {
                        if (! hash_equals($existing->checksum, $checksum)) {
                            throw new ConflictHttpException('This idempotency key was already used for a different file.');
                        }

                        return $existing;
                    }
                }

                $previous = null;
                if ($drawingUuid !== null) {
                    $previous = Drawing::query()
                        ->where('workspace_id', $workspace->id)
                        ->where('drawing_group_uuid', $drawingUuid)
                        ->orderByDesc('revision_number')
                        ->lockForUpdate()
                        ->firstOrFail();
                }

                $groupUuid = $previous?->drawing_group_uuid ?? (string) Str::uuid();
                $revisionNumber = $previous === null ? 1 : $previous->revision_number + 1;
                $storagePath = $file->storeAs(
                    'takeoff/'.$companyId.'/'.$workspace->uuid.'/'.$groupUuid.'/revision-'.$revisionNumber,
                    (string) Str::uuid().'.'.$extension,
                    'local',
                );

                if (! is_string($storagePath)) {
                    throw new \RuntimeException('The original drawing could not be saved.');
                }

                $storedChecksum = hash_file('sha256', Storage::disk('local')->path($storagePath));
                if (! is_string($storedChecksum) || ! hash_equals($checksum, $storedChecksum)) {
                    throw new \RuntimeException('The stored drawing failed its integrity check.');
                }

                $isDxf = $format === 'dxf';
                $drawing = Drawing::create([
                    'company_id' => $companyId,
                    'workspace_id' => $workspace->id,
                    'uploaded_by' => $userId,
                    'drawing_group_uuid' => $groupUuid,
                    'revision_number' => $revisionNumber,
                    'previous_revision_id' => $previous?->id,
                    'title' => $previous?->title ?? $title,
                    'original_filename' => $file->getClientOriginalName(),
                    'format' => $format,
                    'format_version' => $formatVersion,
                    'mime_type' => $mimeType,
                    'checksum' => $checksum,
                    'file_size' => $file->getSize(),
                    'storage_disk' => 'local',
                    'storage_path' => $storagePath,
                    'metadata' => [
                        'original_filename' => $file->getClientOriginalName(),
                        'mime_type' => $mimeType,
                        'file_size' => $file->getSize(),
                    ],
                    'dependencies' => [],
                    'parse_status' => $isDxf ? Drawing::STATUS_QUEUED : Drawing::STATUS_REVIEW_REQUIRED,
                    'parse_progress' => $isDxf ? 0 : 100,
                    'idempotency_key' => $idempotencyHash,
                ]);

                return $drawing;
            });
        } catch (Throwable $exception) {
            if ($storagePath !== null) {
                Storage::disk('local')->delete($storagePath);
            }

            throw $exception;
        }

        if ($drawing->wasRecentlyCreated && $format === 'dxf') {
            try {
                ProcessDrawingImport::dispatch($drawing->id, $companyId)->onQueue('cad-parsing');
            } catch (Throwable) {
                $drawing->update([
                    'parse_status' => Drawing::STATUS_FAILED,
                    'parse_progress' => 100,
                    'parse_error' => 'The original was saved but could not be queued. Retry the import.',
                ]);
            }
        }

        return $drawing->refresh();
    }

    private function pdfVersion(UploadedFile $file, string $format): ?string
    {
        if ($format !== 'pdf') {
            return null;
        }

        $handle = fopen($file->getRealPath(), 'rb');
        $header = $handle === false ? '' : fread($handle, 1024);
        if (is_resource($handle)) {
            fclose($handle);
        }

        return is_string($header) && preg_match('/%PDF-([0-9.]+)/', $header, $matches) === 1
            ? $matches[1]
            : null;
    }
}
