/**
 * @file
 * Drupal behavior bootstrap for canonical-library GM panels.
 */

import { DefinitionEditorShell } from './v2/editor/DefinitionEditorShell.js?v=20261129-room-history-parser-fix-1';

(function (Drupal, drupalSettings, once) {
  'use strict';

  let activeShell = null;

  Drupal.behaviors.definitionEditorGm = {
    attach(context, settings) {
      const [wrapper] = once('definition-editor-gm', '[data-definition-editor]', context);
      if (!wrapper) return;
      const shellSettings = settings?.dungeoncrawlerContent?.definitionEditor ?? {};
      activeShell = new DefinitionEditorShell(wrapper, shellSettings);
      window.DungeonCrawlerDefinitionEditor = activeShell;
      activeShell.init().catch((error) => {
        console.error('[DefinitionEditor] initialization failed', error);
        throw error;
      });
    },

    detach(context, settings, trigger) {
      if (trigger !== 'unload') return;
      activeShell?.destroy();
      activeShell = null;
      window.DungeonCrawlerDefinitionEditor = null;
    },
  };
})(Drupal, drupalSettings, once);
