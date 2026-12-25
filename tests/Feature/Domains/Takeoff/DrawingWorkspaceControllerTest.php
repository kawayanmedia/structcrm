<?php

declare(strict_types=1);

use App\Domains\CompanyManagement\Models\Company;
use App\Domains\Takeoff\Jobs\ProcessDrawingImport;
use App\Domains\Takeoff\Models\Drawing;
use App\Domains\Takeoff\Models\DrawingWorkspace;
use App\Domains\Takeoff\Services\DxfParser;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

function sampleTakeoffDxf(): string
{
    return implode("\n", [
        '0', 'SECTION', '2', 'HEADER', '9', '$ACADVER', '1', 'AC1027', '9', '$INSUNITS', '70', '4', '0', 'ENDSEC',
        '0', 'SECTION', '2', 'BLOCKS', '0', 'BLOCK', '5', 'B', '2', 'External', '70', '4', '1', 'external.dxf',
        '0', 'ENDBLK', '0', 'ENDSEC',
        '0', 'SECTION', '2', 'ENTITIES', '0', 'LINE', '5', '10', '10', '0', '20', '0', '11', '3', '21', '4',
        '0', 'ENDSEC', '0', 'EOF', '',
    ]);
}

function createTakeoffWorkspace(Company $company, User $user): DrawingWorkspace
{
    return DrawingWorkspace::create([
        'company_id' => $company->id,
        'created_by' => $user->id,
        'name' => 'Residential plans',
    ]);
}

test('a company user can create a workspace associated with a project', function () {
    $company = Company::factory()->create();
    $project = makeProject($company);
    $user = User::factory()->create(['company_id' => $company->id]);

    $this->actingAs($user)
        ->postJson('/api/takeoff-workspaces', [
            'name' => 'House plans',
            'project_id' => $project->id,
            'client_id' => $project->client_id,
        ])
        ->assertCreated()
        ->assertJsonPath('name', 'House plans');

    $this->assertDatabaseHas('takeoff_workspaces', [
        'company_id' => $company->id,
        'project_id' => $project->id,
        'client_id' => $project->client_id,
    ]);
});

test('a workspace cannot be associated with another company record', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $projectB = makeProject($companyB);
    $userA = User::factory()->create(['company_id' => $companyA->id]);

    $this->actingAs($userA)
        ->postJson('/api/takeoff-workspaces', [
            'name' => 'Foreign plans',
            'project_id' => $projectB->id,
        ])
        ->assertUnprocessable();
});

test('DXF originals are stored privately with integrity metadata and duplicate requests are idempotent', function () {
    Storage::fake('local');
    Queue::fake();

    $company = Company::factory()->create();
    $workspace = createTakeoffWorkspace($company, User::factory()->create(['company_id' => $company->id]));
    $user = User::factory()->create(['company_id' => $company->id]);
    $payload = [
        'title' => 'Ground floor',
        'file' => UploadedFile::fake()->createWithContent('ground-floor.dxf', sampleTakeoffDxf()),
    ];

    $this->actingAs($user)->withHeader('Idempotency-Key', 'import-1');
    $first = $this->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', $payload)
        ->assertCreated();

    $drawing = Drawing::query()->firstOrFail();
    Storage::disk('local')->assertExists($drawing->storage_path);
    expect(Storage::disk('local')->get($drawing->storage_path))->toBe(sampleTakeoffDxf())
        ->and($drawing->checksum)->toBe(hash('sha256', sampleTakeoffDxf()))
        ->and($drawing->parse_status)->toBe(Drawing::STATUS_QUEUED)
        ->and($drawing->uploaded_by)->toBe($user->id)
        ->and($first->json('storage_path'))->toBeNull()
        ->and($first->json('inspector_url'))->toContain('/takeoff-drawings/'.$drawing->uuid.'/inspector');

    $this->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', [
        'title' => 'Ground floor',
        'file' => UploadedFile::fake()->createWithContent('ground-floor.dxf', sampleTakeoffDxf()),
    ])->assertOk();

    $this->assertDatabaseCount('takeoff_drawings', 1);
    Queue::assertPushedOn('cad-parsing', ProcessDrawingImport::class);
    expect(Queue::pushed(ProcessDrawingImport::class))->toHaveCount(1);
});

