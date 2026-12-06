/**
 * @file
 * JavaScript behaviors for character sheet and character list pages.
 *
 * This file implements client-side UI enhancements for character data rendered
 * from the hybrid columnar storage system:
 *
 * - Hot columns (hp_current, hp_max, armor_class, experience_points) provide
 *   fast database access for high-frequency gameplay mechanics
 * - JSON schema (character.schema.json) stores complete character data in
 *   character_data column for flexibility
 * - CharacterManager service handles mapping between JSON schema fields and
 *   hot columns (see extractHotColumnsFromData and resolveHotColumnsForRecord)
 * - Templates render hot column values into DOM elements
 * - This JS file enhances the rendered DOM with dynamic styling
 *
 * Key behaviors:
 * - HP colorization based on current/max ratio (green/orange/red)
 * - JSON data section toggle for debugging/inspection
 */

(function (Drupal, once) {
  'use strict';

  // Guard: this file may be loaded outside Drupal (e.g. iframe embed).
  if (typeof Drupal === 'undefined' || typeof Drupal.behaviors === 'undefined') {
    return;
  }

  /**
   * Gets CSS custom property value from the document root.
   *
   * @param {string} propertyName
   *   The CSS custom property name (e.g., '--dc-danger').
   *
   * @return {string}
   *   The computed CSS property value.
   */
  function getCssVariable(propertyName) {
    return getComputedStyle(document.documentElement)
      .getPropertyValue(propertyName)
      .trim();
  }

  /**
   * Calculates and returns the appropriate HP status color based on ratio.
   *
   * @param {number} current
   *   The current HP value.
   * @param {number} max
   *   The maximum HP value.
   *
   * @return {string}
   *   The color hex value or CSS variable value for the HP status.
   */
  function getHpStatusColor(current, max) {
    // Calculate HP ratio (default to full health if max is 0)
    var ratio = max > 0 ? current / max : 1;

    // Return appropriate color based on HP threshold
    if (ratio <= 0.25) {
      return getCssVariable('--dc-danger');  // Critical (≤25%)
    }
    else if (ratio <= 0.5) {
      return getCssVariable('--dc-warning'); // Warning (26-50%)
    }
    else {
      return getCssVariable('--dc-success'); // Healthy (>50%)
    }
  }

  /**
   * Toggle raw JSON display on character sheet.
   *
   * Attaches click handlers to toggle buttons that show/hide JSON data sections.
   */
  Drupal.behaviors.dcCharacterSheetJson = {
    attach: function (context) {
      once('dc-json-toggle', '.dc-sheet__json-toggle', context).forEach(function (toggle) {
        toggle.addEventListener('click', function () {
          var targetId = toggle.getAttribute('data-dc-toggle');
          if (!targetId) {
            return; // Exit early if no target specified
          }

          var target = document.getElementById(targetId);
          if (target) {
            var isHidden = target.style.display === 'none' || !target.style.display;
            target.style.display = isHidden ? 'block' : 'none';
            toggle.classList.toggle('dc-sheet__json-toggle--open', isHidden);
          }
        });
      });
    }
  };

  /**
   * Colorize HP display on character sheet based on current/max ratio.
   *
   * Applies dynamic color styling to HP values to indicate health status:
   * - Green (>50%): Healthy
   * - Orange (26-50%): Warning
   * - Red (≤25%): Critical
   */
  Drupal.behaviors.dcCharacterHp = {
    attach: function (context) {
      once('dc-hp-color', '.dc-sheet__hp-current', context).forEach(function (hpElement) {
        var currentHp = parseInt(hpElement.textContent, 10);
        
        // Exit early if current HP is not a valid number
        if (isNaN(currentHp)) {
          return;
        }

        var maxHpElement = hpElement.parentElement.querySelector('.dc-sheet__hp-max');
        if (maxHpElement) {
          var maxHp = parseInt(maxHpElement.textContent, 10);
          
          // Apply color based on HP ratio
          if (!isNaN(maxHp)) {
            hpElement.style.color = getHpStatusColor(currentHp, maxHp);
          }
        }
      });
    }
  };

  /**
   * Colorize HP display on character list cards.
   *
   * Parses HP values from "current/max" format and applies appropriate
   * status color based on the HP ratio.
   */
  Drupal.behaviors.dcCharacterListHp = {
    attach: function (context) {
      once('dc-list-hp', '.dc-character-card__hp', context).forEach(function (hpElement) {
        var hpText = hpElement.textContent;
        var parts = hpText.split('/');
        
        // Validate format is "current/max"
        if (parts.length === 2) {
          var currentHp = parseInt(parts[0], 10);
          var maxHp = parseInt(parts[1], 10);
          
          // Apply color if both values are valid numbers
          if (!isNaN(currentHp) && !isNaN(maxHp)) {
            hpElement.style.color = getHpStatusColor(currentHp, maxHp);
          }
        }
      });
    }
  };

  /**
   * Open full-size character portraits in an in-page viewer.
   */
  Drupal.behaviors.dcCharacterPortraitViewer = {
    attach: function (context) {
      once('dc-portrait-viewer', '.dc-character-sheet', context).forEach(function (sheet) {
        var trigger = sheet.querySelector('[data-dc-portrait-trigger]');
        var viewer = sheet.querySelector('[data-dc-portrait-viewer]');
        var close = viewer ? viewer.querySelector('[data-dc-portrait-close]') : null;
        var versions = sheet.querySelector('[data-dc-portrait-version]');
        if (versions) {
          versions.addEventListener('change', function () {
            var url = versions.value;
            var preview = sheet.querySelector('.dc-sheet__portrait');
            var full = sheet.querySelector('.dc-sheet__portrait-viewer-image');
            if (preview) preview.src = url;
            if (full) full.src = url;
          });
        }

        if (!trigger || !viewer || !close) {
          return;
        }

        function openViewer() {
          viewer.hidden = false;
          document.body.classList.add('dc-sheet__portrait-viewer-open');
          close.focus();
        }

        function closeViewer() {
          viewer.hidden = true;
          document.body.classList.remove('dc-sheet__portrait-viewer-open');
          trigger.focus();
        }

        trigger.addEventListener('click', openViewer);
        close.addEventListener('click', closeViewer);

        viewer.addEventListener('click', function (event) {
          if (event.target === viewer) {
            closeViewer();
          }
        });

        document.addEventListener('keydown', function (event) {
          if (event.key === 'Escape' && !viewer.hidden) {
            closeViewer();
          }
        });
      });
    }
  };

  /**
   * Filter character-card grids by character name.
   */
  Drupal.behaviors.dcCharacterNameFilter = {
    attach: function (context) {
      once('dc-character-name-filter', '.dc-character-list', context).forEach(function (list) {
        var input = list.querySelector('[data-dc-character-filter-input]');
        if (!input) {
          return;
        }

        var cards = Array.prototype.slice.call(list.querySelectorAll('[data-dc-character-card]'));
        if (!cards.length) {
          return;
        }

        var groups = Array.prototype.slice.call(list.querySelectorAll('[data-dc-character-group]'));
        var emptyState = list.querySelector('[data-dc-character-filter-empty]');

        function applyFilter() {
          var query = input.value.trim().toLowerCase();
          var visibleCount = 0;

          cards.forEach(function (card) {
            var name = (card.getAttribute('data-dc-character-name') || '').toLowerCase();
            var matches = query === '' || name.indexOf(query) !== -1;
            card.hidden = !matches;
            if (matches) {
              visibleCount += 1;
            }
          });

          groups.forEach(function (group) {
            var hasVisibleCards = Array.prototype.some.call(
              group.querySelectorAll('[data-dc-character-card]'),
              function (card) {
                return !card.hidden;
              }
            );
            group.hidden = !hasVisibleCards;
          });

          if (emptyState) {
            emptyState.hidden = visibleCount > 0;
          }
        }

        input.addEventListener('input', applyFilter);
        applyFilter();
      });
    }
  };

  /**
   * Save campaign runtime characters to the canonical library from sheet page.
   */
  Drupal.behaviors.dcCharacterSaveToLibrary = {
    attach: function (context) {
      once('dc-save-to-library', '[data-dc-save-library-button]', context).forEach(function (button) {
        function ensureStatusEl() {
          var existing = button.parentElement && button.parentElement.querySelector('[data-dc-save-library-status]');
          if (existing) {
            return existing;
          }
          var statusEl = document.createElement('span');
          statusEl.setAttribute('data-dc-save-library-status', 'true');
          statusEl.style.marginLeft = '8px';
          statusEl.style.fontSize = '0.9em';
          button.insertAdjacentElement('afterend', statusEl);
          return statusEl;
        }

        function setStatus(message, kind) {
          var statusEl = ensureStatusEl();
          statusEl.textContent = message || '';
          statusEl.style.color = kind === 'error' ? '#ef4444' : (kind === 'success' ? '#10b981' : '#9ca3af');
        }

        button.addEventListener('click', async function () {
          var characterId = parseInt(button.getAttribute('data-character-id') || '0', 10);
          var campaignId = parseInt(button.getAttribute('data-campaign-id') || '0', 10);
          if (!characterId) {
            setStatus('Missing character context; unable to save.', 'error');
            return;
          }

          button.disabled = true;
          var originalLabel = button.textContent;
          button.textContent = 'Saving...';
          setStatus('Saving to library…', 'info');

          try {
            var response = await fetch('/api/character/' + encodeURIComponent(characterId) + '/convert-library', {
              method: 'POST',
              headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
              },
              credentials: 'same-origin',
              body: JSON.stringify(campaignId > 0 ? { campaignId: campaignId } : {})
            });
            var payload = await response.json().catch(function () { return {}; });
            if (!response.ok || !payload.success) {
              throw new Error(payload.error || ('Library save failed (' + response.status + ').'));
            }

            var data = payload.data || {};
            var libraryCharacterId = parseInt(data.library_character_id || '0', 10);
            var createdLibraryRow = Boolean(data.created_library_row);
            button.textContent = createdLibraryRow ? 'Saved to Library' : 'Already in Library';
            button.classList.add('is-success');
            if (libraryCharacterId > 0) {
              setStatus(
                createdLibraryRow
                  ? ('Saved as library character #' + libraryCharacterId + '.')
                  : ('Already saved as library character #' + libraryCharacterId + '.'),
                'success'
              );
            }
            else {
              setStatus(createdLibraryRow ? 'Saved to library.' : 'Already saved in library.', 'success');
            }
          }
          catch (error) {
            button.disabled = false;
            button.textContent = originalLabel;
            setStatus(error && error.message ? error.message : 'Unable to save this character to the library.', 'error');
          }
        });
      });
    }
  };

  Drupal.behaviors.dcCharacterProgression = {
    attach: function (context) {
      once('dc-character-progression', '[data-dc-character-progression]', context).forEach(function (root) {
        var characterId = parseInt(root.getAttribute('data-character-id') || '0', 10);
        var status = root.querySelector('[data-dc-progression-status]');
        var summary = root.querySelector('[data-dc-progression-summary]');
        var overview = root.querySelector('[data-dc-progression-overview]');
        var levels = root.querySelector('[data-dc-progression-levels]');
        var steps = root.querySelector('[data-dc-progression-steps]');
        var auto = root.querySelector('[data-dc-progression-auto]');
        var choicesRoot = root.querySelector('[data-dc-progression-choices]');
        var start = root.querySelector('[data-dc-level-up]');
        var message = root.querySelector('[data-dc-progression-message]');
        var settings = (drupalSettings && drupalSettings.dungeoncrawlerCharacterSheet) || {};
        var csrfToken = settings.csrfToken || '';
        var abilities = ['strength', 'dexterity', 'constitution', 'intelligence', 'wisdom', 'charisma'];
        var targetLevel = 0;
        function setMessage(text, kind) {
          message.textContent = text || '';
          message.style.color = kind === 'error' ? 'var(--dc-danger, #ef4444)' : 'var(--dc-muted, #94a3b8)';
        }

        function setBusy(control, busy, waitingText) {
          if (!(control instanceof HTMLButtonElement)) return;
          control.disabled = busy;
          control.setAttribute('aria-busy', busy ? 'true' : 'false');
          if (busy) {
            control.dataset.originalText = control.textContent;
            control.textContent = waitingText || 'Waiting on server…';
          }
          else if (control.dataset.originalText) {
            control.textContent = control.dataset.originalText;
            delete control.dataset.originalText;
          }
        }

        function text(value) {
          return String(value || '').replace(/\s+/g, ' ').trim();
        }

        function normalizeDependencyText(value) {
          return text(value)
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, ' ')
            .trim();
        }

        function buildFeatRelations(feats) {
          var catalog = (feats || []).filter(function (feat) {
            return feat && feat.id;
          });
          var relations = {};
          catalog.forEach(function (feat) {
            var prerequisite = normalizeDependencyText(
              feat.prerequisites
            );
            var dependencies = catalog.filter(function (candidate) {
              if (candidate.id === feat.id) return false;
              var candidateId = normalizeDependencyText(candidate.id);
              var candidateName = normalizeDependencyText(
                candidate.name || candidate.id
              );
              return (candidateId && prerequisite.includes(candidateId))
                || (candidateName && prerequisite.includes(candidateName));
            });
            relations[feat.id] = {
              dependencies: dependencies,
              unlocks: [],
              depth: 0,
            };
          });
          catalog.forEach(function (feat) {
            (relations[feat.id].dependencies || []).forEach(
              function (dependency) {
                if (relations[dependency.id]) {
                  relations[dependency.id].unlocks.push(feat);
                }
              }
            );
          });
          function depth(feat, visited) {
            var relation = relations[feat.id];
            if (!relation) return 0;
            if (visited.indexOf(feat.id) !== -1) return 0;
            var dependencies = relation.dependencies || [];
            if (!dependencies.length) return 0;
            var nextVisited = visited.concat([feat.id]);
            relation.depth = 1 + Math.max.apply(
              null,
              dependencies.map(function (dependency) {
                return depth(dependency, nextVisited);
              })
            );
            return relation.depth;
          }
          catalog.forEach(function (feat) {
            depth(feat, []);
          });
          return relations;
        }

        function groupFeatCards(
          availableRoot,
          unavailableRoot,
          relations
        ) {
          var cards = Array.from(
            availableRoot.querySelectorAll(':scope > [data-feat-id]')
          ).concat(Array.from(
            unavailableRoot.querySelectorAll(':scope > [data-feat-id]')
          ));
          var cardsById = {};
          cards.forEach(function (card) {
            cardsById[card.dataset.featId] = card;
          });
          Object.keys(relations)
            .map(function (id) {
              return {
                id: id,
                relation: relations[id],
              };
            })
            .sort(function (left, right) {
              return Number(left.relation.depth || 0) -
                Number(right.relation.depth || 0);
            })
            .forEach(function (entry) {
              var childCard = cardsById[entry.id];
              var dependency = entry.relation.dependencies?.[0];
              var parentCard = dependency
                ? cardsById[dependency.id]
                : null;
              if (!childCard || !parentCard) return;
              var group = parentCard.querySelector(
                ':scope > .dc-sheet__progression-skill-tree'
              ) || parentCard.querySelector(
                ':scope > .dc-sheet__progression-tree-children'
              );
              if (!group) {
                group = document.createElement('div');
                group.className =
                  'dc-sheet__progression-tree-children';
                parentCard.appendChild(group);
              }
              group.querySelectorAll(
                '.dc-sheet__progression-skill-tree-node'
              ).forEach(function (node) {
                node.remove();
              });
              childCard.classList.add(
                'dc-sheet__progression-option--nested'
              );
              group.appendChild(childCard);
            });

          availableRoot.querySelectorAll(
            ':scope > [data-feat-id]'
          ).forEach(function (rootCard) {
            rootCard.classList.toggle(
              'dc-sheet__progression-option--context-root',
              Boolean(rootCard.querySelector(
                ':scope > .dc-sheet__progression-tree-children'
              ))
            );
          });
          cards.forEach(function (card) {
            if (card.parentElement !== unavailableRoot) return;
            var actionableDescendant = card.querySelector(
              '[data-option-choose="1"]:not([disabled])'
            );
            if (actionableDescendant) {
              availableRoot.appendChild(card);
            }
          });
        }

        function collectFeatTree(feat, relations, visited) {
          var relation = relations[feat.id] || {};
          var members = [];
          (relation.unlocks || []).forEach(function (child) {
            if ((visited || []).indexOf(child.id) !== -1) return;
            members.push(child);
            members = members.concat(collectFeatTree(
              child,
              relations,
              (visited || []).concat([feat.id, child.id])
            ));
          });
          return members.filter(function (member, index, all) {
            return all.findIndex(function (candidate) {
              return candidate.id === member.id;
            }) === index;
          });
        }

        function optionCard(options) {
          var card = document.createElement('article');
          card.className = 'dc-sheet__progression-option';
          card.classList.toggle(
            'dc-sheet__progression-option--tree-root',
            options.treeRoot === true
          );
          card.classList.toggle(
            'dc-sheet__progression-option--solo',
            options.solo === true
          );
          card.classList.toggle(
            'dc-sheet__progression-option--tree-child',
            Number(options.treeDepth || 0) > 0
          );
          card.dataset.treeDepth = String(options.treeDepth || 0);
          var title = document.createElement('h4');
          title.textContent = text(options.name || options.id || 'Option');
          var description = document.createElement('p');
          description.className = 'dc-sheet__progression-option-description';
          description.textContent = text(
            options.description || 'No additional description available.'
          );
          description.hidden = true;
          description.id =
            'dc-progression-description-' +
            Math.random().toString(36).slice(2);
          var expand = document.createElement('button');
          expand.type = 'button';
          expand.className =
            'dc-btn dc-btn-secondary btn-sm ' +
            'dc-sheet__progression-option-expand';
          expand.textContent = 'Expand description';
          expand.setAttribute('aria-expanded', 'false');
          expand.setAttribute('aria-controls', description.id);
          expand.addEventListener('click', function () {
            var expanded = expand.getAttribute('aria-expanded') === 'true';
            expand.setAttribute('aria-expanded', expanded ? 'false' : 'true');
            expand.textContent = expanded
              ? 'Expand description'
              : 'Collapse description';
            description.hidden = expanded;
          });
          var meta = document.createElement('div');
          meta.className = 'dc-sheet__progression-option-meta';
          meta.textContent = text(options.meta);
          var reasons = document.createElement('ul');
          reasons.className =
            'dc-sheet__progression-option-reasons';
          (options.reasons || []).forEach(function (reason) {
            var item = document.createElement('li');
            item.textContent = text(reason);
            reasons.appendChild(item);
          });
          var tree = document.createElement('div');
          tree.className = 'dc-sheet__progression-option-tree';
          if (options.treeRoot) {
            var starts = document.createElement('button');
            starts.type = 'button';
            starts.className =
              'dc-sheet__progression-tree-label ' +
              'dc-sheet__progression-tree-label--root ' +
              'dc-sheet__progression-tree-start-button';
            var treeMembers = options.treeMembers || [];
            starts.textContent = treeMembers.length
              ? 'Starts a skill tree · View ' +
                treeMembers.length + ' linked option' +
                (treeMembers.length === 1 ? '' : 's')
              : 'Starts a skill tree · Expand';
            starts.setAttribute('aria-expanded', 'false');
            tree.appendChild(starts);
          }
          if (options.solo) {
            var solo = document.createElement('span');
            solo.className =
              'dc-sheet__progression-tree-label ' +
              'dc-sheet__progression-tree-label--solo';
            solo.textContent = 'Solo Skill';
            tree.appendChild(solo);
          }
          if ((options.blockedBy || []).length) {
            var blocked = document.createElement('span');
            blocked.className =
              'dc-sheet__progression-tree-label ' +
              'dc-sheet__progression-tree-label--blocked';
            blocked.textContent =
              'Blocked by: ' + options.blockedBy.join(', ');
            tree.appendChild(blocked);
          }
          if ((options.unlocks || []).length) {
            var unlocks = document.createElement('span');
            unlocks.className =
              'dc-sheet__progression-tree-label ' +
              'dc-sheet__progression-tree-label--unlocks';
            unlocks.textContent =
              'Unlocks: ' + options.unlocks.join(', ');
            tree.appendChild(unlocks);
          }
          var button = document.createElement('button');
          button.type = 'button';
          button.className = 'dc-btn dc-btn-primary btn-sm';
          button.textContent = text(
            options.buttonLabel || ('Choose ' + title.textContent)
          );
          button.disabled = options.disabled === true;
          button.dataset.optionChoose = '1';
          button.addEventListener('click', function (event) {
            if (button.disabled) return;
            var optionList = card.closest(
              '.dc-sheet__progression-options'
            );
            if (optionList) {
              optionList.querySelectorAll(
                '.dc-sheet__progression-option--selected'
              ).forEach(function (selected) {
                selected.classList.remove(
                  'dc-sheet__progression-option--selected'
                );
              });
            }
            card.classList.add(
              'dc-sheet__progression-option--selected'
            );
            button.textContent =
              'Selected: ' + (options.name || options.id || 'option');
            if (options.onChoose) options.onChoose(event);
          });
          card.appendChild(title);
          if (options.meta) card.appendChild(meta);
          if (tree.childElementCount) card.appendChild(tree);
          if (options.treeRoot) {
            var treePanel = document.createElement('div');
            treePanel.className =
              'dc-sheet__progression-skill-tree';
            treePanel.hidden = true;
            treePanel.id =
              'dc-progression-skill-tree-' +
              Math.random().toString(36).slice(2);
            starts.setAttribute('aria-controls', treePanel.id);
            starts.addEventListener('click', function () {
              var expanded =
                starts.getAttribute('aria-expanded') === 'true';
              starts.setAttribute(
                'aria-expanded',
                expanded ? 'false' : 'true'
              );
              treePanel.hidden = expanded;
              if (expanded) {
                starts.textContent = options.treeMembers.length
                  ? 'Starts a skill tree · View ' +
                    options.treeMembers.length + ' linked option' +
                    (options.treeMembers.length === 1 ? '' : 's')
                  : 'Starts a skill tree · Expand';
              }
              else {
                starts.textContent = 'Starts a skill tree · Collapse';
              }
            });
            (options.treeMembers || []).forEach(function (member) {
              var memberRow = document.createElement('div');
              memberRow.className =
                'dc-sheet__progression-skill-tree-node';
              var memberName = document.createElement('strong');
              memberName.textContent =
                member.name || member.id || 'Linked option';
              var memberMeta = document.createElement('span');
              var memberReasons = Array.isArray(member.reasons)
                ? member.reasons
                : [];
              memberMeta.textContent = [
                member.level !== undefined
                  ? 'Level ' + member.level
                  : '',
                member.reasons
                  ? 'Unavailable'
                  : 'Available',
                member.prerequisites && member.prerequisites !== 'none'
                  ? 'Requires: ' + member.prerequisites
                  : '',
              ].filter(Boolean).join(' · ');
              var memberReason = document.createElement('p');
              memberReason.className =
                'dc-sheet__progression-skill-tree-reason';
              memberReason.textContent = memberReasons.join(' ');
              memberRow.appendChild(memberName);
              memberRow.appendChild(memberMeta);
              if (memberReasons.length) {
                memberRow.appendChild(memberReason);
              }
              treePanel.appendChild(memberRow);
            });
            if (!(options.treeMembers || []).length) {
              var emptyTree = document.createElement('p');
              emptyTree.className =
                'dc-sheet__progression-skill-tree-empty';
              emptyTree.textContent =
                'No linked options are available in the current target-level catalog.';
              treePanel.appendChild(emptyTree);
            }
            card.appendChild(treePanel);
          }
          if ((options.reasons || []).length) card.appendChild(reasons);
          card.appendChild(description);
          card.appendChild(expand);
          card.appendChild(button);
          if (options.featId) {
            card.dataset.featId = options.featId;
          }
          return card;
        }

        async function request(path, method, body) {
          var headers = { Accept: 'application/json', 'Content-Type': 'application/json' };
          if (method !== 'GET' && csrfToken) {
            headers['X-CSRF-Token'] = csrfToken;
          }
          var response = await fetch(path, {
            method: method,
            headers: headers,
            credentials: 'same-origin',
            body: body === undefined ? undefined : JSON.stringify(body)
          });
          var payload = await response.json().catch(function () { return {}; });
          if (!response.ok || payload.success === false) {
            throw new Error(payload.error || payload.message || ('Request failed (' + response.status + ').'));
          }
          return payload;
        }

        function makeChoice(choice) {
          var wrapper = document.createElement('div');
          wrapper.className = 'dc-sheet__progression-choice';
          wrapper.dataset.choiceType = choice.type || '';
          wrapper.id = 'dc-progression-step-' + (
            choice.branch_field || choice.slot_type || choice.type
          ).replace(/[^a-z0-9_-]/gi, '-');
          var heading = document.createElement('strong');
          heading.textContent = choice.label || choice.type;
          wrapper.appendChild(heading);

          if (choice.type === 'ability_boosts') {
            abilities.forEach(function (ability) {
              var label = document.createElement('label');
              var input = document.createElement('input');
              input.type = 'checkbox';
              input.value = ability;
              label.appendChild(input);
              label.appendChild(document.createTextNode(' ' + ability));
              wrapper.appendChild(label);
            });
            var count = parseInt(choice.count || 4, 10);
            var apply = document.createElement('button');
            apply.type = 'button';
            apply.className = 'dc-btn dc-btn-primary btn-sm';
            apply.textContent = 'Apply ' + count + ' boosts';
            apply.addEventListener('click', async function () {
              var selected = Array.prototype.slice.call(wrapper.querySelectorAll('input:checked')).map(function (input) { return input.value; });
              if (selected.length !== count) {
                setMessage('Choose exactly ' + count + ' different abilities.', 'error');
                return;
              }
              setBusy(apply, true, 'Waiting on server for ability boosts…');
              await submit('/api/character/' + characterId + '/level-up/ability-boosts', { abilities: selected }, 'Ability boosts applied.');
              setBusy(apply, false);
            });
            wrapper.appendChild(apply);
          }
          else if (choice.type === 'skill_increase') {
            var skillSelect = document.createElement('select');
            skillSelect.dataset.progressionControl = 'skill-increase';
            skillSelect.hidden = true;
            var skillDetail = document.createElement('div');
            var skillCards = document.createElement('div');
            skillCards.className = 'dc-sheet__progression-options';
            var skillApply = document.createElement('button');
            skillApply.type = 'button';
            skillApply.className = 'dc-btn dc-btn-primary btn-sm';
            skillApply.textContent = 'Apply skill increase';
            skillApply.disabled = true;
            request('/api/character/' + characterId + '/level-up/skills', 'GET')
              .then(function (payload) {
                skillSelect.textContent = '';
                (payload.skills || []).forEach(function (skill) {
                  var option = document.createElement('option');
                  option.value = skill.id || '';
                  option.textContent = (skill.name || skill.id) + ': ' +
                    (skill.current_rank || 'untrained') +
                    (skill.next_rank ? ' -> ' + skill.next_rank : '') +
                    (!skill.eligible && skill.reasons && skill.reasons.length
                      ? ' (' + skill.reasons[0] + ')'
                      : '');
                  option.disabled = skill.eligible === false;
                  skillSelect.appendChild(option);
                  var reason = (skill.reasons || []).join(' ');
                  skillCards.appendChild(optionCard({
                    name: skill.name || skill.id,
                    meta: (skill.current_rank || 'untrained') +
                      (skill.next_rank ? ' → ' + skill.next_rank : ''),
                    description: reason || (
                      'Increase ' + (skill.name || skill.id) +
                      ' from ' + (skill.current_rank || 'untrained') +
                      ' to ' + (skill.next_rank || 'the next rank') + '.'
                    ),
                    buttonLabel: 'Choose ' + (skill.name || skill.id),
                    disabled: skill.eligible === false,
                    onChoose: function () {
                      skillSelect.value = skill.id;
                      skillSelect.dispatchEvent(new Event('change'));
                      setBusy(skillApply, true, 'Waiting on server for skill increase…');
                      submit(
                        '/api/character/' + characterId +
                        '/level-up/skill-increase',
                        { skill: skill.id },
                        'Skill increase applied.'
                      ).finally(function () {
                        setBusy(skillApply, false);
                      });
                    }
                  }));
                });
                var firstEligible = Array.prototype.slice.call(
                  skillSelect.options
                ).find(function (option) { return !option.disabled; });
                if (firstEligible) {
                  skillSelect.value = firstEligible.value;
                  skillApply.disabled = false;
                  skillSelect.dispatchEvent(new Event('change'));
                }
                else {
                  skillApply.disabled = true;
                  setMessage('No skill increase is legal at this level.', 'error');
                }
              })
              .catch(function (error) {
                setMessage(error.message, 'error');
              });
            skillSelect.addEventListener('change', function () {
              var selected = (skillSelect.options[skillSelect.selectedIndex] || {});
              skillDetail.textContent = selected.value
                ? 'The server will validate and apply the next proficiency rank.'
                : '';
            });
            skillApply.addEventListener('click', function () {
              setBusy(skillApply, true, 'Waiting on server for skill increase…');
              submit('/api/character/' + characterId + '/level-up/skill-increase', { skill: skillSelect.value }, 'Skill increase applied.')
                .finally(function () { setBusy(skillApply, false); });
            });
            wrapper.appendChild(skillSelect);
            wrapper.appendChild(skillDetail);
            wrapper.appendChild(skillCards);
            wrapper.appendChild(skillApply);
            skillApply.hidden = true;
          }
          else if (choice.type === 'feat_choice') {
            var featSelect = document.createElement('select');
            featSelect.dataset.progressionControl = 'feat-choice';
            featSelect.dataset.slotType = choice.slot_type || '';
            featSelect.hidden = true;
            var loading = document.createElement('option');
            loading.textContent = 'Loading eligible feats…';
            featSelect.appendChild(loading);
            var featDetail = document.createElement('div');
            featDetail.className = 'dc-sheet__progression-feat-detail';
            var featParamsRoot = document.createElement('div');
            featParamsRoot.className = 'dc-sheet__progression-feat-params';
            var featCards = document.createElement('div');
            featCards.className = 'dc-sheet__progression-options';
            var unavailableSection =
              document.createElement('section');
            unavailableSection.className =
              'dc-sheet__progression-unavailable';
            var unavailableToggle = document.createElement('button');
            unavailableToggle.type = 'button';
            unavailableToggle.className =
              'dc-btn dc-btn-secondary ' +
              'dc-sheet__progression-unavailable-toggle';
            unavailableToggle.setAttribute('aria-expanded', 'false');
            var unavailableCards = document.createElement('div');
            unavailableCards.className =
              'dc-sheet__progression-options ' +
              'dc-sheet__progression-unavailable-options';
            unavailableCards.hidden = true;
            unavailableSection.hidden = true;
            unavailableToggle.addEventListener('click', function () {
              var expanded =
                unavailableToggle.getAttribute('aria-expanded') === 'true';
              unavailableToggle.setAttribute(
                'aria-expanded',
                expanded ? 'false' : 'true'
              );
              unavailableCards.hidden = expanded;
              unavailableToggle.textContent =
                (expanded ? 'Expand Unavailable' : 'Collapse Unavailable') +
                ' (' + unavailableCards.childElementCount + ')';
            });
            unavailableSection.appendChild(unavailableToggle);
            unavailableSection.appendChild(unavailableCards);
            var featApply = document.createElement('button');
            featApply.type = 'button';
            featApply.className = 'dc-btn dc-btn-primary btn-sm';
            featApply.textContent = 'Apply feat';
            featApply.disabled = true;
            var featsById = {};
            function collectSelectedFeatParams() {
              var featParams = {};
              var complete = true;
              Array.prototype.slice.call(
                featParamsRoot.querySelectorAll('[data-param-name]')
              ).forEach(function (optionGroup) {
                var name = optionGroup.dataset.paramName;
                var values = Array.from(
                  optionGroup.querySelectorAll(
                    'button[aria-pressed="true"]'
                  )
                ).map(function (button) {
                  return button.dataset.optionValue;
                });
                var minimum = parseInt(
                  optionGroup.dataset.min || '1',
                  10
                );
                var maximum = parseInt(
                  optionGroup.dataset.max || '1',
                  10
                );
                featParams[name] =
                  optionGroup.dataset.multiple === '1'
                    ? values
                    : (values[0] || '');
                if (values.length < minimum || values.length > maximum) {
                  complete = false;
                }
              });
              return { params: featParams, complete: complete };
            }
            function applySelectedFeat(featParams) {
              setBusy(
                featApply,
                true,
                'Waiting on server for feat validation…'
              );
              return submit(
                '/api/character/' + characterId + '/level-up/feat',
                {
                  slot_type: choice.slot_type,
                  feat_id: featSelect.value,
                  feat_params: featParams
                },
                'Feat applied.'
              ).finally(function () {
                setBusy(featApply, false);
              });
            }
            function renderFeatSchema() {
              var feat = featsById[featSelect.value] || {};
              featParamsRoot.textContent = '';
              featDetail.textContent = '';
              if (feat.benefit) {
                featDetail.textContent = feat.benefit;
              }
              (feat.ui_schema || []).forEach(function (schema) {
                var controlLabel = document.createElement('label');
                controlLabel.textContent = schema.label || schema.name || 'Selection';
                var optionGroup = document.createElement('div');
                optionGroup.className =
                  'dc-sheet__progression-param-options';
                optionGroup.dataset.paramName = schema.name || '';
                optionGroup.dataset.multiple =
                  schema.type === 'multi_select' ? '1' : '0';
                optionGroup.dataset.min = String(schema.min || 1);
                optionGroup.dataset.max = String(schema.max || 1);
                (schema.options || []).forEach(function (item) {
                  var optionButton = document.createElement('button');
                  optionButton.type = 'button';
                  optionButton.className =
                    'dc-btn dc-btn-secondary ' +
                    'dc-sheet__progression-param-button';
                  optionButton.dataset.optionValue = item.id || '';
                  optionButton.textContent = item.name || item.id || '';
                  optionButton.setAttribute('aria-pressed', 'false');
                  optionButton.addEventListener('click', function () {
                    var multiple = optionGroup.dataset.multiple === '1';
                    if (!multiple) {
                      Array.from(optionGroup.querySelectorAll('button'))
                        .forEach(function (button) {
                          button.setAttribute('aria-pressed', 'false');
                        });
                    }
                    var selected = optionButton.getAttribute(
                      'aria-pressed'
                    ) === 'true';
                    if (multiple && selected) {
                      optionButton.setAttribute('aria-pressed', 'false');
                    }
                    else {
                      var max = parseInt(
                        optionGroup.dataset.max || '1',
                        10
                      );
                      var selectedCount = optionGroup.querySelectorAll(
                        'button[aria-pressed="true"]'
                      ).length;
                      if (!multiple || selectedCount < max) {
                        optionButton.setAttribute('aria-pressed', 'true');
                      }
                      else {
                        setMessage(
                          'Choose no more than ' + max +
                          ' options for this decision.',
                          'error'
                        );
                      }
                    }
                    var required = collectSelectedFeatParams();
                    var exactSelection = Array.from(
                      featParamsRoot.querySelectorAll(
                        '[data-param-name]'
                      )
                    ).every(function (group) {
                      return parseInt(group.dataset.min || '1', 10)
                        === parseInt(group.dataset.max || '1', 10);
                    });
                    if (required.complete && exactSelection) {
                      applySelectedFeat(required.params);
                    }
                  });
                  optionGroup.appendChild(optionButton);
                });
                controlLabel.appendChild(optionGroup);
                featParamsRoot.appendChild(controlLabel);
              });
              var hasVariableSelection = Array.from(
                featParamsRoot.querySelectorAll('[data-param-name]')
              ).some(function (group) {
                return parseInt(group.dataset.min || '1', 10)
                  !== parseInt(group.dataset.max || '1', 10);
              });
              featApply.hidden = !hasVariableSelection;
              featApply.textContent = 'Finish selection';
            }
            request('/api/character/' + characterId + '/level-up/feats?slot_type=' + encodeURIComponent(choice.slot_type), 'GET')
              .then(function (payload) {
                featSelect.textContent = '';
                var unavailableFeats = (payload.excluded || [])
                  .filter(function (feat) {
                    return !feat.level
                      || Number(feat.level) <= targetLevel;
                  });
                var allFeats = (payload.feats || [])
                  .concat(payload.excluded || []);
                var relations = buildFeatRelations(allFeats);
                (payload.feats || []).slice().sort(
                  function (left, right) {
                    return Number(
                      relations[left.id]?.depth || 0
                    ) - Number(
                      relations[right.id]?.depth || 0
                    );
                  }
                ).forEach(function (feat) {
                  featsById[feat.id || ''] = feat;
                  var option = document.createElement('option');
                  option.value = feat.id || '';
                  option.textContent = feat.name || feat.id;
                  featSelect.appendChild(option);
                  var traits = (feat.traits || []).join(', ');
                  var relation = relations[feat.id] || {};
                  featCards.appendChild(optionCard({
                    featId: feat.id,
                    name: feat.name || feat.id,
                    meta: [
                      feat.level !== undefined ? 'Level ' + feat.level : '',
                      traits
                    ].filter(Boolean).join(' · '),
                    description: [
                      feat.prerequisites && feat.prerequisites !== 'none'
                        ? 'Prerequisites: ' + feat.prerequisites
                        : '',
                      feat.benefit || feat.description || ''
                    ].filter(Boolean).join(' '),
                    treeRoot: (relation.dependencies || []).length === 0
                      && (relation.unlocks || []).length > 0,
                    solo: (relation.dependencies || []).length === 0
                      && (relation.unlocks || []).length === 0,
                    treeDepth: relation.depth || 0,
                    treeMembers: collectFeatTree(
                      feat,
                      relations,
                      []
                    ),
                    blockedBy: [],
                    unlocks: (relation.unlocks || []).map(
                      function (child) {
                        return child.name || child.id;
                      }
                    ),
                    buttonLabel: 'Choose ' + (feat.name || feat.id),
                    onChoose: function () {
                      featSelect.value = feat.id || '';
                      renderFeatSchema();
                      if (!featSelect.value) {
                        setMessage('That feat could not be selected.', 'error');
                        return;
                      }
                      var selectedFeat = featsById[feat.id] || {};
                      if ((selectedFeat.ui_schema || []).length === 0) {
                        setBusy(
                          featApply,
                          true,
                          'Waiting on server for feat validation…'
                        );
                        submit(
                          '/api/character/' + characterId +
                          '/level-up/feat',
                          {
                            slot_type: choice.slot_type,
                            feat_id: feat.id,
                            feat_params: {}
                          },
                          'Feat applied.'
                        ).finally(function () {
                          setBusy(featApply, false);
                        });
                      }
                      else {
                        featDetail.scrollIntoView({
                          behavior: 'smooth',
                          block: 'center'
                        });
                      }
                    }
                  }));
                });
                unavailableFeats.slice().sort(
                  function (left, right) {
                    return Number(
                      relations[left.id]?.depth || 0
                    ) - Number(
                      relations[right.id]?.depth || 0
                    );
                  }
                ).forEach(function (feat) {
                  var traits = (feat.traits || []).join(', ');
                  var relation = relations[feat.id] || {};
                  unavailableCards.appendChild(optionCard({
                    featId: feat.id,
                    name: feat.name || feat.id,
                    meta: [
                      feat.level !== undefined && feat.level !== null
                        ? 'Level ' + feat.level
                        : '',
                      traits,
                      'Not currently available'
                    ].filter(Boolean).join(' · '),
                    description: [
                      feat.prerequisites && feat.prerequisites !== 'none'
                        ? 'Prerequisites: ' + feat.prerequisites
                        : '',
                      feat.benefit || ''
                    ].filter(Boolean).join(' '),
                    reasons: feat.reasons || [],
                    treeRoot: (relation.dependencies || []).length === 0
                      && (relation.unlocks || []).length > 0,
                    solo: (relation.dependencies || []).length === 0
                      && (relation.unlocks || []).length === 0,
                    treeDepth: relation.depth || 0,
                    treeMembers: collectFeatTree(
                      feat,
                      relations,
                      []
                    ),
                    blockedBy: (relation.dependencies || []).map(
                      function (dependency) {
                        return dependency.name || dependency.id;
                      }
                    ),
                    unlocks: (relation.unlocks || []).map(
                      function (child) {
                        return child.name || child.id;
                      }
                    ),
                    buttonLabel: 'Unavailable: ' + (feat.name || feat.id),
                    disabled: true
                  }));
                });
                var unavailableCount =
                  unavailableCards.childElementCount;
                groupFeatCards(
                  featCards,
                  unavailableCards,
                  relations
                );
                unavailableCount =
                  unavailableCards.childElementCount;
                unavailableSection.hidden = unavailableCount === 0;
                unavailableToggle.textContent =
                  'Expand Unavailable (' + unavailableCount + ')';
                featApply.disabled = featSelect.options.length === 0;
                if (featSelect.options.length === 0) {
                  setMessage('No eligible ' + choice.slot_type + ' feats are available.', 'error');
                }
                else {
                  renderFeatSchema();
                }
              })
              .catch(function (error) { setMessage(error.message, 'error'); });
            featSelect.addEventListener('change', renderFeatSchema);
            featApply.addEventListener('click', function () {
              var selected = collectSelectedFeatParams();
              if (!selected.complete) {
                setMessage('Complete every feat selection before applying it.', 'error');
                return;
              }
              applySelectedFeat(selected.params);
            });
            wrapper.appendChild(featSelect);
            wrapper.appendChild(featDetail);
            wrapper.appendChild(featParamsRoot);
            wrapper.appendChild(featCards);
            wrapper.appendChild(unavailableSection);
            wrapper.appendChild(featApply);
          }
          else if (choice.type === 'branch_choice') {
            var branchSelect = document.createElement('select');
            branchSelect.dataset.progressionControl = 'branch-choice';
            branchSelect.dataset.branchField = choice.branch_field || '';
            branchSelect.hidden = true;
            (choice.options || []).forEach(function (branch) {
              var option = document.createElement('option');
              option.value = branch;
              option.textContent = String(branch)
                .replace(/-/g, ' ')
                .replace(/\b\w/g, function (letter) {
                  return letter.toUpperCase();
                });
              branchSelect.appendChild(option);
            });
            var permanence = document.createElement('div');
            permanence.textContent = 'This class path choice is permanent unless a rule explicitly says otherwise.';
            permanence.className = 'dc-sheet__progression-note';
            var branchCards = document.createElement('div');
            branchCards.className = 'dc-sheet__progression-options';
            (choice.options || []).forEach(function (branch) {
              var detail = (choice.option_details || {})[branch] || {};
              branchCards.appendChild(optionCard({
                name: detail.name || branch,
                description: detail.description ||
                  'Select this option for ' + (choice.label || 'this step') + '.',
                buttonLabel: 'Choose ' + (detail.name || branch),
                onChoose: function () {
                  branchSelect.value = branch;
                  setBusy(
                    branchApply,
                    true,
                    'Waiting on server for class choice…'
                  );
                  submit(
                    '/api/character/' + characterId +
                    '/level-up/branch-choice',
                    {
                      branch_field: choice.branch_field,
                      choice: branch
                    },
                    'Class choice applied.'
                  ).finally(function () {
                    setBusy(branchApply, false);
                  });
                }
              }));
            });
            var branchApply = document.createElement('button');
            branchApply.type = 'button';
            branchApply.className = 'dc-btn dc-btn-primary btn-sm';
            branchApply.textContent = 'Apply ' + (choice.label || 'class choice');
            branchApply.disabled = branchSelect.options.length === 0;
            branchApply.addEventListener('click', function () {
              setBusy(branchApply, true, 'Waiting on server for class choice…');
              submit('/api/character/' + characterId + '/level-up/branch-choice', {
                branch_field: choice.branch_field,
                choice: branchSelect.value
              }, 'Class choice applied.').finally(function () {
                setBusy(branchApply, false);
              });
            });
            wrapper.appendChild(branchSelect);
            wrapper.appendChild(branchCards);
            wrapper.appendChild(permanence);
            wrapper.appendChild(branchApply);
            branchApply.hidden = true;
          }
          return wrapper;
        }

        function pickedChoiceName(choice) {
          if (choice.type === 'feat_choice') {
            return choice.choice?.feat_name ||
              choice.choice?.feat_id || 'complete';
          }
          if (choice.type === 'skill_increase') {
            return choice.choice?.skill
              ? choice.choice.skill + ': ' +
                (choice.choice.previousRank || '') + ' → ' +
                (choice.choice.newRank || '')
              : 'complete';
          }
          if (choice.type === 'ability_boosts') {
            return (choice.choices || []).join(', ') || 'complete';
          }
          return choice.choice || 'complete';
        }

        function buildCompletedChoiceCard(choice) {
          var pickedCard = document.createElement('article');
          pickedCard.className =
            'dc-sheet__progression-completed-card';
          var label = document.createElement('strong');
          label.textContent = choice.label || choice.type;
          var picked = document.createElement('span');
          picked.textContent = 'Picked: ' + pickedChoiceName(choice);
          pickedCard.appendChild(label);
          pickedCard.appendChild(picked);
          return pickedCard;
        }

        function buildLevelSection(batch, active, currentLevel) {
          var level = Number(batch.level || 0);
          var choices = Array.isArray(batch.choices)
            ? batch.choices
            : [];
          var completedCount = choices.filter(function (choice) {
            return choice.resolved;
          }).length;
          var details = document.createElement('details');
          details.className =
            'dc-sheet__progression-level';
          if (active) {
            details.classList.add(
              'dc-sheet__progression-level--active'
            );
            details.open = true;
          }
          var summaryElement = document.createElement('summary');
          summaryElement.className =
            'dc-sheet__progression-level-summary';
          var title = document.createElement('strong');
          title.textContent = 'Level ' + level;
          var state = document.createElement('span');
          state.textContent = completedCount === choices.length
            && choices.length > 0
            ? 'Complete · ' + completedCount + '/' + choices.length + ' picked'
            : 'In progress · ' + completedCount + '/' + choices.length +
              ' picked';
          summaryElement.appendChild(title);
          summaryElement.appendChild(state);
          details.appendChild(summaryElement);
          var body = document.createElement('div');
          body.className = 'dc-sheet__progression-level-body';
          choices.forEach(function (choice) {
            if (choice.resolved) {
              body.appendChild(buildCompletedChoiceCard(choice));
            }
            else if (active) {
              body.appendChild(makeChoice(choice));
            }
          });
          if (!choices.length) {
            var empty = document.createElement('p');
            empty.textContent =
              'No interactive choices were recorded for this level.';
            body.appendChild(empty);
          }
          var resetTarget = active
            ? Number(currentLevel || 1)
            : Math.max(1, level - 1);
          if (level > 1 || active) {
            var resetActions = document.createElement('div');
            resetActions.className =
              'dc-sheet__progression-level-reset';
            var resetDescription = document.createElement('p');
            resetDescription.textContent = active
              ? 'Cancel this unfinished level-up and keep level ' +
                resetTarget + '.'
              : 'Reset to level ' + resetTarget +
                '. Later feat, skill, class, spell, and automatic ' +
                'level changes will be removed.';
            var resetButton = document.createElement('button');
            resetButton.type = 'button';
            resetButton.className =
              'dc-btn dc-btn-secondary btn-sm';
            resetButton.textContent = active
              ? 'Cancel draft / keep level ' + resetTarget
              : 'Reset to level ' + resetTarget;
            resetButton.addEventListener('click', function () {
              if (!window.confirm(
                resetButton.textContent + '? This cannot be undone.'
              )) {
                return;
              }
              setBusy(
                resetButton,
                true,
                'Waiting on server for progression reset…'
              );
              submit(
                '/api/character/' + characterId +
                '/level-up/reset-to-level',
                { target_level: resetTarget },
                active
                  ? 'Level-up draft cancelled.'
                  : 'Progression reset to level ' + resetTarget + '.'
              ).finally(function () {
                setBusy(resetButton, false);
              });
            });
            resetActions.appendChild(resetDescription);
            resetActions.appendChild(resetButton);
            body.appendChild(resetActions);
          }
          details.appendChild(body);
          return details;
        }

        function render(payload) {
          targetLevel = Number(payload.transitionTo || payload.currentLevel || 0);
          var available = Boolean(payload.levelUpAvailable);
          var completedHistory = Array.isArray(
            payload.completedChoices
          ) ? payload.completedChoices : [];
          var latestCompletedHistory = completedHistory.length
            ? completedHistory[completedHistory.length - 1]
            : null;
          var currentLevelCompleted = Boolean(
            latestCompletedHistory
            && Number(latestCompletedHistory.level || 0)
              === Number(payload.currentLevel || 0)
          );
          status.textContent = payload.inProgress
            ? 'Level-up in progress'
            : (
                currentLevelCompleted
                  ? 'Completed'
                  : (available ? 'Level-up available' : 'Progressing')
              );
          status.style.color = currentLevelCompleted
            ? 'var(--dc-success, #22c55e)'
            : (
                available || payload.inProgress
                  ? 'var(--dc-warning, #f59e0b)'
                  : 'var(--dc-muted, #94a3b8)'
              );
          summary.textContent = 'Level ' + payload.currentLevel + ' · ' + payload.experiencePoints + ' XP · ' +
            (payload.currentLevel >= payload.maxLevel ? 'Maximum level reached' : payload.xpToNextLevel + ' XP to the next level');
          auto.textContent = (payload.autoApplied || []).length
            ? 'Automatically granted: ' + payload.autoApplied.join(', ')
            : '';
          overview.textContent = '';
          steps.textContent = '';
          choicesRoot.textContent = '';
          var plan = payload.activePlan || {};
          var completedBatches = Array.isArray(
            payload.completedChoices
          ) ? payload.completedChoices : [];
          var latestCompleted = completedBatches.length
            ? completedBatches[completedBatches.length - 1]
            : null;
          var allChoices = (payload.pendingChoices || []).length
            ? payload.pendingChoices
            : (
                latestCompleted
                && Number(latestCompleted.level || 0)
                  === Number(plan.target_level || payload.currentLevel || 0)
                ? (latestCompleted.choices || [])
                : []
              );
          var unresolved = allChoices.filter(function (choice) {
            return !choice.resolved;
          });
          var overviewItems = [
            plan.class_id
              ? 'Target class ' + text(plan.class_id)
                  .replace(/\b\w/g, function (letter) {
                    return letter.toUpperCase();
                  })
              : '',
            (payload.transitionTo || plan.target_level)
              ? 'Target level ' + (
                  payload.transitionTo || plan.target_level
                )
              : '',
            payload.hpGranted
              ? '+' + payload.hpGranted + ' maximum HP'
              : '',
            allChoices.length
              ? allChoices.length + ' decision' +
                (allChoices.length === 1 ? '' : 's')
              : '',
          ];
          var targetLevel = Number(
            payload.transitionTo
            || plan.target_level
            || payload.currentLevel
            || 0
          );
          var levelBatches = [];
          completedBatches.forEach(function (batch) {
            if (Number(batch.level || 0) <= Number(
          payload.currentLevel || 0
            )) {
          levelBatches.push({
            level: Number(batch.level || 0),
            choices: Array.isArray(batch.choices)
              ? batch.choices
              : [],
            active: false,
          });
            }
          });
          if ((payload.pendingChoices || []).length) {
            var activeLevelIndex = levelBatches.findIndex(
          function (batch) {
            return batch.level === targetLevel;
          }
            );
            var activeBatch = {
          level: targetLevel,
          choices: payload.pendingChoices || [],
          active: true,
            };
            if (activeLevelIndex >= 0) {
          levelBatches[activeLevelIndex] = activeBatch;
            }
            else {
          levelBatches.push(activeBatch);
            }
          }
          levelBatches.sort(function (left, right) {
            return left.level - right.level;
          });
          levels.textContent = '';
          levelBatches.forEach(function (batch) {
            levels.appendChild(buildLevelSection(
          batch,
          batch.active,
          payload.currentLevel
            ));
          });
          steps.hidden = true;
          choicesRoot.hidden = true;
          var gains = plan.spellcasting_deltas && plan.spellcasting_deltas.gained_slots
            ? Object.keys(plan.spellcasting_deltas.gained_slots).map(
                function (rank) {
                  return '+' +
                    plan.spellcasting_deltas.gained_slots[rank] +
                    ' ' + rank + '-rank slot';
                }
              )
            : [];
          overviewItems = overviewItems.concat(gains);
          overviewItems.filter(Boolean).forEach(function (item) {
            var chip = document.createElement('span');
            chip.className = 'dc-sheet__progression-overview-item';
            chip.textContent = item;
            overview.appendChild(chip);
          });
          allChoices.forEach(function (choice, index) {
            var step = document.createElement('button');
            step.type = 'button';
            step.className = 'dc-sheet__progression-step';
            step.classList.toggle(
              'dc-sheet__progression-step--complete',
              choice.resolved === true
            );
            var picked = '';
            if (choice.resolved) {
              if (choice.type === 'feat_choice') {
                picked = choice.choice?.feat_name ||
                  choice.choice?.feat_id || '';
              }
              else if (choice.type === 'branch_choice') {
                picked = choice.choice || '';
              }
              else if (choice.type === 'skill_increase') {
                picked = choice.choice?.skill
                  ? (choice.choice.skill + ': ' +
                    (choice.choice.previousRank || '') + ' → ' +
                    (choice.choice.newRank || ''))
                  : '';
              }
              else if (choice.type === 'ability_boosts') {
                picked = (choice.choices || []).join(', ');
              }
            }
            step.textContent = (index + 1) + '. ' +
              (choice.label || choice.type) + ' — ' +
              (choice.resolved
                ? ('Picked: ' + (picked || 'complete'))
                : 'Not picked');
            step.disabled = choice.resolved === true;
            step.addEventListener('click', function () {
              var id = 'dc-progression-step-' + (
                choice.branch_field || choice.slot_type || choice.type
              ).replace(/[^a-z0-9_-]/gi, '-');
              var target = document.getElementById(id);
              if (target) {
                target.scrollIntoView({
                  behavior: 'smooth',
                  block: 'start'
                });
                target.querySelector('button')?.focus();
              }
            });
            steps.appendChild(step);
            if (index < allChoices.length - 1) {
              var connector = document.createElement('span');
              connector.className = 'dc-sheet__progression-step-connector';
              connector.setAttribute('aria-hidden', 'true');
              steps.appendChild(connector);
            }
          });
          start.hidden = !payload.canTrigger;
        }

        async function load() {
          setMessage('', '');
          try {
            render(await request('/api/character/' + characterId + '/level-up/status', 'GET'));
          }
          catch (error) {
            status.textContent = 'Progression unavailable';
            setMessage(error.message, 'error');
          }
        }

        async function submit(path, body, success) {
          setMessage('Applying progression choice…', '');
          try {
            var payload = await request(path, 'POST', body);
            render(payload);
            setMessage(success, '');
          }
          catch (error) {
            setMessage(error.message, 'error');
          }
        }

        start.addEventListener('click', function () {
          submit('/api/character/' + characterId + '/level-up', {}, 'Level-up plan ready. Resolve the choices above.');
        });
        document.addEventListener(
          'character:progression-changed',
          function (event) {
            if (Number(event.detail?.characterId || 0)
              !== characterId) {
              return;
            }
            load();
          }
        );
        load();
      });
    }
  };

  Drupal.behaviors.dcSpellManagement = {
    attach: function (context) {
      once('dc-spell-management', '[data-dc-spell-management]', context).forEach(function (root) {
        var characterId = parseInt(root.getAttribute('data-character-id') || '0', 10);
        var summary = root.querySelector('[data-dc-spell-management-summary]');
        var controls = root.querySelector('[data-dc-spell-management-controls]');
        var message = root.querySelector('[data-dc-spell-management-message]');
        var settings = (drupalSettings && drupalSettings.dungeoncrawlerCharacterSheet) || {};
        var csrfToken = settings.csrfToken || '';

        async function request(method, body) {
          var headers = { Accept: 'application/json', 'Content-Type': 'application/json' };
          if (method !== 'GET' && csrfToken) {
            headers['X-CSRF-Token'] = csrfToken;
          }
          var response = await fetch(
            '/api/character/' + characterId + '/spell-management',
            {
              method: method,
              headers: headers,
              credentials: 'same-origin',
              body: body === undefined ? undefined : JSON.stringify(body)
            }
          );
          var payload = await response.json().catch(function () { return {}; });
          if (!response.ok || payload.success === false) {
            throw new Error(payload.error || payload.message || 'Spell management failed.');
          }
          return payload;
        }

        function flatten(ranked) {
          var ids = [];
          Object.keys(ranked || {}).forEach(function (rank) {
            (ranked[rank] || []).forEach(function (id) {
              if (ids.indexOf(String(id)) === -1) ids.push(String(id));
            });
          });
          return ids;
        }

        function render(state) {
          controls.textContent = '';
          if (!state.casting) {
            summary.textContent = state.message || 'This character does not cast spells.';
            return;
          }
          var knownIds = flatten(state.known);
          var preparedIds = flatten(state.prepared);
          var signatureIds = flatten(state.signature);
          summary.textContent =
            String(state.casting_type || '').replace(/_/g, ' ') +
            ' ' + String(state.tradition || '').replace(/_/g, ' ') +
            ' spellcasting. Known: ' + knownIds.length +
            '; prepared: ' + preparedIds.length +
            '; signature: ' + signatureIds.length +
            '; focus: ' + (state.focus || []).length + '.';

          if (!(state.operations || []).length) return;
          if (String(state.casting_type || '') === 'prepared'
            && (state.operations || []).includes('prepare')
            && (state.operations || []).includes('unprepare')) {
            var staticSpellList = root.closest(
              '[data-dc-spell-known-block]'
            )?.querySelector('[data-dc-static-spell-list]');
            if (staticSpellList) staticSpellList.hidden = true;
            var toggleGrid = document.createElement('div');
            toggleGrid.className =
              'dc-sheet__spell-card-grid ' +
              'dc-sheet__spell-preparation-grid';
            var knownSet = {};
            knownIds.forEach(function (id) {
              knownSet[String(id)] = true;
            });
            var preparedSet = {};
            preparedIds.forEach(function (id) {
              preparedSet[String(id)] = true;
            });
            (state.catalog || []).filter(function (spell) {
              return Boolean(knownSet[String(spell.id || '')]);
            }).sort(function (left, right) {
              var rankDiff = Number(left.level ?? left.rank ?? 0)
                - Number(right.level ?? right.rank ?? 0);
              return rankDiff || String(
                left.name || left.id || ''
              ).localeCompare(
                String(right.name || right.id || '')
              );
            }).forEach(function (spell) {
              var spellId = String(spell.id || '');
              var prepared = Boolean(preparedSet[spellId]);
              var card = document.createElement('article');
              card.className =
                'dc-sheet__spell-choice-card' +
                (prepared
                  ? ' dc-sheet__spell-choice-card--prepared'
                  : '');
              var name = document.createElement('strong');
              name.textContent = spell.name || spellId;
              var meta = document.createElement('span');
              meta.className = 'dc-sheet__spell-choice-meta';
              meta.textContent =
                'Rank ' + Number(spell.level ?? spell.rank ?? 0) +
                ' · ' + (prepared ? 'Prepared' : 'Not prepared');
              var description = document.createElement('details');
              var descriptionSummary =
                document.createElement('summary');
              descriptionSummary.textContent =
                'Expand description';
              var descriptionText = document.createElement('p');
              descriptionText.textContent =
                spell.description || 'No description available.';
              description.appendChild(descriptionSummary);
              description.appendChild(descriptionText);
              var toggle = document.createElement('button');
              toggle.type = 'button';
              toggle.className = prepared
                ? 'dc-btn dc-btn-secondary btn-sm'
                : 'dc-btn dc-btn-primary btn-sm';
              toggle.dataset.spellId = spellId;
              toggle.textContent = prepared
                ? 'Unprepare'
                : 'Prepare';
              toggle.addEventListener('click', async function () {
                toggle.disabled = true;
                message.textContent =
                  'Waiting on server for preparation update…';
                try {
                  var next = await request('POST', {
                    operation: prepared
                      ? 'unprepare'
                      : 'prepare',
                    spell_id: spellId,
                    rank: Number(spell.level ?? spell.rank ?? 0),
                  });
                  render(next);
                  message.textContent =
                    next.message || 'Preparation updated.';
                }
                catch (error) {
                  message.textContent = error.message;
                  toggle.disabled = false;
                }
              });
              card.appendChild(name);
              card.appendChild(meta);
              card.appendChild(description);
              card.appendChild(toggle);
              toggleGrid.appendChild(card);
            });
            if (!toggleGrid.childElementCount) {
              var noKnown = document.createElement('p');
              noKnown.textContent =
                'No known spells are available to prepare.';
              toggleGrid.appendChild(noKnown);
            }
            controls.appendChild(toggleGrid);

            var unknownSection = document.createElement(
              'details'
            );
            unknownSection.className =
              'dc-sheet__unknown-spells';
            var unknownSummary = document.createElement(
              'summary'
            );
            unknownSummary.textContent = 'Unknown Spells';
            var unknownGrid = document.createElement('div');
            unknownGrid.className =
              'dc-sheet__spell-card-grid';
            var unknownSpells = (state.catalog || []).filter(
              function (spell) {
                return !knownSet[String(spell.id || '')];
              }
            );
            unknownSummary.textContent =
              'Unknown Spells (' + unknownSpells.length + ')';
            unknownSpells.sort(function (left, right) {
              var rankDiff = Number(left.level ?? left.rank ?? 0)
                - Number(right.level ?? right.rank ?? 0);
              return rankDiff || String(
                left.name || left.id || ''
              ).localeCompare(
                String(right.name || right.id || '')
              );
            }).forEach(function (spell) {
              var spellId = String(spell.id || '');
              var card = document.createElement('article');
              card.className =
                'dc-sheet__spell-choice-card ' +
                'dc-sheet__spell-choice-card--unknown';
              var name = document.createElement('strong');
              name.textContent = spell.name || spellId;
              var meta = document.createElement('span');
              meta.className = 'dc-sheet__spell-choice-meta';
              meta.textContent =
                'Rank ' +
                Number(spell.level ?? spell.rank ?? 0) +
                ' · Unknown';
              var description = document.createElement('details');
              var descriptionSummary =
                document.createElement('summary');
              descriptionSummary.textContent =
                'Expand description';
              var descriptionText = document.createElement('p');
              descriptionText.textContent =
                spell.description || 'No description available.';
              description.appendChild(descriptionSummary);
              description.appendChild(descriptionText);
              var learn = document.createElement('button');
              learn.type = 'button';
              learn.className =
                'dc-btn dc-btn-primary btn-sm';
              learn.textContent = 'Learn';
              learn.addEventListener('click', async function () {
                learn.disabled = true;
                message.textContent =
                  'Waiting on server to learn ' +
                  (spell.name || spellId) + '…';
                try {
                  var next = await request('POST', {
                    operation: 'learn',
                    spell_id: spellId,
                    rank: Number(spell.level ?? spell.rank ?? 0),
                  });
                  render(next);
                  message.textContent =
                    (spell.name || spellId) + ' learned.';
                }
                catch (error) {
                  message.textContent = error.message;
                  learn.disabled = false;
                }
              });
              card.appendChild(name);
              card.appendChild(meta);
              card.appendChild(description);
              card.appendChild(learn);
              unknownGrid.appendChild(card);
            });
            if (!unknownSpells.length) {
              var allKnown = document.createElement('p');
              allKnown.textContent =
                'All currently available spells are known.';
              unknownGrid.appendChild(allKnown);
            }
            unknownSection.appendChild(unknownSummary);
            unknownSection.appendChild(unknownGrid);
            controls.appendChild(unknownSection);
            return;
          }
          var operationBlock = document.createElement('div');
          operationBlock.className =
            'dc-sheet__spell-operation-blocks';
          var operation = String(state.operations[0] || '');
          var pendingOldSpell = '';
          (state.operations || []).forEach(function (operationId) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className =
              'dc-btn dc-btn-secondary btn-sm';
            button.dataset.spellManagementControl = 'operation';
            button.dataset.operation = operationId;
            button.textContent = operationId.charAt(0).toUpperCase() +
              operationId.slice(1).replace(/_/g, ' ');
            button.setAttribute(
              'aria-pressed',
              operationId === operation ? 'true' : 'false'
            );
            button.addEventListener('click', function () {
              operation = operationId;
              pendingOldSpell = '';
              operationBlock.querySelectorAll(
                '[data-spell-management-control="operation"]'
              ).forEach(function (candidate) {
                candidate.setAttribute(
                  'aria-pressed',
                  candidate === button ? 'true' : 'false'
                );
              });
              renderCards();
            });
            operationBlock.appendChild(button);
          });
          var oldSpellBlock = document.createElement('div');
          oldSpellBlock.className =
            'dc-sheet__spell-card-grid';
          var spellCards = document.createElement('div');
          spellCards.className =
            'dc-sheet__spell-card-grid';

          function allowedIds() {
            if (operation === 'swap'
              || operation === 'signature') {
              return knownIds;
            }
            if (operation === 'unprepare') {
              return preparedIds;
            }
            if (operation === 'prepare') {
              return knownIds;
            }
            return (state.catalog || []).map(function (spell) {
              return String(spell.id || '');
            }).filter(function (id) {
              return knownIds.indexOf(id) === -1;
            });
          }

          async function applySpell(spell) {
            if (operation === 'swap' && !pendingOldSpell) {
              pendingOldSpell = String(spell.id || '');
              renderCards();
              message.textContent =
                'Replacing ' + (spell.name || spell.id) +
                '. Choose the new spell.';
              return;
            }
            var cardButton = Array.from(
              spellCards.querySelectorAll(
                '[data-spell-id="' + spell.id + '"]'
              )
            ).find(function (button) {
              return button instanceof HTMLButtonElement;
            });
            if (cardButton) cardButton.disabled = true;
            message.textContent =
              'Waiting on server for spell ' + operation + '…';
            try {
              var payload = {
                operation: operation,
                spell_id: String(spell.id || ''),
                rank: Number(spell.level ?? spell.rank ?? 0)
              };
              if (operation === 'swap') {
                payload.old_spell_id = pendingOldSpell;
              }
              var next = await request('POST', payload);
              render(next);
              message.textContent = next.message || 'Spell state updated.';
            }
            catch (error) {
              message.textContent = error.message;
              if (cardButton) cardButton.disabled = false;
            }
          }

          function buildSpellCard(spell) {
            var card = document.createElement('article');
            card.className =
              'dc-sheet__spell-choice-card';
            var title = document.createElement('strong');
            title.textContent = spell.name || spell.id;
            var meta = document.createElement('span');
            meta.className = 'dc-sheet__spell-choice-meta';
            meta.textContent = [
              'Rank ' + Number(spell.level ?? spell.rank ?? 0),
              (spell.traits || []).join(', '),
            ].filter(Boolean).join(' · ');
            var description = document.createElement('details');
            var summaryElement = document.createElement('summary');
            summaryElement.textContent = 'Expand description';
            var descriptionText = document.createElement('p');
            descriptionText.textContent =
              spell.description || 'No description available.';
            description.appendChild(summaryElement);
            description.appendChild(descriptionText);
            var button = document.createElement('button');
            button.type = 'button';
            button.className =
              'dc-btn dc-btn-primary btn-sm';
            button.dataset.spellId = spell.id || '';
            button.dataset.spellManagementControl = 'spell';
            button.textContent = operation === 'swap'
              && !pendingOldSpell
              ? 'Replace ' + (spell.name || spell.id)
              : operation.charAt(0).toUpperCase() +
                operation.slice(1) + ' ' +
                (spell.name || spell.id);
            button.addEventListener('click', function () {
              applySpell(spell);
            });
            card.appendChild(title);
            card.appendChild(meta);
            card.appendChild(description);
            card.appendChild(button);
            return card;
          }

          function renderCards() {
            oldSpellBlock.textContent = '';
            spellCards.textContent = '';
            var candidates = (state.catalog || []).filter(
              function (spell) {
                var id = String(spell.id || '');
                if (operation === 'swap'
                  && pendingOldSpell
                  && id === pendingOldSpell) {
                  return false;
                }
                return allowedIds().indexOf(id) !== -1;
              }
            );
            if (operation === 'swap' && !pendingOldSpell) {
              var prompt = document.createElement('p');
              prompt.className =
                'dc-sheet__spell-operation-prompt';
              prompt.textContent =
                'Choose the known spell to replace.';
              oldSpellBlock.appendChild(prompt);
            }
            candidates.forEach(function (spell) {
              spellCards.appendChild(buildSpellCard(spell));
            });
            if (!candidates.length) {
              var empty = document.createElement('p');
              empty.className =
                'dc-sheet__spell-operation-prompt';
              empty.textContent =
                'No legal spells are available for this operation.';
              spellCards.appendChild(empty);
            }
          }

          controls.appendChild(operationBlock);
          controls.appendChild(oldSpellBlock);
          controls.appendChild(spellCards);
          renderCards();
        }

        request('GET').then(render).catch(function (error) {
          summary.textContent = 'Spell management unavailable';
          message.textContent = error.message;
        });
      });
    }
  };

  Drupal.behaviors.dcSheetInventory = {
    attach: function (context) {
      once(
        'dc-sheet-inventory',
        '[data-dc-sheet-inventory]',
        context
      ).forEach(function (root) {
        var sheetSettings =
          (drupalSettings
            && drupalSettings.dungeoncrawlerCharacterSheet)
          || {};
        var csrfToken = sheetSettings.csrfToken || '';
        var characterId = Number(
          root.getAttribute('data-character-id') || 0
        );
        var campaignId = Number(
          root.getAttribute('data-campaign-id') || 0
        );
        var status = root.querySelector(
          '[data-dc-inventory-status]'
        );
        var items = Array.from(root.querySelectorAll(
          '[data-dc-inventory-item]'
        ));
        var activeTypeFilter = 'all';
        var nameFilter = '';
        var applyInventoryFilters = function () {
          var normalizedName = nameFilter
            .trim()
            .toLowerCase();
          var visible = 0;
          items.forEach(function (item) {
            var name = String(
              item.querySelector('.inv-item__name')?.textContent
              || ''
            ).toLowerCase();
            var matches =
              (
                activeTypeFilter === 'all'
                || item.dataset.itemCategory === activeTypeFilter
              )
              && (
                !normalizedName
                || name.includes(normalizedName)
              );
            item.hidden = !matches;
            if (matches) visible++;
          });
          var empty = root.querySelector(
            '[data-dc-inventory-filter-empty]'
          );
          if (empty) {
            empty.hidden = visible > 0;
          }
        };

        root.querySelectorAll(
          '[data-dc-inventory-filter]'
        ).forEach(function (button) {
          button.addEventListener('click', function () {
            activeTypeFilter =
              button.dataset.dcInventoryFilter;
            root.querySelectorAll(
              '[data-dc-inventory-filter]'
            ).forEach(function (candidate) {
              candidate.classList.toggle(
                'inv-filter--active',
                candidate === button
              );
            });
            applyInventoryFilters();
          });
        });
        var inventoryNameFilter = root.querySelector(
          '[data-dc-inventory-name-filter]'
        );
        inventoryNameFilter?.addEventListener(
          'input',
          function () {
            nameFilter = inventoryNameFilter.value || '';
            applyInventoryFilters();
          }
        );

        root.querySelectorAll(
          '[data-dc-inventory-action]'
        ).forEach(function (button) {
          button.addEventListener('click', async function () {
            var action = button.dataset.dcInventoryAction;
            var itemInstanceId =
              button.dataset.itemInstanceId || '';
            if (!characterId || !itemInstanceId) {
              if (status) {
                status.hidden = false;
                status.textContent =
                  'This item is missing inventory instance data.';
              }
              return;
            }
            button.disabled = true;
            if (status) {
              status.hidden = false;
              status.textContent =
                action === 'unequip'
                  ? 'Unequipping…'
                  : 'Equipping…';
            }
            var payload = {
              location: action === 'unequip'
                ? 'carried'
                : 'worn',
            };
            if (campaignId) {
              payload.campaignId = campaignId;
            }
            if (action === 'assign') {
              payload.equippedSlotKey =
                button.dataset.slotKey;
              if (button.dataset.slotIndex !== '') {
                payload.equippedSlotIndex = Number(
                  button.dataset.slotIndex
                );
              }
            }
            try {
              var response = await fetch(
                '/api/inventory/character/' +
                encodeURIComponent(characterId) +
                '/item/' +
                encodeURIComponent(itemInstanceId) +
                '/location',
                {
                  method: 'POST',
                  headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(csrfToken
                      ? { 'X-CSRF-Token': csrfToken }
                      : {}),
                  },
                  credentials: 'same-origin',
                  body: JSON.stringify(payload),
                }
              );
              var result = await response.json().catch(
                function () { return {}; }
              );
              if (!response.ok || !result.success) {
                throw new Error(
                  result.error
                  || result.message
                  || 'Inventory update failed.'
                );
              }
              if (status) {
                status.textContent =
                  result.message || 'Inventory updated.';
              }
              window.location.reload();
            }
            catch (error) {
              if (status) {
                status.textContent = error.message;
              }
              button.disabled = false;
            }
          });
        });
      });
    }
  };

  Drupal.behaviors.dcCharacterSheetCards = {
    attach: function (context) {
      once(
        'dc-character-sheet-card-trees',
        '[data-dc-sheet-feat]',
        context
      ).forEach(function () {});

      once(
        'dc-character-sheet-card-tree-roots',
        '.dc-character-sheet',
        context
      ).forEach(function (root) {
        var normalize = function (value) {
          return String(value || '')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, ' ')
            .trim();
        };
        var cards = Array.from(root.querySelectorAll(
          '[data-dc-sheet-feat]'
        ));
        var relationships = cards.map(function (card) {
          var prerequisite = normalize(
            card.dataset.featPrerequisites
          );
          var dependencies = cards.filter(function (candidate) {
            if (candidate === card) return false;
            var id = normalize(candidate.dataset.featId);
            var name = normalize(candidate.dataset.featName);
            return (id && prerequisite.includes(id))
              || (name && prerequisite.includes(name));
          });
          return {
            card: card,
            dependencies: dependencies,
            unlocks: [],
          };
        });
        relationships.forEach(function (relationship) {
          relationship.dependencies.forEach(function (dependency) {
            var parent = relationships.find(function (candidate) {
              return candidate.card === dependency;
            });
            if (parent) parent.unlocks.push(relationship.card);
          });
        });

        relationships.forEach(function (relationship) {
          if (
            relationship.card.querySelector(
              '[data-dc-sheet-tree-label]'
            )
          ) {
            return;
          }
          var labels = document.createElement('div');
          labels.className =
            'dc-sheet__progression-option-tree';
          labels.dataset.dcSheetTreeLabel = 'true';
          if (!relationship.dependencies.length
            && relationship.unlocks.length) {
            var expand = document.createElement('button');
            expand.type = 'button';
            expand.className =
              'dc-sheet__progression-tree-label ' +
              'dc-sheet__progression-tree-label--root ' +
              'dc-sheet__progression-tree-start-button';
            expand.textContent =
              'Starts a skill tree · View ' +
              relationship.unlocks.length + ' linked option' +
              (relationship.unlocks.length === 1 ? '' : 's');
            expand.setAttribute('aria-expanded', 'false');
            var tree = document.createElement('div');
            tree.className =
              'dc-sheet__progression-skill-tree';
            tree.hidden = true;
            expand.addEventListener('click', function () {
              var expanded =
                expand.getAttribute('aria-expanded') === 'true';
              expand.setAttribute(
                'aria-expanded',
                expanded ? 'false' : 'true'
              );
              tree.hidden = expanded;
              expand.textContent = expanded
                ? 'Starts a skill tree · View ' +
                  relationship.unlocks.length + ' linked option' +
                  (relationship.unlocks.length === 1 ? '' : 's')
                : 'Starts a skill tree · Collapse';
            });
            labels.appendChild(expand);
            relationship.card.appendChild(labels);
            relationship.card.appendChild(tree);
            relationship.treePanel = tree;
          }
          else if (!relationship.dependencies.length) {
            var solo = document.createElement('span');
            solo.className =
              'dc-sheet__progression-tree-label ' +
              'dc-sheet__progression-tree-label--solo';
            solo.textContent = 'Solo Skill';
            labels.appendChild(solo);
            relationship.card.appendChild(labels);
          }
          else {
            var requires = document.createElement('span');
            requires.className =
              'dc-sheet__progression-tree-label ' +
              'dc-sheet__progression-tree-label--blocked';
            requires.textContent = 'Requires: ' +
              relationship.dependencies.map(function (dependency) {
                return dependency.dataset.featName;
              }).join(', ');
            labels.appendChild(requires);
            relationship.card.appendChild(labels);
          }
        });
        relationships
          .slice()
          .sort(function (left, right) {
            return left.dependencies.length -
              right.dependencies.length;
          })
          .forEach(function (relationship) {
            if (!relationship.dependencies.length) return;
            var parent = relationships.find(function (candidate) {
              return candidate.card === relationship.dependencies[0];
            });
            if (!parent) return;
            if (!parent.treePanel) {
              var expand = document.createElement('button');
              expand.type = 'button';
              expand.className =
                'dc-sheet__progression-tree-start-button ' +
                'dc-sheet__progression-tree-label ' +
                'dc-sheet__progression-tree-label--unlocks';
              expand.textContent =
                'View linked options';
              expand.setAttribute('aria-expanded', 'false');
              var nestedTree = document.createElement('div');
              nestedTree.className =
                'dc-sheet__progression-skill-tree';
              nestedTree.hidden = true;
              expand.addEventListener('click', function () {
                var expanded =
                  expand.getAttribute('aria-expanded') === 'true';
                expand.setAttribute(
                  'aria-expanded',
                  expanded ? 'false' : 'true'
                );
                nestedTree.hidden = expanded;
                expand.textContent = expanded
                  ? 'View linked options'
                  : 'Hide linked options';
              });
              parent.card.appendChild(expand);
              parent.card.appendChild(nestedTree);
              parent.treePanel = nestedTree;
            }
            parent.treePanel.appendChild(relationship.card);
            relationship.card.classList.add(
              'dc-sheet__progression-option--nested'
            );
          });
      });

      once(
        'dc-character-sheet-expand-description',
        '.dc-sheet__expandable-description summary',
        context
      ).forEach(function (summary) {
        summary.addEventListener('click', function () {
          var details = summary.closest('details');
          summary.textContent = details && details.open
            ? 'Expand description'
            : 'Collapse description';
        });
      });
    }
  };

  Drupal.behaviors.dcCharacterSheetCardFilters = {
    attach: function (context) {
      once(
        'dc-character-sheet-card-filters',
        '[data-dc-card-filter]',
        context
      ).forEach(function (input) {
        var section = input.closest(
          '[data-dc-card-filter-section]'
        );
        if (!section) return;
        var empty = document.createElement('p');
        empty.className = 'dc-sheet__filter-empty';
        empty.hidden = true;
        empty.textContent = 'No matching cards.';
        input.closest('.dc-sheet__filter').after(empty);

        var apply = function () {
          var query = String(input.value || '')
            .trim()
            .toLowerCase();
          var cards = Array.from(section.querySelectorAll(
            '.dc-sheet__feat-item, ' +
            '.dc-sheet__spell-choice-card, ' +
            '.dc-sheet__card-entry, ' +
            '.dc-sheet__spell-list > li'
          )).filter(function (card, index, list) {
            return list.indexOf(card) === index;
          });
          var visible = 0;
          cards.forEach(function (card) {
            var matches = !query
              || card.textContent.toLowerCase().includes(query);
            card.hidden = !matches;
            if (matches) visible++;
          });
          empty.hidden = visible > 0 || !query;
        };
        input.addEventListener('input', apply);
      });
    }
  };

  Drupal.behaviors.dcPsychologyRadar = {
    attach: function (context) {
      once(
        'dc-psychology-radar',
        '[data-dc-psychology-radar]',
        context
      ).forEach(function (root) {
        var dimensions = [];
        try {
          dimensions = JSON.parse(
            root.getAttribute('data-dimensions') || '[]'
          );
        }
        catch (error) {
          root.textContent =
            'Psychology dimensions could not be rendered.';
          return;
        }
        if (!dimensions.length) return;

        var namespace = 'http://www.w3.org/2000/svg';
        var size = 520;
        var center = size / 2;
        var radius = 165;
        var colors = [
          '#60a5fa',
          '#34d399',
          '#f59e0b',
          '#f472b6',
          '#a78bfa',
        ];
        var endpointPair = function (axis) {
          var parts = String(axis || '').trim().split(/\s+/);
          if (parts.length < 2) {
            return { zero: '', hundred: '' };
          }
          return {
            zero: parts[1],
            hundred: parts[0],
          };
        };
        var svg = document.createElementNS(namespace, 'svg');
        svg.setAttribute('viewBox', '0 0 ' + size + ' ' + size);
        svg.setAttribute(
          'aria-label',
          dimensions.map(function (dimension) {
            return dimension.axis + ' ' + dimension.score +
              ' out of 100';
          }).join(', ')
        );
        svg.setAttribute('role', 'img');
        var point = function (index, scale) {
          var angle = -Math.PI / 2
            + ((Math.PI * 2 * index) / dimensions.length);
          return [
            center + Math.cos(angle) * radius * scale,
            center + Math.sin(angle) * radius * scale,
          ];
        };
        var points = function (scale) {
          return dimensions.map(function (_, index) {
            return point(index, scale).map(function (value) {
              return value.toFixed(2);
            }).join(',');
          }).join(' ');
        };

        [0.2, 0.4, 0.6, 0.8, 1].forEach(function (scale) {
          var ring = document.createElementNS(
            namespace,
            'polygon'
          );
          ring.setAttribute('points', points(scale));
          ring.setAttribute(
            'class',
            'dc-sheet__psychology-radar-ring'
          );
          svg.appendChild(ring);
        });

        dimensions.forEach(function (_, index) {
          var endpoint = point(index, 1);
          var spoke = document.createElementNS(
            namespace,
            'line'
          );
          spoke.setAttribute('x1', String(center));
          spoke.setAttribute('y1', String(center));
          spoke.setAttribute('x2', String(endpoint[0]));
          spoke.setAttribute('y2', String(endpoint[1]));
          spoke.setAttribute(
            'class',
            'dc-sheet__psychology-radar-spoke'
          );
          spoke.setAttribute(
            'stroke',
            colors[index % colors.length]
          );
          svg.appendChild(spoke);
        });

        var dataPoints = dimensions.map(function (dimension, index) {
          var score = Math.max(
            0,
            Math.min(100, Number(dimension.score || 0))
          );
          return point(index, score / 100).map(function (value) {
            return value.toFixed(2);
          }).join(',');
        }).join(' ');
        var area = document.createElementNS(
          namespace,
          'polygon'
        );
        area.setAttribute('points', dataPoints);
        area.setAttribute(
          'class',
          'dc-sheet__psychology-radar-area'
        );
        svg.appendChild(area);

        dimensions.forEach(function (dimension, index) {
          var score = Math.max(
            0,
            Math.min(100, Number(dimension.score || 0))
          );
          var endpoints = endpointPair(dimension.axis);
          var valuePoint = point(index, score / 100);
          var circle = document.createElementNS(
            namespace,
            'circle'
          );
          circle.setAttribute('cx', String(valuePoint[0]));
          circle.setAttribute('cy', String(valuePoint[1]));
          circle.setAttribute('r', '5');
          circle.setAttribute(
            'class',
            'dc-sheet__psychology-radar-point'
          );
          circle.setAttribute(
            'fill',
            colors[index % colors.length]
          );
          circle.style.stroke =
            colors[index % colors.length];
          var title = document.createElementNS(
            namespace,
            'title'
          );
          title.textContent = dimension.axis + ': ' +
            score + '/100; 0 = ' + endpoints.zero +
            ', 100 = ' + endpoints.hundred;
          circle.appendChild(title);
          svg.appendChild(circle);

          var value = document.createElementNS(
            namespace,
            'text'
          );
          var outerPoint = point(index, 1);
          var directionX = (outerPoint[0] - center) / radius;
          var directionY = (outerPoint[1] - center) / radius;
          value.setAttribute(
            'x',
            String(valuePoint[0] + directionX * 16)
          );
          value.setAttribute(
            'y',
            String(valuePoint[1] + directionY * 16)
          );
          value.setAttribute('text-anchor', 'middle');
          value.setAttribute('dominant-baseline', 'middle');
          value.setAttribute(
            'class',
            'dc-sheet__psychology-radar-value'
          );
          value.setAttribute(
            'fill',
            colors[index % colors.length]
          );
          value.textContent = String(score);
          svg.appendChild(value);

        });

        var zero = document.createElementNS(
          namespace,
          'text'
        );
        zero.setAttribute('x', String(center));
        zero.setAttribute('y', String(center + 5));
        zero.setAttribute('text-anchor', 'middle');
        zero.setAttribute(
          'class',
          'dc-sheet__psychology-radar-zero'
        );
        zero.textContent = '0';
        svg.appendChild(zero);

        root.appendChild(svg);
        dimensions.forEach(function (dimension, index) {
          var score = Math.max(
            0,
            Math.min(100, Number(dimension.score || 0))
          );
          var endpoints = endpointPair(dimension.axis);
          var labelEndpoint = String(
            endpoints.hundred || ''
          ).toLowerCase();
          var labelScale = 1.18;
          if (
            labelEndpoint === 'duty'
            || labelEndpoint === 'trust'
          ) {
            labelScale = 1.48;
          }
          else if (
            labelEndpoint === 'logic'
            || labelEndpoint === 'order'
          ) {
            labelScale = 1.26;
          }
          var position = point(index, labelScale);
          var x = Math.max(34, Math.min(size - 34, position[0]));
          var y = Math.max(42, Math.min(size - 42, position[1]));
          var label = document.createElement('div');
          label.className = 'dc-sheet__psychology-radar-axis-label';
          label.style.left = ((x / size) * 100) + '%';
          label.style.top = ((y / size) * 100) + '%';
          label.style.setProperty(
            '--dc-psychology-axis-color',
            colors[index % colors.length]
          );
          label.setAttribute(
            'aria-label',
            dimension.axis + ': ' + score +
              '/100, ' + dimension.band
          );

          var name = document.createElement('span');
          name.className =
            'dc-sheet__psychology-radar-axis-label__name';
          name.textContent = endpoints.hundred;
          label.appendChild(name);
          root.appendChild(label);
        });
      });
    }
  };

})(typeof Drupal !== 'undefined' ? Drupal : undefined, typeof once !== 'undefined' ? once : undefined);
