(function (Drupal, once) {
  'use strict';

  function clearOther(select, fields) {
    if (!select.value) return;
    fields.forEach((field) => {
      if (field && field.value) {
        field.value = '';
      }
    });
  }

  function buildH3Options(select, rooms, placeholder) {
    select.innerHTML = '';
    const empty = document.createElement('option');
    empty.value = '';
    empty.textContent = placeholder;
    select.appendChild(empty);
    (rooms || []).forEach((room) => {
      const roomLabel = room.room_name || room.room_id || 'Room';
      const total = Number(room.cell_count || 0);
      const group = document.createElement('optgroup');
      group.label = `${roomLabel} (${total} hexes${room.truncated ? ', sample' : ''})`;
      (room.cells || []).forEach((cell) => {
        const option = document.createElement('option');
        option.value = cell.h3_index;
        option.textContent = `H3 R14 q${cell.q} r${cell.r} — ${cell.h3_index}`;
        group.appendChild(option);
      });
      if (group.children.length > 0) {
        select.appendChild(group);
      }
    });
    select.disabled = false;
  }

  Drupal.behaviors.storylineItemPlacement = {
    attach(context) {
      const h3Select = once('placement-h3', '[data-placement-h3]', context)[0];
      const actorSelect = once('placement-actor', '[data-placement-actor]', context)[0];
      const containerSelect = once('placement-container', '[data-placement-container]', context)[0];
      const districtSelect = once('placement-district', '[data-placement-district]', context)[0];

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
      const template = districtSelect.dataset.tacticalCellsUrlTemplate || '';
      if (!template) return;

      districtSelect.addEventListener('change', async () => {
        const districtId = districtSelect.value;
        if (!districtId) {
          const placeholder = h3Select.dataset.emptyOption || '- Select tactical hex location -';
          buildH3Options(h3Select, [], placeholder);
          h3Select.value = '';
          return;
        }
        const placeholderOption = h3Select.querySelector('option[value=""]');
        const placeholder = placeholderOption ? placeholderOption.textContent : '- Select tactical hex location -';
        h3Select.dataset.emptyOption = placeholder;
        h3Select.disabled = true;
        h3Select.setAttribute('aria-busy', 'true');
        try {
          const url = template.replace('__DISTRICT__', encodeURIComponent(districtId));
          const response = await fetch(url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
          });
          const payload = await response.json().catch(() => ({}));
          if (!response.ok) {
            throw new Error(payload?.error?.message || payload?.error?.code || `tactical_cells_${response.status}`);
          }
          if (h3Select.value) {
            h3Select.value = '';
          }
          buildH3Options(h3Select, payload?.data?.rooms || [], placeholder);
          h3Select.dataset.placementSelectedDistrict = districtId;
        } catch (error) {
          buildH3Options(h3Select, [], `Unable to load hexes: ${error.message}`);
        } finally {
          h3Select.removeAttribute('aria-busy');
        }
      });
    },
  };
})(Drupal, once);
