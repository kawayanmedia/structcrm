const root = document.querySelector('#cad-inspector');

if (root && root.dataset.format === 'dxf' && root.dataset.status === 'complete') {
    const inspection = JSON.parse(root.dataset.inspection || '{}');
    const svgNamespace = 'http://www.w3.org/2000/svg';
    const canvas = document.querySelector('#cad-canvas');
    const world = document.querySelector('#cad-world');
    const layoutSelect = document.querySelector('#cad-layout');
    const layerList = document.querySelector('#cad-layers');
    const entityList = document.querySelector('#cad-entity-list');
    const properties = document.querySelector('#cad-properties');
    const emptyState = document.querySelector('#cad-empty');
    const entities = inspection.entities || [];
    const scaleFactors = {
        in: 0.0254,
        ft: 0.3048,
        mi: 1609.344,
        mm: 0.001,
        cm: 0.01,
        m: 1,
        km: 1000,
        microin: 0.0000000254,
        mil: 0.0000254,
        yd: 0.9144,
        angstrom: 0.0000000001,
        nm: 0.000000001,
        micron: 0.000001,
        dm: 0.1,
        dam: 10,
        hm: 100,
        gm: 1000000000,
        au: 149597870700,
        ly: 9460730472580800,
        pc: 30856775814913672,
    };
    const palette = ['#cbd5e1', '#f87171', '#fbbf24', '#4ade80', '#22d3ee', '#60a5fa', '#e879f9', '#f8fafc'];
    const extents = inspection.extents;
    const bounds = extents
        ? {
            minX: extents.min_x,
            minY: extents.min_y,
            maxX: extents.max_x,
            maxY: extents.max_y,
        }
        : { minX: 0, minY: 0, maxX: 1, maxY: 1 };
    const boundsWidth = Math.max(bounds.maxX - bounds.minX, 1);
    const boundsHeight = Math.max(bounds.maxY - bounds.minY, 1);
    const view = { scale: 1, x: 0, y: 0 };
    let selectedIndex = null;
    let panStart = null;

    const makeSvgElement = (name, attributes = {}) => {
        const element = document.createElementNS(svgNamespace, name);
        Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, String(value)));
        return element;
    };

    const formatNumber = (value) => Number.isFinite(value)
        ? new Intl.NumberFormat(undefined, { maximumFractionDigits: 4 }).format(value)
        : '—';

    const colorForLayer = (layer) => {
        const color = inspection.layers?.find((item) => item.name === layer)?.color;
        if (color === null || color === undefined || color === 0) {
            return palette[0];
        }
        if (color < 0) {
            return '#64748b';
        }
        return palette[color % palette.length] || palette[0];
    };

    const entityPoints = (entity) => {
        const points = [...(entity.geometry?.points || [])];
        const center = entity.geometry?.center;
        const radius = entity.geometry?.radius;
        if (center && Number.isFinite(radius) && radius > 0) {
            let angles = [];
            if (entity.type === 'CIRCLE') {
                angles = [0, 90, 180, 270];
            } else if (entity.type === 'ARC'
                && Number.isFinite(entity.geometry.start_angle)
                && Number.isFinite(entity.geometry.end_angle)) {
                const start = entity.geometry.start_angle;
                const sweep = ((entity.geometry.end_angle - start) % 360 + 360) % 360;
                angles = [start, entity.geometry.end_angle];
                [0, 90, 180, 270].forEach((angle) => {
                    const offset = ((angle - start) % 360 + 360) % 360;
                    if (offset <= sweep) {
                        angles.push(angle);
                    }
                });
            }
            angles.forEach((angle) => {
                const radians = angle * Math.PI / 180;
                points.push({
                    x: center.x + Math.cos(radians) * radius,
                    y: center.y + Math.sin(radians) * radius,
                });
            });
        }
        return points;
    };

    const entityExtents = (entity) => {
        const points = entityPoints(entity);
        if (points.length === 0) {
            return null;
        }
        return {
            minX: Math.min(...points.map(({ x }) => x)),
            minY: Math.min(...points.map(({ y }) => y)),
            maxX: Math.max(...points.map(({ x }) => x)),
            maxY: Math.max(...points.map(({ y }) => y)),
        };
    };

    const visibleEntity = (entity) => {
        const layer = inspection.layers?.find((item) => item.name === entity.layer);
        const layerCheckbox = [...layerList.querySelectorAll('input[type="checkbox"]')]
            .find((input) => input.value === entity.layer);
        return (layoutSelect.value === 'All' || entity.space === layoutSelect.value)
            && (layerCheckbox ? layerCheckbox.checked : layer?.visible !== false);
    };

    const setWorldTransform = () => {
        world.setAttribute(
            'transform',
            `translate(${view.x} ${view.y}) scale(${view.scale} ${-view.scale}) translate(${-bounds.minX} ${-bounds.maxY})`,
        );
    };

    const resetView = () => {
        const { width, height } = canvas.getBoundingClientRect();
        const padding = 36;
        view.scale = Math.max(0.000000001, Math.min(
            Math.max(width - padding * 2, 1) / boundsWidth,
            Math.max(height - padding * 2, 1) / boundsHeight,
        ));
        view.x = (width - boundsWidth * view.scale) / 2;
        view.y = (height - boundsHeight * view.scale) / 2;
        setWorldTransform();
    };

    const appendText = (parent, text, attributes = {}) => {
        const element = makeSvgElement('text', attributes);
        element.textContent = text;
        parent.append(element);
        return element;
    };

    const addEntityGeometry = (entity, index) => {
        const group = makeSvgElement('g', {
            'data-entity-index': index,
            'data-layer': entity.layer,
            'data-handle': entity.handle || '',
            'data-select-entity': 'true',
            class: `cad-entity${entity.linked_candidate ? ' cad-entity-linked' : ''}`,
            stroke: entity.linked_candidate ? '#34d399' : colorForLayer(entity.layer),
            'stroke-width': 1.5,
            fill: 'none',
            'vector-effect': 'non-scaling-stroke',
        });
        const geometry = entity.geometry || {};
        const points = geometry.points || [];
        const pointString = points.map(({ x, y }) => `${x},${y}`).join(' ');

        if (entity.type === 'LINE' && points.length >= 2) {
            group.append(makeSvgElement('line', {
                x1: points[0].x,
                y1: points[0].y,
                x2: points[1].x,
                y2: points[1].y,
            }));
        } else if (['LWPOLYLINE', 'POLYLINE', 'HATCH', 'DIMENSION'].includes(entity.type) && points.length > 0) {
            group.append(makeSvgElement(geometry.closed ? 'polygon' : 'polyline', {
                points: pointString,
                fill: entity.type === 'HATCH' ? 'rgba(96, 165, 250, 0.12)' : 'none',
            }));
            if (entity.type === 'DIMENSION' && geometry.text) {
                appendText(group, geometry.text, {
                    x: points[0].x,
                    y: points[0].y,
                    transform: 'scale(1 -1)',
                    'font-size': 14 / view.scale,
                    stroke: 'none',
                    fill: '#f8fafc',
                });
            }
        } else if (entity.type === 'CIRCLE' && geometry.center && geometry.radius > 0) {
            group.append(makeSvgElement('circle', {
                cx: geometry.center.x,
                cy: geometry.center.y,
                r: geometry.radius,
            }));
        } else if (entity.type === 'ARC' && geometry.center && geometry.radius > 0
            && Number.isFinite(geometry.start_angle) && Number.isFinite(geometry.end_angle)) {
            const start = Number(geometry.start_angle || 0) * Math.PI / 180;
            const end = Number(geometry.end_angle || 0) * Math.PI / 180;
            const startPoint = {
                x: geometry.center.x + Math.cos(start) * geometry.radius,
                y: geometry.center.y + Math.sin(start) * geometry.radius,
            };
            const endPoint = {
                x: geometry.center.x + Math.cos(end) * geometry.radius,
                y: geometry.center.y + Math.sin(end) * geometry.radius,
            };
            const sweep = ((Number(geometry.end_angle) - Number(geometry.start_angle)) % 360 + 360) % 360;
            if (sweep === 0) {
                group.append(makeSvgElement('circle', {
                    cx: geometry.center.x,
                    cy: geometry.center.y,
                    r: geometry.radius,
                }));
            } else {
                group.append(makeSvgElement('path', {
                    d: `M ${startPoint.x} ${startPoint.y} A ${geometry.radius} ${geometry.radius} 0 ${sweep > 180 ? 1 : 0} 0 ${endPoint.x} ${endPoint.y}`,
                }));
            }
        } else if (entity.type === 'TEXT' || entity.type === 'MTEXT') {
            const point = points[0];
            if (point) {
                appendText(group, geometry.text || '', {
                    x: point.x,
                    y: point.y,
                    transform: 'scale(1 -1)',
                    'font-size': 14 / view.scale,
                    stroke: 'none',
                    fill: '#f8fafc',
                });
            }
        } else if (entity.type === 'INSERT') {
            const point = points[0];
            if (point) {
                group.append(makeSvgElement('path', {
                    d: `M ${point.x} ${point.y + 5 / view.scale} L ${point.x + 5 / view.scale} ${point.y} L ${point.x} ${point.y - 5 / view.scale} L ${point.x - 5 / view.scale} ${point.y} Z`,
                    fill: 'rgba(251, 191, 36, 0.2)',
                }));
                appendText(group, geometry.block_name || 'Block', {
                    x: point.x + 7 / view.scale,
                    y: point.y,
                    transform: 'scale(1 -1)',
                    'font-size': 12 / view.scale,
                    stroke: 'none',
                    fill: '#fbbf24',
                });
            }
        } else if (points.length > 0) {
            group.append(makeSvgElement('circle', {
                cx: points[0].x,
                cy: points[0].y,
                r: 4 / view.scale,
            }));
        }

        return group;
    };

    const render = () => {
        world.replaceChildren();
        let visibleCount = 0;
        entities.forEach((entity, index) => {
            if (!visibleEntity(entity)) {
                return;
            }
            visibleCount++;
            const group = addEntityGeometry(entity, index);
            if (selectedIndex === index) {
                group.classList.add('cad-entity-selected');
            }
            world.append(group);
        });
        emptyState.classList.toggle('hidden', visibleCount !== 0);
        emptyState.classList.toggle('flex', visibleCount === 0);
        setWorldTransform();
    };

    const addDetail = (parent, label, value) => {
        const row = document.createElement('div');
        row.className = 'grid grid-cols-[5.5rem_minmax(0,1fr)] gap-2 border-b border-gray-100 py-2 last:border-0';
        const heading = document.createElement('dt');
        heading.className = 'font-medium text-gray-500';
        heading.textContent = label;
        const detail = document.createElement('dd');
        detail.className = 'break-words text-right text-gray-900';
        detail.textContent = value;
        row.append(heading, detail);
        parent.append(row);
    };

    const selectEntity = (index) => {
        selectedIndex = Number.isInteger(index) && entities[index] ? index : null;
        if (selectedIndex === null) {
            entityList.value = '';
            properties.textContent = 'Select an entity in the drawing to view its handle, coordinates, extents, and DXF properties.';
            render();
            return;
        }

        const entity = entities[selectedIndex];
        entityList.value = String(selectedIndex);
        const details = document.createElement('dl');
        details.className = 'divide-y divide-gray-100 text-xs';
        addDetail(details, 'Type', entity.type);
        addDetail(details, 'Handle', entity.handle || 'Not provided');
        addDetail(details, 'Layer', entity.layer);
        addDetail(details, 'Space', entity.space);
        addDetail(details, 'Source pair', String(entity.source_pair));
        if (entity.linked_candidate) {
            addDetail(details, 'Source link', 'Linked to takeoff candidate');
        }

        const points = entityPoints(entity);
        points.forEach((point, pointIndex) => {
            addDetail(details, points.length > 1 ? `Point ${pointIndex + 1}` : 'Coordinate', `${formatNumber(point.x)}, ${formatNumber(point.y)}`);
        });
        if (entity.geometry?.center) {
            addDetail(details, 'Center', `${formatNumber(entity.geometry.center.x)}, ${formatNumber(entity.geometry.center.y)}`);
        }
        if (entity.geometry?.radius !== null && entity.geometry?.radius !== undefined) {
            addDetail(details, 'Radius', formatNumber(entity.geometry.radius));
        }
        const entityBounds = entityExtents(entity);
        if (entityBounds) {
            addDetail(details, 'Extents', `${formatNumber(entityBounds.minX)}, ${formatNumber(entityBounds.minY)} to ${formatNumber(entityBounds.maxX)}, ${formatNumber(entityBounds.maxY)}`);
        }
        Object.entries(entity.properties || {}).forEach(([code, values]) => {
            addDetail(details, `Group ${code}`, values.join(', '));
        });
        properties.replaceChildren(details);
        render();
    };

    const updateScaleForUnit = () => {
        const unit = document.querySelector('#cad-unit').value;
        const scale = document.querySelector('#cad-scale');
        const customWrap = document.querySelector('#cad-custom-unit-wrap');
        customWrap.classList.toggle('hidden', unit !== 'custom');
        if (scaleFactors[unit]) {
            scale.value = String(scaleFactors[unit]);
        }
    };

    (inspection.layouts || ['Model']).forEach((layout) => {
        if (layout === 'Model') {
            return;
        }
        const option = document.createElement('option');
        option.value = layout;
        option.textContent = layout;
        layoutSelect.append(option);
    });

    (inspection.layers || []).forEach((layer) => {
        const label = document.createElement('label');
        label.className = 'flex items-center gap-2 text-xs text-gray-700';
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.value = layer.name;
        checkbox.checked = layer.visible !== false;
        checkbox.className = 'rounded border-gray-300 text-brand-600 focus:ring-brand-500';
        const swatch = document.createElement('span');
        swatch.className = 'h-2.5 w-2.5 shrink-0 rounded-sm';
        swatch.style.backgroundColor = colorForLayer(layer.name);
        const name = document.createElement('span');
        name.className = 'truncate';
        name.textContent = layer.name;
        label.append(checkbox, swatch, name);
        layerList.append(label);
    });

    entities.forEach((entity, index) => {
        const option = document.createElement('option');
        option.value = String(index);
        option.textContent = `${entity.type} · ${entity.handle || `pair ${entity.source_pair}`} · ${entity.layer}`;
        entityList.append(option);
    });

    const extentList = document.querySelector('#cad-extents');
    if (extents) {
        [
            ['Minimum X', extents.min_x],
            ['Minimum Y', extents.min_y],
            ['Maximum X', extents.max_x],
            ['Maximum Y', extents.max_y],
        ].forEach(([label, value]) => {
            const item = document.createElement('div');
            const heading = document.createElement('dt');
            heading.className = 'text-gray-500';
            heading.textContent = label;
            const detail = document.createElement('dd');
            detail.className = 'font-medium text-gray-900';
            detail.textContent = formatNumber(value);
            item.append(heading, detail);
            extentList.append(item);
        });
    } else {
        extentList.textContent = 'No coordinate extents could be calculated.';
    }

    const warnings = [...(inspection.warnings || [])];
    if (Object.keys(inspection.unsupported || {}).length > 0) {
        warnings.push(`Unsupported entity summary: ${Object.entries(inspection.unsupported).map(([type, count]) => `${type} (${count})`).join(', ')}`);
    }
    const warningList = document.querySelector('#cad-warnings');
    warnings.forEach((warning) => {
        const item = document.createElement('li');
        item.textContent = warning;
        warningList.append(item);
    });

    document.querySelector('#cad-entity-count').textContent = `${inspection.entity_count || entities.length} entities · ${entities.length} inspected`;
    document.querySelector('#cad-linked-legend').classList.toggle('hidden', !entities.some((entity) => entity.linked_candidate));

    const detectedUnit = document.querySelector('#cad-unit');
    detectedUnit.value = scaleFactors[inspection.unit] ? inspection.unit : 'custom';
    if (inspection.metres_per_unit) {
        document.querySelector('#cad-scale').value = String(inspection.metres_per_unit);
    } else if (scaleFactors[detectedUnit.value]) {
        document.querySelector('#cad-scale').value = String(scaleFactors[detectedUnit.value]);
    }
    if (detectedUnit.value === 'custom') {
        document.querySelector('#cad-custom-unit').value = inspection.unit_label === 'Unspecified' ? '' : inspection.unit_label || '';
    }
    document.querySelector('#cad-units-detected').textContent = inspection.unit_confirmed
        ? `Confirmed: ${inspection.unit_label} · ${inspection.metres_per_unit} m per drawing unit`
        : `Detected: ${inspection.unit_label || 'Unspecified'}${inspection.metres_per_unit ? ` · ${inspection.metres_per_unit} m per drawing unit` : ''}`;
    if (inspection.unit_confirmed) {
        const status = document.querySelector('#cad-units-status');
        status.textContent = 'Confirmed';
        status.className = 'text-xs font-medium text-green-700';
    }

    layerList.addEventListener('change', render);
    layoutSelect.addEventListener('change', render);
    entityList.addEventListener('change', () => selectEntity(entityList.value === '' ? null : Number(entityList.value)));
    world.addEventListener('click', (event) => {
        const group = event.target.closest('[data-select-entity]');
        if (group) {
            selectEntity(Number(group.dataset.entityIndex));
        }
    });
    document.querySelector('#cad-fit').addEventListener('click', resetView);
    document.querySelector('#cad-zoom-in').addEventListener('click', () => {
        const nextScale = Math.min(view.scale * 1.25, 1_000_000_000);
        view.x = canvas.clientWidth / 2 - (canvas.clientWidth / 2 - view.x) * nextScale / view.scale;
        view.y = canvas.clientHeight / 2 - (canvas.clientHeight / 2 - view.y) * nextScale / view.scale;
        view.scale = nextScale;
        render();
    });
    document.querySelector('#cad-zoom-out').addEventListener('click', () => {
        const nextScale = Math.max(view.scale / 1.25, 0.000000001);
        view.x = canvas.clientWidth / 2 - (canvas.clientWidth / 2 - view.x) * nextScale / view.scale;
        view.y = canvas.clientHeight / 2 - (canvas.clientHeight / 2 - view.y) * nextScale / view.scale;
        view.scale = nextScale;
        render();
    });
    canvas.addEventListener('wheel', (event) => {
        event.preventDefault();
        const rect = canvas.getBoundingClientRect();
        const pointerX = event.clientX - rect.left;
        const pointerY = event.clientY - rect.top;
        const nextScale = Math.max(0.000000001, Math.min(view.scale * (event.deltaY < 0 ? 1.15 : 1 / 1.15), 1_000_000_000));
        view.x = pointerX - (pointerX - view.x) * nextScale / view.scale;
        view.y = pointerY - (pointerY - view.y) * nextScale / view.scale;
        view.scale = nextScale;
        render();
    }, { passive: false });
    canvas.addEventListener('pointerdown', (event) => {
        if (event.target.closest('[data-select-entity]')) {
            return;
        }
        panStart = { x: event.clientX - view.x, y: event.clientY - view.y, pointerId: event.pointerId };
        canvas.setPointerCapture(event.pointerId);
    });
    canvas.addEventListener('pointermove', (event) => {
        if (!panStart || panStart.pointerId !== event.pointerId) {
            return;
        }
        view.x = event.clientX - panStart.x;
        view.y = event.clientY - panStart.y;
        render();
    });
    canvas.addEventListener('pointerup', (event) => {
        if (panStart?.pointerId === event.pointerId) {
            panStart = null;
        }
    });
    document.querySelector('#cad-unit').addEventListener('change', updateScaleForUnit);
    document.querySelector('#cad-units-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const error = document.querySelector('#cad-units-error');
        error.classList.add('hidden');
        const form = new FormData(event.currentTarget);
        try {
            const response = await fetch(root.dataset.unitUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': root.dataset.csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(Object.fromEntries(form.entries())),
            });
            const payload = await response.json();
            if (!response.ok) {
                throw new Error(payload.message || 'Units could not be confirmed. Check the scale and try again.');
            }
            Object.assign(inspection, payload.inspection);
            document.querySelector('#cad-units-status').textContent = 'Confirmed';
            document.querySelector('#cad-units-status').className = 'text-xs font-medium text-green-700';
            document.querySelector('#cad-units-detected').textContent = `Confirmed: ${inspection.unit_label} · ${inspection.metres_per_unit} m per drawing unit`;
            warningList.replaceChildren(...inspection.warnings.map((warning) => {
                const item = document.createElement('li');
                item.textContent = warning;
                return item;
            }));
        } catch (exception) {
            error.textContent = exception.message;
            error.classList.remove('hidden');
        }
    });

    const resizeObserver = new ResizeObserver(() => {
        if (!panStart) {
            resetView();
        }
    });
    resizeObserver.observe(canvas);
    resetView();
    render();
}
