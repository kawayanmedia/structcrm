# ConstructFlow — Architecture Guide

**Version:** 2.0  
**Stack Target:** Laravel 13 / PHP 8.4+ / Livewire 3 & Volt / Tailwind CSS 4  

---

## 1. System Technology Stack

```
┌─────────────────────────────────────────────────────────────────┐
│                       Frontend Presentation                     │
│    Livewire 3 + Volt  │  Alpine.js  │  Tailwind CSS 4 (Vite)    │
└─────────────────────────────────────────────────────────────────┘
                                │
                                ▼
┌─────────────────────────────────────────────────────────────────┐
│                      Application & Domain                       │
│    Laravel 13 (PHP 8.4+)  │  Laravel Breeze  │  Pest PHP     │
└─────────────────────────────────────────────────────────────────┘
                                │
                ┌───────────────┴───────────────┐
                ▼                               ▼
┌───────────────────────────────┐   ┌───────────────────────────────┐
│        Data Persistence       │   │   Background & Queue Layer    │
│      MySQL 8.0+ / InnoDB      │   │    Redis 7.0+ & Horizon      │
└───────────────────────────────┘   └───────────────────────────────┘
```

| Component | Technology | Version | Purpose |
| :--- | :--- | :--- | :--- |
| **Language** | PHP | 8.4+ | Core execution runtime with modern property hooks and type safety. |
| **Framework** | Laravel | 13.x | Application engine, routing, ORM, queues, and container. |
| **Reactive UI** | Livewire + Volt | 3.x | Component-driven reactive UI without full SPA frontend overhead. |
| **Client Scripting** | Alpine.js | 3.x | Lightweight DOM behavior, dropdowns, and client-side modal state. |
| **Styling** | Tailwind CSS | 4.x | Utility-first styling compiled via Vite engine. |
| **Database** | MySQL | 8.0+ | Relational data persistence with foreign keys and transactional integrity. |
| **Cache & Queue** | Redis + Horizon | 7.0+ | Fast session caching, lock management, and queue worker dashboard. |
| **File Storage** | Amazon S3 | API v3 | Cloud object storage for site photos, blueprints, and exported PDFs. |
| **Testing** | Pest PHP | 3.x | Expressive, modern test suite for unit, feature, and architecture tests. |

---

## 2. Layered Architecture Pattern

ConstructFlow follows a **Thin Presentation / Action-Oriented Layered Architecture** to keep domain logic clean, testable, and decoupled from the web transport.

```
Request ──► Middleware (Tenant Verification)
                 │
                 ▼
         Livewire / Volt Component (Presentation)
                 │
                 ▼
          Form Request / Validation Rules
                 │
                 ▼
            Action Class (App\Actions\*) ◄── Executed in Transaction
                 │
        ┌────────┴────────┐
        ▼                 ▼
   Eloquent Model     Event Dispatch (App\Events\*)
   (Global Scope)         │
                          ▼
                     Queued Job / Listener (App\Jobs\*)
```

### Layer Breakdown

1. **Presentation Layer (`App\Livewire\...` or Volt Components):**
   * Handles user interaction, form input binding, and view rendering.
   * **Strict Rule:** No complex SQL queries or direct business transactions inside components. Delegates immediately to Action classes.

2. **Validation Layer (`App\Http\Requests\...`):**
   * Encapsulates parameter validation, input sanitization, and basic authorization rules.

3. **Action Layer (`App\Actions\...`):**
   * Single-responsibility PHP classes that perform atomic business transactions (e.g., `CreateProjectAction`, `ApproveChangeOrderAction`, `GenerateInvoiceAction`).
   * Wrapped in database transactions (`DB::transaction`) to ensure atomicity.

4. **Domain Model Layer (`App\Models\...`):**
   * Eloquent models augmented with relationship definitions, accessors, mutators, and custom query builders.
   * Implements `BelongsToTenant` trait for multi-tenant data isolation.

5. **Security & Policy Layer (`App\Policies\...`):**
   * Model-level authorization ensuring users can only read/update resources belonging to their active `company_id`.

6. **Asynchronous Layer (`App\Jobs\...`, `App\Events\...`):**
   * Non-blocking queue processing for PDF rendering, email dispatch, S3 image optimization, and notification broadcasting.

---

## 3. Multi-Tenancy Architecture

ConstructFlow implements a **Single-Database Multi-Tenant Isolation Pattern** for optimal scalability, simplified migrations, and cost-efficient database pooling.

