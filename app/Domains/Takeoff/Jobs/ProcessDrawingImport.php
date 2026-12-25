<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Jobs;

use App\Domains\Takeoff\Models\Drawing;
use App\Domains\Takeoff\Services\DxfParser;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

class ProcessDrawingImport implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 20;

    public int $uniqueFor = 300;

    /**
     * @var array<int, int>
     */
    public array $backoff = [5, 30, 60];

    public function __construct(public int $drawingId, public int $companyId) {}

    public function uniqueId(): string
    {
        return $this->companyId.':'.$this->drawingId;
    }

    public function handle(DxfParser $parser): void
    {
        $drawing = Drawing::query()
            ->where('company_id', $this->companyId)
            ->find($this->drawingId);

        if (! $drawing) {
            return;
        }

        $staleProcessingBefore = now()->subSeconds($this->timeout * 3);
        $claimed = Drawing::query()
            ->where('company_id', $this->companyId)
            ->whereKey($drawing->id)
            ->where(function ($query) use ($staleProcessingBefore): void {
                $query->where('parse_status', Drawing::STATUS_QUEUED)
                    ->orWhere(function ($query) use ($staleProcessingBefore): void {
                        $query->where('parse_status', Drawing::STATUS_PROCESSING)
                            ->where('updated_at', '<=', $staleProcessingBefore);
                    });
            })
            ->update([
                'parse_status' => Drawing::STATUS_PROCESSING,
                'parse_progress' => 10,
                'parse_attempts' => $drawing->parse_attempts + 1,
                'parse_error' => null,
            ]);

        if ($claimed === 0) {
            return;
        }

        $drawing->refresh();
        $previousMemoryLimit = ini_get('memory_limit');
        $previousExecutionLimit = (int) ini_get('max_execution_time');
        ini_set('memory_limit', '128M');
        set_time_limit($this->timeout);

        try {
            $disk = Storage::disk($drawing->storage_disk);
            if ($disk->size($drawing->storage_path) > 1_048_576) {
                $this->failDrawing($drawing, 'DXF files must be no larger than 1 MiB.');

                return;
            }

            $storedChecksum = hash_file('sha256', $disk->path($drawing->storage_path));
            if (! is_string($storedChecksum) || ! hash_equals($drawing->checksum, $storedChecksum)) {
                $this->failDrawing($drawing, 'The stored drawing failed its integrity check. Re-upload the file.');

                return;
            }

            $drawing->update(['parse_progress' => 30]);
            try {
                $parsed = $parser->parse($disk->get($drawing->storage_path));
            } catch (InvalidArgumentException $exception) {
                $this->failDrawing($drawing, $exception->getMessage());

                return;
            }
            $linkedCandidateHandles = array_values(array_filter(
                $drawing->metadata['linked_candidate_handles'] ?? [],
                'is_string',
            ));

            $drawing->update([
                'format_version' => $parsed['version'],
                'metadata' => array_merge($drawing->metadata ?? [], [
                    'units' => $parsed['units'],
                    'record_count' => count($parsed['records']),
                    'inspection' => $parser->inspect($parsed, $linkedCandidateHandles),
                ]),
                'dependencies' => $this->dependencies($parsed['records']),
                'parse_status' => Drawing::STATUS_COMPLETE,
                'parse_progress' => 100,
            ]);
        } catch (Throwable $exception) {
            $drawing->update([
                'parse_status' => Drawing::STATUS_QUEUED,
                'parse_progress' => 0,
            ]);

            throw $exception;
        } finally {
            if (is_string($previousMemoryLimit)) {
                ini_set('memory_limit', $previousMemoryLimit);
            }
            set_time_limit($previousExecutionLimit);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $drawing = Drawing::query()
            ->where('company_id', $this->companyId)
            ->find($this->drawingId);

        if ($drawing && $drawing->parse_status !== Drawing::STATUS_COMPLETE) {
            $this->failDrawing($drawing, 'The drawing could not be processed. You can retry the import.');
        }
    }

    /**
     * @param  list<array{section: string, type: string, pair: int, groups: array<int, list<string>>}>  $records
     * @return list<array{type: string, reference: string, status: string}>
     */
    private function dependencies(array $records): array
    {
        $dependencies = [];
        foreach ($records as $record) {
            $type = $record['type'];
            $referenceType = match ($type) {
                'BLOCK' => (((int) ($record['groups'][70][0] ?? 0) & 4) === 4) ? 'xref' : null,
                'IMAGE' => 'image',
                'PDFUNDERLAY', 'DWFUNDERLAY', 'DGNUNDERLAY' => 'underlay',
                'STYLE' => 'font',
                default => null,
            };

            if ($referenceType === null) {
                continue;
            }

            $groupCode = $referenceType === 'font' ? 3 : 1;
            foreach (array_unique($record['groups'][$groupCode] ?? []) as $reference) {
                if ($reference !== '') {
                    $dependencies[$referenceType.'|'.$reference] = [
                        'type' => $referenceType,
                        'reference' => $reference,
                        'status' => 'missing',
                    ];
                }
            }
        }

        return array_values($dependencies);
    }

    private function failDrawing(Drawing $drawing, string $message): void
    {
        $drawing->update([
            'parse_status' => Drawing::STATUS_FAILED,
            'parse_progress' => 100,
            'parse_error' => $message,
        ]);
    }
}
