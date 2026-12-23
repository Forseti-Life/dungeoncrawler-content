<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionFormMapper;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionValidationException;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Render\DefinitionEditorPage;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * One schema-driven editor for all six canonical definition families.
 *
 * Normative specification:
 * copilot-hq 20260904-dc-canonical-dungeon-editor-architecture/
 *   19-definition-editor-spec.md
 *
 * The form holds no field knowledge. Every control is produced by
 * DefinitionFormMapper from the family JSON Schema; every save is validated by
 * CanonicalDefinitionService::saveDefinition(). Adding a field to a schema
 * adds it here. There is no raw JSON control anywhere in this form.
 *
 * The working payload lives in form state so add/remove row buttons can
 * rebuild the form without AJAX and without losing edits.
 *
 * Stored definitions that do not conform to their schema are shown with their
 * findings. Properties the schema does not define cannot be rendered and
 * would be dropped on save; the author must explicitly confirm that discard
 * before the form will write.
 */
final class SchemaDrivenDefinitionForm extends FormBase {

  /**
   * Draft payload resolved for the current storyline item request.
   */
  private ?array $resolvedStorylineDraft = NULL;

  /**
   * Draft identifier resolved for the current storyline item request.
   */
  private ?string $resolvedStorylineDraftId = NULL;

