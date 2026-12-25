# Struct AI Takeoff & Estimator — Product Requirements

**Product:** Struct CRM / ConstructFlow  
**Initial market:** Philippine residential contractors and home builders  
**Workflow:** AI-assisted extraction → engineer review and correction → deterministic calculations → approved BOQ and estimate  
**Status:** Proposed product specification

## 1. Product vision

Allow a residential contractor or engineer to upload a construction drawing set and produce a traceable, editable preliminary quantity takeoff and cost estimate without manually measuring every item from scratch.

AI proposes drawing interpretations and quantities; engineers validate them. Only reviewed quantities and configured prices can flow into an approved estimate or client quotation. This feature accelerates estimating; it does not replace professional judgment.

## 2. Problem and users

Estimators commonly review architectural and engineering drawings, measure dimensions, prepare quantity takeoffs, look up material and labor prices, and transfer results into spreadsheets or quotations. The work is repetitive, time-consuming, difficult to audit, and vulnerable to omissions and transcription errors.

| Persona | Responsibilities |
| --- | --- |
| Owner / Contractor | Configures company pricing and markup; approves commercial estimates. |
| Estimator | Uploads plans, reviews takeoff, maintains BOQ and estimate lines. |
| Engineer | Validates drawing interpretation, dimensions, scope, assumptions, and quantities. |
| Project Manager | Uses approved estimate as project budget and baseline. |
| Accountant / Procurement | Maintains supplier price references and reviews cost breakdowns. |

Use existing company roles and permissions where possible. Add granular permissions for drawing upload, takeoff editing, cost-data management, takeoff approval, and estimate approval.

## 3. Goals and success measures

- Reduce time to prepare a first-pass residential takeoff.
- Keep every suggested quantity traceable to drawing, sheet, region, measurement, and calculation.
- Make assumptions, missing information, and low-confidence detections visible.
- Let engineers correct, accept, reject, or manually add takeoff items.
- Reuse company-specific supplier prices, labor rates, productivity assumptions, and markups.
- Convert approved BOQ lines into Struct's existing estimate workflow.

Measure time from upload to reviewable takeoff; acceptance/edit/rejection rates; variance from engineer-approved quantities; percentage of lines with traceable sources; time from review to estimate; and estimates converted to projects. Do not advertise accuracy guarantees until representative field validation is complete.

## 4. MVP scope

### 4.1 Drawing intake and workspace
- Create a takeoff workspace linked to a company and optionally a lead, client, or project.
- Upload PDF drawing sets and common raster images for individual sheets.
- Preserve originals; store file metadata, uploader, timestamps, and document versions.
- Extract PDF page count, page dimensions, text, and metadata asynchronously.
- Let users name and classify sheets: architectural floor plan, elevation, section, structural, electrical, plumbing, or other.
- Show processing status and actionable errors.
- Enforce file type/size limits, safe file handling, private storage, and authorized temporary download links.

**MVP format boundary:** PDF and raster images first. Native DWG/DXF/IFC parsing is a later integration. Users can export CAD drawings to PDF for the initial workflow.

### 4.2 Drawing viewer and scale calibration
- Render pages with zoom and pan.
- Let reviewers calibrate scale using a known dimension or scale annotation.
- Store calibration per sheet, including units, source, and reviewer.
- Support mm, cm, m, ft, and in conversions.
- Flag missing, conflicting, or unverified scale.
- Never infer real-world measurements from pixels without validated scale.

### 4.3 AI-assisted interpretation
- Process eligible sheets asynchronously.
- Extract visible text, dimension strings, symbols, candidate room labels, and candidate geometry/measurement regions where supported.
- Return structured candidate records with sheet/page, bounding region, detected value/unit, proposed item/category, extraction method, and confidence.
- Preserve source coordinates so reviewers can locate suggestions on the drawing.
- Show uncertainty and missing information rather than silently filling gaps.
- Retain extraction runs for audit and debugging; support safe retries.
- Treat AI output as untrusted: validate schema, units, ranges, and tenant ownership before persistence or calculation.

### 4.4 Engineer review workspace
- Show candidate items in an editable table grouped by sheet and work category, with the source drawing region.
- Allow accept, edit, reject, split, combine, and manual creation.
- Capture quantity, unit, formula/method, assumptions, waste factor, reviewer, status, and notes.
- Use statuses such as pending, accepted, corrected, rejected, and needs clarification.
- Require explicit review before an item can be priced.
- Maintain revision history for quantities, formulas, and review decisions.

