import { buildStorylinesByDistrict, destroyDistrictMap, renderDistrictMap } from './district-world-map.js?v=20261227-movement-overlay-dispose-1';

(function (Drupal, once, drupalSettings) {
  Drupal.behaviors.dungeoncrawlerWorldManagement = {
    attach(context) {
      once('district-world-management', '[data-world-management]', context).forEach((root) => {
        const settings = drupalSettings.dungeoncrawlerWorldManagement;
        const find = (name) => root.querySelector(`[data-world-${name}]`);
        const districtSelect = find('district');
        const contextInput = find('context');
        const status = find('status');
        const open = find('open');
        let districts = [];
        let districtGroups = [];
        let geometry = [];
        let exploreGeometry = [];
        let exploredHover = '';
        let exploreRequest = null;
        let exploreSequence = 0;
        let exploreSelecting = false;
        let selected = '';
        let resolution = 10;
        let focus = null;
        let requestNumber = 0;
        let loading = false;
        let storylineBusy = false;
        let storylineOptions = [];
        let storylineDistrictIds = [];
        let storylineSource = '';
        let storylineRequest = 0;
        let fitSelection = false;
        const showStatus = (text) => { status.textContent = text; };
        const setCreateWorking = (working, label = 'Working…') => {
          const button = find('create');
          if (!button) return;
          if (working) {
            button.dataset.idleLabel ||= button.textContent;
            button.textContent = label;
            button.dataset.working = 'true';
            button.setAttribute('aria-busy', 'true');
            root.setAttribute('aria-busy', 'true');
            button.disabled = true;
          } else {
            button.dataset.working = 'false';
            button.removeAttribute('aria-busy');
            root.removeAttribute('aria-busy');
            button.textContent = button.dataset.idleLabel || button.textContent;
            refresh();
          }
        };
        const selectedDistrict = () => districtSelect.value === '' ? null : districts[Number(districtSelect.value)];
        const storylineSettings = settings.storyline;
        const storylineSelect = find('storyline');
        const storylineStatus = find('storyline-status');
        const storylineUrl = (template, id) => template.replace('{draft_id}', encodeURIComponent(id));
        const selectedStoryline = () => storylineOptions.find((option) => (
          `${option.selector_type}:${option.selector_type === 'template' ? option.template_id : option.draft_id}` === storylineSelect.value
        ));
        const updateStorylineLink = () => {
          const link = find('storyline-open');
          const option = selectedStoryline();
          link.hidden = !option;
          if (!option) return;
          const url = new URL(storylineSettings.editorUrl, window.location.href);
          url.searchParams.set(option.selector_type === 'template' ? 'template_id' : 'draft_id',
            option.selector_type === 'template' ? option.template_id : option.draft_id);
          link.href = url.toString();
        };
        const readJson = async (response, operation) => {
          const payload = await response.json();
          if (!response.ok) throw new Error(payload?.error?.message || payload?.error?.code || `${operation}_${response.status}`);
          return payload.data;
        };
        const addToStoryline = async (district) => {
          const option = selectedStoryline();
          if (!option) throw new Error('Select a storyline first.');
          if (storylineBusy) throw new Error('Waiting for the storyline save to finish.');
          storylineBusy = true;
          storylineSelect.disabled = true;
          refresh();
          storylineStatus.textContent = `Adding ${district.name}; waiting for the server…`;
          try {
            const draft = option.selector_type === 'template'
              ? await readJson(await fetch(storylineSettings.createUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': settings.csrfToken },
                body: JSON.stringify({ template_id: option.template_id }),
              }), 'storyline_create')
              : await readJson(await fetch(storylineUrl(storylineSettings.loadUrl, option.draft_id), {
                credentials: 'same-origin', cache: 'no-store',
              }), 'storyline_load');
            const draftId = draft.draft_id;
            if (!draft.can_edit || !draftId || (option.selector_type === 'draft' && draftId !== option.draft_id)) {
              throw new Error('The selected storyline draft is no longer editable.');
            }
            const payload = draft.payload;
            const sites = payload?.objects?.dungeons?.generation_specs;
            if (!Array.isArray(sites) || !payload.storyline_id) throw new Error('The storyline draft has invalid district or identity data.');
            if (option.selector_type === 'template') {
              const working = { selector_type: 'draft', draft_id: draftId, can_edit: true,
                title: option.title, source_template_id: option.template_id, storyline_id: payload.storyline_id,
                district_ids: [...new Set(sites.map((site) => site.dungeon_id).filter(Boolean))] };
              if (!storylineOptions.some((entry) => entry.selector_type === 'draft' && entry.draft_id === draftId)) {
                storylineOptions.push(working);
                storylineSelect.add(new Option(`${option.title} · working draft`, `draft:${draftId}`));
              }
              storylineSelect.value = `draft:${draftId}`;
              updateStorylineLink();
            }
            if (sites.some((site) => site.dungeon_id === district.dungeon_id)) {
              storylineStatus.textContent = `${district.name} is already linked to this storyline.`;
              return;
            }
            const chapterId = payload.process_flow?.chapters?.[0]?.chapter_id
              || payload.process_flow?.scenes?.find((entry) => entry.chapter_id)?.chapter_id
              || payload.process_flow?.journal_entries?.find((entry) => entry.chapter_id)?.chapter_id
              || `${payload.storyline_id}-chapter`;
            sites.push({ dungeon_id: district.dungeon_id, chapter_id: chapterId });
            await readJson(await fetch(storylineUrl(storylineSettings.saveUrl, draftId), {
              method: 'POST',
              credentials: 'same-origin',
              headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': settings.csrfToken },
              body: JSON.stringify({ expected_revision: draft.revision, payload }),
            }), 'storyline_save');
            const savedOption = storylineOptions.find((entry) => entry.selector_type === 'draft' && entry.draft_id === draftId);
            if (savedOption) savedOption.district_ids = [...new Set(sites.map((site) => site.dungeon_id).filter(Boolean))];
            if (storylineSource === 'latest draft') {
              storylineDistrictIds = sites.map((site) => site.dungeon_id).filter(Boolean);
              if (selected) await load({ cell: selected, resolution });
            }
            storylineStatus.textContent = `${district.name} added to the storyline draft. ${district.status === 'published' ? 'Publish the storyline when ready.' : 'Publish the district and storyline when ready.'}`;
          } finally {
            storylineBusy = false;
            storylineSelect.disabled = false;
            refresh();
          }
        };
        const renderStorylineDistricts = () => {
          const container = find('storyline-districts');
          container.replaceChildren();
          if (!storylineSettings || !storylineOptions.length) return;
          const published = storylineOptions.filter((option) => option.selector_type === 'template');
          const identities = new Set(published.map((option) => option.template_id));
          const groups = [...published];
          storylineOptions.filter((option) => option.selector_type === 'draft').forEach((option) => {
            const identity = option.published_template_id || option.source_template_id || option.storyline_id || option.draft_id;
            if (identities.has(identity)) return;
            identities.add(identity);
            groups.push(option);
          });
          if (!groups.length) {
            container.append(document.createTextNode('No storylines available.'));
            return;
          }
          groups.forEach((option) => {
            const group = document.createElement('section');
            group.className = 'world-editor__storyline-group';
            const label = document.createElement('h4');
            const select = document.createElement('button');
            select.type = 'button';
            select.className = 'room-editor__button world-editor__storyline-select';
            select.textContent = `${option.title || 'Untitled storyline'} · ${option.selector_type === 'template' ? 'published' : 'latest draft'}`;
            select.addEventListener('click', () => {
              storylineSelect.value = `${option.selector_type}:${option.selector_type === 'template' ? option.template_id : option.draft_id}`;
              selectStoryline().catch((error) => { storylineStatus.textContent = `Could not load storyline: ${error.message}`; });
            });
            label.append(select);
            group.append(label);
            const ids = option.district_ids;
            if (!Array.isArray(ids)) throw new Error('Storyline district list is invalid.');
            if (!ids.length) group.append(document.createTextNode('No linked districts.'));
            ids.forEach((id) => {
              const district = districts.find((item) => item.dungeon_id === id);
              if (!district) {
                const missing = document.createElement('p');
                missing.textContent = `${id} (not visible or not a located district)`;
                group.append(missing);
                return;
              }
              const row = document.createElement('div');
              row.className = 'world-editor__storyline-district';
              const link = document.createElement('a');
              link.className = 'room-editor__button';
              link.href = districtEditorUrl(district, option);
              link.textContent = `Open ${district.name}`;
              const button = document.createElement('button');
              button.type = 'button';
              button.className = 'room-editor__button';
              button.textContent = 'Show on map';
              button.setAttribute('aria-label', `Show ${district.name} on map`);
              button.addEventListener('click', () => run(async () => {
                storylineSelect.value = `${option.selector_type}:${option.selector_type === 'template' ? option.template_id : option.draft_id}`;
                contextInput.value = district.map_context_id;
                find('id').value = district.world_id;
                find('level').value = String(district.level_id);
                await selectStoryline(false, district);
              }));
              row.append(link, button);
              group.append(row);
            });
            container.append(group);
          });
        };
        const renderCellDistricts = () => {
          const container = find('cell-districts');
          container.replaceChildren();
          const matching = districtGroups.filter((district) => district.h3_cell === selected
            && district.map_context_id === contextInput.value.trim()
            && district.world_id === find('id').value.trim()
            && district.level_id === Number(find('level').value));
          const seen = new Set();
          matching.forEach((group) => {
            const district = districts.find((item) => item.dungeon_id === group.dungeon_id
              && item.map_context_id === group.map_context_id
              && item.world_id === group.world_id
              && item.level_id === group.level_id);
            const key = `${group.dungeon_id}:${group.map_context_id}`;
            if (!district || seen.has(key)) return;
            seen.add(key);
            const row = document.createElement('div');
            row.className = 'world-editor__district';
            const label = document.createElement('span');
            label.textContent = `${district.name} · ${district.map_context_id || 'no context'} · ${district.world_id || 'unknown world'} / ${district.level_id ?? 'unknown level'} · ${district.h3_cell} (${district.status})${storylineDistrictIds.includes(district.dungeon_id) ? ' · linked' : ''}`;
            row.append(label);
            container.append(row);
          });
          if (!seen.size) container.textContent = 'No visible districts in the selected cell.';
        };
        const renderAllDistricts = () => {
          const container = find('all-districts');
          container.replaceChildren();
          const seen = new Set();
          districts.forEach((district) => {
            const key = `${district.dungeon_id}:${district.map_context_id}`;
            if (seen.has(key)) return;
            seen.add(key);
            const row = document.createElement('div');
            row.className = 'world-editor__storyline-district';
            const link = document.createElement('a');
            link.className = 'room-editor__button';
            link.href = districtEditorUrl(district);
            link.textContent = `Open ${district.name}`;
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'room-editor__button';
            button.textContent = 'Show on map';
            button.setAttribute('aria-label', `Show ${district.name} on map`);
            button.addEventListener('click', () => run(() => {
              contextInput.value = district.map_context_id;
              return load({ cell: district.h3_cell, resolution: 10 });
            }));
            const context = document.createElement('span');
            context.textContent = district.map_context_id || 'No map context';
            row.append(link, button, context);
            container.append(row);
          });
          if (!seen.size) container.textContent = 'No located districts are available.';
        };
        const districtEditorUrl = (district, option = selectedStoryline()) => {
          const url = new URL(settings.editorUrl.replace('{dungeon_id}', encodeURIComponent(district.dungeon_id)), window.location.href);
          url.searchParams.set('return_to', 'world');
          url.searchParams.set('world_cell', district.h3_cell);
          url.searchParams.set('world_context', district.map_context_id);
          url.searchParams.set('world_id', district.world_id);
          url.searchParams.set('level_id', String(district.level_id));
          if (option) url.searchParams.set(option.selector_type === 'template' ? 'storyline_template_id' : 'storyline_draft_id',
            option.selector_type === 'template' ? option.template_id : option.draft_id);
          return url.toString();
        };
        const storylineEditorUrl = (option = selectedStoryline()) => {
          if (!option || option.selector_type !== 'draft') {
            return '';
          }
          const url = new URL(storylineSettings.editorUrl, window.location.href);
          url.searchParams.set('draft_id', option.draft_id);
          return url.toString();
        };
        const attachExistingDistrictAndNavigate = async (district, destination = 'storyline') => {
          if (!storylineSettings || !storylineSelect.value) {
            throw new Error('Select a storyline first.');
          }
          setCreateWorking(true, 'Attaching…');
          showStatus(destination === 'district'
            ? `Attaching ${district.name} to the storyline and opening its District Editor…`
            : `Attaching ${district.name} to the storyline and returning to the storyline editor…`);
          try {
            await addToStoryline(district);
            const url = destination === 'district'
              ? districtEditorUrl(district)
              : storylineEditorUrl();
            if (!url) {
              throw new Error('The selected storyline did not resolve to an editable draft.');
            }
            window.location.assign(url);
          } finally {
            setCreateWorking(false);
          }
        };
        const updateDistrictLink = () => {
          const district = selectedDistrict();
          open.hidden = !district;
          if (!district) return;
          open.href = districtEditorUrl(district);
          open.textContent = `Open ${district.name} in District Editor`;
        };
        const syncDistrictSelection = () => {
          const matches = (district) => resolution === 10 && district.h3_cell === selected
            && district.map_context_id === contextInput.value.trim()
            && district.world_id === find('id').value.trim()
            && district.level_id === Number(find('level').value);
          if (!selectedDistrict() || !matches(selectedDistrict())) {
            const index = districts.findIndex(matches);
            districtSelect.value = index < 0 ? '' : String(index);
          }
          updateDistrictLink();
        };
        const refresh = () => {
          updateDistrictLink();
          const levelHint = find('level-hint');
          if (levelHint) {
            const levelId = Number(find('level').value);
            levelHint.textContent = `Region: ${contextInput.value.trim() || 'Absalom'} · Level ${Number.isInteger(levelId) ? levelId : 0} · R10 districts. A new district starts with every tactical hex as wall and no automatic stairs or elevation changes.`;
          }
          renderStorylineDistricts();
          renderAllDistricts();
          renderCellDistricts();
          const occupiedDistrict = districts.find((district) => (
            district.h3_cell === selected
            && district.map_context_id === contextInput.value.trim()
            && district.world_id === find('id').value.trim()
            && district.level_id === Number(find('level').value)
          )) || null;
          const createButton = find('create');
          createButton.disabled = !selected || createButton.dataset.working === 'true';
          if (createButton.dataset.working !== 'true') {
            createButton.title = !selected
              ? 'Select an R10 district cell or existing district on the map first.'
              : '';
          }
          if (createButton.dataset.working !== 'true') {
            createButton.textContent = 'Add district to storyline';
          }
          find('selection').textContent = selected
            ? (resolution <= 10
              ? `R${resolution} · ${selected} — ${occupiedDistrict ? `In use: ${occupiedDistrict.name}` : 'Available'}`
              : `R${resolution} · ${selected}`)
            : 'Select an R10 district cell. Available cells can be created; in-use cells are attached.';
          const currentDistrictGroups = districtGroups.filter((district) => (
            district.map_context_id === contextInput.value.trim()
            && district.world_id === find('id').value.trim()
            && district.level_id === Number(find('level').value)
          ));
          renderDistrictMap(find('map'), {
            geometry,
            exploreGeometry,
            hovered: exploredHover,
            districtGroups: currentDistrictGroups,
            selected,
            resolution,
            storylineDistrictIds,
            storylinesByDistrict: buildStorylinesByDistrict(storylineOptions),
            worldId: find('id').value.trim() || contextInput.value.trim(),
            fitSelection,
            onExplore: (point, select) => {
              if (resolution !== 10) {
                if (select) run(() => load({ ...point, resolution }));
                return;
              }
              explore(point, select);
            },
            onExploreCancel: () => {
              if (!exploreSelecting) {
                cancelExplore();
                exploredHover = '';
              }
            },
            onSelect: (cell) => {
              cancelExplore();
              exploredHover = '';
              ++requestNumber;
              loading = false;
              find('resolution').value = String(resolution);
              selected = cell;
              focus = [...geometry, ...exploreGeometry].find((entry) => entry.h3_cell === cell)?.center || null;
              syncDistrictSelection();
              refresh();
            },
          });
          fitSelection = false;
        };
        const cancelExplore = () => {
          ++exploreSequence;
          if (exploreRequest) exploreRequest.abort();
          exploreRequest = null;
          exploreSelecting = false;
        };
        const explore = async (point, select) => {
          if (!select && exploreSelecting) return;
          const worldId = find('id').value.trim();
          const levelId = Number(find('level').value.trim());
          if (!worldId || !Number.isInteger(levelId)) {
            showStatus('Enter a world ID and integer level ID to explore a map layer.');
            return;
          }
          cancelExplore();
          const sequence = exploreSequence;
          exploreSelecting = select;
          const controller = new AbortController();
          exploreRequest = controller;
          const url = new URL(settings.locationsUrl, window.location.href);
          Object.entries({ ...point, resolution: 10, explore: 1 }).forEach(([key, value]) => url.searchParams.set(key, value));
          url.searchParams.set('world_id', worldId);
          url.searchParams.set('level_id', String(levelId));
          if (select) showStatus('Loading the selected R10 cell; waiting for the server…');
          try {
            const data = await readJson(await fetch(url, {
              credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
            }), 'district_exploration');
            if (sequence !== exploreSequence || resolution !== 10) return;
            const retained = exploreGeometry.find((cell) => cell.h3_cell === selected);
            exploreGeometry = data.geometry;
            exploredHover = data.eligible ? data.cell : '';
            if (retained && !exploreGeometry.some((cell) => cell.h3_cell === retained.h3_cell)) exploreGeometry.push(retained);
            if (select) {
              if (!data.eligible) {
                showStatus('That cell is more than 300 miles from every located district.');
              } else {
                selected = data.cell;
                focus = exploreGeometry.find((cell) => cell.h3_cell === selected).center;
                syncDistrictSelection();
                showStatus('Selected R10 cell within 300 miles of a located district.');
              }
            }
            refresh();
          } catch (error) {
            if (error.name !== 'AbortError') showStatus(`Could not load nearby cells: ${error.message}`);
          } finally {
            if (sequence === exploreSequence) {
              exploreRequest = null;
              exploreSelecting = false;
            }
          }
        };
        const load = async (parameters = {}) => {
          cancelExplore();
          const request = ++requestNumber;
          loading = true;
          showStatus('Loading H3 cells; waiting for the server…');
          const url = new URL(settings.locationsUrl, window.location.href);
          Object.entries(parameters).forEach(([key, value]) => url.searchParams.set(key, value));
          url.searchParams.set('context', contextInput.value.trim());
          const worldId = find('id').value.trim();
          const levelInput = find('level').value.trim();
          const levelId = Number(levelInput);
          if (!worldId || !levelInput || !Number.isInteger(levelId)) {
            throw new Error('Enter a world ID and integer level ID to view a map layer.');
          }
          url.searchParams.set('world_id', worldId);
          url.searchParams.set('level_id', String(levelId));
          url.searchParams.set('overview_all', '1');
          let response;
          let payload;
          try {
            response = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
            payload = await response.json();
          } finally {
            if (request === requestNumber) loading = false;
          }
          if (request !== requestNumber) return;
          if (!response.ok) throw new Error(payload?.error?.message || `district_list_${response.status}`);
          resolution = payload.data.resolution;
          districtGroups = payload.data.district_groups;
          find('resolution').value = String(resolution);
          const previousId = selectedDistrict()?.dungeon_id;
          districts = payload.data.districts;
          districtSelect.replaceChildren(new Option('Select a district', ''));
          districts.forEach((district, index) => {
            districtSelect.add(new Option(`${district.name} · ${district.map_context_id || 'no context'} · ${district.world_id || 'unknown world'} / ${district.level_id ?? 'unknown level'} · ${district.h3_cell} (${district.status})`, String(index)));
          });
          const previous = districts.findIndex((district) => district.dungeon_id === previousId);
          if (previous >= 0) districtSelect.value = String(previous);
          if (payload.data.cell) {
            selected = payload.data.cell;
            geometry = payload.data.geometry;
            exploreGeometry = [];
            exploredHover = '';
            focus = parameters.latitude !== undefined
              ? { latitude: Number(parameters.latitude), longitude: Number(parameters.longitude) }
              : geometry.find((entry) => entry.h3_cell === selected)?.center || null;
            syncDistrictSelection();
          } else {
            updateDistrictLink();
          }
          const tacticalParent = resolution === 10 && payload.data.tactical_parent && payload.data.tactical_parent !== selected
            ? payload.data.tactical_parent : '';
          fitSelection = Boolean(payload.data.cell);
          refresh();
          showStatus(tacticalParent
            ? `The point is in ${selected}; its R14 cell has hierarchy parent ${payload.data.tactical_parent}. Geographic containment and hierarchy differ here.`
            : (contextInput.value.trim()
                ? 'White: includes a visible district on this world and level in any context. Dark: no visible district; occupancy is checked across this world and level on creation. Grouping uses H3 hierarchy.'
                : 'White: includes a visible district on this world and level in any context. Enter a map context to create a district.'));
        };
        const run = (action) => Promise.resolve().then(action).catch((error) => showStatus(error.message));
        districtSelect.addEventListener('change', () => {
          const district = selectedDistrict();
          updateDistrictLink();
          if (!district) return;
          contextInput.value = district.map_context_id;
          find('id').value = district.world_id;
          find('level').value = String(district.level_id);
          run(() => load({ cell: district.h3_cell }));
        });
        find('id').addEventListener('change', () => run(() => load()));
        find('level').addEventListener('change', () => {
          const levelInput = find('level');
          const levelId = Number(levelInput.value);
          if (!Number.isInteger(levelId) || levelId < -1000 || levelId > 1000) {
            levelInput.value = '0';
            showStatus('Enter an integer level from -1000 to 1000.');
            return;
          }
          run(() => load());
        });
        contextInput.addEventListener('input', () => {
          ++requestNumber;
          loading = false;
          syncDistrictSelection();
          refresh();
          showStatus(contextInput.value.trim()
            ? 'At R0–R10, white includes a visible district in any context; availability is checked in the selected context on creation.'
            : 'White includes a visible district in any context. Enter a map context to create a district.');
        });
        contextInput.addEventListener('change', () => {
          if (selected) run(() => load({ cell: selected, resolution }));
        });
        const changeResolution = (next) => run(async () => {
          if (!Number.isInteger(next) || next < 0 || next > 10) throw new Error('Choose R0–R10.');
          if (!focus) {
            find('resolution').value = String(resolution);
            throw new Error('Select a location before changing resolution.');
          }
          try {
            await load({ latitude: focus.latitude, longitude: focus.longitude, resolution: next });
          } catch (error) {
            find('resolution').value = String(resolution);
            throw error;
          }
        });
        find('resolution').addEventListener('change', (event) => changeResolution(Number(event.target.value)));
        find('resolution-out').addEventListener('click', () => changeResolution(resolution - 1));
        find('resolution-in').addEventListener('click', () => changeResolution(resolution + 1));
        find('show').addEventListener('click', () => run(() => {
          const district = selectedDistrict();
          if (!district) throw new Error('Select a district first.');
          return load({ cell: district.h3_cell });
        }));
        find('create').addEventListener('click', () => run(async () => {
          if (loading) throw new Error('Waiting for the server to finish loading the selected location.');
          const requestedName = find('name')?.value.trim()
            || String(new URLSearchParams(window.location.search).get('name') || '').trim();
          const mapContext = contextInput.value.trim();
          const worldId = find('id').value.trim();
          const levelInput = find('level').value.trim();
          const levelId = Number(levelInput);
          if (resolution !== 10) throw new Error('Select an R10 district cell before creating a district.');
          if (!selected || !mapContext || !worldId || !levelInput || !Number.isInteger(levelId)) {
            throw new Error('Select an R10 district cell in Absalom first.');
          }
          const cell = selected;
          const name = requestedName || `District ${cell.slice(-6).toUpperCase()}`;
          await load({ cell });
          if (!districts.some((district) => (
            district.h3_cell === cell
            && district.map_context_id === mapContext
            && district.world_id === worldId
            && district.level_id === levelId
          ))) {
            selected = cell;
          }
          const existingDistrict = districts.find((district) => (
            district.h3_cell === cell
            && district.map_context_id === mapContext
            && district.world_id === worldId
            && district.level_id === levelId
          )) || null;
          if (existingDistrict) {
            await attachExistingDistrictAndNavigate(existingDistrict, 'district');
            return;
          }
          const selectedOption = storylineSettings ? selectedStoryline() : null;
          if (selectedOption) {
            showStatus('Preparing the storyline binding; working…');
          }
          let navigationOption = selectedOption;
          const storylineBinding = {};
          if (selectedOption) {
            const draft = selectedOption.selector_type === 'template'
              ? await readJson(await fetch(storylineSettings.createUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': settings.csrfToken },
                body: JSON.stringify({ template_id: selectedOption.template_id }),
              }), 'storyline_create')
              : await readJson(await fetch(storylineUrl(storylineSettings.loadUrl, selectedOption.draft_id), {
                credentials: 'same-origin',
                cache: 'no-store',
              }), 'storyline_load');
            if (!draft.can_edit || !draft.draft_id || !draft.payload) {
              throw new Error('The selected storyline draft is no longer editable.');
            }
            if (selectedOption.selector_type === 'template') {
              navigationOption = {
                selector_type: 'draft',
                draft_id: draft.draft_id,
                can_edit: true,
                title: selectedOption.title,
                storyline_id: draft.payload.storyline_id,
              };
              storylineOptions.push(navigationOption);
              storylineSelect.add(new Option(`${navigationOption.title} · working draft`, `draft:${navigationOption.draft_id}`));
              storylineSelect.value = `draft:${navigationOption.draft_id}`;
              updateStorylineLink();
            }
            Object.assign(storylineBinding, {
              storyline_draft_id: draft.draft_id,
              expected_storyline_revision: Number(draft.revision),
              chapter_id: draft.payload.process_flow?.chapters?.[0]?.chapter_id
                || draft.payload.process_flow?.scenes?.find((entry) => entry.chapter_id)?.chapter_id
                || draft.payload.process_flow?.journal_entries?.find((entry) => entry.chapter_id)?.chapter_id
                || `${draft.payload.storyline_id || 'storyline'}-chapter`,
              purpose: String(draft.payload.description || draft.payload.premise || `District for ${name}`),
            });
          }
          setCreateWorking(true, 'Creating district…');
          showStatus('Creating district ground; waiting for the server…');
          try {
            const response = await fetch(settings.createUrl, {
              method: 'POST',
              credentials: 'same-origin',
              headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': settings.csrfToken },
              body: JSON.stringify({
                kind: 'district',
                h3_cell: cell,
                map_context_id: mapContext,
                world_id: worldId,
                level_id: levelId,
                name,
                ...storylineBinding,
              }),
            });
            const payload = await response.json();
            if (!response.ok) {
              const code = payload?.error?.code;
              const message = payload?.error?.message;
              console.error('District creation rejected', { status: response.status, code, message, payload });
              throw new Error(code && code !== message
                ? `${message || 'District creation failed.'} [${code}]`
                : (message || `district_create_${response.status}`));
            }
            const draft = payload.data.district?.dungeon || payload.data.dungeon;
            const createdId = payload.data.district?.dungeon_id || draft?.dungeon_id;
            let createdDistrict;
            try {
              await load({ cell });
              const index = districts.findIndex((district) => district.dungeon_id === createdId
                && district.h3_cell === cell
                && district.map_context_id === mapContext
                && district.world_id === worldId
                && district.level_id === levelId);
              if (index < 0) throw new Error('The created district is missing from the catalog.');
              districtSelect.value = String(index);
              contextInput.value = mapContext;
              selected = cell;
              createdDistrict = districts[index];
              updateDistrictLink();
              refresh();
            } catch (error) {
              throw new Error(`${draft.name} was created, but refreshing the catalog failed: ${error.message}`);
            }
            window.location.assign(districtEditorUrl(createdDistrict, navigationOption).toString());
          } finally {
            setCreateWorking(false);
          }
        }));
        const parameters = new URLSearchParams(window.location.search);
        const initialCell = parameters.get('cell') || parameters.get('world_cell') || '';
        const initialContext = parameters.get('context') || parameters.get('world_context') || '';
        contextInput.value = initialContext || 'absalom';
        if (parameters.has('world_id')) find('id').value = parameters.get('world_id');
        if (parameters.has('level_id')) find('level').value = parameters.get('level_id');
        const centerAtPole = async () => {
          const defaultDistrict = districts.find((district) => (
            String(district.map_context_id || '').toLowerCase() === 'absalom'
            && district.world_id === find('id').value.trim()
            && district.level_id === Number(find('level').value)
          ));
          if (defaultDistrict) {
            await load({ cell: defaultDistrict.h3_cell, resolution: 10 });
          } else {
            await load({ latitude: 90, longitude: 0, resolution: 10 });
          }
          if (!contextInput.value.trim()) {
            const poleDistrict = districts.find((district) => district.h3_cell === selected
              && district.map_context_id
              && district.world_id === find('id').value.trim()
              && district.level_id === Number(find('level').value));
            if (poleDistrict) {
              contextInput.value = poleDistrict.map_context_id;
              await load({ cell: selected, resolution: 10 });
            }
          }
        };
        const selectStoryline = async (keepLocation = false, targetDistrict = null) => {
          const currentRequest = ++storylineRequest;
          const option = selectedStoryline();
          storylineDistrictIds = [];
          storylineSource = '';
          updateStorylineLink();
          if (!option) {
            storylineStatus.textContent = 'Select a storyline to link districts.';
            if (!keepLocation) await centerAtPole();
            else refresh();
            return;
          }
          storylineStatus.textContent = 'Loading storyline districts; waiting for the server…';
          let published = option.selector_type === 'template' ? option : null;
          let draft = null;
          if (!published) {
            draft = await readJson(await fetch(storylineUrl(storylineSettings.loadUrl, option.draft_id), {
              credentials: 'same-origin', cache: 'no-store',
            }), 'storyline_load');
            if (currentRequest !== storylineRequest) return;
            const identity = draft.payload.storyline_id;
            published = storylineOptions.find((entry) => entry.selector_type === 'template' && entry.template_id === identity);
            if (!published) {
              const latest = storylineOptions.find((entry) => entry.selector_type === 'draft'
                && entry.storyline_id && entry.storyline_id === draft.payload.storyline_id);
              if (latest && latest.draft_id !== draft.draft_id) {
                draft = await readJson(await fetch(storylineUrl(storylineSettings.loadUrl, latest.draft_id), {
                  credentials: 'same-origin', cache: 'no-store',
                }), 'storyline_load');
                if (currentRequest !== storylineRequest) return;
              }
            }
          }
          if (published) {
            if (!Array.isArray(published.district_ids)) throw new Error('Published storyline district data is invalid.');
            storylineDistrictIds = published.district_ids;
            storylineSource = 'published';
          } else {
            const sites = draft.payload?.objects?.dungeons?.generation_specs;
            if (!Array.isArray(sites)) throw new Error('Storyline draft district data is invalid.');
            storylineDistrictIds = [...new Set(sites.map((site) => site.dungeon_id).filter(Boolean))];
            storylineSource = 'latest draft';
          }
          const primary = published && storylineDistrictIds.includes(published.primary_district_id)
            ? districts.find((district) => district.dungeon_id === published.primary_district_id) : null;
          storylineStatus.textContent = '';
          if (targetDistrict) {
            contextInput.value = targetDistrict.map_context_id;
            find('id').value = targetDistrict.world_id;
            find('level').value = String(targetDistrict.level_id);
            await load({ cell: targetDistrict.h3_cell, resolution: 10 });
          } else if (keepLocation) {
            await load({ cell: selected, resolution });
          } else if (primary) {
            contextInput.value = primary.map_context_id;
            find('id').value = primary.world_id;
            find('level').value = String(primary.level_id);
            await load({ cell: primary.h3_cell, resolution: 10 });
          } else {
            await centerAtPole();
          }
        };
        if (storylineSettings) {
          find('storyline-controls').hidden = false;
          storylineSelect.addEventListener('change', () => {
            selectStoryline().catch((error) => { storylineStatus.textContent = `Could not load storyline: ${error.message}`; });
          });
          storylineStatus.textContent = 'Loading storylines; waiting for the server…';
        } else {
          storylineStatus.textContent = 'Storyline editing permission is required to link districts.';
        }
        run(async () => {
          await load(initialCell ? { cell: initialCell } : {});
          if (storylineSettings) {
            try {
              const options = await readJson(await fetch(storylineSettings.listUrl, {
                credentials: 'same-origin', cache: 'no-store',
              }), 'storyline_list');
              if (!Array.isArray(options)) throw new Error('Invalid storyline list.');
              storylineOptions = options.filter((option) => (option.selector_type === 'template' && option.template_id)
                || (option.selector_type === 'draft' && option.can_edit && option.draft_id));
              storylineOptions.forEach((option) => storylineSelect.add(new Option(
                `${option.title || 'Untitled storyline'} · ${option.selector_type === 'template' ? 'published' : 'draft'}`,
                `${option.selector_type}:${option.selector_type === 'template' ? option.template_id : option.draft_id}`,
              )));
              const initialDraft = parameters.get('storyline_draft_id') || '';
              const initialTemplate = parameters.get('storyline_template_id') || '';
              storylineSelect.value = initialDraft ? `draft:${initialDraft}` : (initialTemplate ? `template:${initialTemplate}` : '');
              if ((initialDraft || initialTemplate) && !storylineSelect.value) {
                storylineStatus.textContent = 'The requested storyline is not available.';
                if (!initialCell) await centerAtPole();
                else refresh();
              } else {
                await selectStoryline(Boolean(initialCell));
              }
            } catch (error) {
              storylineStatus.textContent = `Could not load storylines: ${error.message}`;
              if (!initialCell) await centerAtPole();
            }
          } else if (!initialCell) {
            await centerAtPole();
          }
        });
      });
    },
    detach(context, settings, trigger) {
      if (trigger !== 'unload') return;
      const maps = context.matches?.('[data-world-map]') ? [context] : context.querySelectorAll('[data-world-map]');
      maps.forEach(destroyDistrictMap);
    },
  };
}(Drupal, once, drupalSettings));