  public function __construct(
    private readonly CanonicalDefinitionService $definitions,
    private readonly DefinitionFormMapper $mapper,
    private readonly CsrfTokenGenerator $csrfToken,
    private readonly ?StorylineAuthoringDraftService $storylineDrafts = NULL,
    private readonly ?DungeonEditorService $dungeonEditor = NULL,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dungeoncrawler_content.canonical_definitions'),
      $container->get('dungeoncrawler_content.definition_form_mapper'),
      $container->get('csrf_token'),
      $container->has('dungeoncrawler_content.storyline_authoring_drafts')
        ? $container->get('dungeoncrawler_content.storyline_authoring_drafts')
        : NULL,
      $container->has('dungeoncrawler_content.dungeon_editor')
        ? $container->get('dungeoncrawler_content.dungeon_editor')
        : NULL,
    );
  }

  public function getFormId(): string {
    return 'dungeoncrawler_content_schema_driven_definition_form';
  }

  /**
   * Page title callback shared by the create and edit routes.
   */
  public function title(string $family, ?string $definition_id = NULL): string {
    return $definition_id === NULL
      ? 'New ' . $family . ' definition'
      : ucfirst($family) . ' › ' . $definition_id;
  }

  public function buildForm(array $form, FormStateInterface $form_state, ?string $family = NULL, ?string $definition_id = NULL): array {
    $family = (string) $family;
    $storyline_item_surface = $this->isStorylineItemEditorSurface($family);
    $schema = $this->definitions->schemaForFamily($family);
    $destination = $this->destinationUrl();
    $storyline_context = self::storylineItemContextFromQuery($family);
    $this->resolvedStorylineDraft = NULL;
    $this->resolvedStorylineDraftId = NULL;
    if ($storyline_item_surface) {
      $resolved_draft = $this->resolveStorylineDraft($storyline_context);
      $this->resolvedStorylineDraft = $resolved_draft['payload'] ?? NULL;
      $this->resolvedStorylineDraftId = $resolved_draft['draft_id'] ?? NULL;
      if ($this->resolvedStorylineDraftId !== NULL) {
        $storyline_context['draft_id'] = $this->resolvedStorylineDraftId;
      }
      $storyline_context = self::applyStorylineItemContextIdentifiers($storyline_context, $this->resolvedStorylineDraft);
    }

    if (!$form_state->has('payload')) {
      $form_state->set('family', $family);
      $form_state->set('definition_id', $definition_id);
      try {
        $payload = $definition_id === NULL
          ? $this->createPrefillPayload($family, is_array($schema) ? $schema : [])
          : $this->definitions->definitionPayload($family, $definition_id);
      }
      catch (\OutOfBoundsException $exception) {
        throw new NotFoundHttpException($exception->getMessage(), $exception);
      }
      $form_state->set('payload', $payload);
      $form_state->set('expected_version', $definition_id === NULL ? NULL : $this->definitions->currentVersion($family, $definition_id));
      $form_state->set('stored_findings', $definition_id === NULL ? [] : $this->definitions->validateDefinition($family, $payload));
    }
    $payload = self::applyStorylineItemContextToPayload($form_state->get('payload'), $storyline_context);
    if ($storyline_item_surface && $family === 'item' && is_string($definition_id)) {
      $payload = self::applyStorylineItemDraftLocationToPayload(
        $payload,
        $this->resolvedStorylineDraft,
        $definition_id,
      );
    }
    $form_state->set('payload', $payload);
    $stored_findings = $form_state->get('stored_findings');
    $affected = $definition_id === NULL ? [] : $this->definitions->publishedRoomsReferencing($family, $definition_id);
    $current_version = $form_state->get('expected_version');

    $scope = ['family' => $family];
    if ($definition_id !== NULL) {
      $scope['definition_id'] = $definition_id;
    }
    $form['#attached']['library'][] = 'dungeoncrawler_content/definition-editor';
    $form['#attached']['drupalSettings']['dungeoncrawlerContent']['definitionEditor'] = [
      'gmUrl' => Url::fromRoute($storyline_item_surface
        ? 'dungeoncrawler_content.item_editor_gm_describe'
        : 'dungeoncrawler_content.definition_editor_gm_describe')->toString(),
      'csrfToken' => $this->csrfToken->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
      'scope' => $scope,
      'toolId' => $storyline_item_surface ? 'item_editor' : 'definition_editor',
      'surfaceLabel' => $storyline_item_surface ? 'Item Editor' : 'Definition Editor',
    ];
    $label = $definition_id === NULL
      ? (string) $this->t('New @family', ['@family' => $family])
      : (string) (($payload['name'] ?? $payload['display_name'] ?? $payload['label'] ?? '') ?: $definition_id);
    if ($storyline_item_surface) {
      $form['#storyline_item_payload'] = $payload;
      $form['#storyline_item_label'] = $definition_id === NULL ? (string) $this->t('New item') : $label;
      $form['#storyline_item_version'] = $current_version;
      $form['#storyline_item_affected'] = $affected;
    }
    if (!$storyline_item_surface) {
      $page = DefinitionEditorPage::wrap(
        $this->definitions,
        $label,
        $family,
        [
          ['label' => $this->t('Family'), 'value' => ucfirst($family)],
          ['label' => $this->t('Version'), 'value' => $current_version === NULL ? (string) $this->t('not saved yet') : (string) $current_version],
          ['label' => $this->t('Schema'), 'value' => $definition_id === NULL ? '—' : ($stored_findings === [] ? (string) $this->t('conforms') : (string) $this->formatPlural(count($stored_findings), '1 finding', '@count findings'))],
          ['label' => $this->t('Used by published rooms'), 'value' => (string) count($affected)],
        ],
        NULL,
        array_slice(array_map(static fn(array $f): string => $f['pointer'] . ': ' . $f['message'], $stored_findings), 0, 5),
        [[
          'label' => $destination !== NULL
            ? $this->t('Back to Storyline Builder')
            : $this->t('Back to @family list', ['@family' => $family]),
          'url' => $destination !== NULL
            ? $destination->toString()
            : Url::fromRoute('dungeoncrawler_content.definition_family', ['family' => $family])->toString(),
        ]],
      );
      // Markup, not a string: the page holds the agent's form controls.
      $form['#prefix'] = Markup::create($page['prefix']);
      $form['#suffix'] = Markup::create($page['suffix']);
    }

    $form['#attributes']['class'][] = 'dc-definition-form';
    $form['#attributes']['class'][] = 'dc-sheet';
    if (!$storyline_item_surface) {
      $form['meta'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['dc-definition-form__meta', 'dc-sheet__section']],
        'family' => ['#markup' => '<p><strong>' . $this->t('Family') . ':</strong> ' . $family . '</p>'],
        'schema' => ['#markup' => '<p><strong>' . $this->t('Schema') . ':</strong> ' . CanonicalDefinitionService::SCHEMA_FILES[$family] . '</p>'],
        'version' => $current_version === NULL ? [] : ['#markup' => '<p><strong>' . $this->t('Version') . ':</strong> ' . $current_version . '</p>'],
        'back' => [
          '#type' => 'link',
          '#title' => $destination !== NULL
            ? $this->t('Back to Storyline Builder')
            : $this->t('Back to @family list', ['@family' => $family]),
          '#url' => $destination ?? Url::fromRoute('dungeoncrawler_content.definition_family', ['family' => $family]),
          '#attributes' => ['class' => ['dc-btn', 'dc-btn-secondary', 'dc-btn--sm']],
        ],
      ];
    }

    $discard_pointers = array_values(array_unique(array_column(
      array_filter($stored_findings, static fn(array $f): bool => $f['code'] === 'additional_property'),
      'pointer'
    )));
    $redundant_content_id = $family !== 'item' && $definition_id !== NULL
      && trim((string) ($payload['content_id'] ?? '')) === $definition_id;
    if ($redundant_content_id) {
      $discard_pointers = array_values(array_filter(
        $discard_pointers,
        static fn(string $pointer): bool => $pointer !== '/content_id',
      ));
    }
    if ($stored_findings !== []) {
      $items = array_map(static fn(array $f): string => $f['pointer'] . ' — ' . $f['message'], $stored_findings);
      $form['stored_findings'] = [
        '#type' => 'details',
        '#open' => TRUE,
        '#title' => $this->formatPlural(count($stored_findings), 'Stored definition has 1 schema finding', 'Stored definition has @count schema findings'),
        '#attributes' => ['class' => ['messages', 'messages--warning', 'dc-sheet__section', 'dc-definition-form__section']],
        'list' => ['#theme' => 'item_list', '#items' => $items],
        ...($redundant_content_id ? [
          'legacy_content_id' => [
            '#markup' => '<p>' . $this->t('The legacy content_id matches this definition ID and will be removed automatically on save; no discard confirmation is required for it.') . '</p>',
          ],
        ] : []),
      ];
      if ($discard_pointers !== []) {
        $form['stored_findings']['discard_confirmed'] = [
          '#type' => 'checkbox',
          '#title' => $this->t('Discard the @count properties above that the schema does not define. They cannot be edited here and will be removed on save.', ['@count' => count($discard_pointers)]),
          '#default_value' => FALSE,
        ];
      }
    }
    $form_state->set('discard_pointers', $discard_pointers);

    if ($affected !== []) {
      $rows = array_map(static fn(array $r): array => [$r['room_id'], $r['version'], $r['pinned_definition_version'], (string) $r['placement_count']], $affected);
      $form['blast_radius'] = [
        '#type' => 'details',
        '#open' => TRUE,
        '#title' => $this->formatPlural(count($affected), 'Referenced by 1 published room version', 'Referenced by @count published room versions'),
        '#attributes' => ['class' => ['dc-sheet__section', 'dc-definition-form__section']],
        'note' => [
          '#markup' => '<p>' . $this->t('Saving increments this definition from @from to @to. Published rooms keep their pinned version and are not altered.', [
            '@from' => $this->definitions->normalizeSemanticVersion($current_version),
            '@to' => $this->definitions->incrementPatch($this->definitions->normalizeSemanticVersion($current_version)),
          ]) . '</p>',
        ],
        'table' => [
          '#type' => 'table',
          '#header' => [$this->t('Room'), $this->t('Room version'), $this->t('Pinned definition version'), $this->t('Placements')],
          '#rows' => $rows,
        ],
      ];
    }

    $description = trim((string) (
      $payload['description']
      ?? $payload['summary']
      ?? $payload['appearance']
      ?? ''
    ));
    $form['primary'] = [
      '#type' => 'container',
      '#weight' => -100,
      '#attributes' => ['class' => ['dc-sheet__section', 'dc-definition-hero']],
      'identity' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['dc-definition-hero__identity']],
        'family' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => ucfirst($family),
          '#attributes' => ['class' => ['dc-definition-hero__eyebrow']],
        ],
        'name' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#value' => $label,
          '#attributes' => ['class' => ['dc-definition-hero__name']],
        ],
        'description' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $description !== '' ? $description : $this->t('No description has been saved for this definition yet.'),
          '#attributes' => ['class' => ['dc-definition-hero__description']],
        ],
      ],
    ];
    if ($storyline_context !== []) {
      $storyline_name = trim((string) ($storyline_context['storyline_title'] ?? $storyline_context['storyline_id'] ?? ''));
      $storyline_description = trim((string) ($storyline_context['storyline_description'] ?? ''));
      $reference_location = trim((string) ($storyline_context['storyline_location_h3'] ?? $storyline_context['location_h3'] ?? ''));
      $status = self::storylineContextStatus($payload, $stored_findings, $storyline_context);
      $form['#storyline_item_status'] = $status;
      $checks = $status['checks'];
      $passed_total = $status['passed_total'];
      $total_checks = $status['total_checks'];
      $percent_complete = $status['percent_complete'];
      $error_count = $status['error_count'];
      $warning_count = $status['warning_count'];
      $pass_fail = $status['pass_fail'];
      $status_label = $status['status_label'];
      $check_markup = '';
      foreach ($checks as $check) {
        $check_markup .= '<li><strong>'
          . Html::escape((string) $check['label'])
          . ':</strong> '
          . Html::escape((string) $check['status'])
          . ' — '
          . Html::escape((string) $check['detail'])
          . '</li>';
      }
      $form['primary']['storyline_context'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['dc-definition-hero__storyline-context']],
        'validation_status' => [
          '#markup' => '<div class="dc-storyline-validation">'
            . '<p><strong>' . Html::escape((string) $this->t('Completion')) . ':</strong> '
            . Html::escape((string) $percent_complete) . '% '
            . '(' . Html::escape((string) $passed_total) . '/' . Html::escape((string) $total_checks) . ')</p>'
            . '<p><strong>' . Html::escape((string) $this->t('Pass/Fail')) . ':</strong> '
            . Html::escape((string) $this->t($pass_fail)) . '</p>'
            . '<p><strong>' . Html::escape((string) $this->t('Status')) . ':</strong> '
            . Html::escape((string) $this->t($status_label))
            . ' · <strong>' . Html::escape((string) $this->t('Errors')) . ':</strong> ' . Html::escape((string) $error_count)
            . ' · <strong>' . Html::escape((string) $this->t('Warnings')) . ':</strong> ' . Html::escape((string) $warning_count)
            . '</p>'
            . '</div>',
        ],
        'placement_rule' => [
          '#markup' => '<p class="dc-placement-rule"><strong>' . Html::escape((string) $this->t('Location rule')) . ':</strong> '
            . Html::escape((string) $this->t('Set exactly one of the three location identifiers below — tactical hex location, carrying actor, or storage container. Selecting one clears the other two.'))
            . '</p>',
        ],
        'checks_details' => [
          '#type' => 'details',
          '#title' => (string) $this->t('Validation checks (@passed/@total passing)', ['@passed' => $passed_total, '@total' => $total_checks]),
          '#open' => FALSE,
          'checks' => [
            '#markup' => '<ul class="dc-definition-hero__storyline-checks">' . $check_markup . '</ul>',
          ],
        ],
        'context_details' => [
          '#type' => 'details',
          '#title' => (string) $this->t('Storyline context and reference'),
          '#open' => FALSE,
          'context_metadata' => [
            '#markup' => '<div class="dc-storyline-context-meta">'
              . '<p><strong>' . Html::escape((string) $this->t('Storyline ID')) . ':</strong> '
              . Html::escape(trim((string) ($storyline_context['storyline_id'] ?? '')) ?: (string) $this->t('Not provided')) . '</p>'
              . '<p><strong>' . Html::escape((string) $this->t('Questline ID')) . ':</strong> '
              . Html::escape(trim((string) ($storyline_context['questline_id'] ?? '')) ?: (string) $this->t('Not provided')) . '</p>'
              . '<p><strong>' . Html::escape((string) $this->t('Quest association')) . ':</strong> '
              . Html::escape(trim((string) ($storyline_context['quest_association'] ?? '')) ?: (string) $this->t('Not provided')) . '</p>'
              . '<p><strong>' . Html::escape((string) $this->t('Task ID')) . ':</strong> '
              . Html::escape(trim((string) ($storyline_context['task_id'] ?? '')) ?: (string) $this->t('Not provided')) . '</p>'
              . '<p><strong>' . Html::escape((string) $this->t('Objective ID')) . ':</strong> '
              . Html::escape(trim((string) ($storyline_context['objective_id'] ?? '')) ?: (string) $this->t('Not provided')) . '</p>'
              . '<p><strong>' . Html::escape((string) $this->t('Referring path')) . ':</strong> '
              . Html::escape(trim((string) ($storyline_context['referring_path'] ?? '')) ?: (string) $this->t('Not provided')) . '</p>'
              . '</div>',
          ],
          'storyline' => [
            '#markup' => '<p><strong>' . $this->t('Storyline') . ':</strong> '
              . Html::escape($storyline_name !== '' ? $storyline_name : (string) $this->t('Not provided'))
              . '</p>',
          ],
          'storyline_description' => [
            '#markup' => '<p><strong>' . $this->t('Storyline description') . ':</strong> '
              . Html::escape($storyline_description !== '' ? $storyline_description : (string) $this->t('Not provided'))
              . '</p>',
          ],
          'reference_location' => [
            '#markup' => '<p><strong>' . $this->t('H3 reference location') . ':</strong> '
              . Html::escape($reference_location !== '' ? $reference_location : (string) $this->t('Not provided'))
              . '</p>',
          ],
        ],
      ];
    }

    $form['definition'] = $this->mapper->build($schema, $payload === [] ? NULL : $payload, 'definition');
    $form['definition']['#title'] = (string) ($schema['title'] ?? ucfirst($family));
    $form['definition']['#attributes']['class'][] = 'dc-sheet__section';
    $form['definition']['#attributes']['class'][] = 'dc-definition-form__section';
    if ($storyline_item_surface && $family === 'item') {
      $this->organizeStorylineItemDefinitionForm($form['definition']);
      $this->lockStorylineItemMetadataFields($form['definition']);
      $submitted_definition = (array) ($form_state->getUserInput()['definition'] ?? []);
      $this->applyStorylineItemPlacementControls($form['definition'], $payload, $storyline_context, $this->resolvedStorylineDraft, $submitted_definition);
    }
    if ($storyline_context !== []) {
      $this->collapseDetailsElements($form['definition']);
      if (isset($form['stored_findings']['#open'])) {
        $form['stored_findings']['#open'] = FALSE;
      }
      if (isset($form['blast_radius']['#open'])) {
        $form['blast_radius']['#open'] = FALSE;
      }
    }

    if ($definition_id !== NULL) {
      $image_section = [
        '#type' => 'details',
        '#title' => $this->t('Image generation (optional)'),
        '#open' => FALSE,
        '#attributes' => [
          'class' => ['dc-sheet__section', 'object-image-panel', 'dc-storyline-item-image-panel'],
          'data-object-image-panel' => '',
          'data-kind' => $family,
          'data-object-id' => $definition_id,
          'data-endpoint' => Url::fromRoute('dungeoncrawler_content.object_image', [
            'kind' => $family,
            'object_id' => $definition_id,
          ])->toString(),
          'data-csrf-token' => $this->csrfToken->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
        ],
        'preview' => [
          '#type' => 'html_tag',
          '#tag' => 'img',
          '#attributes' => [
            'data-object-image-preview' => '',
            'class' => ['object-image-panel__preview'],
            'alt' => $this->t('@label image', ['@label' => $label]),
            'hidden' => TRUE,
          ],
        ],
        'placeholder' => [
          '#markup' => '<p data-object-image-placeholder>' . $this->t('No generated image exists for this definition yet.') . '</p>',
        ],
        'status' => [
          '#markup' => '<p data-object-image-status aria-live="polite">' . $this->t('Loading image history…') . '</p>',
        ],
        'actions' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['object-image-panel__actions']],
          'prompt' => [
            '#type' => 'html_tag',
            '#tag' => "textarea",
            '#value' => '',
            '#attributes' => [
              'data-object-image-prompt' => '',
              'rows' => 3,
              'aria-label' => $this->t('Generation prompt override'),
            ],
          ],
          'version' => [
            '#type' => 'container',
            'label' => [
              '#markup' => '<label>' . $this->t('Image version') . '</label>',
            ],
            'control' => [
              '#type' => 'html_tag',
              '#tag' => 'select',
              '#value' => '',
              '#attributes' => [
                'data-object-image-version' => '',
                'aria-label' => $this->t('Image version'),
              ],
            ],
          ],
          'generate' => [
            '#type' => 'html_tag',
            '#tag' => 'button',
            '#value' => $this->t('Generate / Regenerate'),
            '#attributes' => [
              'data-object-image-generate' => '',
              'class' => ['dc-btn', 'dc-btn-primary'],
              'type' => 'button',
            ],
          ],
          'promote' => [
            '#type' => 'html_tag',
            '#tag' => 'button',
            '#value' => $this->t('Use selected as current'),
            '#attributes' => [
              'data-object-image-promote' => '',
              'class' => ['dc-btn', 'dc-btn-secondary'],
              'type' => 'button',
            ],
          ],
        ],
      ];
      $form['primary']['object_image'] = $image_section;
    }

    $form['actions'] = [
      '#type' => 'actions',
      '#weight' => -80,
      '#attributes' => ['class' => ['dc-sheet__section', 'dc-definition-form__actions']],
      'save' => [
        '#type' => 'submit',
        '#value' => $definition_id === NULL ? $this->t('Create') : $this->t('Save'),
        '#button_type' => 'primary',
        '#name' => 'dc_def_save',
        '#attributes' => ['class' => ['dc-definition-form__save']],
      ],
    ];

    $this->attachRowButtonHandlers($form);

    return $form;
  }

  /**
   * Points every add/remove button at the mutate handler.
   */
  private function attachRowButtonHandlers(array &$element): void {
    foreach ($element as $key => &$child) {
      if (!is_array($child) || (is_string($key) && $key[0] === '#')) {
        continue;
      }
      if (($child['#type'] ?? NULL) === 'submit' && DefinitionFormMapper::parseButton((string) ($child['#name'] ?? '')) !== NULL) {
        $child['#submit'] = ['::mutateRows'];
        $child['#validate'] = [];
      }
      $this->attachRowButtonHandlers($child);
    }
  }

  /**
   * Add/remove row submit handler: fold input into the payload and rebuild.
   */
  public function mutateRows(array &$form, FormStateInterface $form_state): void {
    $button = DefinitionFormMapper::parseButton((string) ($form_state->getTriggeringElement()['#name'] ?? ''));
    if ($button === NULL) {
      return;
    }
    $schema = $this->definitions->schemaForFamily($form_state->get('family'));
    $payload = $this->mapper->extract($schema, $this->definitionInputForExtraction($form_state));
    $payload = $this->mapper->mutate($schema, is_array($payload) ? $payload : [], $button['op'], $button['pointer']);
    $form_state->set('payload', $payload);
    // Drop the raw input so re-indexed rows render from the payload rather
    // than from the stale input of the row that was removed.
    $input = $form_state->getUserInput();
    unset($input['definition']);
    $form_state->setUserInput($input);
    $form_state->setRebuild();
  }

  /**
   * Maps an element name into the collapsed optional_metadata container.
   */
  private function storylineItemElementName(array $form, string $name, string $pointer): string {
    $segments = array_values(array_filter(explode('/', $pointer), static fn(string $segment): bool => $segment !== ''));
    $first = $segments[0] ?? '';
    if ($first === '' || $first === 'optional_metadata') {
      return $name;
    }
    $nested = $form['definition']['optional_metadata'] ?? NULL;
    if (!is_array($nested) || !array_key_exists($first, $nested)) {
      return $name;
    }
    $needle = 'definition][' . $first;
    if ($name !== $needle && !str_starts_with($name, $needle . ']')) {
      return $name;
    }
    return 'definition][optional_metadata][' . substr($name, strlen('definition]['));
  }

  /**
   * Returns submitted definition values in the schema's top-level shape.
   *
   * Storyline item surfaces visually collapse non-required fields under an
   * optional_metadata container, so unwrap that container before extraction.
   */
  private function definitionInputForExtraction(FormStateInterface $form_state): mixed {
    $input = $form_state->getValue('definition');
    if (($form_state->get('family') ?? '') !== 'item' || !$this->isStorylineItemEditorSurface('item') || !is_array($input)) {
      return $input;
    }
    $nested = $input['optional_metadata'] ?? NULL;
    if (!is_array($nested)) {
      return $input;
    }
    unset($input['optional_metadata']);
    foreach ($nested as $key => $value) {
      if (!is_string($key) || $key === '' || $key[0] === '#' || array_key_exists($key, $input)) {
        continue;
      }
      $input[$key] = $value;
    }
    return $input;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (($form_state->getTriggeringElement()['#name'] ?? '') !== 'dc_def_save') {
      return;
    }
    $family = $form_state->get('family');
    $schema = $this->definitions->schemaForFamily($family);
    $payload = $this->mapper->extract($schema, $this->definitionInputForExtraction($form_state));
    $payload = is_array($payload) ? $payload : [];
    $payload = $this->restoreLockedStorylineItemMetadata(
      $payload,
      (array) ($form_state->get('payload') ?? []),
      (string) $family
    );
    $definition_id = $form_state->get('definition_id');
    $id_property = $this->definitions->idProperty($family);
    if ($definition_id === NULL && trim((string) ($payload[$id_property] ?? '')) === '') {
      $generated_id = $this->generateDefinitionIdFromPayload($family, $payload);
      if ($generated_id !== '') {
        $payload[$id_property] = $generated_id;
      }
    }
    $form_state->set('payload', $payload);

    if ($form_state->get('discard_pointers') !== [] && !$form_state->getValue(['stored_findings', 'discard_confirmed'])) {
      $form_state->setErrorByName('stored_findings][discard_confirmed', $this->t('Confirm the discard of non-schema properties, or cancel.'));
    }

    foreach ($this->definitions->validateDefinition($family, $payload) as $finding) {
      $name = $this->mapper->elementName($finding['pointer']) ?? 'definition';
      if ($family === 'item' && $this->isStorylineItemEditorSurface('item')) {
        $name = $this->storylineItemElementName($form, $name, (string) $finding['pointer']);
      }
      $form_state->setErrorByName($name, $this->t('@pointer: @message', ['@pointer' => $finding['pointer'], '@message' => $finding['message']]));
    }

    $payload_id = (string) ($payload[$id_property] ?? '');
    if ($definition_id !== NULL && $payload_id !== $definition_id) {
      $form_state->setErrorByName($this->mapper->elementName('/' . $id_property) ?? 'definition', $this->t('definition_id_mismatch: @prop must stay @id.', ['@prop' => $id_property, '@id' => $definition_id]));
    }
    if ($definition_id === NULL && $payload_id !== '' && $this->definitions->currentVersion($family, $payload_id) !== NULL) {
      $form_state->setErrorByName($this->mapper->elementName('/' . $id_property) ?? 'definition', $this->t('definition_exists: a @family with id @id already exists.', ['@family' => $family, '@id' => $payload_id]));
    }
    $storyline_context = self::storylineItemContextFromQuery($family);
    if ($family === 'item' && (trim((string) ($payload['storyline_id'] ?? '')) !== '' || $storyline_context !== [])) {
      $placement_sources = self::storylineItemPlacementSources($payload);
      if ($placement_sources === []) {
        $message = $this->t('storyline_item_location_required: location is required. Set exactly one of: tactical hex location, carrying actor, or storage container.');
        foreach (['/storyline_location_h3', '/inventory_actor_id', '/storage_object_id'] as $pointer) {
          $name = $this->mapper->elementName($pointer);
          if (is_string($name) && $name !== '') {
            $form_state->setErrorByName($name, $message);
          }
        }
        $form_state->setErrorByName('definition', $message);
      }
      elseif (count($placement_sources) > 1) {
        $message = $this->t('storyline_item_location_exclusive: only one location identifier may be set at a time (found: @found). Clear the others.', [
          '@found' => implode(', ', array_keys($placement_sources)),
        ]);
        foreach (array_keys($placement_sources) as $field) {
          $name = $this->mapper->elementName('/' . $field);
          if (is_string($name) && $name !== '') {
            $form_state->setErrorByName($name, $message);
          }
        }
        $form_state->setErrorByName('definition', $message);
      }
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $family = $form_state->get('family');
    $storyline_item_surface = $this->isStorylineItemEditorSurface((string) $family);
    $definition_id = $form_state->get('definition_id');
    try {
      $result = $this->definitions->saveDefinition($family, $definition_id, $form_state->get('payload'), $form_state->get('expected_version'));
    }
    catch (DefinitionValidationException $exception) {
      foreach ($exception->findings as $finding) {
        $this->messenger()->addError($finding['pointer'] . ': ' . $finding['message']);
      }
      $form_state->setRebuild();
      return;
    }
    catch (\RuntimeException $exception) {
      if ($exception->getMessage() === 'definition_version_conflict') {
        $this->messenger()->addError($this->t('definition_version_conflict: this definition was changed by someone else since you opened it. Reload and reapply your edit.'));
        $form_state->setRebuild();
        return;
      }
      throw $exception;
    }

    $this->messenger()->addStatus($result['created']
      ? $this->t('Created @family @id at version @version.', ['@family' => $family, '@id' => $result['definition_id'], '@version' => $result['version']])
      : $this->t('Saved @family @id at version @version.', ['@family' => $family, '@id' => $result['definition_id'], '@version' => $result['version']]));
    if ($result['affected_rooms'] !== []) {
      $this->messenger()->addWarning($this->formatPlural(
        count($result['affected_rooms']),
        'Version incremented from @from: 1 published room version still pins the prior definition.',
        'Version incremented from @from: @count published room versions still pin the prior definition.',
        ['@from' => (string) $result['previous_version']]
      ));
    }
    if (($destination = $this->destinationUrl()) !== NULL) {
      $form_state->setRedirectUrl($destination);
      return;
    }
    if ($storyline_item_surface && $family === 'item') {
      $form_state->setRedirect('dungeoncrawler_content.gm_storyline_item_editor', ['definition_id' => $result['definition_id']]);
      return;
    }
    $form_state->setRedirect('dungeoncrawler_content.definition_edit', ['family' => $family, 'definition_id' => $result['definition_id']]);
  }

  /**
   * Whether the current request is the dedicated storyline item editor surface.
   */
  private function isStorylineItemEditorSurface(string $family): bool {
    if ($family !== 'item' || !\Drupal::hasContainer()) {
      return FALSE;
    }
    $route = (string) (\Drupal::request()->attributes->get('_route') ?? '');
    return in_array($route, [
      'dungeoncrawler_content.gm_storyline_item_create',
      'dungeoncrawler_content.gm_storyline_item_editor',
    ], TRUE);
  }

  /**
   * Read an internal destination query parameter, if present and safe.
   */
  private function destinationUrl(): ?Url {
    $query = self::requestQuery();
    $destination = $query === NULL ? '' : trim((string) $query->get('destination', ''));
    if ($destination === '' || !str_starts_with($destination, '/') || str_starts_with($destination, '//')) {
      return NULL;
    }
    try {
      return Url::fromUserInput($destination);
    }
    catch (\InvalidArgumentException) {
      return NULL;
    }
  }

  /**
   * Build a schema-validated payload from prefilling query parameters.
   */
  private function createPrefillPayload(string $family, array $schema): array {
    $query = self::requestQuery();
    if ($query === NULL) {
      return [];
    }
    $properties = is_array($schema['properties'] ?? NULL) ? $schema['properties'] : [];
    $payload = [];
    foreach ($properties as $name => $property) {
      if (!is_array($property) || $name === 'content_id' || !$query->has($name)) {
        continue;
      }
      $raw = trim((string) $query->get($name));
      if ($raw === '') {
        continue;
      }
      $type = $property['type'] ?? NULL;
      if ($type === 'integer') {
        if (!preg_match('/^-?\d+$/', $raw)) {
          continue;
        }
        $value = (int) $raw;
        if ((isset($property['minimum']) && $value < (int) $property['minimum'])
          || (isset($property['maximum']) && $value > (int) $property['maximum'])) {
          continue;
        }
      }
      elseif ($type === 'string') {
        if (isset($property['maxLength']) && mb_strlen($raw) > (int) $property['maxLength']) {
          continue;
        }
        if (isset($property['minLength']) && mb_strlen($raw) < (int) $property['minLength']) {
          continue;
        }
        $pattern = isset($property['pattern']) ? (string) $property['pattern'] : '';
        if ($pattern !== '' && @preg_match('~' . str_replace('~', '\~', $pattern) . '~u', $raw) !== 1) {
          continue;
        }
        if (isset($property['enum']) && is_array($property['enum']) && !in_array($raw, $property['enum'], TRUE)) {
          continue;
        }
        $value = $raw;
      }
      else {
        continue;
      }
      $payload[$name] = $value;
    }
    if ($family === 'item') {
      $payload += [
        'schema_version' => '1.0.0',
        'item_type' => 'quest_item',
        'level' => 1,
        'rarity' => 'common',
      ];
    }
    return $payload;
  }

  private static function requestQuery(): ?\Symfony\Component\HttpFoundation\InputBag {
    if (!\Drupal::hasContainer()) {
      return NULL;
    }
    $request = \Drupal::request();
    return $request === NULL ? NULL : $request->query;
  }

  /**
   * Resolves Storyline ID and Questline ID from link context and draft data.
   *
   * @return array{storyline_id: string, questline_id: string}
   */
  public static function storylineItemContextIdentifiers(array $context, ?array $draft): array {
    $draft_id = trim((string) ($context['draft_id'] ?? $context['storyline_draft_id'] ?? ''));
    $storyline_id = trim((string) ($context['storyline_id'] ?? ''));
    $template = [];
    if (is_array($draft)) {
      $template = is_array($draft['canonical_template'] ?? NULL) ? $draft['canonical_template'] : $draft;
    }
    if ($storyline_id === '' && $template !== []) {
      foreach ([
        $draft['storyline_id'] ?? '',
        $template['template_id'] ?? '',
        $template['storyline_id'] ?? '',
        $draft['template_id'] ?? '',
        $draft_id,
      ] as $candidate) {
        $candidate = trim((string) $candidate);
        if ($candidate !== '') {
          $storyline_id = $candidate;
          break;
        }
      }
    }
    $questline_id = trim((string) ($context['questline_id'] ?? $context['quest_id'] ?? ''));
    if ($questline_id === '' && $template !== []) {
      $questline_id = self::questlineIdentifierFromDraft($template, $context);
    }
    return [
      'storyline_id' => $storyline_id,
      'questline_id' => $questline_id,
    ];
  }

  /**
   * Fills missing Storyline ID and Questline ID context keys from identifiers.
   */
  public static function applyStorylineItemContextIdentifiers(array $context, ?array $draft): array {
    if ($context === [] && !is_array($draft)) {
      return $context;
    }
    $identifiers = self::storylineItemContextIdentifiers($context, $draft);
    foreach ($identifiers as $key => $value) {
      if ($value !== '' && trim((string) ($context[$key] ?? '')) === '') {
        $context[$key] = $value;
      }
    }
    return $context;
  }

  /**
   * Finds the questline quest id associated with the linked task or objective.
   */
  private static function questlineIdentifierFromDraft(array $template, array $context): string {
    $questline = is_array($template['questline'] ?? NULL) ? $template['questline'] : [];
    $linked = is_array($template['linked_quests'] ?? NULL) ? $template['linked_quests'] : [];
    $candidates = [];
    foreach ($linked as $key => $value) {
      $quest_id = is_array($value) ? trim((string) ($value['quest_id'] ?? $key)) : trim((string) $key);
      if ($quest_id !== '') {
        $candidates[$quest_id] = is_array($value) ? $value : [];
      }
    }
    foreach ((array) ($questline['ordered_quest_ids'] ?? []) as $quest_id) {
      $quest_id = trim((string) $quest_id);
      if ($quest_id !== '' && !isset($candidates[$quest_id])) {
        $candidates[$quest_id] = [];
      }
    }
    foreach ((array) ($questline['quest_nodes'] ?? []) as $node) {
      if (!is_array($node)) {
        continue;
      }
      $quest_id = trim((string) ($node['quest_id'] ?? ''));
      if ($quest_id !== '') {
        $candidates[$quest_id] = ($candidates[$quest_id] ?? []) + $node;
      }
    }
    $tasks = [];
    foreach (['task_id', 'quest_association'] as $key) {
      $value = trim((string) ($context[$key] ?? ''));
      if ($value !== '') {
        $tasks[$value] = TRUE;
      }
    }
    $objective_id = trim((string) ($context['objective_id'] ?? ''));
    if ($tasks !== []) {
      foreach (array_keys($tasks) as $task) {
        if (isset($candidates[$task])) {
          return $task;
        }
      }
      foreach ($candidates as $quest_id => $meta) {
        foreach (array_keys($tasks) as $task) {
          if (trim((string) ($meta['task_id'] ?? '')) === $task
            || trim((string) ($meta['quest_association'] ?? '')) === $task
            || str_ends_with($quest_id, '-' . $task)
            || str_contains($quest_id, '-' . $task . '-')) {
            return $quest_id;
          }
        }
      }
    }
    if ($objective_id !== '') {
      foreach ($candidates as $quest_id => $meta) {
        if (trim((string) ($meta['objective_id'] ?? '')) === $objective_id) {
          return $quest_id;
        }
        foreach ((array) ($meta['objective_ids'] ?? []) as $node_objective_id) {
          if (trim((string) $node_objective_id) === $objective_id) {
            return $quest_id;
          }
        }
      }
    }
    foreach ([
      $questline['primary_quest_id'] ?? '',
      $questline['ordered_quest_ids'][0] ?? '',
      $questline['quest_nodes'][0]['quest_id'] ?? '',
    ] as $fallback) {
      $fallback = trim((string) $fallback);
      if ($fallback !== '') {
        return $fallback;
      }
    }
    return '';
  }

  /**
   * Storyline context supplied by Storyline Builder item links.
   *
   * @return array<string, string>
   */
  public static function storylineItemContextFromQuery(string $family): array {
    if ($family !== 'item') {
      return [];
    }
    $query = self::requestQuery();
    if ($query === NULL) {
      return [];
    }
    $keys = [
      'storyline_id',
      'storyline_title',
      'storyline_description',
      'quest_association',
      'questline_id',
      'quest_id',
      'task_id',
      'objective_id',
      'chapter_id',
      'scene_id',
      'storyline_location_h3',
      'inventory_actor_id',
      'storage_object_id',
      'room_id',
      'location_h3',
      'referring_path',
      'draft_id',
      'storyline_draft_id',
    ];
    $context = [];
    foreach ($keys as $key) {
      if (!$query->has($key)) {
        continue;
      }
      $value = self::decodeQueryValue((string) $query->get($key, ''));
      if ($value !== '') {
        $context[$key] = $value;
      }
    }
    $destination = $query->has('destination') ? (string) $query->get('destination', '') : '';
    if ($destination !== '') {
      $destination = self::decodeQueryValue($destination);
      $parts = parse_url($destination);
      $nested = $parts['query'] ?? '';
      if ($nested !== '') {
        parse_str($nested, $destination_query);
        foreach (['draft_id', 'storyline_draft_id'] as $key) {
          if (empty($context[$key]) && isset($destination_query[$key]) && is_scalar($destination_query[$key])) {
            $value = self::decodeQueryValue((string) $destination_query[$key]);
            if ($value !== '') {
              $context[$key] = $value;
            }
          }
        }
      }
    }
    return $context;
  }

  /**
   * Decodes percent-encoded query values that may have been encoded repeatedly.
   */
  private static function decodeQueryValue(string $value): string {
    $decoded = trim($value);
    for ($i = 0; $i < 4; $i++) {
      $next = rawurldecode($decoded);
      if ($next === $decoded) {
        break;
      }
      $decoded = $next;
    }
    return trim($decoded);
  }

  /**
   * Applies storyline query context to item payload defaults.
   */
  public static function applyStorylineItemContextToPayload(mixed $payload, array $context): array {
    $resolved = is_array($payload) ? $payload : [];
    if ($context === []) {
      return $resolved;
    }
    foreach ([
      'storyline_id' => 'storyline_id',
      'quest_association' => 'quest_association',
      'storyline_location_h3' => 'storyline_location_h3',
      'inventory_actor_id' => 'inventory_actor_id',
      'storage_object_id' => 'storage_object_id',
    ] as $field => $context_key) {
      $current = trim((string) ($resolved[$field] ?? ''));
      $incoming = trim((string) ($context[$context_key] ?? ''));
      if ($current === '' && $incoming !== '') {
        $resolved[$field] = $incoming;
      }
    }
    return $resolved;
  }

  /**
   * Overlay the active storyline draft's placement fields onto an item payload.
   */
  public static function applyStorylineItemDraftLocationToPayload(
    mixed $payload,
    ?array $draft,
    string $item_id,
  ): array {
    $resolved = is_array($payload) ? $payload : [];
    $item_id = trim($item_id);
    if (!is_array($draft) || $item_id === '') {
      return $resolved;
    }
    foreach ((array) ($draft['objects']['items']['generation_specs'] ?? []) as $row) {
      if (!is_array($row) || trim((string) ($row['item_id'] ?? '')) !== $item_id) {
        continue;
      }
      foreach ([
        'storyline_location_h3',
        'inventory_actor_id',
        'storage_object_id',
      ] as $field) {
        $value = trim((string) ($row[$field] ?? ''));
        if ($value !== '') {
          $resolved[$field] = $value;
        }
      }
      return $resolved;
    }
    return $resolved;
  }

  /**
   * Summarizes storyline item checks and stored schema findings for status UI.
   *
   * @return array{checks: array<int, array{label: string, status: string, detail: string, target: string}>, pass_checks: int, warning_findings: int, error_findings: int, error_count: int, warning_count: int, total_checks: int, passed_total: int, percent_complete: int, pass_fail: string, status_label: string, needed: string[], needed_items: array<int, array{text: string, target: string}>}
   */
  public static function storylineContextStatus(array $payload, array $stored_findings, array $context): array {
    $checks = self::storylineItemContextChecks($payload, $context);
    $pass_checks = count(array_filter($checks, static fn(array $check): bool => strtoupper((string) ($check['status'] ?? '')) === 'PASS'));
    $warning_findings = array_values(array_filter($stored_findings, static fn(array $f): bool => (string) ($f['code'] ?? '') === 'additional_property'));
    $error_findings = array_values(array_filter($stored_findings, static fn(array $f): bool => (string) ($f['code'] ?? '') !== 'additional_property'));
    $check_errors = count($checks) - $pass_checks;
    $error_count = max(0, count($error_findings) + $check_errors);
    $warning_count = max(0, count($warning_findings));
    $total_checks = count($checks) + count($stored_findings);
    $passed_total = $pass_checks;
    $percent_complete = $total_checks > 0 ? (int) round(($passed_total / $total_checks) * 100) : 100;
    $pass_fail = ($error_count === 0 && $warning_count === 0) ? 'PASS' : 'FAIL';
    $status_label = $pass_fail === 'PASS' ? 'Success' : ($error_count > 0 ? 'Error' : 'Warning');
    $needed = [];
    $needed_items = [];
    foreach ($checks as $check) {
      if (strtoupper((string) ($check['status'] ?? '')) !== 'PASS') {
        $text = (string) $check['label'] . ': ' . (string) $check['detail'];
        $needed[] = $text;
        $needed_items[] = ['text' => $text, 'target' => (string) ($check['target'] ?? '')];
      }
    }
    foreach ($error_findings as $finding) {
      $text = (string) ($finding['message'] ?? 'Schema error');
      $needed[] = $text;
      $needed_items[] = ['text' => $text, 'target' => 'edit-stored-findings'];
    }
    foreach ($warning_findings as $finding) {
      $text = 'Warning: ' . (string) ($finding['message'] ?? 'Schema warning');
      $needed[] = $text;
      $needed_items[] = ['text' => $text, 'target' => 'edit-stored-findings'];
    }
    return [
      'checks' => $checks,
      'pass_checks' => $pass_checks,
      'warning_findings' => count($warning_findings),
      'error_findings' => count($error_findings),
      'error_count' => $error_count,
      'warning_count' => $warning_count,
      'total_checks' => $total_checks,
      'passed_total' => $passed_total,
      'percent_complete' => $percent_complete,
      'pass_fail' => $pass_fail,
      'status_label' => $status_label,
      'needed' => $needed,
      'needed_items' => $needed_items,
    ];
  }

  /**
   * Validation checks shown on storyline-scoped item edit sessions.
   *
   * @return array<int, array{label: string, status: string, detail: string, target: string}>
   */
  public static function storylineItemContextChecks(array $payload, array $context): array {
    $checks = [];
    $name = trim((string) ($payload['name'] ?? ''));
    $description = trim((string) ($payload['description'] ?? ''));
    $storyline_id = trim((string) ($payload['storyline_id'] ?? ''));
    $quest_association = trim((string) ($payload['quest_association'] ?? ''));
    $context_storyline = trim((string) ($context['storyline_id'] ?? ''));
    $context_quest = trim((string) ($context['quest_association'] ?? ''));

    $checks[] = [
      'label' => 'Name',
      'status' => $name !== '' ? 'PASS' : 'FAIL',
      'detail' => $name !== '' ? 'Item has a name.' : 'Item name is empty.',
      'target' => 'edit-definition-name',
    ];
    $checks[] = [
      'label' => 'Description',
      'status' => $description !== '' ? 'PASS' : 'FAIL',
      'detail' => $description !== '' ? 'Item has a description.' : 'Item description is empty.',
      'target' => 'edit-definition-description',
    ];
    $checks[] = [
      'label' => 'Storyline attachment',
      'status' => $storyline_id !== '' && ($context_storyline === '' || $storyline_id === $context_storyline) ? 'PASS' : 'FAIL',
      'detail' => $storyline_id === ''
        ? 'storyline_id is empty.'
        : ($context_storyline !== '' && $storyline_id !== $context_storyline
          ? 'storyline_id does not match the Storyline Builder link context.'
          : 'storyline_id is set from storyline context.'),
      'target' => 'edit-context-details',
    ];
    $checks[] = [
      'label' => 'Quest association',
      'status' => $quest_association !== '' && ($context_quest === '' || $quest_association === $context_quest) ? 'PASS' : 'FAIL',
      'detail' => $quest_association === ''
        ? 'quest_association is empty.'
        : ($context_quest !== '' && $quest_association !== $context_quest
          ? 'quest_association does not match the Storyline Builder link context.'
          : 'quest_association is set from storyline context.'),
      'target' => 'edit-context-details',
    ];
    $placement_sources = self::storylineItemPlacementSources($payload);
    $placement_count = count($placement_sources);
    $checks[] = [
      'label' => 'Location (exactly one of three)',
      'status' => $placement_count === 1 ? 'PASS' : 'FAIL',
      'detail' => match (TRUE) {
        $placement_count === 1 => 'Set via ' . self::placementSourceLabel((string) array_key_first($placement_sources)) . ' (' . (string) array_key_first($placement_sources) . ').',
        $placement_count === 0 => 'None set: choose a tactical hex location, a carrying actor, or a storage container.',
        default => 'Too many set (' . implode(', ', array_keys($placement_sources)) . '): exactly one location identifier is allowed.',
      },
      'target' => 'edit-location-placement',
    ];
    return $checks;
  }

  /**
   * Recursively collapse detail sections.
   */
  private function collapseDetailsElements(array &$element): void {
    foreach ($element as $key => &$child) {
      if (!is_array($child) || (is_string($key) && $key[0] === '#')) {
        continue;
      }
      if (($child['#type'] ?? NULL) === 'details') {
        $child['#open'] = FALSE;
      }
      $this->collapseDetailsElements($child);
    }
  }

  /**
   * Keep required storyline item fields first; collapse optional metadata.
   */
  private function organizeStorylineItemDefinitionForm(array &$definition): void {
    $required_first = [
      'item_id',
      'name',
      'description',
      'item_type',
      'level',
      'rarity',
      'storyline_id',
      'quest_association',
      'storyline_location_h3',
      'inventory_actor_id',
      'storage_object_id',
    ];

    $meta = [];
    $field_nodes = [];
    foreach ($definition as $key => $value) {
      if (is_string($key) && $key !== '' && $key[0] === '#') {
        $meta[$key] = $value;
        continue;
      }
      if (is_array($value)) {
        $field_nodes[$key] = $value;
      }
    }
    if ($field_nodes === []) {
      return;
    }

    $ordered_required = [];
    foreach ($required_first as $key) {
      if (array_key_exists($key, $field_nodes)) {
        $ordered_required[$key] = $field_nodes[$key];
        unset($field_nodes[$key]);
      }
    }

    if ($field_nodes === []) {
      $definition = $meta + $ordered_required;
      return;
    }

    $definition = $meta + $ordered_required + [
      'optional_metadata' => [
        '#type' => 'details',
        '#title' => $this->t('Optional metadata'),
        '#open' => FALSE,
        '#attributes' => ['class' => ['dc-item-optional-metadata']],
      ] + $field_nodes,
    ];
  }

  /**
   * Hide auto-managed metadata fields on storyline item editor surface.
   */
  private function lockStorylineItemMetadataFields(array &$definition): void {
    $locked = [
      'schema_version',
      'content_id',
      'storyline_id',
      'quest_association',
      'created_at',
      'updated_at',
      'room_id',
    ];
    foreach ($locked as $key) {
      if (isset($definition[$key]) && is_array($definition[$key])) {
        $definition[$key]['#access'] = FALSE;
      }
    }
    if (isset($definition['optional_metadata']) && is_array($definition['optional_metadata'])) {
      foreach ($locked as $key) {
        if (isset($definition['optional_metadata'][$key]) && is_array($definition['optional_metadata'][$key])) {
          $definition['optional_metadata'][$key]['#access'] = FALSE;
        }
      }
    }
  }

  /**
   * Resolves the storyline authoring draft payload and identifier for the editor link.
   *
   * @return array{draft_id: string, payload: array}
   *   The resolved draft id and payload, or an empty array when unavailable.
   */
  private function resolveStorylineDraft(array $context): array {
    if ($this->storylineDrafts === NULL) {
      return [];
    }
    $draft = NULL;
    $draft_id = trim((string) ($context['draft_id'] ?? $context['storyline_draft_id'] ?? ''));
    if ($draft_id !== '') {
      try {
        $draft = $this->storylineDrafts->getDraftForViewing($draft_id);
      }
      catch (\Throwable) {
        $draft = NULL;
      }
    }
    if (!is_array($draft)) {
      $template_id = trim((string) ($context['storyline_id'] ?? ''));
      if ($template_id !== '') {
        try {
          $draft = $this->storylineDrafts->findLatestDraftForTemplate($template_id);
        }
        catch (\Throwable) {
          $draft = NULL;
        }
      }
    }
    if (!is_array($draft)) {
      return [];
    }
    $payload = $draft['payload'] ?? NULL;
    $resolved_draft_id = trim((string) ($draft['draft_id'] ?? ''));
    if (!is_array($payload) || $resolved_draft_id === '') {
      return [];
    }
    return [
      'draft_id' => $resolved_draft_id,
      'payload' => $payload,
    ];
  }

  /**
   * Returns non-empty placement identifiers keyed by field name.
   */
  private static function storylineItemPlacementSources(array $payload): array {
    $sources = [];
    foreach ([
      'storyline_location_h3' => 'Tactical hex (R14)',
      'inventory_actor_id' => 'Carrying actor',
      'storage_object_id' => 'Storage container',
    ] as $field => $label) {
      if (trim((string) ($payload[$field] ?? '')) !== '') {
        $sources[$field] = $label;
      }
    }
    return $sources;
  }

  private static function placementSourceLabel(string $field): string {
    return match ($field) {
      'storyline_location_h3' => 'tactical hex location',
      'inventory_actor_id' => 'carrying actor',
      'storage_object_id' => 'storage container',
      default => $field,
    };
  }

  /**
   * Replaces free-text placement fields with guided, mutually exclusive selectors.
   */
  private function applyStorylineItemPlacementControls(array &$definition, array $payload, array $context, ?array $draft, array $submitted = []): void {
    $current_h3 = trim((string) ($submitted['storyline_location_h3'] ?? ''));
    if ($current_h3 === '') {
      $current_h3 = trim((string) ($payload['storyline_location_h3'] ?? $context['storyline_location_h3'] ?? $context['location_h3'] ?? ''));
    }
    $current_actor = trim((string) ($submitted['inventory_actor_id'] ?? ''));
    if ($current_actor === '') {
      $current_actor = trim((string) ($payload['inventory_actor_id'] ?? $context['inventory_actor_id'] ?? ''));
    }
    $current_container = trim((string) ($submitted['storage_object_id'] ?? ''));
    if ($current_container === '') {
      $current_container = trim((string) ($payload['storage_object_id'] ?? $context['storage_object_id'] ?? ''));
    }

    $attached_district_ids = $this->storylineAttachedDistrictIds($draft);
    $districts = $this->placementDistrictOptions($attached_district_ids);
    $district_filtered = $attached_district_ids !== NULL;
    $selected_district = trim((string) ($submitted['placement_district'] ?? ''));
    if ($selected_district !== '' && !isset($districts[$selected_district])) {
      $selected_district = '';
    }
    if ($selected_district === '' && $current_h3 !== '' && $this->dungeonEditor !== NULL) {
      $district_parent = H3SpatialHelper::h3CellParent(
        strtolower(trim($current_h3)),
        H3SpatialHelper::DISTRICT_RESOLUTION,
      );
      foreach ($this->dungeonEditor->districtLocationCatalog() as $district_row) {
        $district_id = trim((string) ($district_row['dungeon_id'] ?? ''));
        $district_h3 = trim((string) ($district_row['h3_cell'] ?? ''));
        if ($district_id !== '' && isset($districts[$district_id])
          && $district_h3 === $district_parent) {
          $selected_district = $district_id;
          break;
        }
      }
    }

    $actors = $this->draftActorOptions($draft, $current_actor);
    $containers = $this->draftContainerOptions($draft, $current_container);

    $resolved_draft_id = $this->resolvedStorylineDraftId
      ?? trim((string) ($context['draft_id'] ?? $context['storyline_draft_id'] ?? ''));
    $district_query = array_filter([
      'storyline_draft_id' => $resolved_draft_id,
      'item_id' => trim((string) ($payload['item_id'] ?? '')),
      'placement_mode' => 'storyline_location_h3',
    ], static fn($value) => is_string($value) && $value !== '');
    $district_edit_url = $selected_district !== ''
      ? Url::fromRoute('dungeoncrawler_content.dungeon_editor_edit', ['dungeon_id' => $selected_district], ['query' => $district_query])->toString()
      : Url::fromRoute('dungeoncrawler_content.dungeon_editor', [], ['query' => $district_query])->toString();
    $attached_district_links = [];
    foreach ($attached_district_ids ?? [] as $attached_district_id) {
      $attached_district_url = Url::fromRoute(
        'dungeoncrawler_content.dungeon_editor_edit',
        ['dungeon_id' => $attached_district_id],
        ['query' => $district_query],
      )->toString();
      $attached_district_label = $districts[$attached_district_id] ?? $attached_district_id;
      $attached_district_links[] = '<li><a href="' . Html::escape($attached_district_url) . '">'
        . Html::escape($attached_district_label) . '</a></li>';
    }
    $add_district_query = $resolved_draft_id !== '' ? ['storyline_draft_id' => $resolved_draft_id] : [];
    $add_district_url = Url::fromRoute('dungeoncrawler_content.world_management', [], ['query' => $add_district_query])->toString();
    $add_district_label = $attached_district_links !== []
      ? (string) $this->t('Add another district')
      : (string) $this->t('Add a district');
    $actors_url = Url::fromRoute('dungeoncrawler_content.analysis_explorer_actors')->toString();
    $items_url = Url::fromRoute('dungeoncrawler_content.analysis_explorer_items')->toString();

    $definition['placement_rule'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('Exactly one location field may be set: H3 tactical hex, carrying actor, or storage container.'),
      '#attributes' => [
        'id' => 'edit-location-placement',
        'class' => ['dc-placement-rule'],
      ],
      '#prefix' => '<section class="dc-item-location-section"><h2>Item location</h2>',
    ];

    $district_name = $selected_district !== '' && isset($districts[$selected_district])
      ? $districts[$selected_district]
      : ($district_filtered ? (string) $this->t('No district attached') : (string) $this->t('District not selected'));
    $district_h3 = '';
    if ($selected_district !== '' && $this->dungeonEditor !== NULL) {
      foreach ($this->dungeonEditor->districtLocationCatalog() as $district_row) {
        if (trim((string) ($district_row['dungeon_id'] ?? '')) === $selected_district) {
          $district_h3 = trim((string) ($district_row['h3_cell'] ?? $district_row['h3_anchor'] ?? ''));
          break;
        }
      }
    }
    $h3_display = $current_h3 !== ''
      ? 'H3 Tactical Hex (R14): ' . $current_h3
      : 'H3 Tactical Hex (R14): (Unplaced)';
    $district_display = 'H3 District (R10): ' . $district_name;
    if ($district_h3 !== '') {
      $district_display .= ' — ' . $district_h3;
    }
    $definition['placement_district'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => Markup::create(
        '<strong>' . Html::escape((string) $district_display) . '</strong>'
      ),
      '#attributes' => [
        'class' => ['dc-placement-readonly', 'dc-placement-readonly--district'],
        'data-placement-district-readonly' => '',
      ],
    ];

    $attached_district_markup = $attached_district_links !== []
      ? '<ul class="dc-attached-districts__list">' . implode('', $attached_district_links) . '</ul>'
      : '<div class="dc-attached-districts__empty">' . Html::escape((string) $this->t('No districts attached to this storyline.')) . '</div>';
    $definition['storyline_location_h3'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => Markup::create(
        '<strong>' . Html::escape((string) $h3_display) . '</strong><br>'
        . '<span>' . Html::escape((string) $this->t('In order to change this item’s tactical hex location, open the District Editor and use the right-click menu on a hex.')) . '</span><br>'
        . '<a class="btn btn-secondary btn-sm" href="' . Html::escape($district_edit_url) . '">' . Html::escape((string) $this->t('Open District Editor')) . '</a>'
        . '<div class="dc-attached-districts">'
        . '<div class="dc-attached-districts__label">' . Html::escape((string) $this->t('Districts attached to this storyline:')) . '</div>'
        . $attached_district_markup
        . '<div class="dc-attached-districts__actions"><a class="dc-attached-districts__add" href="' . Html::escape($add_district_url) . '">' . Html::escape($add_district_label) . '</a></div>'
        . '</div>'
      ),
      '#attributes' => [
        'class' => ['dc-placement-readonly', 'dc-placement-readonly--h3'],
        'data-placement-h3-readonly' => '',
      ],
    ];

    $definition['inventory_actor_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Carrying actor'),
      '#options' => $actors,
      '#empty_option' => $this->t('- No carrying actor -'),
      '#empty_value' => '',
      '#default_value' => $current_actor,
      '#description' => Markup::create(
        Html::escape((string) $this->t('Actors associated with this storyline.')) . ' '
        . '<a href="' . Html::escape($actors_url) . '">' . Html::escape((string) $this->t('Browse actors')) . '</a>'
      ),
      '#attributes' => ['data-placement-actor' => ''],
    ];

    $container_description = $containers === []
      ? $this->t('No container items are associated with this storyline yet. Add a chest, sack, or other container item to place the item inside one.')
      : $this->t('Container items associated with this storyline (chests, sacks, etc.).');
    $definition['storage_object_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Storage container'),
      '#options' => $containers,
      '#empty_option' => $this->t('- No storage container -'),
      '#empty_value' => '',
      '#default_value' => $current_container,
      '#description' => Markup::create(
        Html::escape((string) $container_description) . ' '
        . '<a href="' . Html::escape($items_url) . '">' . Html::escape((string) $this->t('Browse items')) . '</a>'
      ),
      '#attributes' => ['data-placement-container' => ''],
      '#suffix' => '</section>',
    ];

    $this->orderStorylineItemPlacementControls($definition);
  }

  /**
   * Moves placement selectors into the required-fields area before optional metadata.
   */
  private function orderStorylineItemPlacementControls(array &$definition): void {
    $placement_order = [
      'placement_rule',
      'placement_district',
      'storyline_location_h3',
      'inventory_actor_id',
      'storage_object_id',
    ];
    $reordered = [];
    $inserted = FALSE;
    foreach ($definition as $key => $value) {
      if (!$inserted && $key === 'storyline_location_h3') {
        foreach ($placement_order as $placement_key) {
          if (array_key_exists($placement_key, $definition)) {
            $reordered[$placement_key] = $definition[$placement_key];
          }
        }
        $inserted = TRUE;
        continue;
      }
      if (in_array($key, $placement_order, TRUE)) {
        continue;
      }
      $reordered[$key] = $value;
    }
    if (!$inserted) {
      $placement_nodes = [];
      foreach ($placement_order as $placement_key) {
        if (array_key_exists($placement_key, $definition)) {
          $placement_nodes[$placement_key] = $definition[$placement_key];
        }
      }
      if ($placement_nodes !== []) {
        $final = [];
        foreach ($reordered as $key => $value) {
          if ($key === 'optional_metadata') {
            $final += $placement_nodes;
          }
          $final[$key] = $value;
        }
        $reordered = $final + ($reordered === [] ? $placement_nodes : []);
      }
    }
    $definition = $reordered;
  }

  /**
   * Returns the district identifiers attached to the storyline draft.
   *
   * NULL means the draft could not be resolved, so callers keep the full
   * district catalog. An empty array means the storyline has no districts.
   */
  private function storylineAttachedDistrictIds(?array $draft): ?array {
    if ($draft === NULL) {
      return NULL;
    }
    $ids = [];
    $add = static function (mixed $value) use (&$ids): void {
      if (!is_scalar($value)) {
        return;
      }
      $id = trim((string) $value);
      if ($id !== '') {
        $ids[$id] = TRUE;
      }
    };

    foreach ((array) ($draft['objects']['dungeons']['generation_specs'] ?? []) as $spec) {
      if (is_array($spec)) {
        $add($spec['dungeon_id'] ?? '');
      }
    }

    foreach ((array) ($draft['objects']['rooms']['generation_specs'] ?? []) as $spec) {
      if (is_array($spec)) {
        $add($spec['dungeon_id'] ?? '');
      }
    }
    $scopes = [$draft];
    if (isset($draft['canonical_template']) && is_array($draft['canonical_template'])) {
      $scopes[] = $draft['canonical_template'];
    }
    foreach ($scopes as $scope) {
      $outline = $scope['metadata']['generated_outline'] ?? [];
      if (is_array($outline)) {
        $add($outline['entry_point']['primary_district_id'] ?? '');
        $add($outline['entry_point']['district_id'] ?? '');
        $add($outline['entry_dungeon']['district_id'] ?? '');
        foreach ((array) ($outline['dungeons'] ?? []) as $district) {
          if (is_array($district)) {
            $add($district['district_id'] ?? '');
          }
        }
      }
      $scopes_to_scan = [$scope];
      foreach ((array) ($scope['chapters'] ?? []) as $chapter) {
        if (!is_array($chapter)) {
          continue;
        }
        $scopes_to_scan[] = $chapter;
        foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
          if (is_array($scene)) {
            $scopes_to_scan[] = $scene;
          }
        }
      }
      foreach ($scopes_to_scan as $reference_scope) {
        foreach ((array) ($reference_scope['asset_references'] ?? []) as $reference) {
          if (!is_array($reference)) {
            continue;
          }
          $type = strtolower(trim((string) ($reference['asset_type'] ?? $reference['type'] ?? '')));
          if ($type === 'district') {
            $add($reference['asset_id'] ?? $reference['id'] ?? '');
          }
          $add($reference['link_data']['district_id'] ?? '');
        }
      }
    }
    return array_keys($ids);
  }

  /**
   * Builds district options, optionally filtered to storyline-attached ids.
   */
  private function placementDistrictOptions(?array $attached_ids = NULL): array {
    if ($this->dungeonEditor === NULL) {
      return [];
    }
    $allowed = $attached_ids === NULL ? NULL : array_fill_keys($attached_ids, TRUE);
    $options = [];
    try {
      foreach ($this->dungeonEditor->districtLocationCatalog() as $row) {
        $id = trim((string) ($row['dungeon_id'] ?? ''));
        if ($id === '' || ($allowed !== NULL && !isset($allowed[$id]))) {
          continue;
        }
        $name = trim((string) ($row['name'] ?? '')) ?: $id;
        $status = trim((string) ($row['status'] ?? ''));
        $options[$id] = $status !== '' ? $name . ' (' . $status . ')' : $name;
      }
    }
    catch (\Throwable) {
      return [];
    }
    return $options;
  }

  private function draftActorOptions(?array $draft, string $current): array {
    $options = [];
    $specs = $draft['objects']['actors']['generation_specs'] ?? [];
    if (is_array($specs)) {
      foreach ($specs as $spec) {
        if (!is_array($spec)) {
          continue;
        }
        $id = trim((string) ($spec['actor_id'] ?? $spec['contact_id'] ?? ''));
        if ($id === '') {
          continue;
        }
        $name = trim((string) ($spec['display_name'] ?? $spec['name'] ?? ''));
        $role = trim((string) ($spec['role'] ?? ''));
        $label = ($name !== '' ? $name : $id) . ($name !== '' ? ' (' . $id . ')' : '') . ($role !== '' ? ' — ' . $role : '');
        $options[$id] = $label;
      }
    }
    if ($current !== '' && !isset($options[$current])) {
      $options[$current] = $current . ' (not in current storyline actors)';
    }
    return $options;
  }

  private function draftContainerOptions(?array $draft, string $current): array {
    $options = [];
    $specs = $draft['objects']['items']['generation_specs'] ?? [];
    if (is_array($specs)) {
      foreach ($specs as $spec) {
        if (!is_array($spec)) {
          continue;
        }
        $id = trim((string) ($spec['item_id'] ?? ''));
        if ($id === '' || !$this->isContainerItemSpec($spec, $id)) {
          continue;
        }
        $name = trim((string) ($spec['name'] ?? $spec['display_name'] ?? $spec['title'] ?? ''));
        $options[$id] = $name !== '' && $name !== $id ? $name . ' (' . $id . ')' : $id;
      }
    }
    if ($current !== '' && !isset($options[$current])) {
      $options[$current] = $current . ' (not in current storyline containers)';
    }
    return $options;
  }

  private function isContainerItemSpec(array $spec, string $item_id): bool {
    if (!empty($spec['container_stats']) || !empty($spec['inventory_metadata']['container'])) {
      return TRUE;
    }
    if (!empty($spec['container_type']) || !empty($spec['inventory_metadata']['container_type'])) {
      return TRUE;
    }
    try {
      $canonical = $this->definitions->definitionPayload('item', $item_id);
    }
    catch (\Throwable) {
      $canonical = NULL;
    }
    if (is_array($canonical)) {
      if (!empty($canonical['container_stats']) || !empty($canonical['inventory_metadata']['container'])) {
        return TRUE;
      }
    }
    $name = strtolower(trim((string) ($spec['name'] ?? $spec['display_name'] ?? $spec['title'] ?? $canonical['name'] ?? '')));
    if ($name !== '') {
      foreach (['chest', 'sack', 'crate', 'barrel', 'pouch', 'backpack', 'satchel', 'bag', 'quiver', 'case'] as $needle) {
        if (str_contains($name, $needle)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Preserve locked metadata fields that are hidden from storyline item editor.
   */
  private function restoreLockedStorylineItemMetadata(array $payload, array $original, string $family): array {
    if (!$this->isStorylineItemEditorSurface($family) || $family !== 'item') {
      return $payload;
    }
    foreach ([
      'schema_version',
      'content_id',
      'storyline_id',
      'quest_association',
      'created_at',
      'updated_at',
      'room_id',
    ] as $key) {
      if (array_key_exists($key, $original)) {
        $payload[$key] = $original[$key];
      }
      else {
        unset($payload[$key]);
      }
    }
    return $payload;
  }

  /**
   * Generate a stable definition id candidate from the payload name.
   */
  private function generateDefinitionIdFromPayload(string $family, array $payload): string {
    $name_property = $this->definitions->nameProperty($family);
    $base = $this->sanitizeIdentifier((string) ($payload[$name_property] ?? ''));
    if ($base === '') {
      return '';
    }
    $candidate = $base;
    $suffix = 2;
    while ($this->definitions->currentVersion($family, $candidate) !== NULL) {
      $candidate = $base . '-' . $suffix;
      $suffix += 1;
    }
    return $candidate;
  }

  /**
   * Normalize text to the canonical slug-like identifier pattern.
   */
  private function sanitizeIdentifier(string $value): string {
    $value = trim(mb_strtolower($value));
    if ($value === '') {
      return '';
    }
    $normalized = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
    if (!is_string($normalized) || $normalized === '') {
      $normalized = $value;
    }
    $normalized = preg_replace('/[^a-z0-9]+/', '-', $normalized) ?? '';
    $normalized = trim($normalized, '-');
    $normalized = preg_replace('/-+/', '-', $normalized) ?? '';
    return $normalized;
  }

}