### 3.1 Tenant Isolation Strategy
Every database table containing client or project data includes a `company_id` foreign key column referencing `companies.id`.

```php
namespace App\Traits;

use App\Models\Scopes\TenantScope;

trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope());

        static::creating(function ($model) {
            if (auth()->check() && ! $model->company_id) {
                $model->company_id = auth()->user()->company_id;
            }
        });
    }
}
```

### 3.2 Tenant Global Scope
```php
namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (auth()->check()) {
            $builder->where($model->getTable() . '.company_id', auth()->user()->company_id);
        }
    }
}
```

---

## 4. Directory & Namespace Structure

```
app/
├── Actions/                  # Single-purpose business transaction actions
│   ├── Clients/
│   ├── Projects/
│   ├── Estimates/
│   ├── DailyLogs/
│   └── Invoices/
├── Console/                  # Scheduled artisan commands
├── Events/                   # Domain event triggers
├── Http/
│   ├── Controllers/          # API & Web controllers
│   ├── Middleware/           # IdentifyTenant, VerifySubscription
│   └── Requests/             # Form validation classes
├── Jobs/                     # Queued async jobs (PDFs, S3 resize, Emails)
├── Livewire/                 # Livewire full-page & nested components
├── Models/                   # Eloquent Models
│   └── Scopes/               # TenantScope
├── Notifications/            # Multi-channel notifications
├── Policies/                 # Policy authorization classes
├── Services/                 # Third-party integrations (Stripe, S3, PDF)
└── Traits/                   # BelongsToTenant, HasUuid
```

---

## 5. Development Principles & Code Standards

### Core Guidelines
* **SOLID Principles:** Single Responsibility per Action class, Open-Closed design for modules, Interface segregation for services.
* **PSR-12 Compliance:** Strictly formatted code enforced via `laravel/pint`.
* **Zero Fat Controllers / Components:** Livewire components only collect input and trigger Actions.
* **No Logic in Blade:** Blade templates only present pre-computed view data.
* **Strict Type Declarations:** Every method must have explicit argument types and return type declarations (`declare(strict_types=1);`).

---

## 6. Testing & Quality Assurance Strategy

ConstructFlow utilizes **Pest PHP** for comprehensive automated testing across three tiers:

1. **Unit Tests (`tests/Unit`):** Isolated tests for Action classes, value objects, and utility helpers without database overhead.
2. **Feature Tests (`tests/Feature`):** Full end-to-end component tests verifying Livewire inputs, policy enforcement, database mutations, and queue dispatch.
3. **Tenant Security Tests (`tests/Feature/TenancyTest.php`):** Dedicated assertion suite ensuring User A in Company 1 cannot access, modify, or leak data to User B in Company 2.

```php
test('user cannot view projects belonging to another tenant', function () {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();

    $userA = User::factory()->create(['company_id' => $companyA->id]);
    $projectB = Project::factory()->create(['company_id' => $companyB->id]);

    $this->actingAs($userA);

    expect(Project::find($projectB->id))->toBeNull();
});
```

---

## 7. CAD takeoff phase 0 (2026-12-25)

**Decision: research only; do not connect this prototype to uploads, queues, estimates or BOQs.** No parser, DWG SDK, schema or accuracy threshold is approved. A selected line's length is not a material takeoff. An engineer must determine scope, scale, material, waste and quantities before any estimate is created.

### Existing integration points

