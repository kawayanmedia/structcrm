<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Requests;

use App\Domains\Takeoff\Models\Drawing;
use App\Domains\Takeoff\Models\DrawingWorkspace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Throwable;

class StoreDrawingRequest extends FormRequest
{
    public function authorize(): bool
    {
        $workspace = $this->route('workspace');

        return $workspace instanceof DrawingWorkspace
            && ($this->user()?->can('create', [Drawing::class, $workspace]) ?? false);
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'drawing_uuid' => ['nullable', 'uuid'],
            'file' => ['required', 'file', 'max:25600'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $idempotencyKey = $this->header('Idempotency-Key');
                if ($idempotencyKey !== null && (strlen($idempotencyKey) > 128 || $idempotencyKey === '')) {
                    $validator->errors()->add('Idempotency-Key', 'The idempotency key must be between 1 and 128 characters.');
                }

                $file = $this->file('file');
                if (! $file || ! $file->isValid()) {
                    return;
                }

                $extension = strtolower($file->getClientOriginalExtension());
                $allowed = ['dxf', 'pdf', 'jpg', 'jpeg', 'png', 'webp'];
                if (! in_array($extension, $allowed, true)) {
                    $validator->errors()->add('file', 'Upload a DXF, PDF, JPEG, PNG, or WebP drawing.');

                    return;
                }

                if (strlen($file->getClientOriginalName()) > 255) {
                    $validator->errors()->add('file', 'The original filename must not exceed 255 characters.');
                }

                $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());

                if ($extension === 'dxf') {
                    if ($file->getSize() > 1_048_576) {
                        $validator->errors()->add('file', 'DXF files must be no larger than 1 MiB.');
                    }

                    if (! in_array($mimeType, ['text/plain', 'application/octet-stream', 'application/dxf', 'image/vnd.dxf'], true)) {
                        $validator->errors()->add('file', 'The uploaded file content does not look like a text-based DXF.');
                    }

                    return;
                }

                $expectedMimeTypes = [
                    'pdf' => ['application/pdf'],
                    'jpg' => ['image/jpeg'],
                    'jpeg' => ['image/jpeg'],
                    'png' => ['image/png'],
                    'webp' => ['image/webp'],
                ];

                if (! in_array($mimeType, $expectedMimeTypes[$extension], true)) {
                    $validator->errors()->add('file', 'The uploaded file content does not match its extension.');
                }

                if ($extension === 'pdf') {
                    $handle = fopen($file->getRealPath(), 'rb');
                    $header = $handle === false ? '' : fread($handle, 1024);
                    $size = $file->getSize();
                    $tail = '';
                    if (is_resource($handle)) {
                        if ($size > 1024) {
                            fseek($handle, -1024, SEEK_END);
                        } else {
                            rewind($handle);
                        }
                        $tail = stream_get_contents($handle);
                        fclose($handle);
                    }

                    if (! is_string($header) || ! str_contains($header, '%PDF-') || ! is_string($tail) || ! str_contains($tail, '%%EOF')) {
                        $validator->errors()->add('file', 'The PDF header or end marker is missing or invalid.');
                    }
                }

                if (in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                    try {
                        $image = getimagesize($file->getRealPath());
                    } catch (Throwable) {
                        $image = false;
                    }

                    if ($image === false || ($image['mime'] ?? null) !== $mimeType) {
                        $validator->errors()->add('file', 'The image content is invalid or truncated.');
                    } elseif ($image[0] > 20_000 || $image[1] > 20_000 || $image[0] * $image[1] > 50_000_000) {
                        $validator->errors()->add('file', 'Images must be at most 20,000 pixels per side and 50 megapixels.');
                    }
                }
            },
        ];
    }
}