### 4.5 Deterministic quantity engine
- Calculate using tested, versioned application formulas; never delegate final arithmetic to an LLM.
- Start with count, length, area, and volume primitives.
- Support configurable assembly/formula templates for common residential work items.
- Distinguish gross quantity, deductions, net quantity, waste allowance, and priced quantity.
- Store formula inputs and formula version so calculations are reproducible.
- Flag missing dimensions and assumptions. Do not fabricate wall heights, slab thicknesses, reinforcement schedules, or specifications.

### 4.6 Philippine cost library
- Support company-managed materials, labor, equipment, subcontract, and other direct-cost items.
- Store unit, currency (PHP initially), unit price, supplier/source, effective date, location/region, and notes.
- Support multiple supplier references and price history.
- Support configurable labor trade/rate and productivity assumptions.
- Support waste, overhead, profit/markup, contingency, and tax settings; tax treatment must be explicit and company-reviewed.
- Snapshot selected unit costs and effective dates when pricing an estimate; later catalog updates must not rewrite historical estimates.
- Clearly identify sample data. Production prices must be supplied or verified by the customer; never present stale/sample prices as current market rates.

### 4.7 BOQ and CRM integration
- Generate BOQ grouped by work section with description, unit, reviewed quantity, unit rate, amount, assumptions, and source reference.
- Let estimators select reviewed BOQ lines for conversion to estimate line items.
- Integrate with Struct's existing estimate and estimate-item domain; do not create a parallel financial ledger.
- Preserve links from estimate line to BOQ item, takeoff revision, and price snapshot.
- Reuse existing estimate approval, quotation/PDF, client, and estimate-to-project workflows where available.
- Require authorized commercial approval before sending a quotation.

## 5. Out of scope for first release

- Replacing a licensed engineer, architect, quantity surveyor, or professional estimator.
- Structural design, reinforcement design, load calculations, code compliance, or safety certification.
- Automatic approval or sending of quotations without human approval.
- Guaranteed fully automatic takeoff from arbitrary drawings.
- Native CAD/BIM authoring or full DWG/DXF/IFC parsing.
- Commercial, industrial, infrastructure, or civil works estimating.
- Live nationwide material-price scraping or claims of authoritative regional pricing.
- Procurement orders generated solely from unapproved AI output.

## 6. User journey

1. Estimator creates a workspace from a lead, client, or project.
2. Uploads a PDF drawing set and classifies relevant sheets.
3. System validates and processes files in background jobs.
4. Estimator calibrates scale on sheets requiring measurement.
5. AI proposes observations and candidate takeoff items.
6. Engineer reviews each suggestion, corrects quantities, and records assumptions.
7. Deterministic engine calculates reviewed quantities and assembly totals.
8. Estimator applies company cost data and reviews missing or stale prices.
9. Authorized user approves BOQ; authorized commercial approver reviews estimate.
10. User generates BOQ and quotation, then optionally converts approved estimate into a Struct project.

## 7. Functional acceptance criteria

- Every drawing and takeoff record is isolated by company; tests cover files, sheets, extraction runs, items, price lists, and exports.
- Uploaded files are never publicly accessible; access requires an authorized tenant user.
- An item cannot be priced or approved while required scale, quantity, unit, or review fields are unresolved.
- Every AI suggestion shows source sheet/page and confidence, or explicitly says confidence is unavailable.
- Reviewers can edit or reject suggestions without losing the original AI output.
- Every calculated quantity is reproducible from stored inputs and formula version.
- Every price used in an estimate is snapshotted with currency, unit, source, and effective date.
- Updating the cost library does not change an already-issued estimate.
- Unreviewed AI suggestions cannot enter an approved estimate.
- BOQ export totals reconcile with the estimate lines selected for conversion.
- Approval, edit, rejection, price change, and export actions are auditable.
- Queue failures and unsupported files are visible and safely retryable without duplicate records.

## 8. Non-functional requirements and architecture

Follow the repository's Laravel 13, PHP 8.4+, Livewire 3/Volt, Tailwind 4, MySQL, Redis/queue, and S3-compatible storage conventions. Keep Livewire components thin; use domain Actions/services for workflows and calculation logic. Use queued jobs for rendering, OCR/AI extraction, and report generation. Make processing idempotent and safe to retry.

Apply tenant scopes and policies at every read/write boundary, including queued jobs and file access. Put AI providers behind an interface. Record provider, model/version, prompt/config version, processing time, and failure metadata without unnecessarily logging drawing content. Provide retention/deletion controls. Include Pest tests for calculations, permissions, tenant isolation, job retries, and estimate integration.