test('new revisions preserve the previous original', function () {
    Storage::fake('local');
    Queue::fake();

    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $workspace = createTakeoffWorkspace($company, $user);

    $firstResponse = $this->actingAs($user)->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', [
        'title' => 'Elevation',
        'file' => UploadedFile::fake()->createWithContent('elevation.dxf', sampleTakeoffDxf()),
    ])->assertCreated();

    $first = Drawing::query()->findOrFail($firstResponse->json('id'));
    $secondResponse = $this->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', [
        'title' => 'Updated elevation',
        'drawing_uuid' => $first->drawing_group_uuid,
        'file' => UploadedFile::fake()->createWithContent('elevation.dxf', sampleTakeoffDxf()."\n"),
    ])->assertCreated();

    $second = Drawing::query()->findOrFail($secondResponse->json('id'));
    expect($second->revision_number)->toBe(2)
        ->and($second->previous_revision_id)->toBe($first->id)
        ->and(Storage::disk('local')->get($first->storage_path))->toBe(sampleTakeoffDxf());

    $this->assertDatabaseCount('takeoff_drawings', 2);
});

test('PDF and image uploads use the review fallback and malformed DXF receives a useful parse failure', function () {
    Storage::fake('local');
    Queue::fake();

    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $workspace = createTakeoffWorkspace($company, $user);

    $pdfResponse = $this->actingAs($user)->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', [
        'title' => 'Scanned plan',
        'file' => UploadedFile::fake()->createWithContent('plan.pdf', "%PDF-1.7\n1 0 obj\n<<>>\nendobj\n%%EOF"),
    ])->assertCreated();
    expect($pdfResponse->json('parse_status'))->toBe(Drawing::STATUS_REVIEW_REQUIRED);
    $pdfDrawing = Drawing::query()->findOrFail($pdfResponse->json('id'));
    $this->get('/takeoff-drawings/'.$pdfDrawing->uuid.'/preview')
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertHeader('x-content-type-options', 'nosniff');

    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
    $imageResponse = $this->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', [
        'title' => 'Plan thumbnail',
        'file' => UploadedFile::fake()->createWithContent('thumbnail.png', $image),
    ])->assertCreated();
    expect($imageResponse->json('parse_status'))->toBe(Drawing::STATUS_REVIEW_REQUIRED);
    $imageDrawing = Drawing::query()->findOrFail($imageResponse->json('id'));
    $this->get('/takeoff-drawings/'.$imageDrawing->uuid.'/preview')
        ->assertOk()
        ->assertHeader('content-type', 'image/png');

    $invalidDxfResponse = $this->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', [
        'title' => 'Broken plan',
        'file' => UploadedFile::fake()->createWithContent('broken.dxf', "0\nEOF\n"),
    ])->assertCreated();
    $invalidDxf = Drawing::query()->findOrFail($invalidDxfResponse->json('id'));

    (new ProcessDrawingImport($invalidDxf->id, $company->id))->handle(new DxfParser);

    expect($invalidDxf->refresh()->parse_status)->toBe(Drawing::STATUS_FAILED)
        ->and($invalidDxf->parse_error)->toContain('ENTITIES section');
});

