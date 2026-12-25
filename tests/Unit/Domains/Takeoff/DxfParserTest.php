<?php

declare(strict_types=1);

use App\Domains\Takeoff\Services\DxfParser;

function sampleDxf(): string
{
    return implode("\n", [
        '0', 'SECTION', '2', 'HEADER', '9', '$INSUNITS', '70', '4', '0', 'ENDSEC',
        '0', 'SECTION', '2', 'TABLES', '0', 'LAYER', '5', 'A', '2', 'Walls', '0', 'ENDSEC',
        '0', 'SECTION', '2', 'BLOCKS', '0', 'BLOCK', '5', 'B', '2', 'External', '70', '4', '1', 'external.dxf',
        '0', 'ENDBLK', '0', 'ENDSEC',
        '0', 'SECTION', '2', 'ENTITIES',
        '0', 'LINE', '5', '10', '8', 'Walls', '410', 'Model', '10', '0', '20', '0', '11', '3000', '21', '4000',
        '0', 'LWPOLYLINE', '5', '11', '8', 'Walls', '10', '0', '20', '0', '10', '10', '20', '0',
        '0', 'INSERT', '5', '12', '2', 'External', '10', '0', '20', '0',
        '0', 'DIMENSION', '5', '13', '410', 'Layout1', '42', '5000',
        '0', 'ENDSEC', '0', 'EOF', '',
    ]);
}

function sampleInspectionDxf(): string
{
    return implode("\n", [
        '0', 'SECTION', '2', 'HEADER', '9', '$INSUNITS', '70', '4', '0', 'ENDSEC',
        '0', 'SECTION', '2', 'TABLES', '0', 'LAYER', '2', 'Walls', '70', '0', '62', '1',
        '0', 'LAYER', '2', 'Frozen', '70', '1', '62', '2', '0', 'ENDSEC',
        '0', 'SECTION', '2', 'ENTITIES',
        '0', 'LINE', '5', 'L1', '8', 'Walls', '10', '0', '20', '0', '11', '3', '21', '4',
        '0', 'LWPOLYLINE', '5', 'L2', '8', 'Frozen', '70', '1', '10', '5', '20', '5', '10', '9', '20', '5',
        '0', 'ARC', '5', 'A1', '8', 'Walls', '10', '10', '20', '10', '40', '2', '50', '0', '51', '90',
        '0', 'CIRCLE', '5', 'C1', '8', 'Walls', '10', '20', '20', '20', '40', '3',
        '0', 'HATCH', '5', 'H1', '8', 'Walls', '10', '1', '20', '1', '10', '4', '20', '1', '10', '4', '20', '4',
        '0', 'INSERT', '5', 'I1', '2', 'Column', '10', '12', '20', '8',
        '0', 'DIMENSION', '5', 'D1', '410', 'Sheet1', '10', '1', '20', '2', '11', '4', '21', '2', '1', '3.0',
        '0', 'TEXT', '5', 'T1', '10', '0', '20', '6', '1', 'Note',
        '0', 'MTEXT', '5', 'M1', '10', '1', '20', '6', '3', 'Multi ', '1', 'line',
        '0', 'SPLINE', '5', 'U1', '8', 'Walls',
        '0', 'ENDSEC', '0', 'EOF', '',
    ]);
}

test('extracts source records and measures an explicitly selected line', function () {
    $prototype = new DxfParser;
    $drawing = $prototype->parse(sampleDxf());

    expect($drawing['units'])->toBe('4')
        ->and(array_column($drawing['records'], 'type'))->toBe(['LAYER', 'BLOCK', 'ENDBLK', 'LINE', 'LWPOLYLINE', 'INSERT', 'DIMENSION'])
        ->and($drawing['records'][1]['groups'][1])->toBe(['external.dxf'])
        ->and($drawing['records'][4]['groups'][10])->toBe(['0', '10'])
        ->and($drawing['records'][6]['groups'][410])->toBe(['Layout1']);

    $item = $prototype->measureLine($drawing, '10', 0.001);
    expect($item['quantity'])->toBe(5.0)
        ->and($item['source_handle'])->toBe('10')
        ->and($item['source_pair'])->toBe($drawing['records'][3]['pair'])
        ->and($item['layer'])->toBe('Walls');
});