| Concern | Current implementation and implications |
| --- | --- |
| Estimates | `Sales\Models\Estimate` is tenant scoped; `EstimateItem` belongs to it but is not independently tenant scoped. `CreateEstimateAction::execute` writes items transactionally and computes totals. `StoreEstimateRequest` requires integer quantities, so a fractional CAD length cannot be transferred without a deliberate model/API decision. |
| BOQ | `Finance\Models\BoqItem` has float quantity, unit, cost code and integer-cent prices. `ImportBoqAction::execute` imports rows using `Money::fromDecimal`; `Finance\Imports\BoqImport` reads heading rows. Neither provides CAD provenance. No estimate/BOQ export implementation was found in the application; do not assume spreadsheet export exists. |
| Money and suppliers | `Common\ValueObjects\Money` represents cents; `Sales\Models\Supplier` is tenant scoped and `SupplierPolicy` requires `manage_suppliers` for changes. Geometry does not determine supplier or price. |
| Documents | `ProjectManagement\Models\Document` is tenant scoped. `StoreDocumentRequest` authorizes creation, validates the project belongs to the company, limits uploads to 10 MiB and stores in `documents` on the default disk. `DeleteDocumentAction` soft-deletes the row, not the stored file. `DocumentResource` uses `Storage::url`; this is not a CAD access-control design. |
| Authorization and tenancy | `EstimatePolicy` checks company and `manage_estimates` for changes; `UpdateEstimateRequest` and `UpdateDocumentRequest` authorize through policies. API resources in `routes/api.php` use `auth:sanctum` and `throttle:api`. `BelongsToTenant` uses `TenantScope`, which filters only when a user is authenticated: a future job must explicitly carry and enforce company ownership, including for document, project and result reads. |
| Storage and jobs | `config/filesystems.php` defaults to the local private disk but allows configuration overrides; `config/queue.php` defaults to the database queue. There is no CAD job. Existing `Marketing\Jobs\SyncResendContactJob` and queued `Sales\Notifications\ClientInvitation` are examples, not evidence of process isolation. |

### DXF experiment and boundary

`Sales\Services\DxfTakeoffPrototype::parse` takes an in-memory text string, limits it to 1 MiB, rejects NULs, malformed group pairs and missing EOF, and retains each record's section, type, one-based group-pair position and repeated raw group values. `$INSUNITS` is returned as an uninterpreted code. Layers (`LAYER`), blocks (`BLOCK`/`ENDBLK`), block inserts, dimensions, layout names (`410`), xref flags and paths can be inspected as raw records; xrefs are **never opened**. Geometry records, including polylines, are not normalized. It does not validate the full DXF specification, recover damaged files, parse binary DXF, resolve block transforms, interpret dimensions, curves, bulges, OCS, nested inserts or layouts, or detect all unsupported constructs. Values are trimmed; positions refer to the original group-pair order. Treat all input and retained text as untrusted.

`measureLine($drawing, $handle, $metresPerDrawingUnit)` accepts one uniquely selected, untransformed, model-space 2D `LINE` and an explicitly supplied positive scale. It returns a BOQ-shaped **review candidate**, including layer, handle, pair position, scale and length in metres; it does not calculate materials, pricing or persist anything. It rejects ambiguous, paper-space, 3D and non-LINE selections. Missing or misleading units, other entities, external references, duplicate geometry, scale, layout and construction meaning still require human review. Pair positions and handles are meaningful only with the exact source file: a future implementation must record an immutable file digest/version, parser/version, selection, units and engineer approval alongside each result. Do not silently drop unsupported entities or treat this example as a complete takeoff.

The focused example and negative cases are in `tests/Unit/Domains/Sales/DxfTakeoffPrototypeTest.php`. Run with `php artisan test --compact tests/Unit/Domains/Sales/DxfTakeoffPrototypeTest.php` after installing the locked dependencies with PHP 8.4.1 or later. This code has no network, subprocess or persistence entry point.

### Parser, conversion and fallback decisions

