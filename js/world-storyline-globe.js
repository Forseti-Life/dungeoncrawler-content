(function (Drupal, drupalSettings, once) {
  'use strict';

  const UI_VERSION = 'world-storyline-globe-20261225.25';
  const EMPTY_COLOR = '#73777d';
  const DB_DISTRICT_COLOR = '#e7bd72';
  const READINESS_STATUS_ORDER = ['pending', 'running', 'ready', 'failed', 'blocked'];
  const READINESS_STATUS_LABELS = {
    pending: 'Pending',
    running: 'Running',
    ready: 'Ready',
    failed: 'Failed',
    blocked: 'Blocked',
  };
  const READINESS_STATUS_COLORS = {
    pending: '#f59e0b',
    running: '#60a5fa',
    ready: '#34d399',
    failed: '#f87171',
    blocked: '#c084fc',
  };
  const COLORS = ['#9bd5ff', '#65b9f5', '#3f9be5', '#247ac9', '#155ca7', '#0c3f7d'];
  const ECOSYSTEM_COLORS = ['#3b82f6', '#10b981', '#f59e0b', '#a855f7', '#ef4444', '#14b8a6', '#f97316', '#84cc16', '#0ea5e9', '#eab308'];
  const ZOOM_ALTITUDES = Array.from({ length: 16 }, (_, index) => 2.8 * (0.35 ** index));
  const H3_SCALE = {
    8: { name: 'Region', edge: '~461 m', area: '~0.737 km²' },
    10: { name: 'District', edge: '~65.9 m', area: '~0.015 km²' },
    14: { name: 'Tactical hex', edge: '~2.5 m', area: '~5.97 m²' },
  };

  function globeGeometry(feature) {
    const ring = feature.geometry.coordinates[0].slice().reverse();
    return { type: 'Polygon', coordinates: [ring] };
  }

  function zoomNumber(altitude) {
    return ZOOM_ALTITUDES.reduce((best, value, index) => (
      Math.abs(Math.log(altitude / value)) < Math.abs(Math.log(altitude / ZOOM_ALTITUDES[best]))
        ? index : best
    ), 0) + 1;
  }

  Drupal.behaviors.dungeoncrawlerWorldStorylineGlobe = {
    attach(context) {
      const roots = [...context.querySelectorAll('[data-world-storyline-globe]')];
      if (context instanceof Element && context.matches('[data-world-storyline-globe]')) roots.push(context);
      once('world-storyline-globe', roots).forEach((root) => {
        console.info('[world-storyline-globe]', UI_VERSION, { polygonLayers: 1, outlineLayers: 1, markerLayers: 1 });
        const settings = drupalSettings.dungeoncrawlerWorldStorylineGlobe;
        const element = (name) => {
          const result = root.querySelector(`[data-world-storyline-${name}]`);
          if (!result) throw new Error(`${UI_VERSION}: missing ${name} control`);
          return result;
        };
        const ensureControl = (name, tag, attributes = {}, parentName = null) => {
          let result = root.querySelector(`[data-world-storyline-${name}]`);
          if (result) return result;
          result = document.createElement(tag);
          Object.entries(attributes).forEach(([key, value]) => result.setAttribute(key, value));
          result.dataset[`worldStoryline${name.split('-').map((part) => part.charAt(0).toUpperCase() + part.slice(1)).join('')}`] = '';
          const parent = parentName
            ? root.querySelector(`[data-world-storyline-${parentName}]`) || root
            : root;
          parent.append(result);
          return result;
        };
        const canvas = element('canvas');
        const worldInput = element('world');
        const levelInput = element('level');
        const resolutionInput = element('resolution');
        const zoomInput = element('zoom');
        const highestDensity = element('highest-density');
        const fullscreen = ensureControl('fullscreen', 'button', {
          type: 'button',
          class: 'world-storyline-globe__fullscreen',
        }, 'actions');
        if (!fullscreen.textContent) fullscreen.textContent = 'Fullscreen';
        const summary = element('summary');
        const coverage = element('coverage');
        const coverageTable = element('coverage-table');
        const legend = element('legend');
        const details = element('details');
        const hexSelect = ensureControl('hex-select', 'select', {
          id: 'world-storyline-hex-select',
        });
        const hexGo = ensureControl('hex-go', 'button', { type: 'button' });
        if (!hexGo.textContent) hexGo.textContent = 'Go to hex';
        const scale = document.createElement('div');
        scale.className = 'world-storyline-globe__scale';
        scale.dataset.worldStorylineScale = '';
        scale.innerHTML = '<div class="world-storyline-globe__scale-bar" aria-hidden="true"></div><strong></strong><span></span><small></small>';
        canvas.append(scale);
        const updateScale = () => {
          const current = H3_SCALE[resolution];
          const bar = scale.querySelector('.world-storyline-globe__scale-bar');
          const title = scale.querySelector('strong');
          const detail = scale.querySelector('span');
          const reference = scale.querySelector('small');
          const pixelScale = 58 + Math.max(0, 16 - zoomNumber(view.altitude)) * 5;
          bar.style.width = `${pixelScale}px`;
          title.textContent = `R${resolution} ${current.name}`;
          detail.textContent = `Edge ${current.edge} · Area ${current.area}`;
          reference.textContent = 'R8: 461 m edge · R10: 65.9 m · R14: 2.5 m';
        };
        let globe;
        let payload;
        let features = [];
        let featureByIndex = new Map();
        let climateColorByLabel = {};
        let districtIndex = {};
        let readinessByCell = new Map();
        let contextMenu;
        let contextTarget = null;
        let moveState = null;
        let selectedWorld;
        let selectedLevel;
        let resolution = 10;
        let view = { lat: 24, lng: -20, altitude: ZOOM_ALTITUDES[7] };
        let selectionSummary = '';
        const metric = () => {
          if (resolution === 14) return 'placed objects';
          if (resolution === 8) return 'regions';
          return 'storylines';
        };
        const climateLabel = (feature) => {
          if (resolution !== 8) return '';
          const first = feature.properties.regions?.[0];
          return first?.environment_type || first?.region_name || first?.region_code || 'Unknown climate';
        };
        const climateColor = (feature) => {
          if (feature.properties.count === 0) return EMPTY_COLOR;
          return climateColorByLabel[climateLabel(feature)] || COLORS[0];
        };
        const formatCoverage = (inventory) => `${inventory.coverage_percent.toFixed(15)}%`;
        const readinessKey = (worldId, levelId, cell) => `${worldId || ''}|${Number(levelId)}|${String(cell || '').toLowerCase()}`;
        const readinessStatusLabel = (entry) => {
          if (!entry) return 'Not recorded';
          return payload?.district_readiness?.status_labels?.[entry.status]
            || READINESS_STATUS_LABELS[entry.status]
            || String(entry.status || 'Unknown');
        };
        const readinessForCell = (cell, worldId = selectedWorld, levelId = selectedLevel) => {
          if (!cell) return null;
          return readinessByCell.get(readinessKey(worldId, levelId, cell)) || null;
        };
        const readinessForDistrict = (district) => {
          if (!district) return null;
          if (district.readiness) return district.readiness;
          if (district.h3_r10 && district.world_id && Number.isInteger(district.level_id)) {
            return readinessForCell(district.h3_r10, district.world_id, district.level_id);
          }
          return null;
        };
        const readinessForFeatureDistrict = (district, h3Index) => {
          const indexed = districtIndex[district?.dungeon_id] || district || {};
          const readiness = readinessForDistrict(indexed);
          if (readiness) return readiness;
          return indexed.world_id === selectedWorld && indexed.level_id === selectedLevel
            ? readinessForCell(indexed.h3_r10 || h3Index)
            : null;
        };
        const readinessBadge = (entry, caption = 'Readiness') => {
          const badge = document.createElement('span');
          const status = READINESS_STATUS_COLORS[entry?.status] ? entry.status : 'none';
          badge.className = `world-storyline-globe__readiness world-storyline-globe__readiness--${status}`;
          badge.textContent = `${caption}: ${readinessStatusLabel(entry)}`;
          return badge;
        };
        const readinessDetails = (entry) => {
          const row = document.createElement('div');
          row.className = 'world-storyline-globe__readiness-row';
          row.append(readinessBadge(entry));
          const detailsList = [];
          if (entry?.retryable) detailsList.push('Retryable');
          if (entry?.attempts) detailsList.push(`Attempts: ${entry.attempts}`);
          if (entry?.receipt_ref) detailsList.push(`Receipt: ${entry.receipt_ref}`);
          if (entry?.last_error) detailsList.push(`Last error: ${entry.last_error}`);
          if (detailsList.length) {
            const detail = document.createElement('span');
            detail.className = 'world-storyline-globe__readiness-detail';
            detail.textContent = detailsList.join(' · ');
            row.append(detail);
          }
          return row;
        };

        const updateSummary = () => {
          if (globe) {
            globe.camera().near = view.altitude * globe.getGlobeRadius() * 0.1;
            globe.camera().updateProjectionMatrix();
          }
          zoomInput.value = String(zoomNumber(view.altitude));
          summary.textContent = `${selectionSummary} · Zoom ≈ ${zoomInput.value}`;
          updateScale();
          if (payload) {
            const inventory = payload.resolution_coverage[String(resolution)];
            coverage.textContent = `R${resolution} globe: ${inventory.globe_cell_count.toLocaleString('en-US')} cells · Database: ${inventory.database_cell_count.toLocaleString('en-US')} stored · ${inventory.represented_cell_count.toLocaleString('en-US')} represented · Cell coverage: ${formatCoverage(inventory)}`;
            const body = coverageTable.querySelector('tbody');
            if (body.firstElementChild?.dataset.h3Resolution !== String(resolution)) {
              const row = document.createElement('tr');
              row.dataset.h3Resolution = String(resolution);
              [
                `R${resolution}`,
                inventory.globe_cell_count.toLocaleString('en-US'),
                inventory.database_cell_count.toLocaleString('en-US'),
                inventory.represented_cell_count.toLocaleString('en-US'),
                formatCoverage(inventory),
              ].forEach((value, index) => {
                const cell = document.createElement(index === 0 ? 'th' : 'td');
                if (index === 0) cell.scope = 'row';
                cell.textContent = value;
                row.append(cell);
              });
              if (inventory.excluded_index_count > 0) {
                row.cells[2].append(document.createTextNode(` (${inventory.excluded_index_count} invalid/misclassified excluded)`));
              }
              body.replaceChildren(row);
            }
          }
        };
        const clearDetails = () => {
          details.textContent = `Select a hex to inspect its ${metric()}. Gray means no entry.`;
        };
        const closeContextMenu = () => {
          if (!contextMenu) return;
          contextMenu.hidden = true;
          contextTarget = null;
        };
        const metadataList = (metadata) => {
          const entries = Object.entries(metadata || {});
          if (!entries.length) return 'No non-system metadata.';
          return entries.map(([key, value]) => `${key}: ${typeof value === 'string' ? value : JSON.stringify(value)}`).join('\n');
        };
        const actionUrl = (template, districtId) => template.replace('{dungeon_id}', encodeURIComponent(districtId));
        const worldManagementUrlFor = (district, fallbackCell) => {
          const url = new URL(settings.worldManagementUrl, window.location.href);
          url.searchParams.set('cell', fallbackCell || '');
          url.searchParams.set('context', district.map_context_id || '');
          url.searchParams.set('world_id', district.world_id || selectedWorld || 'Forseti');
          url.searchParams.set('level_id', String(Number.isInteger(district.level_id) ? district.level_id : selectedLevel));
          return url.toString();
        };
        const requestMutation = async (url, method, body) => {
          const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
              'Content-Type': 'application/json',
              'X-CSRF-Token': settings.csrfToken || '',
            },
            body: body ? JSON.stringify(body) : undefined,
          });
          const payload = await response.json();
          if (!response.ok) throw new Error(payload?.error?.message || `Request failed (${response.status})`);
          return payload;
        };
        const requestRead = async (url) => {
          const response = await fetch(url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
          });
          const payload = await response.json();
          if (!response.ok) throw new Error(payload?.error?.message || `Request failed (${response.status})`);
          return payload;
        };
        const formatInspectResult = (data) => {
          const readiness = data.readiness || {};
          const lines = [
            `Readiness: ${readinessStatusLabel(readiness)}${readiness.ready ? ' (ready)' : ''} · Next: ${readiness.next_action || 'none'}`,
          ];
          if (readiness.blockers?.length) lines.push(`Blockers: ${readiness.blockers.join(', ')}`);
          [
            ['district_job', 'District job'],
            ['elevation_job', 'Elevation job'],
          ].forEach(([key, label]) => {
            const job = readiness[key] || {};
            const parts = [`${label}: ${job.status || 'missing'}`];
            if (job.retryable) parts.push('retryable');
            if (job.attempts) parts.push(`attempts ${job.attempts}`);
            if (job.last_error) parts.push(`last error: ${job.last_error}`);
            if (job.receipt_ref) parts.push(`receipt ${job.receipt_ref}`);
            if (job.result_ref) parts.push(`result ${job.result_ref}`);
            lines.push(parts.join(' · '));
          });
          const receipt = data.receipt;
          if (receipt) {
            const document = receipt.receipt || {};
            lines.push(`Receipt: ${receipt.receipt_key || 'recorded'}`);
            lines.push(`Receipt readiness: ${document.readiness?.status || 'unknown'}${document.readiness?.ready ? ' (ready)' : ''} · Validation: ${document.validation?.status || 'unknown'}`);
            if (document.metadata?.generated_at) lines.push(`Generated: ${document.metadata.generated_at}`);
          } else {
            lines.push('Receipt: not recorded');
          }
          return lines;
        };
        const reloadPayload = async () => {
          const response = await fetch(settings.dataUrl, { headers: { Accept: 'application/json' } });
          if (!response.ok) throw new Error(`Density API returned HTTP ${response.status}`);
          payload = await response.json();
          selectedWorld = payload.available_worlds.includes(selectedWorld) ? selectedWorld : payload.default_world;
          populateLevels();
          render();
        };
        const startDistrictMove = (target, district) => {
          if (!settings.canManageDistricts) {
            details.textContent = 'District moving requires administrator access.';
            return;
          }
          moveState = {
            dungeonId: target.dungeonId,
            sourceCell: target.cell,
            district,
            targetCell: '',
            preview: null,
          };
          closeContextMenu();
          details.textContent = `Move mode: select an available R10 hex for ${district.name || target.dungeonId}. Press Escape to cancel.`;
          summary.textContent = `Moving ${district.name || target.dungeonId} · select target R10 hex`;
        };
        const cancelDistrictMove = () => {
          if (!moveState) return;
          const name = moveState.district?.name || moveState.dungeonId;
          moveState = null;
          details.textContent = `Move cancelled for ${name}.`;
        };
        const previewDistrictMove = async (targetFeature) => {
          if (!moveState || resolution !== 10) return;
          const targetCell = String(targetFeature.properties.h3_index || '');
          if (!targetCell) throw new Error('World map did not provide a target R10 H3 index.');
          if (targetCell === moveState.sourceCell) {
            throw new Error('The district is already in that R10 hex.');
          }
          const district = moveState.district || {};
          const url = new URL(settings.districtRelocationPreviewUrl, window.location.href);
          url.searchParams.set('dungeon_id', moveState.dungeonId);
          url.searchParams.set('source_cell', moveState.sourceCell);
          url.searchParams.set('map_context_id', district.map_context_id || '');
          url.searchParams.set('target_cell', targetCell);
          const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
          const payload = await response.json();
          if (!response.ok) throw new Error(payload?.error?.message || payload?.error?.code || 'district_relocation_preview_failed');
          moveState.targetCell = targetCell;
          moveState.preview = payload.data;
          openContextMenu({
            kind: 'move_preview',
            dungeonId: moveState.dungeonId,
            district,
            targetCell,
            preview: payload.data,
          }, window.innerWidth / 2, window.innerHeight / 2);
        };
        const openContextMenu = (target, x, y) => {
          if (!contextMenu) return;
          contextTarget = target;
          const panel = contextMenu.querySelector('[data-world-context-panel]');
          panel.replaceChildren();
          const heading = document.createElement('h4');
          heading.className = 'world-storyline-globe__context-title';
          panel.append(heading);
          if (target.kind === 'district') {
            const district = districtIndex[target.dungeonId] || {};
            heading.textContent = `District ${district.name || target.dungeonId}`;
            const info = document.createElement('pre');
            info.className = 'world-storyline-globe__context-metadata';
            info.textContent = metadataList(district.metadata_custom);
            panel.append(info);
            const districtReadiness = readinessForDistrict(district) || (
              district.world_id === selectedWorld && district.level_id === selectedLevel
                ? readinessForCell(target.cell || district.h3_r10)
                : null
            );
            let readinessRow = readinessDetails(districtReadiness);
            panel.append(readinessRow);
            const actions = document.createElement('div');
            actions.className = 'world-storyline-globe__actions';
            const output = document.createElement('div');
            output.className = 'world-storyline-globe__job-result';
            output.hidden = true;
            output.setAttribute('role', 'status');
            output.setAttribute('aria-live', 'polite');
            const showJobResult = (lines, isError = false) => {
              output.hidden = false;
              output.classList.toggle('world-storyline-globe__job-result--error', isError);
              output.replaceChildren(...lines.map((line) => {
                const paragraph = document.createElement('p');
                paragraph.textContent = line;
                return paragraph;
              }));
            };
            const jobIdentity = districtReadiness && Number.isInteger(Number(districtReadiness.campaign_id))
              ? {
                campaign_id: Number(districtReadiness.campaign_id),
                world_id: districtReadiness.world_id,
                level_id: Number(districtReadiness.level_id),
                h3_r10: districtReadiness.h3_r10,
              }
              : null;
            const edit = document.createElement('button');
            edit.type = 'button';
            edit.textContent = 'Edit district';
            edit.addEventListener('click', () => {
              window.location.assign(actionUrl(settings.districtEditorUrlTemplate, target.dungeonId));
            });
            actions.append(edit);
            const inspect = document.createElement('button');
            inspect.type = 'button';
            inspect.textContent = 'Inspect job receipt';
            inspect.addEventListener('click', async () => {
              if (!settings.districtJobInspectUrl) {
                showJobResult(['Job inspection is unavailable.'], true);
                return;
              }
              if (!jobIdentity) {
                showJobResult(['No district job readiness is recorded for this district.']);
                return;
              }
              showJobResult(['Loading job readiness and receipt…']);
              try {
                const url = new URL(settings.districtJobInspectUrl, window.location.href);
                Object.entries(jobIdentity).forEach(([key, value]) => url.searchParams.set(key, String(value)));
                const result = await requestRead(url.toString());
                showJobResult(formatInspectResult(result.data || {}));
              } catch (error) {
                showJobResult([error.message || 'Unable to inspect job receipt.'], true);
              }
            });
            actions.append(inspect);
            if (settings.canManageDistricts) {
              if (districtReadiness?.retryable) {
                const retry = document.createElement('button');
                retry.type = 'button';
                retry.textContent = 'Retry failed job';
                retry.addEventListener('click', async () => {
                  if (!settings.districtJobRetryUrl || !jobIdentity) {
                    showJobResult(['Job retry is unavailable.'], true);
                    return;
                  }
                  showJobResult(['Retrying failed job…']);
                  try {
                    const result = await requestMutation(settings.districtJobRetryUrl, 'POST', {
                      ...jobIdentity,
                      scope: 'failed',
                    });
                    const retried = result.data?.retried || [];
                    await reloadPayload();
                    const refreshedRow = readinessDetails(
                      readinessForCell(jobIdentity.h3_r10, jobIdentity.world_id, jobIdentity.level_id),
                    );
                    readinessRow.replaceWith(refreshedRow);
                    readinessRow = refreshedRow;
                    showJobResult([`Retry queued for: ${retried.length ? retried.join(', ') : 'none'}.`]);
                  } catch (error) {
                    showJobResult([error.message || 'Unable to retry failed job.'], true);
                  }
                });
                actions.append(retry);
              }
              const reassign = document.createElement('button');
              reassign.type = 'button';
              reassign.textContent = 'Move district';
              reassign.addEventListener('click', () => startDistrictMove(target, district));
              actions.append(reassign);
              const remove = document.createElement('button');
              remove.type = 'button';
              remove.textContent = 'Delete district';
              remove.addEventListener('click', async () => {
                if (!window.confirm(`Delete district ${district.name || target.dungeonId}?`)) return;
                await requestMutation(actionUrl(settings.districtDeleteUrlTemplate, target.dungeonId), 'DELETE');
                closeContextMenu();
                await reloadPayload();
              });
              actions.append(remove);
            }
            const openWorld = document.createElement('button');
            openWorld.type = 'button';
            openWorld.textContent = 'Open world editor';
            openWorld.addEventListener('click', () => {
              window.location.assign(worldManagementUrlFor(district, target.cell));
            });
            actions.append(openWorld);
            panel.append(actions, output);
          } else if (target.kind === 'move_preview') {
            const preview = target.preview || {};
            heading.textContent = `Move ${target.district.name || target.dungeonId}`;
            const occupied = preview.target_occupied === true;
            const destinationReadiness = readinessForCell(preview.target_cell, preview.world_id, preview.level_id);
            const info = document.createElement('pre');
            info.className = 'world-storyline-globe__context-metadata';
            info.textContent = [
              `From R10: ${preview.source_cell}`,
              `To R10: ${preview.target_cell}`,
              `World: ${preview.world_id} · Level ${preview.level_id}`,
              occupied ? 'Destination occupied — move blocked.' : 'Destination available.',
            ].join('\n');
            panel.append(info, readinessDetails(destinationReadiness));
            const actions = document.createElement('div');
            actions.className = 'world-storyline-globe__actions';
            const confirm = document.createElement('button');
            confirm.type = 'button';
            confirm.textContent = occupied ? 'Destination occupied' : 'Confirm move';
            confirm.disabled = occupied;
            confirm.addEventListener('click', async () => {
              try {
                confirm.disabled = true;
                await requestMutation(
                  actionUrl(settings.districtReassignUrlTemplate, target.dungeonId),
                  'POST',
                  { target_h3_index: target.targetCell },
                );
                moveState = null;
                closeContextMenu();
                await reloadPayload();
                details.textContent = `Moved ${target.district.name || target.dungeonId} to R10 ${target.targetCell}.`;
              } catch (error) {
                details.textContent = `Move failed: ${error.message}`;
                confirm.disabled = occupied;
              }
            });
            const cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.textContent = 'Cancel move';
            cancel.addEventListener('click', () => {
              cancelDistrictMove();
              closeContextMenu();
            });
            actions.append(confirm, cancel);
            panel.append(actions);
          } else if (target.kind === 'hex') {
            heading.textContent = `R10 Hex ${target.cell}`;
            const info = document.createElement('pre');
            info.className = 'world-storyline-globe__context-metadata';
            info.textContent = `H3 R10 index: ${target.cell}\nWorld: ${selectedWorld} · Level ${selectedLevel}\nNo district is assigned to this hex.`;
            panel.append(info, readinessDetails(readinessForCell(target.cell)));
            const actions = document.createElement('div');
            actions.className = 'world-storyline-globe__actions';
            const openWorld = document.createElement('button');
            openWorld.type = 'button';
            openWorld.textContent = 'Open World Editor at hex';
            openWorld.addEventListener('click', () => {
              const url = new URL(settings.worldManagementUrl, window.location.href);
              url.searchParams.set('cell', target.cell);
              url.searchParams.set('world_id', selectedWorld || 'Forseti');
              url.searchParams.set('level_id', String(selectedLevel));
              window.location.assign(url.toString());
            });
            actions.append(openWorld);
            panel.append(actions);
          } else {
            heading.textContent = `Region ${target.region.region_name || target.region.region_code}`;
            const info = document.createElement('pre');
            info.className = 'world-storyline-globe__context-metadata';
            info.textContent = metadataList(target.region);
            panel.append(info);
          }
          contextMenu.style.left = `${Math.max(8, x)}px`;
          contextMenu.style.top = `${Math.max(8, y)}px`;
          contextMenu.hidden = false;
        };
        const focusFeature = (feature) => {
          if (!feature) return;
          const center = feature.properties.center;
          view = { ...view, lat: center.latitude, lng: center.longitude };
          globe.pointOfView(view, 500);
          updateSummary();
          showDetails(feature);
        };
        const refreshHexSelector = () => {
          featureByIndex = new Map();
          const sorted = [...features].sort((a, b) => (
            (b.properties.count - a.properties.count)
            || String(a.properties.h3_index).localeCompare(String(b.properties.h3_index))
          ));
          hexSelect.replaceChildren();
          if (sorted.length === 0) {
            const option = new Option('No hexes available', '');
            hexSelect.append(option);
            hexSelect.disabled = true;
            hexGo.disabled = true;
            return;
          }
          sorted.forEach((feature) => {
            const index = String(feature.properties.h3_index);
            featureByIndex.set(index, feature);
            const readiness = resolution === 10 ? readinessForCell(index) : null;
            const option = new Option(
              `R${resolution} · ${index} · ${feature.properties.count} ${metric()}${readiness ? ` · ${readinessStatusLabel(readiness)}` : ''}`,
              index,
            );
            hexSelect.append(option);
          });
          hexSelect.disabled = false;
          hexGo.disabled = false;
        };
        const showDetails = (feature) => {
          details.replaceChildren();
          const title = document.createElement('strong');
          title.textContent = `${feature.properties.count} ${metric()} · R${resolution} · ${feature.properties.h3_index}`;
          details.append(title);
          if (resolution === 14) {
            Object.entries(feature.properties.object_families).forEach(([family, count]) => {
              const item = document.createElement('span');
              item.textContent = `${family}: ${count}`;
              details.append(item);
            });
            return;
          }
          if (resolution === 8) {
            feature.properties.regions.forEach((region) => {
              const row = document.createElement('span');
              row.textContent = `${region.region_name} (${region.region_code}) · ${region.biome_name || 'Unknown climate group'}`;
              details.append(row);
            });
            return;
          }
          const districts = Object.values(feature.properties.worlds || {})
            .flatMap((levels) => Object.values(levels || {}))
            .flatMap((level) => level.districts || [])
            .filter((district, index, list) => (
              district?.dungeon_id
              && list.findIndex((item) => item?.dungeon_id === district.dungeon_id) === index
            ));
          districts.forEach((district) => {
            const row = document.createElement('span');
            row.className = 'world-storyline-globe__details-row';
            const name = document.createElement('span');
            name.textContent = `District: ${districtIndex[district.dungeon_id]?.name || district.dungeon_id}`;
            const readiness = readinessForFeatureDistrict(district, feature.properties.h3_index);
            row.append(name, readinessBadge(readiness));
            details.append(row);
          });
          if (districts.length === 0) {
            const row = document.createElement('span');
            row.className = 'world-storyline-globe__details-row';
            const label = document.createElement('span');
            label.textContent = 'No named district in this hex.';
            row.append(label, readinessBadge(readinessForCell(feature.properties.h3_index), 'Hex readiness'));
            details.append(row);
          }
          feature.properties.storylines.forEach((storyline) => {
            const link = document.createElement('a');
            const url = new URL(settings.explorerUrl, window.location.href);
            url.searchParams.set('template_id', storyline.template_id);
            link.href = url.toString();
            link.textContent = storyline.name;
            details.append(link);
          });
        };
        const populateLevels = () => {
          const levels = payload.world_levels[selectedWorld];
          if (!levels?.length) throw new Error(`No available levels for ${selectedWorld}`);
          selectedLevel = levels.includes(0) ? 0 : levels[0];
          levelInput.replaceChildren(...levels.map((value) => new Option(
            `Level ${value}`, String(value), false, value === selectedLevel,
          )));
        };
        const render = () => {
          const data = payload.resolutions[String(resolution)];
          if (!data) throw new Error(`Missing H3 resolution ${resolution}`);
          root.dataset.resolution = String(resolution);
          districtIndex = payload.district_index || {};
          readinessByCell = new Map();
          (payload.district_readiness?.entries || []).forEach((entry) => {
            readinessByCell.set(readinessKey(entry.world_id, entry.level_id, entry.h3_r10), entry);
          });
          features = data.features.map((feature) => {
            const selection = feature.properties.worlds[selectedWorld]?.[String(selectedLevel)];
            return {
              ...feature,
              properties: {
                ...feature.properties,
                count: resolution === 14
                  ? (selection?.object_count || 0)
                  : (resolution === 8 ? (feature.properties.region_count || 0) : (selection?.count || 0)),
                storylines: selection ? selection.storylines : [],
                object_families: selection?.object_families || {},
                district_count: selection?.district_count || 0,
              },
            };
          });
          const occupied = features.filter((feature) => feature.properties.count > 0);
          const maximum = Math.max(1, ...occupied.map((feature) => feature.properties.count));
          if (resolution === 8) {
            const ordered = [...occupied]
              .sort((a, b) => climateLabel(a).localeCompare(climateLabel(b)))
              .map((feature) => {
                const first = feature.properties.regions?.[0] || {};
                return {
                  label: climateLabel(feature),
                  color: first.color_rgb,
                };
              });
            climateColorByLabel = {};
            ordered.forEach((entry, index) => {
              if (climateColorByLabel[entry.label]) return;
              if (typeof entry.color === 'string' && /^\d+\s+\d+\s+\d+$/.test(entry.color.trim())) {
                const [r, g, b] = entry.color.trim().split(/\s+/).map((value) => Number(value));
                climateColorByLabel[entry.label] = `rgb(${r}, ${g}, ${b})`;
                return;
              }
              climateColorByLabel[entry.label] = ECOSYSTEM_COLORS[index % ECOSYSTEM_COLORS.length];
            });
          } else {
            climateColorByLabel = {};
          }
          const markerGroups = new Map();
          payload.district_markers.filter((marker) => (
            marker.world_id === selectedWorld && marker.level_id === selectedLevel
          )).forEach((marker) => {
            const key = `${marker.family}:${marker.h3_indexes[String(resolution)]}`;
            if (!markerGroups.has(key)) markerGroups.set(key, { ...marker, districts: [] });
            markerGroups.get(key).districts.push(marker);
          });
          const markers = [...markerGroups.values()].map((marker) => ({
            ...marker,
            label: marker.districts.length === 1 ? marker.name : `${marker.family} · ${marker.districts.length} districts`,
          }));
          globe.polygonCapColor((feature) => {
            if (resolution === 8) return climateColor(feature);
            const count = feature.properties.count;
            if (resolution === 10 && count === 0 && feature.properties.district_count > 0) {
              return DB_DISTRICT_COLOR;
            }
            return count === 0 ? EMPTY_COLOR : COLORS[Math.min(5, Math.ceil(count / maximum * 6) - 1)];
          }).polygonsData(features).pathsData(features).htmlElementsData(markers);
          highestDensity.disabled = occupied.length === 0;
          refreshHexSelector();
          const total = resolution === 14
            ? payload.world_object_counts[selectedWorld][String(selectedLevel)]
            : (resolution === 8
              ? (payload.region_count || 0)
              : payload.world_storyline_counts[selectedWorld][String(selectedLevel)]);
          selectionSummary = `${selectedWorld} · Level ${selectedLevel} · H3 R${resolution} · ${occupied.length} occupied hexes · ${total} ${resolution === 14 ? 'placed objects' : 'unique storylines'}`;
          if (resolution === 8) {
            selectionSummary = `${selectedWorld} · Level ${selectedLevel} · H3 R8 Region · ${occupied.length} occupied hexes · ${total} unique climates · ${Object.keys(climateColorByLabel).length} climate labels`;
          }
          if (resolution === 14 && payload.unlocated_object_count > 0) {
            selectionSummary += ` · ${payload.unlocated_object_count} dataset-wide objects lack a geographic origin`;
          }
          updateSummary();
          clearDetails();
          legend.replaceChildren();
          const addLegendGroup = (titleText) => {
            const group = document.createElement('div');
            group.className = 'world-storyline-globe__legend-group';
            const title = document.createElement('strong');
            title.textContent = titleText;
            group.append(title);
            legend.append(group);
            return group;
          };
          const addLegendEntry = (group, color, label, shape = 'square') => {
            const item = document.createElement('span');
            item.className = `world-storyline-globe__legend-entry world-storyline-globe__legend-entry--${shape}`;
            const swatch = document.createElement('i');
            swatch.style.backgroundColor = color;
            item.append(swatch, document.createTextNode(label));
            group.append(item);
          };

          if (resolution === 8) {
            const climateGroup = addLegendGroup('Köppen climate regions');
            addLegendEntry(climateGroup, EMPTY_COLOR, 'No climate data');
            Object.entries(climateColorByLabel).forEach(([name, color]) => {
              addLegendEntry(climateGroup, color, name);
            });
          } else {
            const densityGroup = addLegendGroup(resolution === 10 ? 'R10 storyline density' : 'R14 placed-object density');
            addLegendEntry(densityGroup, EMPTY_COLOR, 'No entries');
            if (resolution === 10) {
              addLegendEntry(densityGroup, DB_DISTRICT_COLOR, 'Named district in DB · no storyline');
            }
            const bands = Array.from({ length: 6 }, () => []);
            for (let count = 1; count <= maximum; count++) {
              const band = Math.min(5, Math.ceil(count / maximum * 6) - 1);
              bands[band].push(count);
            }
            bands.forEach((counts, index) => {
              if (!counts.length) return;
              const low = counts[0];
              const high = counts[counts.length - 1];
              const label = low === high
                ? `${low} ${metric()}`
                : `${low}–${high} ${metric()}`;
              addLegendEntry(densityGroup, COLORS[index], label);
            });
          }

          if (resolution === 10) {
            const readinessGroup = addLegendGroup('District generation readiness');
            const readinessCounts = payload.district_readiness?.counts || {};
            READINESS_STATUS_ORDER.forEach((status) => {
              const count = readinessCounts[status];
              const label = typeof count === 'number'
                ? `${READINESS_STATUS_LABELS[status]} (${count})`
                : READINESS_STATUS_LABELS[status];
              addLegendEntry(readinessGroup, READINESS_STATUS_COLORS[status], label, 'status');
            });
            addLegendEntry(readinessGroup, EMPTY_COLOR, 'No job recorded', 'status');
          }

          const mapGroup = addLegendGroup('Map symbols');
          addLegendEntry(mapGroup, '#e7bd72', 'Gold pin: district origin; hover for name', 'circle');
          addLegendEntry(mapGroup, '#dce1e7', 'White line: district/hex outline', 'line');
          addLegendEntry(mapGroup, '#73777d', 'Gray hex: no matching entry', 'square');

          const scaleGroup = addLegendGroup('H3 scale');
          addLegendEntry(scaleGroup, '#e7bd72', 'R8 Region: ~461 m edge', 'line');
          addLegendEntry(scaleGroup, '#e7bd72', 'R10 District: ~65.9 m edge', 'line');
          addLegendEntry(scaleGroup, '#e7bd72', 'R14 Tactical: ~2.5 m edge', 'line');
          console.info('[world-storyline-globe]', UI_VERSION, {
            world: selectedWorld, level: selectedLevel, resolution,
            polygonLayers: 1, outlineLayers: 1, markerLayers: 1, markerGroups: markers.length,
            polygons: features.length, occupiedCells: occupied.length,
          });
        };
        const focusHighestDensity = () => {
          const highest = features.reduce((best, feature) => (
            feature.properties.count > (best?.properties.count || 0) ? feature : best
          ), null);
          if (!highest) return;
          const center = highest.properties.center;
          const ring = highest.geometry.coordinates[0];
          const radians = Math.PI / 180;
          const radius = Math.max(...ring.map(([lng, lat]) => {
            const dLat = (lat - center.latitude) * radians;
            const dLng = (lng - center.longitude) * radians;
            const haversine = Math.sin(dLat / 2) ** 2 +
              Math.cos(lat * radians) * Math.cos(center.latitude * radians) * Math.sin(dLng / 2) ** 2;
            return 2 * Math.asin(Math.sqrt(Math.min(1, haversine)));
          }));
          const zoom = zoomNumber(Math.max(ZOOM_ALTITUDES[15], radius * 12));
          view = { lat: center.latitude, lng: center.longitude, altitude: ZOOM_ALTITUDES[zoom - 1] };
          globe.pointOfView(view, 500);
          updateSummary();
          showDetails(highest);
          if (highest?.properties?.h3_index && featureByIndex.has(String(highest.properties.h3_index))) {
            hexSelect.value = String(highest.properties.h3_index);
          }
        };
        const load = async () => {
          try {
            if (!window.Globe) throw new Error('Globe.gl renderer did not load');
            const response = await fetch(settings.dataUrl, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(`Density API returned HTTP ${response.status}`);
            payload = await response.json();
            selectedWorld = payload.default_world;
            worldInput.replaceChildren(...payload.available_worlds.map((value) => new Option(
              value, value, false, value === selectedWorld,
            )));
            populateLevels();
            globe = new window.Globe(canvas, {
              animateIn: false,
              rendererConfig: { logarithmicDepthBuffer: true },
            })
              .backgroundColor('#070b12')
              .showAtmosphere(false)
              .showGraticules(false)
              .lineHoverPrecision(0)
              .polygonsTransitionDuration(0)
              // H3/GeoJSON rings are counterclockwise; D3's spherical caps require clockwise.
              .polygonGeoJsonGeometry(globeGeometry)
              .polygonAltitude(0.0000001)
              .polygonSideColor(() => EMPTY_COLOR)
              // Native strokes have a fixed 1e-4 lift, above the camera at fine zooms.
              // Transparent valid strokes also avoid Globe.gl's empty-line raycast bug.
              .polygonStrokeColor(() => 'rgba(0, 0, 0, 0)')
              .pathsData([])
              .pathPoints((feature) => feature.geometry.coordinates[0])
              .pathPointLat((point) => point[1])
              .pathPointLng((point) => point[0])
              .pathPointAlt(0.0000002)
              .pathResolution(360)
              .pathColor(() => '#dce1e7')
              .pathStroke(1.2)
              .pathTransitionDuration(0)
              .pointerEventsFilter((object) => object.__globeObjType !== 'path')
              .htmlLat((marker) => marker.latitude)
              .htmlLng((marker) => marker.longitude)
              .htmlAltitude(0.0000003)
              .htmlElement((marker) => {
                const element = document.createElement('div');
                element.className = 'world-storyline-globe__district-marker';
                element.dataset.districtFamily = marker.family;
                const markerReadiness = readinessForDistrict(marker.districts[0])
                  || readinessForCell(marker.h3_indexes?.[10]);
                element.dataset.readinessStatus = markerReadiness?.status || 'none';
                const pin = document.createElement('span');
                pin.className = 'world-storyline-globe__district-pin';
                const label = document.createElement('span');
                label.className = 'world-storyline-globe__district-label';
                label.textContent = marker.label;
                label.title = marker.districts.map((district) => {
                  const readiness = readinessForDistrict(district);
                  return `${district.name} · ${readiness ? readinessStatusLabel(readiness) : 'Not recorded'}`;
                }).join('\n');
                element.addEventListener('contextmenu', (event) => {
                  event.preventDefault();
                  const district = marker.districts?.[0];
                  if (!district?.dungeon_id) return;
                  openContextMenu({
                    kind: 'district',
                    dungeonId: district.dungeon_id,
                    cell: marker.h3_indexes?.[10] || '',
                  }, event.clientX, event.clientY);
                });
                element.append(pin, label);
                return element;
              })
              .polygonLabel((feature) => {
                if (resolution === 8) {
                  return `${climateLabel(feature)} · R8 Region<br>${feature.properties.h3_index}`;
                }
                const readiness = resolution === 10
                  ? readinessForCell(feature.properties.h3_index)
                  : null;
                const readinessText = readiness
                  ? `<br>Readiness: ${readinessStatusLabel(readiness)}`
                  : '';
                return `${feature.properties.count} ${metric()} · R${resolution}<br>${feature.properties.h3_index}${readinessText}`;
              })
              .onPolygonClick((feature) => {
                closeContextMenu();
                if (moveState && resolution === 10) {
                  previewDistrictMove(feature).catch((error) => {
                    details.textContent = `Move preview failed: ${error.message}`;
                  });
                  return;
                }
                showDetails(feature);
                if (feature?.properties?.h3_index && featureByIndex.has(String(feature.properties.h3_index))) {
                  hexSelect.value = String(feature.properties.h3_index);
                }
              })
              .onPolygonRightClick((feature, event) => {
                if (!feature || !event) return;
                if (resolution === 8) {
                  const region = feature.properties.regions?.[0];
                  if (!region) return;
                  openContextMenu({ kind: 'region', region }, event.clientX || 16, event.clientY || 16);
                  return;
                }
                if (resolution === 10) {
                  const district = feature.properties.districts?.[0];
                  if (district?.dungeon_id) {
                    openContextMenu({
                      kind: 'district',
                      dungeonId: district.dungeon_id,
                      cell: feature.properties.h3_index,
                    }, event.clientX || 16, event.clientY || 16);
                  } else {
                    openContextMenu({
                      kind: 'hex',
                      cell: feature.properties.h3_index,
                    }, event.clientX || 16, event.clientY || 16);
                  }
                }
              })
              .onGlobeClick(clearDetails)
              .onZoom((nextView) => { view = nextView; updateSummary(); });
            globe.globeMaterial().color.set(EMPTY_COLOR);
            globe.controls().minDistance = 100 * (1 + ZOOM_ALTITUDES[15]);
            const resize = () => globe.width(canvas.clientWidth).height(canvas.clientHeight);
            resize();
            const observer = new ResizeObserver(resize);
            observer.observe(canvas);
            render();
            focusHighestDensity();
            worldInput.addEventListener('change', () => {
              selectedWorld = worldInput.value;
              populateLevels();
              render();
            });
            levelInput.addEventListener('change', () => {
              selectedLevel = Number(levelInput.value);
              render();
            });
            resolutionInput.addEventListener('change', () => {
              resolution = Number(resolutionInput.value);
              if (resolution !== 10) {
                moveState = null;
              }
              render();
            });
            zoomInput.addEventListener('change', () => {
              view = { ...view, altitude: ZOOM_ALTITUDES[Number(zoomInput.value) - 1] };
              globe.pointOfView(view, 500);
            });
            highestDensity.addEventListener('click', focusHighestDensity);
            fullscreen.addEventListener('click', async () => {
              if (!document.fullscreenElement) {
                await root.requestFullscreen();
                fullscreen.textContent = 'Exit fullscreen';
                return;
              }
              await document.exitFullscreen();
              fullscreen.textContent = 'Fullscreen';
            });
            document.addEventListener('fullscreenchange', () => {
              fullscreen.textContent = document.fullscreenElement ? 'Exit fullscreen' : 'Fullscreen';
            });
            hexGo.addEventListener('click', () => {
              const selected = featureByIndex.get(String(hexSelect.value || ''));
              focusFeature(selected || null);
            });
            hexSelect.addEventListener('change', () => {
              const selected = featureByIndex.get(String(hexSelect.value || ''));
              focusFeature(selected || null);
            });
            root.addEventListener('click', (event) => {
              if (contextMenu?.contains(event.target)) return;
              closeContextMenu();
            });
            root.addEventListener('keydown', (event) => {
              if (event.key === 'Escape') {
                if (moveState) cancelDistrictMove();
                closeContextMenu();
              }
            });
          }
          catch (error) {
            summary.textContent = `Could not render storyline locations: ${error.message}`;
            summary.classList.add('world-storyline-globe__summary--warning');
            console.error('[world-storyline-globe]', UI_VERSION, error);
          }
        };
        contextMenu = document.createElement('div');
        contextMenu.className = 'world-storyline-globe__context-menu';
        contextMenu.hidden = true;
        contextMenu.innerHTML = '<div class="world-storyline-globe__context-panel" data-world-context-panel></div>';
        root.append(contextMenu);
        load();
      });
    },
  };
}(window.Drupal, window.drupalSettings, window.once));
