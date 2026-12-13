(function (Drupal, drupalSettings) {
  'use strict';

  const UI_VERSION = 'world-storyline-globe-20261213.6';
  const COLOR_STEPS = [
    '#9bd5ff',
    '#65b9f5',
    '#3f9be5',
    '#247ac9',
    '#155ca7',
    '#0c3f7d',
  ];
  const EMPTY_COLOR = '#73777d';

  const AUTO_RESOLUTIONS = [
    { altitude: 2.5, resolution: 5 },
    { altitude: 1.8, resolution: 6 },
    { altitude: 1.15, resolution: 7 },
    { altitude: 0.72, resolution: 8 },
    { altitude: 0.42, resolution: 9 },
    { altitude: 0.22, resolution: 10 },
    { altitude: 0.12, resolution: 11 },
    { altitude: 0.06, resolution: 12 },
    { altitude: 0, resolution: 13 },
  ];
  const ZOOM_ALTITUDES = {
    1: 2.8,
    2: 1.8,
    3: 0.95,
    4: 0.45,
    5: 0.22,
    6: 0.1,
    7: 0.05,
    8: 0.02,
  };

  function colorForCount(count, maximum) {
    if (count <= 0) return EMPTY_COLOR;
    if (maximum <= 1) return COLOR_STEPS[0];
    const ratio = Math.max(0, Math.min(1, count / maximum));
    return COLOR_STEPS[Math.min(COLOR_STEPS.length - 1, Math.floor(ratio * COLOR_STEPS.length))];
  }

  function selectedResolution(altitude) {
    return AUTO_RESOLUTIONS.find((entry) => altitude >= entry.altitude)?.resolution || 13;
  }

  function resizeObserver(element, callback) {
    if (!window.ResizeObserver) return { disconnect() {} };
    const observer = new ResizeObserver(callback);
    observer.observe(element);
    return observer;
  }

  Drupal.behaviors.dungeoncrawlerWorldStorylineGlobe = {
    attach(context) {
      const roots = [];
      if (context instanceof Element && context.matches('[data-world-storyline-globe]')) {
        roots.push(context);
      }
      roots.push(...context.querySelectorAll('[data-world-storyline-globe]'));
      roots.forEach((root) => {
        if (root.dataset.worldStorylineGlobeInitialized === 'true') return;
        const settings = drupalSettings.dungeoncrawlerWorldStorylineGlobe || {};
        const canvas = root.querySelector('[data-world-storyline-canvas]');
        const resolutionInput = root.querySelector('[data-world-storyline-resolution]');
        const zoomInput = root.querySelector('[data-world-storyline-zoom]');
        const worldInput = root.querySelector('[data-world-storyline-world]');
        const worldLevelInput = root.querySelector('[data-world-storyline-level]');
        const level = root.querySelector('[data-world-storyline-h3-level]');
        const summary = root.querySelector('[data-world-storyline-summary]');
        const legend = root.querySelector('[data-world-storyline-legend]');
        const details = root.querySelector('[data-world-storyline-details]');
        const highestDensity = root.querySelector('[data-world-storyline-highest-density]');
        const controlsReady = [
          canvas, resolutionInput, zoomInput, worldInput, worldLevelInput, level, summary,
          legend, details, highestDensity,
        ].every(Boolean);
        if (!controlsReady) {
          console.warn('[world-storyline-globe]', UI_VERSION, JSON.stringify({
            state: 'waiting_for_controls',
            canvas: Boolean(canvas),
            resolution: Boolean(resolutionInput),
            zoom: Boolean(zoomInput),
            world: Boolean(worldInput),
            worldLevel: Boolean(worldLevelInput),
            h3Level: Boolean(level),
            summary: Boolean(summary),
            legend: Boolean(legend),
            details: Boolean(details),
            highestDensity: Boolean(highestDensity),
          }));
          if (root.dataset.worldStorylineGlobeInitialized === 'waiting') return;
          root.dataset.worldStorylineGlobeInitialized = 'waiting';
          const observer = new MutationObserver(() => {
            if (root.querySelectorAll(
              '[data-world-storyline-canvas], [data-world-storyline-resolution], [data-world-storyline-zoom], ' +
              'select[data-world-storyline-world], select[data-world-storyline-level], [data-world-storyline-h3-level], ' +
              '[data-world-storyline-summary], [data-world-storyline-legend], ' +
              '[data-world-storyline-details], [data-world-storyline-highest-density]'
            ).length >= 10) {
              observer.disconnect();
              delete root.dataset.worldStorylineGlobeInitialized;
              Drupal.attachBehaviors(root);
            }
          });
          observer.observe(root, { childList: true, subtree: true });
          window.setTimeout(() => {
            if (root.dataset.worldStorylineGlobeInitialized === 'waiting') {
              observer.disconnect();
              delete root.dataset.worldStorylineGlobeInitialized;
              Drupal.attachBehaviors(root);
            }
          }, 150);
          return;
        }
        root.dataset.worldStorylineGlobeInitialized = 'true';
        const GlobeFactory = window.Globe;
        let globe = null;
        let payload = null;
        let resolution = 7;
        let selectedWorld = 'Forseti';
        let worldLevel = 0;
        let automatic = true;
        let showContextLayer = true;
        let showRecordLayer = true;
        let view = { lat: 24, lng: -20, altitude: 1.75 };

        const showDetails = (feature) => {
          const properties = feature.properties;
          details.replaceChildren();
          const title = document.createElement('strong');
          title.textContent = `${properties.count} storyline${properties.count === 1 ? '' : 's'} in R${properties.resolution}`;
          details.append(title);
          const cell = document.createElement('span');
          cell.textContent = properties.h3_index;
          details.append(cell);
          const list = document.createElement('div');
          list.className = 'world-storyline-globe__storylines';
          properties.storylines.forEach((storyline) => {
            const link = document.createElement('a');
            const url = new URL(settings.explorerUrl, window.location.href);
            url.searchParams.set('template_id', storyline.template_id);
            link.href = url.toString();
            link.textContent = storyline.name;
            list.append(link);
          });
          details.append(list);
        };

        const featureForSelection = (feature) => {
          const data = feature.properties.worlds?.[selectedWorld]?.[String(worldLevel)] || {
            count: 0,
            district_count: 0,
            storylines: [],
            districts: [],
          };
          return {
            ...feature,
            properties: {
              ...feature.properties,
              count: Number(data.count || 0),
              district_count: Number(data.district_count || 0),
              storylines: data.storylines || [],
              districts: data.districts || [],
            },
          };
        };

        const selectedFeatures = (data) => data.features.map(featureForSelection);

        const renderResolution = (nextResolution) => {
          if (!payload || !globe || !payload.resolutions[nextResolution]) return;
          resolution = nextResolution;
          if (level) level.textContent = `H3 R${resolution} · ${automatic ? 'Auto' : 'Manual'}`;
          const data = payload.resolutions[String(resolution)];
          const levelFeatures = selectedFeatures(data);
          const occupiedFeatures = levelFeatures.filter((feature) => feature.properties.count > 0);
          const visibleFeatures = levelFeatures.filter((feature) => (
            feature.properties.count > 0 ? showRecordLayer : showContextLayer
          ));
          const maximum = Math.max(1, ...occupiedFeatures.map((feature) => feature.properties.count));
          const levelTotal = Number(
            payload.world_storyline_counts?.[selectedWorld]?.[String(worldLevel)] || 0
          );
          globe
            .polygonsData(visibleFeatures)
            .polygonGeoJsonGeometry((feature) => feature.geometry)
            .polygonAltitude((feature) => feature.properties.count > 0
              ? 0.007 + (feature.properties.count / maximum) * 0.025
              : 0.003)
            .polygonCapColor((feature) => colorForCount(feature.properties.count, maximum))
            .polygonSideColor((feature) => colorForCount(feature.properties.count, maximum))
            .polygonStrokeColor((feature) => feature.properties.count > 0
              ? 'rgba(226, 238, 248, 0.96)'
              : 'rgba(200, 205, 211, 0.72)')
            .polygonLabel((feature) => (
              `${feature.properties.count} storyline${feature.properties.count === 1 ? '' : 's'} · R${resolution}<br>` +
              feature.properties.h3_index
            ));
          const missing = Number(data.missing_storyline_count || 0);
          summary.textContent = `${selectedWorld} · Level ${worldLevel} · R${resolution} · ${occupiedFeatures.length.toLocaleString()} occupied hex${occupiedFeatures.length === 1 ? '' : 'es'} · ${levelTotal} unique storylines total`;
          console.info('[world-storyline-globe]', UI_VERSION, {
            resolution,
            automatic,
            visibleLayerCount: Number(showContextLayer) + Number(showRecordLayer),
            configuredLayerCount: 2,
            visiblePolygons: visibleFeatures.length,
            occupiedCells: data.cell_count,
            selectedWorldLevel: worldLevel,
            selectedWorld,
            occupiedLevelCells: occupiedFeatures.length,
            contextCells: data.display_cell_count - occupiedFeatures.length,
          });
          if (missing > 0) {
            summary.classList.add('world-storyline-globe__summary--warning');
          }
          else {
            summary.classList.remove('world-storyline-globe__summary--warning');
          }
          legend.replaceChildren();
          const emptyItem = document.createElement('span');
          const emptySwatch = document.createElement('i');
          emptySwatch.style.backgroundColor = EMPTY_COLOR;
          emptyItem.append(emptySwatch, document.createTextNode('Gray: no entry'));
          legend.append(emptyItem);
          const occupiedItem = document.createElement('span');
          const occupiedSwatch = document.createElement('i');
          occupiedSwatch.style.background = `linear-gradient(90deg, ${COLOR_STEPS[0]}, ${COLOR_STEPS.at(-1)})`;
          occupiedItem.append(
            occupiedSwatch,
            document.createTextNode(maximum === 1 ? 'Blue: 1 storyline' : `Blue: 1–${maximum} storylines`),
          );
          legend.append(occupiedItem);
        };

        const resize = () => {
          if (!globe) return;
          globe.width(canvas.clientWidth).height(canvas.clientHeight);
        };

        const focusHighestDensity = () => {
          if (!payload || !globe) return;
          const data = payload.resolutions[String(resolution)];
          const candidates = selectedFeatures(data).filter((feature) => feature.properties.count > 0);
          const feature = candidates.reduce((highest, candidate) => (
            !highest || candidate.properties.count > highest.properties.count ? candidate : highest
          ), null);
          if (!feature) return;
          const altitudeByResolution = {
            5: 0.8, 6: 0.4, 7: 0.2, 8: 0.1, 9: 0.06,
            10: 0.035, 11: 0.02, 12: 0.012, 13: 0.007,
          };
          automatic = false;
          resolutionInput.value = String(resolution);
          if (level) level.textContent = `H3 R${resolution} · Manual`;
          view = {
            lat: feature.properties.center.latitude,
            lng: feature.properties.center.longitude,
            altitude: altitudeByResolution[resolution] || 0.2,
          };
          globe.pointOfView(view, 850);
          showDetails(feature);
        };

        const setAuto = () => {
          if (!payload || !automatic) return;
          const next = selectedResolution(view.altitude);
          if (next !== resolution) renderResolution(next);
        };

        const load = async () => {
          if (!GlobeFactory) {
            summary.textContent = 'The globe renderer failed to load.';
            return;
          }
          try {
            const response = await fetch(settings.dataUrl, {
              credentials: 'same-origin',
              headers: { Accept: 'application/json' },
            });
            payload = await response.json();
            if (!response.ok || !payload.resolutions) {
              throw new Error(payload?.error?.message || `storyline_density_${response.status}`);
            }
            globe = GlobeFactory()(canvas)
              .backgroundColor('#070b12')
              .showAtmosphere(true)
              .atmosphereColor('#d8a957')
              .atmosphereAltitude(0.16)
              .pointOfView(view)
              .showGraticules(true)
              .onPolygonClick(showDetails)
              .onZoom((nextView) => {
                view = nextView;
                setAuto();
              });
            globe.globeMaterial().color.set(EMPTY_COLOR);
            const worlds = payload.available_worlds || ['default'];
            selectedWorld = worlds.includes('Forseti') ? 'Forseti' : (payload.default_world || worlds[0]);
            worldInput.replaceChildren(...worlds.map((worldId) => {
              const option = document.createElement('option');
              option.value = worldId;
              option.textContent = worldId;
              option.selected = worldId === selectedWorld;
              return option;
            }));
            const levels = payload.world_levels?.[selectedWorld] || [0];
            worldLevel = levels.includes(0) ? 0 : Number(payload.default_level || levels[0]);
            worldLevelInput.replaceChildren(...levels.map((levelId) => {
              const option = document.createElement('option');
              option.value = String(levelId);
              option.textContent = `Level ${levelId}`;
              option.selected = Number(levelId) === worldLevel;
              return option;
            }));
            resize();
            renderResolution(resolution);
            focusHighestDensity();
            resizeObserver(canvas, resize);
          }
          catch (error) {
            summary.textContent = `Could not load storyline locations: ${error.message}`;
          }
        };

        resolutionInput.addEventListener('change', () => {
          automatic = resolutionInput.value === 'auto';
          if (!automatic) {
            renderResolution(Number(resolutionInput.value));
            focusHighestDensity();
          }
          else {
            setAuto();
            if (level) level.textContent = `H3 R${resolution} · Auto`;
          }
        });
        zoomInput.addEventListener('change', () => {
          const altitude = ZOOM_ALTITUDES[Number(zoomInput.value)];
          if (!globe || !Number.isFinite(altitude)) return;
          view.altitude = altitude;
          globe.pointOfView(view, 500);
          if (automatic) setAuto();
        });
        worldInput.addEventListener('change', () => {
          selectedWorld = worldInput.value;
          const levels = payload?.world_levels?.[selectedWorld] || [0];
          worldLevel = levels.includes(0) ? 0 : levels[0];
          worldLevelInput.replaceChildren(...levels.map((levelId) => {
            const option = document.createElement('option');
            option.value = String(levelId);
            option.textContent = `Level ${levelId}`;
            option.selected = Number(levelId) === worldLevel;
            return option;
          }));
          renderResolution(resolution);
          focusHighestDensity();
        });
        worldLevelInput.addEventListener('change', () => {
          worldLevel = Number(worldLevelInput.value);
          renderResolution(resolution);
          focusHighestDensity();
        });
        highestDensity.addEventListener('click', focusHighestDensity);
        console.info('[world-storyline-globe]', UI_VERSION, {
          configuredLayerCount: 2,
          defaultResolution: resolution,
          automatic,
        });
        load();
      });
    },
  };
}(window.Drupal, window.drupalSettings));