| Option | Phase 0 assessment |
| --- | --- |
| DXF | Evaluate [ezdxf](https://github.com/mozman/ezdxf/blob/master/LICENSE) (MIT) as a candidate, not an approved dependency. Its [units](https://github.com/mozman/ezdxf/blob/master/docs/source/concepts/units.rst) and [coordinate-system](https://github.com/mozman/ezdxf/blob/master/docs/source/concepts/ocs.rst) documentation illustrates why unit and transform handling need explicit tests. Compare its outputs against the reference corpus before selecting it. |
| DWG | Prefer requesting a native DXF export initially; do not automatically convert or claim fidelity. Evaluate an isolated [ODA File Converter](https://github.com/mozman/ezdxf/blob/master/docs/source/addons/odafc.rst) trial against engineer-verified source DWGs and DXFs. Its vendor terms, server/headless use, redistribution, supported versions and prices must be confirmed in writing before deployment; Linux may need a display/headless setup. Compare [LibreDWG `dwg2dxf`](https://github.com/LibreDWG/libredwg/blob/master/programs/dwg2dxf.1) (GPL-3.0-or-later: legal review required) and a commercial ODA SDK or Autodesk cloud service (vendor quote, per-file/storage/egress costs and data residency/retention must be checked). No costs, licensing permission or conversion fidelity have been verified. A cloud service additionally needs customer consent for third-party processing and a deletion policy. |
| PDF/image | If CAD is missing, unsupported or unreliable, offer a separately reviewed manual measurement workflow using a rendered PDF/image and an engineer-confirmed scale. Vector PDF text/geometry and scanned images differ; OCR is only a possible aid. [PDF.js](https://github.com/mozilla/pdf.js/blob/master/examples/node/pdf2png/pdf2png.mjs) can render pages; it does not reconstruct CAD semantics. Never automatically substitute an unverified raster measurement. |
| Future formats | IFC/Revit/BIM are deferred. A future adapter boundary should preserve source format/version, entity identifiers, coordinate systems, units, relationships and provenance independently of the measurement/review workflow. No schema or adapter is committed now. |

### Evidence and benchmark protocol

One **synthetic smoke measurement**, not a residential corpus benchmark: on Linux x86_64, PHP 8.3.6 CLI with Xdebug loaded, `/usr/bin/time` launched a fresh PHP process with 5,000 generated model-space LINE records (235,716 bytes, all 3,000 × 4,000 drawing units, scale 0.001). One run returned 5,000 records and a 5 m selected line; parse plus selection was 37.923 ms, PHP peak allocated memory 16,781,312 bytes, process wall time 0.07 s and max RSS 61,252 KiB. This includes no real file, converter, worker sandbox or accuracy comparison; it is not representative and cannot establish compatibility, performance capacity or isolation overhead.

Reproduce the smoke measurement from the repository root:

```sh
/usr/bin/time -f 'elapsed=%e maxrss_kib=%M' php -r '
require "app/Domains/Sales/Services/DxfTakeoffPrototype.php";
$d="0\nSECTION\n2\nHEADER\n9\n\$INSUNITS\n70\n4\n0\nENDSEC\n0\nSECTION\n2\nENTITIES\n";
for ($i=0; $i<5000; $i++) {
    $d.="0\nLINE\n5\n".dechex($i+1)."\n8\nWalls\n10\n0\n20\n0\n11\n3000\n21\n4000\n";
}
$d.="0\nENDSEC\n0\nEOF\n";
$p=new App\Domains\Sales\Services\DxfTakeoffPrototype;
$start=hrtime(true);
$r=$p->parse($d);
$item=$p->measureLine($r,"1",0.001);
printf("bytes=%d records=%d parse_and_measure_ms=%.3f peak_php_bytes=%d quantity=%.1f\n",strlen($d),count($r["records"]),(hrtime(true)-$start)/1e6,memory_get_peak_usage(true),$item["quantity"]);
'
```

Before any production choice, benchmark candidate versions on identical consented inputs, hardware and cold/warm runs; report file/version, bytes, entity counts, failures, wall/CPU time, peak RSS, p50/p95, throughput and reviewed quantity differences, including conversions and fallback. Compare in-process and per-job sandboxed workers separately, measuring startup overhead, timeouts, memory and concurrency; no isolation benchmark has yet been run. On the smoke-test host, `unshare --user --map-root-user --net true` failed with `Operation not permitted`, so the fresh process above is **not** a verified sandbox. Proposed deployment controls to validate, not current guarantees: private ephemeral workspace, unprivileged user, no network, read-only runtime, CPU/memory/process/file-size/time limits, bounded queue concurrency, no xref fetching, cleanup on success/failure, idempotency and tenant-scoped result access. The prototype's 1 MiB input cap is not a production worker limit.

### Reference corpus and release gate

Recruit rights holders and engineers with written, revocable consent covering internal processing, retention, access and any third-party conversion; record permitted use and deletion dates. Store drawings and derived artifacts privately, keyed by digest, with tenant/access controls; never commit drawings or personal information. Include synthetic and consented residential plans across CAD versions, metric/imperial/unspecified units, layers, blocks and nested transforms, dimensions, model/paper layouts, xrefs (missing and present), curves, dense/corrupt files and PDF/scans. Track expected unsupported cases rather than excluding failures.

For each versioned drawing, retain an independent engineer-verified takeoff, scope, units, assumptions, source references and reviewer sign-off; record disagreements and revisions. Blindly compare per-item quantities and provenance, omissions, false positives and manual corrections, with agreed tolerances set **before** testing. Select a parser/converter and production limits only after results, license/security review and stakeholder approval. No engineer-verified reference corpus, compatibility results, accuracy claims or worker-isolation results exist in this phase.