## 9. Proposed domain concepts

Names are provisional and must be reconciled with existing models before migrations:

- Takeoff workspace: company and optional CRM/project linkage.
- Takeoff documents: original drawing files and versions.
- Takeoff sheets: page metadata, classification, and scale calibration.
- Extraction runs: queued processing attempts and provider metadata.
- Observations: source-linked candidate detections and confidence.
- Takeoff items: editable measurement/BOQ records, formulas, assumptions, and review state.
- Item revisions or audit events: immutable change history.
- Cost catalog items and dated price records: company cost library and price history.
- Approval events: only if existing audit patterns do not already cover this.

All company-owned records must carry tenant ownership. Link to existing estimates and estimate items rather than duplicating them.

## 10. Implementation roadmap

### Phase 0 — Discovery and technical validation
- Audit existing Estimate, EstimateItem, Document, Supplier, Money, authorization, storage, and queue implementations.
- Confirm how estimate lines can reference BOQ items and price snapshots.
- Select PDF rendering and OCR/vision approach; benchmark representative residential drawings.
- Define supported drawing conventions, file limits, retention, provider cost controls, and acceptance dataset.
- Deliver architecture decisions and a small end-to-end prototype.

**Exit gate:** A representative residential PDF can be rendered, calibrated, and reviewed with a traceable measurement prototype.

### Phase 1 — Secure drawing workspace
- Tenant-scoped workspace, PDF/image upload, document versioning, sheet list, viewer, scale calibration, queue status, and audit events.
- Validate storage privacy, policies, and cross-tenant tests.

**Exit gate:** Users can securely upload and inspect drawings, calibrate a sheet, and retain versions.

### Phase 2 — AI-assisted extraction and review
- Provider abstraction, OCR/text and candidate geometry extraction, structured observations, source coordinates, confidence/uncertainty, and retryable jobs.
- Review UI for accept/edit/reject/manual add and revision history.

**Exit gate:** Suggestions are reviewable and no unapproved suggestion can enter a priced BOQ.

### Phase 3 — Quantity and assembly engine
- Versioned formulas for count, length, area, and volume.
- Residential work item templates, unit conversions, waste/deduction handling, calculation trace, and warnings.
- Engineer review and BOQ approval.

**Exit gate:** Approved quantities reproduce from stored formula inputs and pass an agreed benchmark.

### Phase 4 — Philippine cost library and estimate integration
- Company cost catalog, supplier price history, labor rates/productivity, dated price snapshots, configurable markups and taxes.
- BOQ-to-existing-estimate mapping, approval, PDF export, quotation, and project conversion.

**Exit gate:** A reviewed residential BOQ produces a traceable estimate whose totals reconcile with Struct's existing financial records.

### Phase 5 — Pilot and quality improvement
- Pilot with a small group of residential contractors/engineers using consented representative drawing sets.
- Compare AI suggestions with engineer-approved takeoffs; track time saved, edits, omissions, and cost per sheet.
- Improve supported patterns and publish limitations.

**Exit gate:** Pilot users confirm workflow value and quality thresholds are agreed from measured results.

### Phase 6 — Expanded drawing support
- Evaluate native DXF/DWG and IFC/BIM integrations, elevations/sections/structural sheets, more assemblies, and regional cost data.
- Expand only after the residential PDF workflow is validated.

## 11. Risks and mitigations

| Risk | Mitigation |
| --- | --- |
| Poor scans or inconsistent conventions | Image quality checks, unsupported-state, human correction, representative benchmark. |
| Incorrect scale or units | Per-sheet calibration, visible source, validation, and warnings. |
| Hallucinated dimensions/components | Source-linked observations, uncertainty, no silent defaults, mandatory review. |
| False precision in costs | Dated company prices, source labels, assumptions, and snapshots. |
| Tenant leakage through files/jobs | Tenant-aware authorization at every boundary and isolation tests. |
| Slow or expensive processing | Async jobs, page limits, cost telemetry, caching, retry controls, provider abstraction. |
| Scope expands into full BIM/engineering | Residential PDF MVP boundary and phase exit gates. |

## 12. Product principles

1. Human approval is mandatory; AI output is a draft, not professional certification.
2. Every quantity and cost has an explainable source or explicit manual basis.
3. Final quantities and totals use deterministic, tested application code.
4. Missing data and uncertainty remain visible.
5. Tenant isolation is foundational.
6. Integrate with Struct's existing CRM, estimates, suppliers, projects, permissions, and financial workflows.
7. Validate residential PDF workflows before expanding to every construction discipline.
