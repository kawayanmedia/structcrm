<?php

declare(strict_types=1);

namespace App\Domains\Takeoff\Services;

use InvalidArgumentException;

/**
 * Parse bounded ASCII DXF records and measure explicitly selected supported entities.
 */
final class DxfParser
{
    private const MAX_BYTES = 1_048_576;

    private const MAX_GROUP_PAIRS = 25_000;

    /**
     * @return array{units: ?string, version: ?string, records: list<array{section: string, type: string, pair: int, groups: array<int, list<string>>}>}
     */
    public function parse(string $dxf): array
    {
        if (strlen($dxf) > self::MAX_BYTES || str_contains($dxf, "\0") || preg_match('/[^\x00-\x7F]/', $dxf) === 1) {
            throw new InvalidArgumentException('DXF must be ASCII text no larger than 1 MiB.');
        }

        $lines = preg_split('/\r\n|\n|\r/', $dxf);
        if (end($lines) === '') {
            array_pop($lines);
        }
        if (count($lines) % 2 !== 0) {
            throw new InvalidArgumentException('Incomplete DXF group pair.');
        }

        $records = [];
        $section = '';
        $record = null;
        $units = null;
        $version = null;
        $headerVariable = null;
        $hasEntities = false;
        $ended = false;

        for ($i = 0; $i < count($lines); $i += 2) {
            if (intdiv($i, 2) >= self::MAX_GROUP_PAIRS) {
                throw new InvalidArgumentException('DXF exceeds the supported group-pair limit.');
            }

            $code = trim($lines[$i]);
            $value = trim($lines[$i + 1]);
            if ($code === '' || ! ctype_digit($code) || (int) $code > 1071 || $ended) {
                throw new InvalidArgumentException('Invalid DXF group code or trailing data.');
            }
            $code = (int) $code;

            if ($code === 0) {
                if ($record !== null) {
                    $records[] = $record;
                    $record = null;
                }
                if ($value === 'SECTION') {
                    if ($section !== '') {
                        throw new InvalidArgumentException('Nested DXF section.');
                    }
                    $section = '?';
                } elseif ($value === 'ENDSEC') {
                    if ($section === '' || $section === '?') {
                        throw new InvalidArgumentException('Unexpected DXF section end.');
                    }
                    $section = '';
                } elseif ($value === 'EOF') {
                    if ($section !== '') {
                        throw new InvalidArgumentException('Unclosed DXF section.');
                    }
                    $ended = true;
                } elseif ($section !== '' && $section !== '?') {
                    $record = ['section' => $section, 'type' => $value, 'pair' => intdiv($i, 2) + 1, 'groups' => []];
                } else {
                    throw new InvalidArgumentException('DXF record outside a section.');
                }

                continue;
            }

            if ($section === '?' && $code === 2 && $value !== '') {
                $section = $value;
                $hasEntities = $hasEntities || $section === 'ENTITIES';
            } elseif ($section === 'HEADER' && $record === null) {
                if ($code === 9) {
                    $headerVariable = $value;
                } elseif ($headerVariable === '$ACADVER' && $code === 1) {
                    $version = $value;
                    $headerVariable = null;
                } elseif ($headerVariable === '$INSUNITS' && $code === 70) {
                    $units = $value;
                    $headerVariable = null;
                }
            } elseif ($record !== null) {
                $record['groups'][$code][] = $value;
            } else {
                throw new InvalidArgumentException('Unexpected DXF group.');
            }
        }

        if (! $ended) {
            throw new InvalidArgumentException('Missing DXF EOF.');
        }

        if (! $hasEntities) {
            throw new InvalidArgumentException('DXF is missing its ENTITIES section.');
        }

        return ['units' => $units, 'version' => $version, 'records' => $records];
    }

    /**
     * Calculate an explicitly selected model-space LINE, not a material quantity.
     *
     * @param  array{units: ?string, version: ?string, records: list<array{section: string, type: string, pair: int, groups: array<int, list<string>>}>}  $drawing
     * @return array{description: string, quantity: float, unit: string, source_handle: string, source_pair: int, layer: ?string, metres_per_drawing_unit: float}
     */
    public function measureLine(array $drawing, string $handle, float $metresPerDrawingUnit): array
    {
        if ($handle === '' || ! is_finite($metresPerDrawingUnit) || $metresPerDrawingUnit <= 0) {
            throw new InvalidArgumentException('A handle and positive, finite unit scale are required.');
        }

        $matches = array_values(array_filter($drawing['records'], fn (array $record): bool => $record['section'] === 'ENTITIES'
            && ($record['groups'][5][0] ?? null) === $handle));
        if (count($matches) !== 1) {
            throw new InvalidArgumentException('The selected entity handle must be unique.');
        }

        $record = $matches[0];
        $groups = $record['groups'];
        if ($record['type'] !== 'LINE' || count($groups[5] ?? []) !== 1
            || count($groups[67] ?? []) > 1 || count($groups[410] ?? []) > 1
            || ($groups[67][0] ?? '0') !== '0'
            || (isset($groups[410]) && strcasecmp($groups[410][0], 'Model') !== 0)
            || isset($groups[210]) || isset($groups[220]) || isset($groups[230])) {
            throw new InvalidArgumentException('Only untransformed model-space LINE entities are measurable.');
        }

        $coordinates = [];
        foreach ([10, 20, 11, 21] as $code) {
            if (count($groups[$code] ?? []) !== 1 || ! is_numeric($groups[$code][0]) || ! is_finite((float) $groups[$code][0])) {
                throw new InvalidArgumentException('LINE coordinates must be finite and unambiguous.');
            }
            $coordinates[$code] = (float) $groups[$code][0];
        }
        foreach ([30, 31] as $code) {
            if (isset($groups[$code]) && (count($groups[$code]) !== 1 || ! is_numeric($groups[$code][0]) || (float) $groups[$code][0] !== 0.0)) {
                throw new InvalidArgumentException('Only 2D LINE entities are measurable.');
            }
        }

        $quantity = hypot($coordinates[11] - $coordinates[10], $coordinates[21] - $coordinates[20]) * $metresPerDrawingUnit;
        if (! is_finite($quantity)) {
            throw new InvalidArgumentException('Measurement exceeds numeric limits.');
        }

        return [
            'description' => 'Selected line length (review required)',
            'quantity' => $quantity,
            'unit' => 'm',
            'source_handle' => $handle,
            'source_pair' => $record['pair'],
            'layer' => $groups[8][0] ?? null,
            'metres_per_drawing_unit' => $metresPerDrawingUnit,
        ];
    }
}
