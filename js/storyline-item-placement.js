import { renderDistrictMap, destroyDistrictMap } from './district-world-map.js?v=20261220-item-hex-map-1';

(function (Drupal, once) {
  'use strict';

  function clearOther(field, fields) {
    if (!field.value) return;
    fields.forEach((other) => {
      if (other && other.value) {
        other.value = '';
        other.dispatchEvent(new Event('change', { bubbles: true }));
      }
    });
  }

  function buildH3Options(select, rooms, placeholder, keepValue = '') {
    select.innerHTML = '';
    const empty = document.createElement('option');
    empty.value = '';
    empty.textContent = placeholder;
    select.appendChild(empty);
    let found = false;
    (rooms || []).forEach((room) => {
      const roomLabel = room.room_name || room.room_id || 'Room';
      const total = Number(room.cell_count || 0);
      const group = document.createElement('optgroup');
      group.label = `${roomLabel} (${total} hexes${room.truncated ? ', sample' : ''})`;
      (room.cells || []).forEach((cell) => {
        const option = document.createElement('option');
        option.value = cell.h3_index;
        option.textContent = `H3 R14 q${cell.q} r${cell.r} — ${cell.h3_index}`;
        if (cell.h3_index === keepValue) found = true;
        group.appendChild(option);
      });
      if (group.children.length > 0) {
        select.appendChild(group);
      }
    });
    if (keepValue && !found) {
      const group = document.createElement('optgroup');
      group.label = 'Current value';
      const option = document.createElement('option');
      option.value = keepValue;
      option.textContent = `H3 R14 ${keepValue}`;
      group.appendChild(option);
      select.appendChild(group);
    }
    select.disabled = false;
  }

  function flattenGeometry(rooms) {
    const geometry = [];
    (rooms || []).forEach((room) => {
      const roomName = room.room_name || room.room_id || 'Room';
      (room.cells || []).forEach((cell) => {
        if (!cell.h3_index || !cell.center || !cell.boundary) return;
        geometry.push({
          ...cell,
          h3_cell: cell.h3_index,
          room_id: room.room_id || '',
          room_name: roomName,
        });
      });
    });
    return geometry;
  }

  function geoTemplateUrl(template, districtId) {
    const raw = template.replace('__DISTRICT__', encodeURIComponent(districtId));
    try {
      const url = new URL(raw, window.location.href);
      url.searchParams.set('geometry', '1');
      return url.toString();
    } catch (error) {
      return `${raw}${raw.includes('?') ? '&' : '?'}geometry=1`;
    }
  }

  Drupal.behaviors.storylineItemPlacement = {
    attach(context) {
      const h3Select = once('placement-h3', '[data-placement-h3]', context)[0];
      const actorSelect = once('placement-actor', '[data-placement-actor]', context)[0];
      const containerSelect = once('placement-container', '[data-placement-container]', context)[0];
      const districtSelect = once('placement-district', '[data-placement-district]', context)[0];
      const mapSection = once('placement-map', '[data-placement-map]', context)[0];

      if (h3Select) {
        h3Select.addEventListener('change', () => clearOther(h3Select, [actorSelect, containerSelect]));
      }
      if (actorSelect) {
        actorSelect.addEventListener('change', () => clearOther(actorSelect, [h3Select, containerSelect]));
      }
      if (containerSelect) {
        containerSelect.addEventListener('change', () => clearOther(containerSelect, [h3Select, actorSelect]));
      }

      if (!districtSelect || !h3Select) return;
      const template = districtSelect.dataset.tacticalCellsUrlTemplate || h3Select.dataset.tacticalCellsUrlTemplate || '';
      if (!template) return;

      const h3FormItem = h3Select.closest('.form-item') || h3Select;
      const placeholderOption = h3Select.querySelector('option[value=""]');
      const placeholder = placeholderOption ? placeholderOption.textContent : '- Select tactical hex location -';
      h3Select.dataset.emptyOption = placeholder;

      const mapCanvas = mapSection ? mapSection.querySelector('[data-placement-map-canvas]') : null;
      const mapStatus = mapSection ? mapSection.querySelector('[data-placement-map-status]') : null;
      const mapClear = mapSection ? mapSection.querySelector('[data-placement-map-clear]') : null;
      let mapEnabled = Boolean(mapSection && mapCanvas && window.PIXI);
      const state = { district: '', geometry: [], requestSeq: 0 };

      const setStatus = (text) => {
        if (mapStatus) mapStatus.textContent = text;
      };
      const setBusy = (busy) => {
        if (!mapSection) return;
        if (busy) mapSection.setAttribute('aria-busy', 'true');
        else mapSection.removeAttribute('aria-busy');
      };
      const labelForHex = (h3) => {
        if (!h3) return '';
        const cell = state.geometry.find((entry) => entry.h3_cell === h3);
        if (!cell) return h3;
        return `${cell.room_name} · R14 q${cell.q} r${cell.r} — ${h3}`;
      };
      const showStatusForSelection = () => {
        const value = h3Select.value;
        if (value) {
          setStatus(`Selected tactical hex: ${labelForHex(value)}`);
        } else if (!districtSelect.value) {
          setStatus('Select a district above to load its tactical hex map.');
        } else if (!state.geometry.length) {
          setStatus('No R14 tactical hexes were found for this district.');
        } else {
          setStatus('Click a hex on the map to select it.');
        }
      };
      const renderMap = (selected) => {
        if (!mapEnabled) return;
        if (!state.geometry.length) {
          destroyDistrictMap(mapCanvas);
          mapCanvas.replaceChildren();
          mapCanvas.hidden = true;
          return;
        }
        mapCanvas.hidden = false;
        try {
          renderDistrictMap(mapCanvas, {
            geometry: state.geometry,
            selected: selected || '',
            resolution: 14,
            showCellList: false,
            hostLabel: 'Tactical hex map (R14)',
            cellLabel: (cell) => `${cell.room_name} · R14 q${cell.q} r${cell.r} — ${cell.h3_index}`,
            cellFill: (cell, { selected: isSelected }) => isSelected ? 0x0369a1 : 0x263445,
            onSelect: (h3) => {
              if (h3Select.value === h3) return;
              h3Select.value = h3;
              h3Select.dispatchEvent(new Event('change', { bubbles: true }));
            },
            onExplore: () => {},
            onExploreCancel: () => {},
          });
        } catch (error) {
          destroyDistrictMap(mapCanvas);
          mapCanvas.replaceChildren();
          mapCanvas.hidden = true;
          mapEnabled = false;
          if (mapSection) mapSection.hidden = true;
          h3FormItem.hidden = false;
          h3Select.disabled = false;
          setStatus(`The district hex map could not be displayed (${error.message}). Use the tactical hex dropdown instead.`);
        }
      };
      const clearMap = () => {
        if (!mapEnabled) return;
        destroyDistrictMap(mapCanvas);
        mapCanvas.replaceChildren();
      };

      if (mapEnabled) {
        mapSection.hidden = false;
        h3FormItem.hidden = true;
      } else if (mapSection) {
        mapSection.hidden = true;
      }

      if (mapEnabled && mapClear) {
        mapClear.addEventListener('click', () => {
          if (!h3Select.value) return;
          h3Select.value = '';
          h3Select.dispatchEvent(new Event('change', { bubbles: true }));
        });
      }

      if (mapEnabled) {
        h3Select.addEventListener('change', () => {
          showStatusForSelection();
          if (state.geometry.length) renderMap(h3Select.value);
          else renderMap('');
        });
      }

      async function loadDistrict(districtId, preserveSelection) {
        const priorValue = preserveSelection ? h3Select.value : '';
        state.requestSeq += 1;
        const seq = state.requestSeq;
        state.district = districtId;
        if (!districtId) {
          state.geometry = [];
          buildH3Options(h3Select, [], placeholder);
          h3Select.value = '';
          h3Select.dataset.placementSelectedDistrict = '';
          clearMap();
          showStatusForSelection();
          return;
        }
        if (mapEnabled) {
          setBusy(true);
          setStatus('Loading tactical hex map…');
        }
        h3Select.disabled = true;
        h3Select.setAttribute('aria-busy', 'true');
        try {
          const response = await fetch(geoTemplateUrl(template, districtId), {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
          });
          const payload = await response.json().catch(() => ({}));
          if (!response.ok) {
            throw new Error(payload?.error?.message || payload?.error?.code || `tactical_cells_${response.status}`);
          }
          if (seq !== state.requestSeq) return;
          const rooms = payload?.data?.rooms || [];
          buildH3Options(h3Select, rooms, placeholder, priorValue);
          h3Select.value = priorValue;
          h3Select.dataset.placementSelectedDistrict = districtId;
          state.geometry = flattenGeometry(rooms);
          if (mapEnabled) {
            if (state.geometry.length) {
              renderMap(h3Select.value);
            } else {
              clearMap();
            }
            showStatusForSelection();
          }
        } catch (error) {
          if (seq !== state.requestSeq) return;
          state.geometry = [];
          buildH3Options(h3Select, [], `Unable to load hexes: ${error.message}`);
          h3Select.value = '';
          clearMap();
          if (mapEnabled) setStatus(`Unable to load the district hex map: ${error.message}`);
        } finally {
          if (seq === state.requestSeq) {
            h3Select.removeAttribute('aria-busy');
            setBusy(false);
          }
        }
      }

      if (districtSelect.dataset.placementDistrictBound !== '1') {
        districtSelect.dataset.placementDistrictBound = '1';
        districtSelect.addEventListener('change', () => {
          const districtId = districtSelect.value;
          if (h3Select.value) {
            h3Select.value = '';
            h3Select.dispatchEvent(new Event('change', { bubbles: true }));
          }
          loadDistrict(districtId, false);
        });
      }

      const initialDistrict = districtSelect.value;
      if (initialDistrict) {
        loadDistrict(initialDistrict, true);
      } else {
        showStatusForSelection();
      }
    },

    detach(context, settings, trigger) {
      if (trigger !== 'unload') return;
      context.querySelectorAll?.('[data-placement-map-canvas]').forEach((canvas) => destroyDistrictMap(canvas));
    },
  };
})(Drupal, once);