test('a failed DXF import can be retried', function () {
    Storage::fake('local');
    Queue::fake();

    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $workspace = createTakeoffWorkspace($company, $user);
    $drawing = Drawing::create([
        'company_id' => $company->id,
        'workspace_id' => $workspace->id,
        'uploaded_by' => $user->id,
        'drawing_group_uuid' => (string) \Illuminate\Support\Str::uuid(),
        'revision_number' => 1,
        'title' => 'Broken plan',
        'original_filename' => 'broken.dxf',
        'format' => 'dxf',
        'mime_type' => 'text/plain',
        'checksum' => str_repeat('a', 64),
        'file_size' => 8,
        'storage_disk' => 'local',
        'storage_path' => 'missing.dxf',
        'parse_status' => Drawing::STATUS_FAILED,
        'parse_error' => 'DXF is missing its ENTITIES section.',
    ]);

    $this->postJson('/api/takeoff-drawings/'.$drawing->uuid.'/retry')
        ->assertOk()
        ->assertJsonPath('parse_status', Drawing::STATUS_QUEUED);
    Queue::assertPushedOn('cad-parsing', ProcessDrawingImport::class);
});

test('only authorized tenant users can list, download, or retry drawings', function () {
    Storage::fake('local');
    Queue::fake();

    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $userA = User::factory()->create(['company_id' => $companyA->id]);
    $userB = User::factory()->create(['company_id' => $companyB->id]);
    $workspaceB = createTakeoffWorkspace($companyB, $userB);

    $uploaded = $this->actingAs($userB)->post('/api/takeoff-workspaces/'.$workspaceB->uuid.'/drawings', [
        'title' => 'Private plan',
        'file' => UploadedFile::fake()->createWithContent('private.dxf', sampleTakeoffDxf()),
    ])->assertCreated();
    $drawingB = Drawing::query()->findOrFail($uploaded->json('id'));

    $this->actingAs($userA)
        ->getJson('/api/takeoff-workspaces/'.$workspaceB->uuid)
        ->assertNotFound();

    $this->getJson('/api/takeoff-workspaces/'.$workspaceB->uuid.'/drawings')->assertNotFound();
    $this->getJson('/api/takeoff-drawings/'.$drawingB->uuid)->assertNotFound();
    $this->get('/api/takeoff-drawings/'.$drawingB->uuid.'/download')->assertNotFound();
    $this->postJson('/api/takeoff-drawings/'.$drawingB->uuid.'/retry')->assertNotFound();
    $this->get('/takeoff-drawings/'.$drawingB->uuid.'/inspector')->assertNotFound();
    $this->get('/takeoff-drawings/'.$drawingB->uuid.'/preview')->assertNotFound();
    $this->postJson('/takeoff-drawings/'.$drawingB->uuid.'/units', [
        'unit' => 'mm',
        'metres_per_unit' => 0.001,
    ])->assertNotFound();
    $this->post('/api/takeoff-workspaces/'.$workspaceB->uuid.'/drawings', [
        'title' => 'Unauthorized upload',
        'file' => UploadedFile::fake()->createWithContent('unauthorized.dxf', sampleTakeoffDxf()),
    ])->assertNotFound();
});

test('DXF parsing captures format version and unresolved external dependencies', function () {
    Storage::fake('local');
    Queue::fake();

    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $workspace = createTakeoffWorkspace($company, $user);
    $response = $this->actingAs($user)->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', [
        'title' => 'Plan with xref',
        'file' => UploadedFile::fake()->createWithContent('plan.dxf', sampleTakeoffDxf()),
    ])->assertCreated();
    $drawing = Drawing::query()->findOrFail($response->json('id'));

    (new ProcessDrawingImport($drawing->id, $company->id))->handle(new DxfParser);

    expect($drawing->refresh()->parse_status)->toBe(Drawing::STATUS_COMPLETE)
        ->and($drawing->format_version)->toBe('AC1027')
        ->and($drawing->metadata['units'])->toBe('4')
        ->and($drawing->metadata['inspection']['unit'])->toBe('mm')
        ->and($drawing->metadata['inspection']['unit_confirmed'])->toBeFalse()
        ->and($drawing->metadata['inspection']['entities'][0]['handle'])->toBe('10')
        ->and($drawing->metadata['inspection']['extents'])->toEqual([
            'min_x' => 0,
            'min_y' => 0,
            'max_x' => 3,
            'max_y' => 4,
        ])
        ->and($drawing->dependencies)->toBe([
            ['type' => 'xref', 'reference' => 'external.dxf', 'status' => 'missing'],
        ]);
});

