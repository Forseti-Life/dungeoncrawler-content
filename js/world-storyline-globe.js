(function (Drupal, once, drupalSettings) {
  'use strict';

  const COLOR_STEPS = [
    '#f5d37a',
    '#efb45b',
    '#e88d4f',
    '#d95c48',
    '#b63c55',
    '#7f2e62',
  ];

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
        const summary = root.querySelector('[data-world-storyline-summary]');
        const legend = root.querySelector('[data-world-storyline-legend]');
        const details = root.querySelector('[data-world-storyline-details]');
        const zoomIn = root.querySelector('[data-world-storyline-zoom-in]');
        const zoomOut = root.querySelector('[data-world-storyline-zoom-out]');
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
          const data = payload.resolutions[String(resolution)];
          const maximum = Math.max(1, data.max_count);
          globe
            .polygonsData(data.features)
            .polygonGeoJsonGeometry((feature) => feature.geometry)
            .polygonAltitude((feature) => 0.007 + (feature.properties.count / maximum) * 0.025)
            .polygonCapColor((feature) => colorForCount(feature.properties.count, maximum))
            .polygonSideColor((feature) => colorForCount(feature.properties.count, maximum))
            .polygonStrokeColor(() => 'rgba(255, 244, 214, 0.72)')
            .polygonLabel((feature) => (
              `${feature.properties.count} storyline${feature.properties.count === 1 ? '' : 's'} · R${resolution}<br>` +
              feature.properties.h3_index
            ));
          summary.textContent = `R${resolution} · ${data.cell_count.toLocaleString()} occupied hex${data.cell_count === 1 ? '' : 'es'} · ${payload.storyline_count.toLocaleString()} published storylines`;
          legend.replaceChildren();
          [1, maximum].filter((value, index, values) => index === 0 || values[0] !== value).forEach((count) => {
            const item = document.createElement('span');
            const swatch = document.createElement('i');
            swatch.style.backgroundColor = colorForCount(count, maximum);
            item.append(swatch, document.createTextNode(`${count}${count === 1 ? ' storyline' : ' storylines'}`));
            legend.append(item);
          });
        };

        const resize = () => {
          if (!globe) return;
          globe.width(canvas.clientWidth).height(canvas.clientHeight);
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
            globe.globeMaterial().color.set('#142337');
            resize();
            renderResolution(resolution);
            resizeObserver(canvas, resize);
          }
          catch (error) {
            summary.textContent = `Could not load storyline locations: ${error.message}`;
          }
        };

        resolutionInput.addEventListener('change', () => {
          automatic = resolutionInput.value === 'auto';
          if (!automatic) renderResolution(Number(resolutionInput.value));
          else setAuto();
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
        reset.addEventListener('click', () => {
          if (!globe) return;
          view = { lat: 24, lng: -20, altitude: 1.75 };
          globe.pointOfView(view, 650);
          setAuto();
        });

        load();
      });
    },
  };
}(window.Drupal, window.once, window.drupalSettings));
