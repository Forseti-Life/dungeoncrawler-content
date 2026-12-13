(function (Drupal, once, drupalSettings) {
  'use strict';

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
      once('dungeoncrawler-world-storyline-globe', '[data-world-storyline-globe]', context).forEach((root) => {
        const settings = drupalSettings.dungeoncrawlerWorldStorylineGlobe || {};
        const canvas = root.querySelector('[data-world-storyline-canvas]');
        const resolutionInput = root.querySelector('[data-world-storyline-resolution]');
        const level = root.querySelector('[data-world-storyline-level]');
        const summary = root.querySelector('[data-world-storyline-summary]');
        const legend = root.querySelector('[data-world-storyline-legend]');
        const details = root.querySelector('[data-world-storyline-details]');
        const zoomIn = root.querySelector('[data-world-storyline-zoom-in]');
        const zoomOut = root.querySelector('[data-world-storyline-zoom-out]');
        const highestDensity = root.querySelector('[data-world-storyline-highest-density]');
        const reset = root.querySelector('[data-world-storyline-reset]');
        const GlobeFactory = window.Globe;
        let globe = null;
        let payload = null;
        let resolution = 7;
        let automatic = true;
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

        const renderResolution = (nextResolution) => {
          if (!payload || !globe || !payload.resolutions[nextResolution]) return;
          resolution = nextResolution;
          if (level) level.textContent = `H3 R${resolution} · ${automatic ? 'Auto' : 'Manual'}`;
          const data = payload.resolutions[String(resolution)];
          const maximum = Math.max(1, data.max_count);
          globe
            .polygonsData(data.features)
            .polygonGeoJsonGeometry((feature) => feature.geometry)
            .polygonAltitude((feature) => feature.properties.count > 0
              ? 0.007 + (feature.properties.count / maximum) * 0.025
              : 0.003)
            .polygonCapColor((feature) => colorForCount(feature.properties.count, maximum))
            .polygonSideColor((feature) => colorForCount(feature.properties.count, maximum))
            .polygonStrokeColor(() => 'rgba(226, 238, 248, 0.92)')
            .polygonLabel((feature) => (
              `${feature.properties.count} storyline${feature.properties.count === 1 ? '' : 's'} · R${resolution}<br>` +
              feature.properties.h3_index
            ));
          const missing = Number(data.missing_storyline_count || 0);
          summary.textContent = `R${resolution} · ${data.cell_count.toLocaleString()} occupied hex${data.cell_count === 1 ? '' : 'es'} · ${data.display_cell_count.toLocaleString()} context hexes · ${data.total_storyline_count} unique storylines total`;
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
          const feature = data.features.reduce((highest, candidate) => (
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
          if (!automatic) renderResolution(Number(resolutionInput.value));
          else {
            setAuto();
            if (level) level.textContent = `H3 R${resolution} · Auto`;
          }
        });
        zoomIn.addEventListener('click', () => {
          if (!globe) return;
          view.altitude = Math.max(0.012, view.altitude * 0.72);
          globe.pointOfView(view, 350);
          setAuto();
        });
        zoomOut.addEventListener('click', () => {
          if (!globe) return;
          view.altitude = Math.min(4, view.altitude * 1.4);
          globe.pointOfView(view, 350);
          setAuto();
        });
        highestDensity.addEventListener('click', focusHighestDensity);
        reset.addEventListener('click', () => {
          if (!globe) return;
          automatic = true;
          resolutionInput.value = 'auto';
          view = { lat: 24, lng: -20, altitude: 2.8 };
          globe.pointOfView(view, 650);
          setAuto();
        });

        load();
      });
    },
  };
}(window.Drupal, window.once, window.drupalSettings));
