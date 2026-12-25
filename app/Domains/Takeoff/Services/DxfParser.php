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

    private const MAX_INSPECTED_ENTITIES = 5_000;

    private const UNITS = [
        '0' => ['unit' => 'custom', 'label' => 'Unspecified', 'metres_per_unit' => null],
        '1' => ['unit' => 'in', 'label' => 'Inches', 'metres_per_unit' => 0.0254],
        '2' => ['unit' => 'ft', 'label' => 'Feet', 'metres_per_unit' => 0.3048],
        '3' => ['unit' => 'mi', 'label' => 'Miles', 'metres_per_unit' => 1609.344],
        '4' => ['unit' => 'mm', 'label' => 'Millimeters', 'metres_per_unit' => 0.001],
        '5' => ['unit' => 'cm', 'label' => 'Centimeters', 'metres_per_unit' => 0.01],
        '6' => ['unit' => 'm', 'label' => 'Meters', 'metres_per_unit' => 1.0],
        '7' => ['unit' => 'km', 'label' => 'Kilometers', 'metres_per_unit' => 1000.0],
        '8' => ['unit' => 'microin', 'label' => 'Microinches', 'metres_per_unit' => 0.0000000254],
        '9' => ['unit' => 'mil', 'label' => 'Mils', 'metres_per_unit' => 0.0000254],
        '10' => ['unit' => 'yd', 'label' => 'Yards', 'metres_per_unit' => 0.9144],
        '11' => ['unit' => 'angstrom', 'label' => 'Angstroms', 'metres_per_unit' => 0.0000000001],
        '12' => ['unit' => 'nm', 'label' => 'Nanometers', 'metres_per_unit' => 0.000000001],
        '13' => ['unit' => 'micron', 'label' => 'Microns', 'metres_per_unit' => 0.000001],
        '14' => ['unit' => 'dm', 'label' => 'Decimeters', 'metres_per_unit' => 0.1],
        '15' => ['unit' => 'dam', 'label' => 'Decameters', 'metres_per_unit' => 10.0],
        '16' => ['unit' => 'hm', 'label' => 'Hectometers', 'metres_per_unit' => 100.0],
        '17' => ['unit' => 'gm', 'label' => 'Gigameters', 'metres_per_unit' => 1_000_000_000.0],
        '18' => ['unit' => 'au', 'label' => 'Astronomical units', 'metres_per_unit' => 149_597_870_700.0],
        '19' => ['unit' => 'ly', 'label' => 'Light years', 'metres_per_unit' => 9_460_730_472_580_800.0],
        '20' => ['unit' => 'pc', 'label' => 'Parsecs', 'metres_per_unit' => 30_856_775_814_913_672.0],
    ];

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
     * @param  array{units: ?string, version: ?string, records: list<array{section: string, type: string, pair: int, groups: array<int, list<string>>}>}  $drawing
     * @param  list<string>  $linkedCandidateHandles
     * @return array{unit: string, unit_label: string, metres_per_unit: ?float, unit_confirmed: bool, layers: list<array{name: string, color: ?int, visible: bool}>, layouts: list<string>, entities: list<array{type: string, handle: ?string, layer: string, space: string, source_pair: int, geometry: array<string, mixed>, properties: array<string, list<string>>, linked_candidate: bool}>, extents: ?array{min_x: float, min_y: float, max_x: float, max_y: float}, unsupported: array<string, int>, warnings: list<string>, entity_count: int, truncated: bool}
     */
    public function inspect(array $drawing, array $linkedCandidateHandles = []): array
    {
        $unit = self::UNITS[$drawing['units'] ?? '0'] ?? self::UNITS['0'];
        $layers = [];
        foreach ($drawing['records'] as $record) {
            if ($record['section'] !== 'TABLES' || $record['type'] !== 'LAYER') {
                continue;
            }

            $name = $record['groups'][2][0] ?? '0';
            $flags = (int) ($record['groups'][70][0] ?? 0);
            $layers[$name] = [
                'name' => $name,
                'color' => isset($record['groups'][62][0]) ? (int) $record['groups'][62][0] : null,
                'visible' => ($flags & 1) === 0 && ((int) ($record['groups'][62][0] ?? 1)) >= 0,
            ];
        }
        $layers['0'] ??= ['name' => '0', 'color' => null, 'visible' => true];

        $layouts = ['Model'];
        $entities = [];
        $unsupported = [];
        $warnings = [];
        $coordinates = [];
        $seenHandles = [];
        $entityCount = 0;
        $truncated = false;
        $hasIgnoredBulges = false;
        $hasNonPlanarGeometry = false;
        $hasUnexpandedBlocks = false;
        $hasHatchPatterns = false;
        $hasInvalidGeometry = false;
        $supportedTypes = ['LINE', 'LWPOLYLINE', 'POLYLINE', 'ARC', 'CIRCLE', 'HATCH', 'INSERT', 'DIMENSION', 'TEXT', 'MTEXT'];

        foreach ($drawing['records'] as $index => $record) {
            if ($record['section'] !== 'ENTITIES' || in_array($record['type'], ['VERTEX', 'SEQEND'], true)) {
                continue;
            }

            $type = $record['type'];
            if (! in_array($type, $supportedTypes, true)) {
                $unsupported[$type] = ($unsupported[$type] ?? 0) + 1;

                continue;
            }

            if ($entityCount >= self::MAX_INSPECTED_ENTITIES) {
                $truncated = true;

                continue;
            }
            $entityCount++;

            $groups = $record['groups'];
            $hasIgnoredBulges = $hasIgnoredBulges || array_filter($groups[42] ?? [], static fn (string $value): bool => is_numeric($value) && (float) $value !== 0.0) !== [];
            $hasNonPlanarGeometry = $hasNonPlanarGeometry || $this->hasNonPlanarCoordinates($groups);
            $hasUnexpandedBlocks = $hasUnexpandedBlocks || $type === 'INSERT';
            $hasHatchPatterns = $hasHatchPatterns || $type === 'HATCH';
            $handle = $groups[5][0] ?? null;
            if ($handle === null) {
                $warnings[] = "A {$type} entity at source pair {$record['pair']} has no handle.";
            } elseif (isset($seenHandles[$handle])) {
                $warnings[] = "Duplicate entity handle {$handle}.";
            } else {
                $seenHandles[$handle] = true;
            }

            $layer = $groups[8][0] ?? '0';
            $layers[$layer] ??= ['name' => $layer, 'color' => null, 'visible' => true];
            $space = $groups[410][0] ?? (((int) ($groups[67][0] ?? 0)) === 1 ? 'Layout' : 'Model');
            if ($space !== 'Model' && ! in_array($space, $layouts, true)) {
                $layouts[] = $space;
            }

            $polylinePoints = [];
            if ($type === 'POLYLINE') {
                for ($vertexIndex = $index + 1; isset($drawing['records'][$vertexIndex]); $vertexIndex++) {
                    $vertex = $drawing['records'][$vertexIndex];
                    if ($vertex['section'] !== 'ENTITIES' || $vertex['type'] === 'SEQEND') {
                        break;
                    }
                    if ($vertex['type'] === 'VERTEX') {
                        $point = $this->point($vertex['groups'], 10, 20);
                        if ($point !== null) {
                            $polylinePoints[] = $point;
                        }
                    }
                }
            }

            $geometry = $this->geometry($type, $groups, $polylinePoints);
            $hasInvalidGeometry = $hasInvalidGeometry || match ($type) {
                'LINE' => count($geometry['points']) < 2,
                'LWPOLYLINE', 'POLYLINE', 'HATCH', 'DIMENSION' => $geometry['points'] === [],
                'ARC' => $geometry['center'] === null || $geometry['radius'] === null || $geometry['radius'] <= 0
                    || $geometry['start_angle'] === null || $geometry['end_angle'] === null,
                'CIRCLE' => $geometry['center'] === null || $geometry['radius'] === null || $geometry['radius'] <= 0,
                default => $geometry['points'] === [],
            };
            foreach ($this->geometryPoints($geometry) as $point) {
                $coordinates[] = $point;
            }

            $properties = [];
            foreach ($groups as $code => $values) {
                $properties[(string) $code] = array_map(
                    static fn (string $value): string => mb_substr($value, 0, 240),
                    array_slice($values, 0, 20),
                );
            }

            $entities[] = [
                'type' => $type,
                'handle' => $handle,
                'layer' => $layer,
                'space' => $space,
                'source_pair' => $record['pair'],
                'geometry' => $geometry,
                'properties' => $properties,
                'linked_candidate' => $handle !== null && in_array($handle, $linkedCandidateHandles, true),
            ];
        }

        if ($truncated) {
            $warnings[] = 'Only the first 5,000 supported entities are shown.';
        }
        if ($hasIgnoredBulges) {
            $warnings[] = 'Polyline bulges are shown as straight segments.';
        }
        if ($hasNonPlanarGeometry) {
            $warnings[] = 'Non-planar geometry is shown as a 2D XY projection.';
        }
        if ($hasUnexpandedBlocks) {
            $warnings[] = 'Block inserts are shown at their insertion points; block definitions are not expanded.';
        }
        if ($hasHatchPatterns) {
            $warnings[] = 'Hatches show their available boundary points, not pattern fills.';
        }
        if ($hasInvalidGeometry) {
            $warnings[] = 'Some supported entities are missing valid 2D coordinates and may not render.';
        }
        foreach ($unsupported as $type => $count) {
            $warnings[] = "{$count} unsupported {$type} entities are not rendered.";
        }
        if ($unit['metres_per_unit'] === null) {
            $warnings[] = 'Drawing units are unspecified. Confirm the unit and scale before using measurements.';
        } else {
            $warnings[] = 'Drawing units were detected from the DXF header. Confirm the unit and scale before using measurements.';
        }

        $extents = $this->extents($coordinates);

        return [
            'unit' => $unit['unit'],
            'unit_label' => $unit['label'],
            'metres_per_unit' => $unit['metres_per_unit'],
            'unit_confirmed' => false,
            'layers' => array_values($layers),
            'layouts' => $layouts,
            'entities' => $entities,
            'extents' => $extents,
            'unsupported' => $unsupported,
            'warnings' => array_values(array_unique($warnings)),
            'entity_count' => $entityCount,
            'truncated' => $truncated,
        ];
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

    /**
     * @param  array<int, list<string>>  $groups
     * @param  list<array{x: float, y: float}>  $polylinePoints
     * @return array<string, mixed>
     */
    private function geometry(string $type, array $groups, array $polylinePoints): array
    {
        $points = match ($type) {
            'LINE' => array_values(array_filter([
                $this->point($groups, 10, 20),
                $this->point($groups, 11, 21),
            ])),
            'LWPOLYLINE', 'HATCH' => $this->repeatedPoints($groups, 10, 20),
            'POLYLINE' => $polylinePoints,
            'DIMENSION' => array_values(array_filter(array_map(
                fn (int $code): ?array => $this->point($groups, $code, $code + 10),
                [10, 11, 13, 14, 15, 16],
            ))),
            default => array_values(array_filter([$this->point($groups, 10, 20)])),
        };
        $center = in_array($type, ['ARC', 'CIRCLE'], true) ? $this->point($groups, 10, 20) : null;
        $radius = isset($groups[40][0]) && is_numeric($groups[40][0]) && is_finite((float) $groups[40][0])
            ? max(0.0, (float) $groups[40][0])
            : null;

        return [
            'type' => $type,
            'points' => $points,
            'center' => $center,
            'radius' => $radius,
            'start_angle' => isset($groups[50][0]) && is_numeric($groups[50][0]) && is_finite((float) $groups[50][0]) ? (float) $groups[50][0] : null,
            'end_angle' => isset($groups[51][0]) && is_numeric($groups[51][0]) && is_finite((float) $groups[51][0]) ? (float) $groups[51][0] : null,
            'closed' => in_array($type, ['LWPOLYLINE', 'POLYLINE', 'HATCH'], true)
                && (((int) ($groups[70][0] ?? 0) & 1) === 1 || $type === 'HATCH'),
            'text' => mb_substr(implode('', array_merge($groups[3] ?? [], $groups[1] ?? [])), 0, 4000),
            'block_name' => $groups[2][0] ?? null,
        ];
    }

    /**
     * @param  array<int, list<string>>  $groups
     * @return array{x: float, y: float}|null
     */
    private function point(array $groups, int $xCode, int $yCode): ?array
    {
        $x = $groups[$xCode][0] ?? null;
        $y = $groups[$yCode][0] ?? null;
        if (! is_string($x) || ! is_string($y) || ! is_numeric($x) || ! is_numeric($y)
            || ! is_finite((float) $x) || ! is_finite((float) $y)) {
            return null;
        }

        return ['x' => (float) $x, 'y' => (float) $y];
    }

    /**
     * @param  array<int, list<string>>  $groups
     * @return list<array{x: float, y: float}>
     */
    private function repeatedPoints(array $groups, int $xCode, int $yCode): array
    {
        $points = [];
        foreach ($groups[$xCode] ?? [] as $index => $x) {
            $y = $groups[$yCode][$index] ?? null;
            if (! is_string($y) || ! is_numeric($x) || ! is_numeric($y)
                || ! is_finite((float) $x) || ! is_finite((float) $y)) {
                continue;
            }
            $points[] = ['x' => (float) $x, 'y' => (float) $y];
        }

        return $points;
    }

    /**
     * @param  array<string, mixed>  $geometry
     * @return list<array{x: float, y: float}>
     */
    private function geometryPoints(array $geometry): array
    {
        $points = $geometry['points'];
        $center = $geometry['center'];
        $radius = $geometry['radius'];

        if (is_array($center) && is_float($radius) && $radius > 0) {
            $angles = $geometry['type'] === 'CIRCLE' ? [0.0, 90.0, 180.0, 270.0] : [];
            if ($geometry['type'] === 'ARC' && $geometry['start_angle'] !== null && $geometry['end_angle'] !== null) {
                $start = $geometry['start_angle'];
                $sweep = fmod($geometry['end_angle'] - $start + 360.0, 360.0);
                $angles = [$start, $geometry['end_angle']];
                foreach ([0.0, 90.0, 180.0, 270.0] as $cardinalAngle) {
                    $offset = fmod($cardinalAngle - $start + 360.0, 360.0);
                    if ($offset <= $sweep) {
                        $angles[] = $cardinalAngle;
                    }
                }
            }
            foreach ($angles as $angle) {
                $radians = deg2rad($angle);
                $point = [
                    'x' => $center['x'] + cos($radians) * $radius,
                    'y' => $center['y'] + sin($radians) * $radius,
                ];
                if (is_finite($point['x']) && is_finite($point['y'])) {
                    $points[] = $point;
                }
            }
        }

        return array_values(array_filter(
            $points,
            static fn (array $point): bool => is_finite($point['x']) && is_finite($point['y']),
        ));
    }

    /**
     * @param  array<int, list<string>>  $groups
     */
    private function hasNonPlanarCoordinates(array $groups): bool
    {
        foreach (range(30, 38) as $code) {
            foreach ($groups[$code] ?? [] as $value) {
                if (is_numeric($value) && is_finite((float) $value) && (float) $value !== 0.0) {
                    return true;
                }
            }
        }

        return ($groups[210][0] ?? '0') !== '0'
            || ($groups[220][0] ?? '0') !== '0'
            || (isset($groups[230][0]) && (float) $groups[230][0] !== 1.0);
    }

    /**
     * @param  list<array{x: float, y: float}>  $points
     * @return array{min_x: float, min_y: float, max_x: float, max_y: float}|null
     */
    private function extents(array $points): ?array
    {
        if ($points === []) {
            return null;
        }

        return [
            'min_x' => min(array_column($points, 'x')),
            'min_y' => min(array_column($points, 'y')),
            'max_x' => max(array_column($points, 'x')),
            'max_y' => max(array_column($points, 'y')),
        ];
    }
}
