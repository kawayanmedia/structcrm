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
