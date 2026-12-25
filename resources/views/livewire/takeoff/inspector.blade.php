<?php

use App\Domains\Takeoff\Models\Drawing;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts.app')] class extends Component {
    public Drawing $drawing;

    public function mount(Drawing $drawing): void
    {
        $this->authorize('view', $drawing);
        $this->drawing = $drawing;
    }
}; ?>

<div
    id="cad-inspector"
    data-inspection="{{ json_encode($drawing->metadata['inspection'] ?? [], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_HEX_TAG) }}"
    data-unit-url="{{ route('takeoff-drawings.confirm-units', $drawing) }}"
    data-csrf-token="{{ csrf_token() }}"
    data-format="{{ $drawing->format }}"
    data-status="{{ $drawing->parse_status }}"
    data-revision="{{ $drawing->revision_number }}"
    data-drawing-uuid="{{ $drawing->uuid }}"
    wire:ignore
>
    <x-page-header :title="$drawing->title" description="CAD drawing inspector">
        <x-slot name="actions">
            <a href="{{ route('api.takeoff-drawings.download', $drawing) }}" class="inline-flex items-center rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50">
                Download original
            </a>
        </x-slot>
    </x-page-header>

    <div class="mt-5 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white px-4 py-3 shadow-sm ring-1 ring-gray-900/5">
        <div class="flex flex-wrap items-center gap-x-5 gap-y-1 text-sm text-gray-600">
            <span class="font-medium text-gray-900">{{ $drawing->original_filename }}</span>
            <span>Revision {{ $drawing->revision_number }}</span>
            <span>{{ strtoupper($drawing->format) }}</span>
            <span class="capitalize">{{ str_replace('_', ' ', $drawing->parse_status) }}</span>
        </div>
        <span class="text-xs text-gray-500">Source {{ $drawing->uuid }}</span>
    </div>

    @if ($drawing->format !== 'dxf')
        <div class="mt-5 space-y-4">
            <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                This {{ strtoupper($drawing->format) }} is a visual review fallback. Geometry inspection is available for DXF drawings.
            </div>
            @if ($drawing->format === 'pdf')
                <iframe
                    src="{{ route('takeoff-drawings.preview', $drawing) }}"
                    title="PDF drawing preview"
                    sandbox
                    class="h-[70vh] min-h-[32rem] w-full rounded-xl bg-white shadow-sm ring-1 ring-gray-900/5"
                ></iframe>
            @else
                <img
                    src="{{ route('takeoff-drawings.preview', $drawing) }}"
                    alt="Drawing preview for {{ $drawing->original_filename }}"
                    class="max-h-[70vh] max-w-full rounded-xl bg-white object-contain shadow-sm ring-1 ring-gray-900/5"
                >
            @endif
        </div>
    @elseif ($drawing->parse_status !== Drawing::STATUS_COMPLETE)
        <div class="mt-5 rounded-xl border border-gray-200 bg-white p-5 text-sm text-gray-700 shadow-sm">
            @if ($drawing->parse_status === Drawing::STATUS_FAILED)
                <p class="font-semibold text-red-700">The DXF could not be inspected.</p>
                <p class="mt-1">{{ $drawing->parse_error }}</p>
            @else
                <p class="font-semibold">DXF inspection is {{ str_replace('_', ' ', $drawing->parse_status) }}.</p>
                <p class="mt-1">Refresh this page after parsing completes.</p>
            @endif
        </div>
    @else
        <div class="mt-5 grid gap-4 xl:grid-cols-[15rem_minmax(0,1fr)_19rem]">
            <aside class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-900/5">
                <h2 class="text-sm font-semibold text-gray-900">Drawing space</h2>
                <label for="cad-layout" class="mt-4 block text-xs font-medium text-gray-600">Layout</label>
                <select id="cad-layout" class="mt-1 block w-full rounded-lg border-gray-300 text-sm focus:border-brand-500 focus:ring-brand-500">
                    <option value="Model">Model space</option>
                </select>
                <h3 class="mt-6 text-xs font-semibold uppercase tracking-wide text-gray-500">Layers</h3>
                <div id="cad-layers" class="mt-2 max-h-[32rem] space-y-2 overflow-y-auto" aria-live="polite"></div>
            </aside>

            <section class="min-w-0 overflow-hidden rounded-xl bg-gray-950 shadow-sm ring-1 ring-gray-900/5">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-white/10 px-4 py-3">
                    <div class="flex items-center gap-2">
                        <button id="cad-zoom-out" type="button" class="rounded-md px-2 py-1 text-sm text-gray-200 hover:bg-white/10" aria-label="Zoom out">−</button>
                        <button id="cad-zoom-in" type="button" class="rounded-md px-2 py-1 text-sm text-gray-200 hover:bg-white/10" aria-label="Zoom in">+</button>
                        <button id="cad-fit" type="button" class="rounded-md px-3 py-1 text-xs font-medium text-gray-200 hover:bg-white/10">Fit drawing</button>
                    </div>
                    <div class="flex items-center gap-3">
                        <span id="cad-linked-legend" class="hidden text-xs text-emerald-300">Green entities are linked to takeoff candidates</span>
                        <span id="cad-entity-count" class="text-xs text-gray-400"></span>
                    </div>
                </div>
                <div id="cad-canvas" class="cad-canvas relative h-[34rem] min-h-[24rem] w-full overflow-hidden" aria-label="Interactive drawing canvas">
                    <svg id="cad-svg" class="h-full w-full select-none" role="img" aria-label="DXF model-space drawing">
                        <g id="cad-world"></g>
                    </svg>
                    <div id="cad-empty" class="pointer-events-none absolute inset-0 hidden items-center justify-center px-6 text-center text-sm text-gray-400">
                        No supported entities are visible in this layout.
                    </div>
                </div>
                <p class="border-t border-white/10 px-4 py-2 text-xs text-gray-400">Scroll to zoom · drag to pan · select an entity to inspect it</p>
            </section>

            <aside class="space-y-4">
                <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-900/5">
                    <h2 class="text-sm font-semibold text-gray-900">Entity properties</h2>
                    <label for="cad-entity-list" class="mt-3 block text-xs font-medium text-gray-600">Select entity</label>
                    <select id="cad-entity-list" class="mt-1 block w-full rounded-lg border-gray-300 text-xs focus:border-brand-500 focus:ring-brand-500">
                        <option value="">No entity selected</option>
                    </select>
                    <div id="cad-properties" class="mt-4 text-sm text-gray-500">Select an entity in the drawing to view its handle, coordinates, extents, and DXF properties.</div>
                </section>

                <section class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-900/5">
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-sm font-semibold text-gray-900">Units and scale</h2>
                        <span id="cad-units-status" class="text-xs font-medium text-amber-700">Confirmation required</span>
                    </div>
                    <p id="cad-units-detected" class="mt-1 text-xs text-gray-500"></p>
                    <form id="cad-units-form" class="mt-3 space-y-3">
                        <div>
                            <label for="cad-unit" class="block text-xs font-medium text-gray-600">Drawing unit</label>
                            <select id="cad-unit" name="unit" required class="mt-1 block w-full rounded-lg border-gray-300 text-sm focus:border-brand-500 focus:ring-brand-500">
                                <option value="in">Inches</option>
                                <option value="ft">Feet</option>
                                <option value="mi">Miles</option>
                                <option value="mm">Millimeters</option>
                                <option value="cm">Centimeters</option>
                                <option value="m">Meters</option>
                                <option value="km">Kilometers</option>
                                <option value="yd">Yards</option>
                                <option value="microin">Microinches</option>
                                <option value="mil">Mils</option>
                                <option value="angstrom">Angstroms</option>
                                <option value="nm">Nanometers</option>
                                <option value="micron">Microns</option>
                                <option value="dm">Decimeters</option>
                                <option value="dam">Decameters</option>
                                <option value="hm">Hectometers</option>
                                <option value="gm">Gigameters</option>
                                <option value="au">Astronomical units</option>
                                <option value="ly">Light years</option>
                                <option value="pc">Parsecs</option>
                                <option value="custom">Custom / unitless</option>
                            </select>
                        </div>
                        <div id="cad-custom-unit-wrap" class="hidden">
                            <label for="cad-custom-unit" class="block text-xs font-medium text-gray-600">Custom unit label</label>
                            <input id="cad-custom-unit" name="unit_label" maxlength="60" class="mt-1 block w-full rounded-lg border-gray-300 text-sm focus:border-brand-500 focus:ring-brand-500">
                        </div>
                        <div>
                            <label for="cad-scale" class="block text-xs font-medium text-gray-600">Meters per drawing unit</label>
                            <input id="cad-scale" name="metres_per_unit" type="number" min="0.000000000000000001" max="1000000000000000000" step="any" required class="mt-1 block w-full rounded-lg border-gray-300 text-sm focus:border-brand-500 focus:ring-brand-500">
                        </div>
                        <p id="cad-units-error" class="hidden text-xs text-red-700" role="alert"></p>
                        <button type="submit" class="inline-flex w-full justify-center rounded-lg bg-brand-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-brand-700">Confirm units and scale</button>
                    </form>
                </section>
            </aside>
        </div>

        <section class="mt-4 grid gap-4 lg:grid-cols-2">
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-900/5">
                <h2 class="text-sm font-semibold text-gray-900">Drawing extents</h2>
                <dl id="cad-extents" class="mt-3 grid grid-cols-2 gap-3 text-xs text-gray-600"></dl>
            </div>
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-900/5">
                <h2 class="text-sm font-semibold text-gray-900">Import warnings</h2>
                <ul id="cad-warnings" class="mt-3 list-inside list-disc space-y-1 text-xs text-gray-600"></ul>
                <div id="cad-dependencies" class="mt-3 space-y-1 text-xs text-gray-600">
                    @foreach ($drawing->dependencies ?? [] as $dependency)
                        <p>{{ ucfirst($dependency['type']) }} unavailable: {{ $dependency['reference'] }}</p>
                    @endforeach
                </div>
            </div>
        </section>
    @endif
</div>
