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

  Drupal.behaviors.storylineItemPlacement = {
    attach(context) {
      const h3Field = once('placement-h3', '[data-placement-h3]', context)[0];
      const actorSelect = once('placement-actor', '[data-placement-actor]', context)[0];
      const containerSelect = once('placement-container', '[data-placement-container]', context)[0];
      const districtSelect = once('placement-district', '[data-placement-district]', context)[0];

      if (h3Field) {
        h3Field.addEventListener('input', () => clearOther(h3Field, [actorSelect, containerSelect]));
      }
      if (actorSelect) {
        actorSelect.addEventListener('change', () => clearOther(actorSelect, [h3Field, containerSelect]));
      }
      if (containerSelect) {
        containerSelect.addEventListener('change', () => clearOther(containerSelect, [h3Field, actorSelect]));
      }

      if (!districtSelect) return;
      const template = districtSelect.dataset.districtEditorUrlTemplate || '';
      const descriptionLink = districtSelect
        .closest('.form-item')
        ?.querySelector('a[href]');

      const updateLink = () => {
        if (!template) return;
        const districtId = districtSelect.value;
        let url = template;
        if (districtId) {
          url = url.replace('__DISTRICT__', encodeURIComponent(districtId));
        }
        if (descriptionLink) descriptionLink.setAttribute('href', url);
      };

      if (districtSelect.dataset.placementDistrictBound !== '1') {
        districtSelect.dataset.placementDistrictBound = '1';
        districtSelect.addEventListener('change', updateLink);
      }
      updateLink();
    },
  };
})(Drupal, once);