test('the inspector confirms units against an authorized source revision', function () {
    Storage::fake('local');
    Queue::fake();

    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $workspace = createTakeoffWorkspace($company, $user);
    $this->actingAs($user);

    $firstResponse = $this->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', [
        'title' => 'Floor plan',
        'file' => UploadedFile::fake()->createWithContent('floor-plan.dxf', sampleTakeoffDxf()),
    ])->assertCreated();
    $firstRevision = Drawing::query()->findOrFail($firstResponse->json('id'));
    (new ProcessDrawingImport($firstRevision->id, $company->id))->handle(new DxfParser);

    $secondResponse = $this->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', [
        'title' => 'Floor plan',
        'drawing_uuid' => $firstRevision->drawing_group_uuid,
        'file' => UploadedFile::fake()->createWithContent('floor-plan-rev2.dxf', sampleTakeoffDxf()),
    ])->assertCreated();
    $secondRevision = Drawing::query()->findOrFail($secondResponse->json('id'));
    (new ProcessDrawingImport($secondRevision->id, $company->id))->handle(new DxfParser);

    $this->get('/takeoff-drawings/'.$secondRevision->uuid.'/inspector')
        ->assertOk()
        ->assertSee('Entity properties')
        ->assertSee('Revision 2');

    $this->postJson('/takeoff-drawings/'.$secondRevision->uuid.'/units', [
        'unit' => 'ft',
        'metres_per_unit' => 0.3048,
    ])->assertOk()
        ->assertJsonPath('drawing_uuid', $secondRevision->uuid)
        ->assertJsonPath('revision_number', 2)
        ->assertJsonPath('inspection.unit_label', 'Feet')
        ->assertJsonPath('inspection.unit_confirmed', true);

    $this->postJson('/takeoff-drawings/'.$firstRevision->uuid.'/units', [
        'unit' => 'custom',
        'unit_label' => 'site unit',
        'metres_per_unit' => 1,
    ])->assertOk()
        ->assertJsonPath('revision_number', 1);

    expect($secondRevision->refresh()->metadata['inspection']['metres_per_unit'])->toBe(0.3048)
        ->and($firstRevision->refresh()->metadata['inspection']['unit_label'])->toBe('site unit');

    $this->postJson('/takeoff-drawings/'.$secondRevision->uuid.'/units', [
        'unit' => 'mm',
        'metres_per_unit' => '1e999',
    ])->assertUnprocessable();
});

test('a tenant can download its own original without serving it inline', function () {
    Storage::fake('local');
    Queue::fake();

    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $workspace = createTakeoffWorkspace($company, $user);
    $response = $this->actingAs($user)->post('/api/takeoff-workspaces/'.$workspace->uuid.'/drawings', [
        'title' => 'Download plan',
        'file' => UploadedFile::fake()->createWithContent('plan.dxf', sampleTakeoffDxf()),
    ])->assertCreated();
    $drawing = Drawing::query()->findOrFail($response->json('id'));

    $this->get('/api/takeoff-drawings/'.$drawing->uuid.'/download')
        ->assertOk()
        ->assertHeader('content-type', 'application/octet-stream')
        ->assertHeader('x-content-type-options', 'nosniff');
});

test('uploads reject unsupported extensions and DXF files larger than the parser limit', function () {
    Storage::fake('local');
    Queue::fake();

    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    $workspace = createTakeoffWorkspace($company, $user);
    $url = '/api/takeoff-workspaces/'.$workspace->uuid.'/drawings';

    $this->actingAs($user)->post($url, [
        'title' => 'Executable',
        'file' => UploadedFile::fake()->createWithContent('malware.exe', 'not a drawing'),
    ])->assertUnprocessable();

    $this->post($url, [
        'title' => 'Oversized',
        'file' => UploadedFile::fake()->createWithContent('oversized.dxf', str_repeat('0', 1_048_577)),
    ])->assertUnprocessable();
});