test('inspects supported CAD geometry, layers, layouts, properties, and units', function () {
    $parser = new DxfParser;
    $inspection = $parser->inspect($parser->parse(sampleInspectionDxf()), ['L1']);
    $entities = collect($inspection['entities'])->keyBy('handle');

    expect($inspection['unit'])->toBe('mm')
        ->and($inspection['metres_per_unit'])->toBe(0.001)
        ->and($inspection['unit_confirmed'])->toBeFalse()
        ->and(array_column($inspection['layers'], 'name'))->toContain('Walls', 'Frozen')
        ->and($inspection['layers'][1]['visible'])->toBeFalse()
        ->and($inspection['layouts'])->toContain('Model')
        ->and($inspection['layouts'])->toContain('Sheet1')
        ->and($entities)->toHaveCount(9)
        ->and($entities['L1']['geometry']['points'])->toBe([
            ['x' => 0.0, 'y' => 0.0],
            ['x' => 3.0, 'y' => 4.0],
        ])
        ->and($entities['L1']['linked_candidate'])->toBeTrue()
        ->and($entities['A1']['geometry']['center'])->toBe(['x' => 10.0, 'y' => 10.0])
        ->and($entities['C1']['geometry']['radius'])->toBe(3.0)
        ->and($entities['I1']['geometry']['block_name'])->toBe('Column')
        ->and($entities['D1']['space'])->toBe('Sheet1')
        ->and($entities['D1']['geometry']['text'])->toBe('3.0')
        ->and($entities['T1']['geometry']['text'])->toBe('Note')
        ->and($entities['M1']['geometry']['text'])->toBe('Multi line')
        ->and($inspection['unsupported'])->toBe(['SPLINE' => 1])
        ->and($inspection['extents']['max_x'])->toBe(23.0)
        ->and($inspection['warnings'])->toContain('1 unsupported SPLINE entities are not rendered.');
});

test('rejects invalid input and unsafe selections', function () {
    $prototype = new DxfParser;
    $drawing = $prototype->parse(sampleDxf());

    foreach ([
        fn () => $prototype->parse("0\nSECTION\n2\nENTITIES\n"),
        fn () => $prototype->parse("0\nEOF\n0\nEOF\n"),
        fn () => $prototype->parse(str_repeat('x', 1_048_577)),
        fn () => $prototype->parse(sampleDxf().'é'),
        fn () => $prototype->parse("0\nSECTION\n2\nENTITIES\n0\nLINE\n".str_repeat("9\nX\n", 25_001)."0\nENDSEC\n0\nEOF\n"),
        fn () => $prototype->parse("0\nEOF\n\0"),
        fn () => $prototype->measureLine($drawing, '11', 1),
        fn () => $prototype->measureLine($drawing, 'missing', 1),
        fn () => $prototype->measureLine($drawing, '10', 0),
        fn () => $prototype->measureLine($drawing, '10', INF),
    ] as $operation) {
        expect($operation)->toThrow(InvalidArgumentException::class);
    }
});

test('rejects paper-space, 3D, ambiguous and duplicate line entities', function () {
    $prototype = new DxfParser;
    $drawing = $prototype->parse(sampleDxf());

    foreach ([
        [67 => ['1']],
        [410 => ['Layout1']],
        [30 => ['1']],
        [210 => ['0']],
        [5 => ['10', 'other']],
        [410 => ['Model', 'Layout1']],
        [10 => ['0', '1']],
        [11 => ['1e999']],
    ] as $changedGroups) {
        $modified = $drawing;
        $modified['records'][3]['groups'] = array_replace($modified['records'][3]['groups'], $changedGroups);
        expect(fn () => $prototype->measureLine($modified, '10', 1))->toThrow(InvalidArgumentException::class);
    }

    $drawing['records'][] = $drawing['records'][3];
    expect(fn () => $prototype->measureLine($drawing, '10', 1))->toThrow(InvalidArgumentException::class);
});
