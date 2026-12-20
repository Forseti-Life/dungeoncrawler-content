(function (Drupal, once) {
  'use strict';

  const HIGHLIGHT_CLASS = 'dc-nav-target';
  const HIGHLIGHT_MS = 2200;

  function openAncestorDetails(target) {
    let node = target;
    while (node && node !== document.body) {
      if (node.tagName === 'DETAILS') {
        node.open = true;
      }
      node = node.parentElement;
    }
  }

  function focusTarget(target) {
    let focusable = target;
    if (target.tagName === 'DETAILS') {
      focusable = target.querySelector(':scope > summary') || target;
    }
    if (focusable.matches('input, select, textarea, button, a[href], summary, [tabindex]')) {
      focusable.focus({ preventScroll: true });
      return;
    }
    if (!focusable.hasAttribute('tabindex')) {
      focusable.setAttribute('tabindex', '-1');
    }
    focusable.focus({ preventScroll: true });
  }

  function highlight(target) {
    const node = target.matches('input, select, textarea')
      ? (target.closest('.form-item') || target)
      : target;
    if (node._dcNavTimer) {
      window.clearTimeout(node._dcNavTimer);
    }
    node.classList.add(HIGHLIGHT_CLASS);
    node._dcNavTimer = window.setTimeout(() => {
      node.classList.remove(HIGHLIGHT_CLASS);
      delete node._dcNavTimer;
    }, HIGHLIGHT_MS);
  }

  function navigateTo(target, options) {
    const settings = options || {};
    openAncestorDetails(target);
    if (settings.focus !== false) {
      focusTarget(target);
    }
    if (settings.scroll !== false) {
      const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      target.scrollIntoView({ block: 'center', behavior: reduced ? 'auto' : 'smooth' });
    }
    highlight(target);
  }

  Drupal.behaviors.storylineItemNavigation = {
    attach(context) {
      once('storyline-item-nav', '[data-dc-target]', context).forEach((trigger) => {
        trigger.addEventListener('click', (event) => {
          const targetId = (trigger.dataset.dcTarget || '').replace(/^#/, '');
          const target = targetId ? document.getElementById(targetId) : null;
          if (!target) return;
          event.preventDefault();
          navigateTo(target);
          if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', `#${targetId}`);
          }
        });
      });

      const hashTarget = once('storyline-item-nav-hash', 'body', context)[0];
      if (hashTarget && window.location.hash) {
        const target = document.getElementById(window.location.hash.slice(1));
        if (target) {
          navigateTo(target, { focus: false });
        }
      }
    },
  };
})(Drupal, once);
