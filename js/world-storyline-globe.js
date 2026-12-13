(function (Drupal, drupalSettings, once) {
  'use strict';

  const UI_VERSION = 'world-storyline-globe-20261213.11';
  const EMPTY_COLOR = '#73777d';
  const COLORS = ['#9bd5ff', '#65b9f5', '#3f9be5', '#247ac9', '#155ca7', '#0c3f7d'];
  const ZOOM_ALTITUDES = Array.from({ length: 16 }, (_, index) => 2.8 * (0.35 ** index));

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
        const canvas = element('canvas');
        const worldInput = element('world');
        const levelInput = element('level');
        const resolutionInput = element('resolution');
        const zoomInput = element('zoom');
        const highestDensity = element('highest-density');
        const summary = element('summary');
        const coverage = element('coverage');
        const coverageTable = element('coverage-table');
        const legend = element('legend');
        const details = element('details');
        let globe;
        let payload;
        let features = [];
        let selectedWorld;
        let selectedLevel;
        let resolution = 7;
        let view = { lat: 24, lng: -20, altitude: ZOOM_ALTITUDES[7] };
        let selectionSummary = '';
        const metric = () => resolution === 14 ? 'placed objects' : 'storylines';
        const formatCoverage = (inventory) => `${inventory.coverage_percent.toFixed(15)}%`;

        const updateSummary = () => {
          if (globe) {
            globe.camera().near = view.altitude * globe.getGlobeRadius() * 0.1;
            globe.camera().updateProjectionMatrix();
          }
          zoomInput.value = String(zoomNumber(view.altitude));
          summary.textContent = `${selectionSummary} · Zoom ≈ ${zoomInput.value}`;
          if (payload) {
            const inventory = payload.resolution_coverage[String(resolution)];
            coverage.textContent = `R${resolution} globe: ${inventory.globe_cell_count.toLocaleString('en-US')} cells · Database: ${inventory.database_cell_count.toLocaleString('en-US')} stored · ${inventory.represented_cell_count.toLocaleString('en-US')} represented · Cell coverage: ${formatCoverage(inventory)}`;
          }
        };
        const clearDetails = () => {
          details.textContent = `Select a hex to inspect its ${metric()}. Gray means no entry.`;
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
          features = data.features.map((feature) => {
            const selection = feature.properties.worlds[selectedWorld]?.[String(selectedLevel)];
            return {
              ...feature,
              properties: {
                ...feature.properties,
                count: resolution === 14 ? (selection?.object_count || 0) : (selection?.count || 0),
                storylines: selection ? selection.storylines : [],
                object_families: selection?.object_families || {},
              },
            };
          });
          const occupied = features.filter((feature) => feature.properties.count > 0);
          const maximum = Math.max(1, ...occupied.map((feature) => feature.properties.count));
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
            const count = feature.properties.count;
            return count === 0 ? EMPTY_COLOR : COLORS[Math.min(5, Math.ceil(count / maximum * 6) - 1)];
          }).polygonsData(features).pathsData(features).htmlElementsData(markers);
          highestDensity.disabled = occupied.length === 0;
          const total = resolution === 14
            ? payload.world_object_counts[selectedWorld][String(selectedLevel)]
            : payload.world_storyline_counts[selectedWorld][String(selectedLevel)];
          selectionSummary = `${selectedWorld} · Level ${selectedLevel} · H3 R${resolution} · ${occupied.length} occupied hexes · ${total} ${resolution === 14 ? 'placed objects' : 'unique storylines'}`;
          if (resolution === 14 && payload.unlocated_object_count > 0) {
            selectionSummary += ` · ${payload.unlocated_object_count} dataset-wide objects lack a geographic origin`;
          }
          updateSummary();
          clearDetails();
          legend.replaceChildren();
          [[EMPTY_COLOR, 'Gray: no entry'], [COLORS[5], `Blue: 1–${maximum} ${metric()}`]].forEach(([color, label]) => {
            const item = document.createElement('span');
            const swatch = document.createElement('i');
            swatch.style.backgroundColor = color;
            item.append(swatch, document.createTextNode(label));
            legend.append(item);
          });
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
        };
        const load = async () => {
          try {
            if (!window.Globe) throw new Error('Globe.gl renderer did not load');
            const response = await fetch(settings.dataUrl, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(`Density API returned HTTP ${response.status}`);
            payload = await response.json();
            const body = coverageTable.querySelector('tbody');
            Object.values(payload.resolution_coverage).forEach((inventory) => {
              const row = document.createElement('tr');
              row.dataset.h3Resolution = String(inventory.resolution);
              [
                `R${inventory.resolution}`,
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
              body.append(row);
            });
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
                const pin = document.createElement('span');
                pin.className = 'world-storyline-globe__district-pin';
                const label = document.createElement('span');
                label.className = 'world-storyline-globe__district-label';
                label.textContent = marker.label;
                label.title = marker.districts.map((district) => district.name).join('\n');
                element.append(pin, label);
                return element;
              })
              .polygonLabel((feature) => `${feature.properties.count} ${metric()} · R${resolution}<br>${feature.properties.h3_index}`)
              .onPolygonClick(showDetails)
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
              render();
            });
            zoomInput.addEventListener('change', () => {
              view = { ...view, altitude: ZOOM_ALTITUDES[Number(zoomInput.value) - 1] };
              globe.pointOfView(view, 500);
            });
            highestDensity.addEventListener('click', focusHighestDensity);
          }
          catch (error) {
            summary.textContent = `Could not render storyline locations: ${error.message}`;
            summary.classList.add('world-storyline-globe__summary--warning');
            console.error('[world-storyline-globe]', UI_VERSION, error);
          }
        };
        load();
      });
    },
  };
}(window.Drupal, window.drupalSettings, window.once));
