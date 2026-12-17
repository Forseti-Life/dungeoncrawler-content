<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Storyline explorer page for canonical storyline analysis.
 *
 * Source-of-truth rule: validator checks are DB-authoritative via services;
 * JSON template files are analysis/reference material for fixing DB drift.
 */
class StorylineExplorerPageController extends ControllerBase {

  protected ?StorylineManagerService $storylineManager;

  protected ?ObjectiveTypeService $objectiveTypeService;

  public function __construct(?StorylineManagerService $storyline_manager = NULL, ?ObjectiveTypeService $objective_type_service = NULL) {
    $this->storylineManager = $storyline_manager;
    $this->objectiveTypeService = $objective_type_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $storyline_manager = $container->has('dungeoncrawler_content.storyline_manager')
      ? $container->get('dungeoncrawler_content.storyline_manager')
      : NULL;
    $objective_type_service = $container->has('dungeoncrawler_content.objective_type')
      ? $container->get('dungeoncrawler_content.objective_type')
      : NULL;

    return new static($storyline_manager, $objective_type_service);
  }

  /**
   * Render the storyline explorer.
   */
  public function index(Request $request): array {
    $templates = $this->loadStorylineTemplates();
    $selected_template_id = trim((string) $request->query->get('template_id', ''));
    if ($selected_template_id === '' && isset($templates[0]['template_id'])) {
      $selected_template_id = (string) $templates[0]['template_id'];
    }

    $all_canonical_quest_ids = $this->loadCanonicalQuestTemplateIds();
    $selected_template = $this->findTemplate($templates, $selected_template_id);
    $selected_template_data = is_array($selected_template['template_data'] ?? NULL) ? $selected_template['template_data'] : [];
    $linked_quest_template_ids = $this->collectTemplateQuestIds($selected_template_data);
    $unlinked_quest_template_ids = array_values(array_diff($all_canonical_quest_ids, $linked_quest_template_ids));
    sort($unlinked_quest_template_ids);
    $selected_quest_id = trim((string) $request->query->get('quest_id', ''));
    if ($selected_quest_id !== '' && !in_array($selected_quest_id, $all_canonical_quest_ids, TRUE)) {
      $selected_quest_id = '';
    }
    $selected_quest_linked = $selected_quest_id === '' || in_array($selected_quest_id, $linked_quest_template_ids, TRUE);

    $graph = $this->buildTemplateGraph($selected_template['template_data'] ?? []);
    $diagnostics = $this->collectValidationDiagnostics(
      $selected_template['template_data'] ?? [],
      $graph,
      $selected_quest_id
    );
    $diagram = $this->buildMermaidDiagram($graph['nodes'], $graph['edges']);
    $player_party_projection = $this->buildPlayerPartyHappyPath(
      $selected_template_id,
      $selected_template['template_data'] ?? [],
      $graph
    );

    $filters = $this->buildFilterSection(
      $templates,
      $selected_template_id,
      $linked_quest_template_ids,
      $unlinked_quest_template_ids,
      $selected_quest_id
    );
    $validator_top_status = $this->buildTopLevelValidatorStatusCard($diagnostics);
    $canonical_storylines = $this->buildCanonicalStorylinesTable(
      $templates,
      $selected_template_id
    );
    $validator = $this->buildValidationSummaryCard(
      $selected_template_id,
      $selected_template['template_data'] ?? [],
      $graph,
      $selected_quest_id,
      $selected_quest_linked,
      $diagnostics
    );
    $flow = $this->buildCanonicalProcessFlowTable($selected_template_id, $selected_template['template_data'] ?? []);
    $trace = $this->buildStorylineTraceAccordion($selected_template_id, $selected_template['template_data'] ?? []);

    $graph_section = [
      '#type' => 'container',
      '#attributes' => ['class' => ['card', 'mb-4']],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card-body']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#attributes' => ['class' => ['h5', 'mb-3']],
          '#value' => (string) $this->t('Canonical Storyline Graph (@template)', ['@template' => $selected_template_id ?: 'none']),
        ],
        'diagram' => [
          '#markup' => '<div class="world-game-flow__mermaid-shell"><div class="world-game-flow__mermaid" data-mermaid-diagram>'
            . Html::escape($diagram)
            . '</div></div>',
        ],
      ],
    ];
    $player_party_graph = $this->buildPlayerPartyPerspectiveCard(
      $selected_template_id,
      $player_party_projection
    );
    $happy_path = $this->buildHappyPathStoryCard(
      $selected_template_id,
      $player_party_projection
    );

    return [
      '#theme' => 'storyline_explorer_page',
      '#selected_template_id' => $selected_template_id,
      '#selected_template_name' => (string) (
        $selected_template['name']
        ?? ($selected_template_id !== '' ? $selected_template_id : $this->t('Select a storyline'))
      ),
      '#metrics' => [
        ['value' => strtoupper((string) ($diagnostics['validator_status'] ?? 'unavailable')), 'label' => (string) $this->t('Validator')],
        ['value' => count($graph['nodes']), 'label' => (string) $this->t('Canonical nodes')],
        ['value' => count($graph['edges']), 'label' => (string) $this->t('Canonical edges')],
        ['value' => count($linked_quest_template_ids), 'label' => (string) $this->t('Linked quests')],
      ],
      '#filters' => $filters,
      '#validator_top_status' => $validator_top_status,
      '#validator' => $validator,
      '#flow' => $flow,
      '#trace' => $trace,
      '#graph' => $graph_section,
      '#player_party_graph' => $player_party_graph,
      '#happy_path' => $happy_path,
      '#canonical_storylines' => $canonical_storylines,
      '#nodes' => $this->buildNodesTable($graph['nodes'], (string) $this->t('Canonical Nodes')),
      '#edges' => $this->buildEdgesTable($graph['edges'], (string) $this->t('Canonical Edges')),
      '#storylines_url' => Url::fromRoute('dungeoncrawler_content.storyline_management')->toString(),
      '#builder_url' => Url::fromRoute('dungeoncrawler_content.gm_storyline_builder')->toString(),
      '#editor_suite_url' => Url::fromRoute('dungeoncrawler_content.editor_suite')->toString(),
      '#attached' => [
        'library' => [
          'dungeoncrawler_content/storyline-explorer',
        ],
      ],
      '#cache' => [
        'max-age' => 0,
        'contexts' => ['user', 'url.query_args'],
      ],
    ];
  }

  /**
   * Load storyline templates from DB-authoritative storage.
   *
   * @return array<int, array<string, mixed>>
   *   Template rows.
   */
  protected function loadStorylineTemplates(): array {
    if (!($this->storylineManager instanceof StorylineManagerService)) {
      throw new \RuntimeException(
        'Storyline explorer requires StorylineManagerService to load canonical storyline templates from DB storage.'
      );
    }

    $canonical_templates = $this->storylineManager->listTemplates();
    $templates = [];
    foreach ($canonical_templates as $row) {
      if (!is_array($row)) {
        continue;
      }
      $template_id = trim((string) ($row['template_id'] ?? ''));
      if ($template_id === '') {
        continue;
      }
      $templates[] = [
        'template_id' => $template_id,
        'name' => (string) ($row['name'] ?? $template_id),
        'template_data' => is_array($row['template_data'] ?? NULL) ? $row['template_data'] : [],
      ];
    }

    usort($templates, static fn(array $a, array $b): int => strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
    return $templates;
  }

  /**
   * Locate the selected template row.
   */
  protected function findTemplate(array $templates, string $template_id): array {
    foreach ($templates as $template) {
      if ((string) ($template['template_id'] ?? '') === $template_id) {
        return is_array($template) ? $template : [];
      }
    }
    return [];
  }

  /**
   * Build query-link filters for canonical template selection.
   */
  protected function buildFilterSection(
    array $templates,
    string $selected_template_id,
    array $linked_quest_template_ids = [],
    array $unlinked_quest_template_ids = [],
    string $selected_quest_id = ''
  ): array {
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['row', 'g-3', 'mb-4']],
    ];

    $template_options = $this->buildTemplateSelectorOptions($templates);
    $quest_options = $this->buildQuestSelectorOptions($linked_quest_template_ids, $unlinked_quest_template_ids);
    $form_action = Html::escape($this->buildExplorerUrl(''));
    $template_options_markup = $this->renderSelectOptionsMarkup($template_options, $selected_template_id);
    $quest_options_markup = $this->renderSelectOptionsMarkup($quest_options, $selected_quest_id);

    $build['templates'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['col-lg-12']],
      'card' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card', 'h-100']],
        'body' => [
          '#type' => 'container',
          '#attributes' => ['class' => ['card-body']],
          'title' => [
            '#type' => 'html_tag',
            '#tag' => 'h2',
            '#attributes' => ['class' => ['h6', 'mb-3']],
            '#value' => (string) $this->t('Template selector'),
          ],
          'selectors' => [
            '#markup' => Markup::create(
              '<form method="get" action="' . $form_action . '">' .
              '<div class="row g-3 align-items-end">' .
              '<div class="col-md-6">' .
              '<label for="storyline-template-selector" class="form-label">' . Html::escape((string) $this->t('Storyline template')) . '</label>' .
              '<select id="storyline-template-selector" name="template_id" class="form-select">' .
              $template_options_markup .
              '</select>' .
              '</div>' .
              '<div class="col-md-6">' .
              '<label for="storyline-quest-selector" class="form-label">' . Html::escape((string) $this->t('Quest template scope')) . '</label>' .
              '<select id="storyline-quest-selector" name="quest_id" class="form-select">' .
              $quest_options_markup .
              '</select>' .
              '</div>' .
              '<div class="col-12">' .
              '<button type="submit" class="btn btn-primary">' . Html::escape((string) $this->t('Apply selectors')) . '</button>' .
              '</div>' .
              '</div>' .
              '</form>'
            ),
          ],
        ],
      ],
    ];

    return $build;
  }

  /**
   * Build a URL to this explorer route with optional template selector.
   */
  protected function buildExplorerUrl(string $template_id, string $quest_id = ''): string {
    $query = [];
    if ($template_id !== '') {
      $query['template_id'] = $template_id;
    }
    if ($quest_id !== '') {
      $query['quest_id'] = $quest_id;
    }
    return Url::fromRoute('dungeoncrawler_content.storyline_explorer', [], ['query' => $query])->toString();
  }

  /**
   * Build selector options for storyline templates.
   *
   * @return array<string, string>
   *   Template id => label options.
   */
  protected function buildTemplateSelectorOptions(array $templates): array {
    $options = [];
    foreach ($templates as $template) {
      if (!is_array($template)) {
        continue;
      }
      $template_id = trim((string) ($template['template_id'] ?? ''));
      if ($template_id === '') {
        continue;
      }
      $options[$template_id] = trim((string) ($template['name'] ?? $template_id));
    }
    return $options;
  }

  /**
   * Build grouped selector options for linked and unlinked canonical quests.
   *
   * @return array<string, string|array<string, string>>
   *   Select options with optgroups.
   */
  protected function buildQuestSelectorOptions(array $linked_quest_template_ids, array $unlinked_quest_template_ids): array {
    $linked_ids = array_values(array_filter(
      array_map(static fn($value): string => trim((string) $value), $linked_quest_template_ids),
      static fn(string $quest_id): bool => $quest_id !== ''
    ));
    sort($linked_ids);
    $unlinked_ids = array_values(array_filter(
      array_map(static fn($value): string => trim((string) $value), $unlinked_quest_template_ids),
      static fn(string $quest_id): bool => $quest_id !== ''
    ));
    sort($unlinked_ids);

    $options = [
      '' => (string) $this->t('All linked quests'),
    ];

    if ($linked_ids !== []) {
      $options[(string) $this->t('Linked to selected storyline')] = array_combine($linked_ids, $linked_ids) ?: [];
    }
    if ($unlinked_ids !== []) {
      $options[(string) $this->t('Unlinked canonical library quests')] = array_combine($unlinked_ids, $unlinked_ids) ?: [];
    }

    return $options;
  }

  /**
   * Render scalar/grouped <option> and <optgroup> markup for a select control.
   */
  protected function renderSelectOptionsMarkup(array $options, string $selected_value): string {
    $selected_value = (string) $selected_value;
    $markup = '';
    foreach ($options as $value => $label) {
      if (is_array($label)) {
        $markup .= '<optgroup label="' . Html::escape((string) $value) . '">';
        foreach ($label as $nested_value => $nested_label) {
          $is_selected = (string) $nested_value === $selected_value ? ' selected' : '';
          $markup .= '<option value="' . Html::escape((string) $nested_value) . '"' . $is_selected . '>'
            . Html::escape((string) $nested_label)
            . '</option>';
        }
        $markup .= '</optgroup>';
        continue;
      }

      $is_selected = (string) $value === $selected_value ? ' selected' : '';
      $markup .= '<option value="' . Html::escape((string) $value) . '"' . $is_selected . '>'
        . Html::escape((string) $label)
        . '</option>';
    }
    return $markup;
  }

  /**
   * Load canonical quest template ids from DB-authoritative storage.
   *
   * @return array<int, string>
   *   Sorted quest template ids.
   */
  protected function loadCanonicalQuestTemplateIds(): array {
    if (!($this->storylineManager instanceof StorylineManagerService)) {
      throw new \RuntimeException(
        'Storyline explorer requires StorylineManagerService to load canonical quest template ids from DB storage.'
      );
    }

    return $this->storylineManager->listCanonicalQuestTemplateIds();
  }

  /**
   * Build graph nodes/edges from template_data.
   *
   * @return array{
   *   nodes: array<string, array{type: string, label: string}>,
   *   edges: array<int, array{from: string, to: string, relation: string}>
   * }
   *   Graph payload.
   */
  protected function buildTemplateGraph(array $template_data): array {
    $nodes = [];
    $edges = [];
    $quest_context_map = [];

    $storyline_id = 'storyline:' . trim((string) ($template_data['template_id'] ?? 'unknown'));
    $nodes[$storyline_id] = [
      'type' => 'storyline',
      'label' => (string) ($template_data['name'] ?? $storyline_id),
    ];

    foreach (($template_data['chapters'] ?? []) as $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      $chapter_id = 'chapter:' . trim((string) ($chapter['chapter_id'] ?? ''));
      if ($chapter_id === 'chapter:') {
        continue;
      }
      $nodes[$chapter_id] = ['type' => 'chapter', 'label' => (string) ($chapter['name'] ?? $chapter_id)];
      $edges[] = ['from' => $storyline_id, 'to' => $chapter_id, 'relation' => 'has_chapter'];

      foreach (($chapter['scenes'] ?? []) as $scene) {
        if (!is_array($scene)) {
          continue;
        }
        $scene_id = 'scene:' . trim((string) ($scene['scene_id'] ?? ''));
        if ($scene_id === 'scene:') {
          continue;
        }
        $nodes[$scene_id] = ['type' => 'scene', 'label' => (string) ($scene['name'] ?? $scene_id)];
        $edges[] = ['from' => $chapter_id, 'to' => $scene_id, 'relation' => 'has_scene'];

        foreach (($scene['quest_ids'] ?? []) as $quest_id_value) {
          $quest_template_id = trim((string) $quest_id_value);
          $quest_id = 'quest:' . $quest_template_id;
          if ($quest_id === 'quest:') {
            continue;
          }
          $nodes[$quest_id] = ['type' => 'quest', 'label' => str_replace('quest:', '', $quest_id)];
          $edges[] = ['from' => $scene_id, 'to' => $quest_id, 'relation' => 'has_quest'];
          $quest_context_map[$quest_template_id] = [
            'chapter_id' => trim((string) ($chapter['chapter_id'] ?? '')),
            'scene_id' => trim((string) ($scene['scene_id'] ?? '')),
          ];
        }
      }
    }

    foreach (($template_data['contacts'] ?? []) as $contact) {
      if (!is_array($contact)) {
        continue;
      }
      $contact_id = 'contact:' . trim((string) ($contact['contact_id'] ?? ''));
      $entity_id = trim((string) ($contact['entity_id'] ?? ''));
      if ($contact_id === 'contact:') {
        continue;
      }
      $nodes[$contact_id] = ['type' => 'contact', 'label' => (string) ($contact['display_name'] ?? $contact_id)];
      $edges[] = ['from' => $storyline_id, 'to' => $contact_id, 'relation' => 'has_contact'];
      if ($entity_id !== '') {
        $entity_node = 'entity:' . $entity_id;
        $nodes[$entity_node] = ['type' => (string) ($contact['entity_type'] ?? 'entity'), 'label' => $entity_id];
        $edges[] = ['from' => $contact_id, 'to' => $entity_node, 'relation' => 'entity_ref'];
      }
      foreach (($contact['introduces_to'] ?? []) as $introduced) {
        if (!is_array($introduced)) {
          continue;
        }
        $introduced_id = trim((string) ($introduced['entity_id'] ?? ''));
        if ($introduced_id === '') {
          continue;
        }
        $introduced_node = 'entity:' . $introduced_id;
        $nodes[$introduced_node] = [
          'type' => (string) ($introduced['entity_type'] ?? 'entity'),
          'label' => (string) ($introduced['display_name'] ?? $introduced_id),
        ];
        $edges[] = [
          'from' => $contact_id,
          'to' => $introduced_node,
          'relation' => (string) ($introduced['relationship_type'] ?? 'introduces_to'),
        ];
      }
    }

    foreach (($template_data['asset_references'] ?? []) as $reference) {
      if (!is_array($reference)) {
        continue;
      }
      $asset_id = trim((string) ($reference['asset_id'] ?? ''));
      $asset_type = trim((string) ($reference['asset_type'] ?? 'asset'));
      if ($asset_id === '') {
        continue;
      }
      $asset_node = $asset_type . ':' . $asset_id;
      $nodes[$asset_node] = ['type' => $asset_type, 'label' => $asset_id];
      $edges[] = [
        'from' => $storyline_id,
        'to' => $asset_node,
        'relation' => 'asset_' . trim((string) ($reference['asset_role'] ?? 'linked')),
      ];
    }

    $this->enrichGraphWithQuestObjectiveDetails($nodes, $edges, $quest_context_map);

    return [
      'nodes' => $nodes,
      'edges' => $edges,
    ];
  }

  /**
   * Enrich graph with DB-authoritative objective/action/location/trigger nodes.
   */
  protected function enrichGraphWithQuestObjectiveDetails(array &$nodes, array &$edges, array $quest_context_map): void {
    if (!($this->storylineManager instanceof StorylineManagerService)) {
      return;
    }

    foreach ($quest_context_map as $quest_id => $quest_meta) {
      $quest_id = trim((string) $quest_id);
      if ($quest_id === '') {
        continue;
      }
      $quest_node_id = 'quest:' . $quest_id;
      if (!isset($nodes[$quest_node_id])) {
        continue;
      }

      try {
        $objective_phases = $this->storylineManager->getCanonicalQuestTemplateObjectivePhases($quest_id);
      }
      catch (\Throwable) {
        continue;
      }

      if (!is_array($objective_phases) || $objective_phases === []) {
        continue;
      }

      foreach (array_values($objective_phases) as $phase_index => $phase) {
        if (!is_array($phase)) {
          continue;
        }
        $objectives = array_values(array_filter(is_array($phase['objectives'] ?? NULL) ? $phase['objectives'] : [], 'is_array'));
        foreach ($objectives as $objective_index => $objective) {
          $objective_label = trim((string) ($objective['objective_id'] ?? ''));
          if ($objective_label === '') {
            $objective_label = 'phase-' . ($phase_index + 1) . '-objective-' . ($objective_index + 1);
          }

          $objective_node_id = 'objective:' . $quest_id . ':' . $objective_label;
          if (isset($nodes[$objective_node_id])) {
            $objective_node_id .= '-' . ($phase_index + 1) . '-' . ($objective_index + 1);
          }
          $nodes[$objective_node_id] = [
            'type' => 'objective',
            'label' => $objective_label,
          ];
          $edges[] = [
            'from' => $quest_node_id,
            'to' => $objective_node_id,
            'relation' => 'has_objective',
          ];

          $action = $this->resolveObjectiveAction($objective);
          $location = $this->resolveObjectiveLocation($objective, is_array($quest_meta) ? $quest_meta : []);
          $completion_trigger = $this->resolveObjectiveCompletionTrigger($objective);

          $action_node_id = $objective_node_id . ':action';
          $nodes[$action_node_id] = ['type' => 'objective_action', 'label' => $action];
          $edges[] = ['from' => $objective_node_id, 'to' => $action_node_id, 'relation' => 'objective_action'];

          $location_node_id = $objective_node_id . ':location';
          $nodes[$location_node_id] = ['type' => 'objective_location', 'label' => $location];
          $edges[] = ['from' => $objective_node_id, 'to' => $location_node_id, 'relation' => 'objective_location'];

          $trigger_node_id = $objective_node_id . ':completion-trigger';
          $nodes[$trigger_node_id] = ['type' => 'objective_completion_trigger', 'label' => $completion_trigger];
          $edges[] = ['from' => $objective_node_id, 'to' => $trigger_node_id, 'relation' => 'objective_completion_trigger'];
        }
      }
    }
  }

  /**
   * Build a player-party path from canonical storyline + objective data only.
   *
   * @param array{
   *   nodes?: array<string, array{type: string, label: string}>,
   *   edges?: array<int, array{from: string, to: string, relation: string}>
   * } $graph
   *   Canonical graph payload.
   *
   * @return array{
   *   diagram: string,
   *   steps: array<int, array{
   *     title: string,
   *     detail: string,
   *     touches: array<int, string>,
   *     progression_gate: string,
   *     how_to_trigger: string,
   *     location: string,
   *     actors: string
   *   }>,
   *   coverage: array{touched: int, total: int, missing: array<int, string>},
   *   node_map: array<string, array{type: string, label: string}>
   * }
   *   Player-party projection payload.
   */
  protected function buildPlayerPartyHappyPath(string $selected_template_id, array $template_data, array $graph): array {
    $nodes = is_array($graph['nodes'] ?? NULL) ? $graph['nodes'] : [];
    $steps = [];
    $touched = [];

    $add_step = function (
      string $title,
      string $detail,
      array $touches = [],
      string $progression_gate = '',
      string $how_to_trigger = '',
      string $location = '',
      string $actors = ''
    ) use (&$steps, &$touched, $nodes): void {
      $normalized_touches = [];
      foreach ($touches as $node_id) {
        $node_id = trim((string) $node_id);
        if ($node_id === '' || !isset($nodes[$node_id])) {
          continue;
        }
        $normalized_touches[] = $node_id;
        $touched[$node_id] = TRUE;
      }

      $steps[] = [
        'title' => $title,
        'detail' => $detail,
        'touches' => array_values(array_unique($normalized_touches)),
        'progression_gate' => $progression_gate,
        'how_to_trigger' => $how_to_trigger,
        'location' => $location,
        'actors' => $actors,
      ];
    };

    $template_id = trim((string) ($template_data['template_id'] ?? $selected_template_id));
    $storyline_node = 'storyline:' . ($template_id !== '' ? $template_id : 'unknown');
    $contacts = array_values(array_filter(is_array($template_data['contacts'] ?? NULL) ? $template_data['contacts'] : [], 'is_array'));
    $asset_references = array_values(array_filter(is_array($template_data['asset_references'] ?? NULL) ? $template_data['asset_references'] : [], 'is_array'));

    $contact_id_by_entity = [];
    foreach ($contacts as $contact) {
      $entity_id = trim((string) ($contact['entity_id'] ?? ''));
      $contact_id = trim((string) ($contact['contact_id'] ?? ''));
      if ($entity_id !== '' && $contact_id !== '') {
        $contact_id_by_entity[$entity_id] = $contact_id;
      }
    }

    $entry_point = is_array($template_data['metadata']['generated_outline']['entry_point'] ?? NULL)
      ? $template_data['metadata']['generated_outline']['entry_point']
      : [];

    if ($entry_point !== []) {
      $primary_quest_giver_id = trim((string) ($entry_point['primary_quest_giver_id'] ?? ''));
      $broker_id = trim((string) ($entry_point['broker_id'] ?? ''));
      $primary_dungeon_id = trim((string) ($entry_point['primary_dungeon_id'] ?? ''));
      $primary_location_id = trim((string) ($entry_point['primary_location_id'] ?? ''));
      $primary_chapter_id = trim((string) ($entry_point['primary_chapter_id'] ?? ''));
      $primary_scene_id = trim((string) ($entry_point['primary_scene_id'] ?? ''));
      $entry_how_to_trigger = trim((string) ($entry_point['how_to_trigger'] ?? $entry_point['introduction_path'] ?? ''));
      $entry_progression_gate = trim((string) ($entry_point['progression_gate'] ?? ''));

      $entry_touches = [];
      if (isset($nodes[$storyline_node])) {
        $entry_touches[] = $storyline_node;
      }
      foreach ([
        $primary_dungeon_id !== '' ? 'dungeon:' . $primary_dungeon_id : '',
        $primary_location_id !== '' ? 'room:' . $primary_location_id : '',
        $primary_location_id !== '' ? 'location:' . $primary_location_id : '',
        $primary_chapter_id !== '' ? 'chapter:' . $primary_chapter_id : '',
        $primary_scene_id !== '' ? 'scene:' . $primary_scene_id : '',
      ] as $entry_node_id) {
        if ($entry_node_id !== '' && isset($nodes[$entry_node_id])) {
          $entry_touches[] = $entry_node_id;
        }
      }
      foreach ([$primary_quest_giver_id, $broker_id] as $entity_id) {
        if ($entity_id === '') {
          continue;
        }
        $contact_id = $contact_id_by_entity[$entity_id] ?? '';
        if ($contact_id !== '' && isset($nodes['contact:' . $contact_id])) {
          $entry_touches[] = 'contact:' . $contact_id;
        }
        if (isset($nodes['entity:' . $entity_id])) {
          $entry_touches[] = 'entity:' . $entity_id;
        }
      }

      $entry_location = array_values(array_filter([
        $primary_dungeon_id,
        $primary_location_id,
        $primary_chapter_id,
        $primary_scene_id,
      ], static fn(string $value): bool => trim($value) !== ''));
      $entry_actors = array_values(array_filter([
        $primary_quest_giver_id,
        $broker_id,
      ], static fn(string $value): bool => trim($value) !== ''));

      $add_step(
        'Entry point',
        trim((string) ($entry_point['detail_summary'] ?? '')),
        $entry_touches,
        $entry_progression_gate,
        $entry_how_to_trigger,
        $entry_location !== [] ? implode(' / ', array_values(array_unique($entry_location))) : '',
        $entry_actors !== [] ? implode(', ', array_values(array_unique($entry_actors))) : ''
      );
    }
    elseif (isset($nodes[$storyline_node])) {
      $add_step(
        'Storyline',
        trim((string) ($template_data['name'] ?? $template_id)),
        [$storyline_node]
      );
    }

    $chapters = array_values(array_filter(is_array($template_data['chapters'] ?? NULL) ? $template_data['chapters'] : [], 'is_array'));
    foreach ($chapters as $chapter) {
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      $scenes = array_values(array_filter(is_array($chapter['scenes'] ?? NULL) ? $chapter['scenes'] : [], 'is_array'));
      foreach ($scenes as $scene) {
        $scene_id = trim((string) ($scene['scene_id'] ?? ''));
        $scene_summary = trim((string) ($scene['summary'] ?? ''));
        $quest_ids = array_values(array_filter(array_map('strval', is_array($scene['quest_ids'] ?? NULL) ? $scene['quest_ids'] : []), static fn(string $id): bool => trim($id) !== ''));
        $scene_how_to_trigger = trim((string) ($scene['how_to_trigger'] ?? $scene['player_trigger'] ?? ''));
        $scene_progression_gate = trim((string) ($scene['progression_gate'] ?? ''));
        if ($scene_progression_gate === '' && $quest_ids !== []) {
          $scene_progression_gate = implode(', ', $quest_ids);
        }

        $scene_touches = [];
        foreach ([
          $chapter_id !== '' ? 'chapter:' . $chapter_id : '',
          $scene_id !== '' ? 'scene:' . $scene_id : '',
          $scene_id !== '' ? 'location:' . $scene_id : '',
          $scene_id !== '' ? 'room:' . $scene_id : '',
        ] as $scene_node_id) {
          if ($scene_node_id !== '' && isset($nodes[$scene_node_id])) {
            $scene_touches[] = $scene_node_id;
          }
        }
        foreach ($quest_ids as $quest_id) {
          if (isset($nodes['quest:' . $quest_id])) {
            $scene_touches[] = 'quest:' . $quest_id;
          }
        }

        $scene_actor_ids = [];
        foreach ($contacts as $contact) {
          $entity_id = trim((string) ($contact['entity_id'] ?? ''));
          $relationship_state = is_array($contact['relationship_state'] ?? NULL) ? $contact['relationship_state'] : [];
          $contact_chapter_id = trim((string) ($relationship_state['chapter_id'] ?? ''));
          $contact_scene_id = trim((string) ($relationship_state['scene_id'] ?? ''));
          if (
            $entity_id !== ''
            && (($contact_chapter_id !== '' && $contact_chapter_id === $chapter_id) || ($contact_scene_id !== '' && $contact_scene_id === $scene_id))
          ) {
            $scene_actor_ids[$entity_id] = TRUE;
          }
        }
        foreach ($asset_references as $asset_reference) {
          $asset_type = trim((string) ($asset_reference['asset_type'] ?? ''));
          $asset_id = trim((string) ($asset_reference['asset_id'] ?? ''));
          $asset_chapter_id = trim((string) ($asset_reference['chapter_id'] ?? ''));
          $asset_scene_id = trim((string) ($asset_reference['scene_id'] ?? ''));
          if (
            $asset_id !== ''
            && in_array($asset_type, ['npc', 'hazard', 'creature', 'character', 'character_group', 'campaign_npc', 'npc_template'], TRUE)
            && (($asset_chapter_id !== '' && $asset_chapter_id === $chapter_id) || ($asset_scene_id !== '' && $asset_scene_id === $scene_id))
          ) {
            $scene_actor_ids[$asset_id] = TRUE;
          }
        }

        $scene_location = implode(' / ', array_values(array_filter([$chapter_id, $scene_id], static fn(string $value): bool => trim($value) !== '')));
        $add_step(
          'Scene: ' . $scene_id,
          $scene_summary,
          $scene_touches,
          $scene_progression_gate,
          $scene_how_to_trigger,
          $scene_location,
          implode(', ', array_keys($scene_actor_ids))
        );

        foreach ($quest_ids as $quest_id) {
          $quest_meta = [
            'chapter_id' => $chapter_id,
            'scene_id' => $scene_id,
          ];
          $objective_phases = NULL;
          if ($this->storylineManager instanceof StorylineManagerService) {
            try {
              $objective_phases = $this->storylineManager->getCanonicalQuestTemplateObjectivePhases($quest_id);
            }
            catch (\Throwable) {
              $objective_phases = NULL;
            }
          }

          $quest_touches = [];
          if (isset($nodes['quest:' . $quest_id])) {
            $quest_touches[] = 'quest:' . $quest_id;
          }
          $quest_objective_ids = [];
          $quest_action_details = [];
          $quest_how_triggers = [];
          $quest_completion_gates = [];
          $quest_actor_ids = [];

          if (is_array($objective_phases) && $objective_phases !== []) {
            foreach (array_values($objective_phases) as $phase_index => $phase) {
              if (!is_array($phase)) {
                continue;
              }
              $objectives = array_values(array_filter(is_array($phase['objectives'] ?? NULL) ? $phase['objectives'] : [], 'is_array'));
              foreach ($objectives as $objective_index => $objective) {
                $objective_id = trim((string) ($objective['objective_id'] ?? ''));
                if ($objective_id === '') {
                  $objective_id = 'phase-' . ($phase_index + 1) . '-objective-' . ($objective_index + 1);
                }
                $quest_objective_ids[$objective_id] = TRUE;

                $objective_node_id = 'objective:' . $quest_id . ':' . $objective_id;
                if (!isset($nodes[$objective_node_id])) {
                  $candidate = $objective_node_id . '-' . ($phase_index + 1) . '-' . ($objective_index + 1);
                  if (isset($nodes[$candidate])) {
                    $objective_node_id = $candidate;
                  }
                }
                if (isset($nodes[$objective_node_id])) {
                  $quest_touches[] = $objective_node_id;
                }

                $objective_action = $this->resolveObjectiveAction($objective);
                $objective_completion_gate = $this->resolveObjectiveCompletionTrigger($objective);
                $objective_how_to_trigger = $this->resolveObjectiveHowToTrigger($objective, $quest_meta);

                $objective_location_values = [];
                foreach (['location_id', 'destination_id', 'location', 'destination'] as $location_field) {
                  $location_value = trim((string) ($objective[$location_field] ?? ''));
                  if ($location_value !== '') {
                    $objective_location_values[$location_value] = TRUE;
                  }
                }
                if ($objective_location_values === []) {
                  foreach (array_values(array_filter([$chapter_id, $scene_id], static fn(string $value): bool => trim($value) !== '')) as $fallback_location) {
                    $objective_location_values[$fallback_location] = TRUE;
                  }
                }

                $objective_actor_ids = [];
                $objective_actor_touches = [];
                foreach (['target', 'npc_id', 'npc_ref'] as $actor_field) {
                  $actor_value = trim((string) ($objective[$actor_field] ?? ''));
                  if ($actor_value === '') {
                    continue;
                  }
                  $resolved_as_actor = FALSE;
                  foreach (['contact', 'entity', 'campaign_npc', 'npc_template', 'npc', 'hazard', 'creature', 'character', 'character_group'] as $actor_prefix) {
                    $actor_node_id = $actor_prefix . ':' . $actor_value;
                    if (!isset($nodes[$actor_node_id])) {
                      continue;
                    }
                    $objective_actor_touches[] = $actor_node_id;
                    $resolved_as_actor = TRUE;
                  }
                  if ($resolved_as_actor || $actor_field !== 'target') {
                    $objective_actor_ids[$actor_value] = TRUE;
                    $quest_actor_ids[$actor_value] = TRUE;
                  }
                }

                if ($objective_action !== '') {
                  $quest_action_details[] = $objective_action;
                }
                if ($objective_how_to_trigger !== '') {
                  $quest_how_triggers[] = $objective_id . ': ' . $objective_how_to_trigger;
                }
                if ($objective_completion_gate !== '') {
                  $quest_completion_gates[] = $objective_id . ': ' . $objective_completion_gate;
                }

                $add_step(
                  'Objective: ' . $objective_id,
                  $objective_action,
                  [
                    $objective_node_id,
                    $objective_node_id . ':action',
                    $objective_node_id . ':location',
                    $objective_node_id . ':completion-trigger',
                    ...$objective_actor_touches,
                  ],
                  $objective_completion_gate,
                  $objective_how_to_trigger,
                  implode(', ', array_keys($objective_location_values)),
                  implode(', ', array_keys($objective_actor_ids))
                );
              }
            }
          }

          $quest_location = implode(' / ', array_values(array_filter([$chapter_id, $scene_id], static fn(string $value): bool => trim($value) !== '')));
          $quest_detail = implode(' | ', array_values(array_unique(array_filter(array_map('strval', $quest_action_details), static fn(string $detail): bool => trim($detail) !== ''))));
          $quest_how_to_trigger = implode(' ; ', array_values(array_unique(array_filter(array_map('strval', $quest_how_triggers), static fn(string $detail): bool => trim($detail) !== ''))));
          $quest_progression_gate = implode(' ; ', array_values(array_unique(array_filter(array_map('strval', $quest_completion_gates), static fn(string $detail): bool => trim($detail) !== ''))));
          if ($quest_progression_gate === '' && $quest_objective_ids !== []) {
            $quest_progression_gate = 'Complete objectives: ' . implode(', ', array_keys($quest_objective_ids));
          }
          $add_step(
            'Quest: ' . $quest_id,
            $quest_detail,
            $quest_touches,
            $quest_progression_gate,
            $quest_how_to_trigger,
            $quest_location,
            implode(', ', array_keys($quest_actor_ids))
          );
        }
      }
    }

    foreach ($contacts as $contact) {
      $contact_id = trim((string) ($contact['contact_id'] ?? ''));
      $entity_id = trim((string) ($contact['entity_id'] ?? ''));
      if ($contact_id === '') {
        continue;
      }

      $contact_touches = [];
      if (isset($nodes['contact:' . $contact_id])) {
        $contact_touches[] = 'contact:' . $contact_id;
      }
      if ($entity_id !== '' && isset($nodes['entity:' . $entity_id])) {
        $contact_touches[] = 'entity:' . $entity_id;
      }

      $relationship_state = is_array($contact['relationship_state'] ?? NULL) ? $contact['relationship_state'] : [];
      $contact_location = implode(' / ', array_values(array_filter([
        trim((string) ($relationship_state['chapter_id'] ?? '')),
        trim((string) ($relationship_state['scene_id'] ?? '')),
      ], static fn(string $value): bool => trim($value) !== '')));
      $contact_how_to_trigger = trim((string) ($contact['how_to_trigger'] ?? ''));
      $contact_progression_gate = trim((string) ($contact['progression_gate'] ?? ''));

      $add_step(
        'Contact: ' . $contact_id,
        trim((string) ($contact['notes'] ?? '')),
        $contact_touches,
        $contact_progression_gate,
        $contact_how_to_trigger,
        $contact_location,
        $entity_id
      );
    }

    $diagram = $this->buildPlayerPartyMermaidDiagram($steps);
    $missing = array_values(array_filter(array_keys($nodes), static fn(string $node_id): bool => !isset($touched[$node_id])));

    return [
      'diagram' => $diagram,
      'steps' => $steps,
      'coverage' => [
        'touched' => count($touched),
        'total' => count($nodes),
        'missing' => $missing,
      ],
      'node_map' => $nodes,
    ];
  }

  /**
   * Build a player-party perspective Mermaid card.
   */
  protected function buildPlayerPartyPerspectiveCard(string $selected_template_id, array $projection): array {
    $diagram = (string) ($projection['diagram'] ?? 'graph LR' . PHP_EOL . '  PARTY["party: Player Party"]');
    $coverage = is_array($projection['coverage'] ?? NULL) ? $projection['coverage'] : [];
    $covered = (int) ($coverage['touched'] ?? 0);
    $total = (int) ($coverage['total'] ?? 0);
    $coverage_text = $total > 0
      ? "{$covered}/{$total} canonical nodes touched by happy path."
      : 'No canonical nodes available.';

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['card', 'mb-4']],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card-body']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#attributes' => ['class' => ['h5', 'mb-2']],
          '#value' => (string) $this->t('Player Party Journey Diagram (@template)', ['@template' => $selected_template_id !== '' ? $selected_template_id : 'none']),
        ],
        'summary' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#attributes' => ['class' => ['text-muted', 'mb-3']],
          '#value' => (string) $this->t('Linear happy-path projection from the player party perspective. @coverage', ['@coverage' => $coverage_text]),
        ],
        'diagram' => [
          '#markup' => '<div class="world-game-flow__mermaid-shell"><div class="world-game-flow__mermaid" data-mermaid-diagram>'
            . Html::escape($diagram)
            . '</div></div>',
        ],
      ],
    ];
  }

  /**
   * Build a happy-path story table with touched-node mapping.
   */
  protected function buildHappyPathStoryCard(string $selected_template_id, array $projection): array {
    $steps = array_values(array_filter(is_array($projection['steps'] ?? NULL) ? $projection['steps'] : [], 'is_array'));
    $node_map = is_array($projection['node_map'] ?? NULL) ? $projection['node_map'] : [];
    $rows = [];
    foreach ($steps as $index => $step) {
      $touches = array_values(array_filter(array_map('strval', is_array($step['touches'] ?? NULL) ? $step['touches'] : []), static fn(string $id): bool => trim($id) !== ''));
      $location = trim((string) ($step['location'] ?? ''));
      if ($location === '') {
        $location = $this->resolveHappyPathStepLocations($touches, $node_map);
      }
      $actors = trim((string) ($step['actors'] ?? ''));
      if ($actors === '') {
        $actors = $this->resolveHappyPathStepActors($touches, $node_map);
      }
      $how_to_trigger = trim((string) ($step['how_to_trigger'] ?? ''));
      $progression_gate = trim((string) ($step['progression_gate'] ?? ''));
      $rows[] = [
        (string) ($index + 1),
        (string) ($step['title'] ?? ''),
        (string) ($step['detail'] ?? ''),
        $how_to_trigger !== '' ? $how_to_trigger : '[not specified in data]',
        $progression_gate !== '' ? $progression_gate : '[not specified in data]',
        $location,
        $actors,
        $touches !== [] ? implode(', ', $touches) : '-',
      ];
    }

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['card', 'mb-4']],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card-body']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#attributes' => ['class' => ['h5', 'mb-3']],
          '#value' => (string) $this->t('Happy Path Story (@template)', ['@template' => $selected_template_id !== '' ? $selected_template_id : 'none']),
        ],
        'table' => [
          '#type' => 'table',
          '#header' => ['Step', 'Player-party narrative', 'What happens', 'How (player trigger)', 'Progression gate', 'Location', 'Actors', 'Touched canonical nodes'],
          '#rows' => $rows,
          '#empty' => $this->t('No happy-path steps available.'),
        ],
      ],
    ];
  }

  /**
   * Resolve location display text for one happy-path step.
   *
   * @param array<int, string> $touches
   *   Touched node ids for the step.
   * @param array<string, array{type: string, label: string}> $node_map
   *   Canonical node map keyed by node id.
   */
  protected function resolveHappyPathStepLocations(array $touches, array $node_map): string {
    $locations = [];
    foreach ($touches as $node_id) {
      $node_id = trim((string) $node_id);
      if ($node_id === '' || !isset($node_map[$node_id])) {
        continue;
      }
      $type = trim((string) ($node_map[$node_id]['type'] ?? ''));
      if (!in_array($type, ['objective_location', 'room', 'location', 'scene', 'chapter', 'dungeon'], TRUE)) {
        continue;
      }
      $label = trim((string) ($node_map[$node_id]['label'] ?? $node_id));
      if ($label === '') {
        continue;
      }
      $locations[$label] = TRUE;
    }

    return $locations !== [] ? implode(', ', array_keys($locations)) : '-';
  }

  /**
   * Resolve actor display text for one happy-path step.
   *
   * @param array<int, string> $touches
   *   Touched node ids for the step.
   * @param array<string, array{type: string, label: string}> $node_map
   *   Canonical node map keyed by node id.
   */
  protected function resolveHappyPathStepActors(array $touches, array $node_map): string {
    $actors = [];
    foreach ($touches as $node_id) {
      $node_id = trim((string) $node_id);
      if ($node_id === '' || !isset($node_map[$node_id])) {
        continue;
      }
      $type = trim((string) ($node_map[$node_id]['type'] ?? ''));
      if (!in_array($type, ['contact', 'campaign_npc', 'npc_template', 'npc', 'entity', 'hazard', 'creature', 'character', 'character_group'], TRUE)) {
        continue;
      }
      $label = trim((string) ($node_map[$node_id]['label'] ?? $node_id));
      if ($label === '') {
        continue;
      }
      $actors[$label] = TRUE;
    }

    if ($actors === []) {
      return '-';
    }

    return implode(', ', array_keys($actors));
  }

  /**
   * Build a linear Mermaid journey flow from happy-path steps.
   *
   * @param array<int, array{title: string, detail: string, touches: array<int, string>}> $steps
   *   Happy-path steps.
   */
  protected function buildPlayerPartyMermaidDiagram(array $steps): string {
    if ($steps === []) {
      return 'graph LR' . PHP_EOL . '  PARTY["party: Player Party"]';
    }

    $lines = ['graph LR', '  PARTY["party: Player Party"]'];
    $previous = 'PARTY';
    foreach ($steps as $index => $step) {
      $alias = 'P' . ($index + 1);
      $label = trim((string) ($step['title'] ?? ('Step ' . ($index + 1))));
      $label = str_replace(['\\', '"', '|', '`', "\n", "\r"], ['\\\\', '\"', '/', '', ' ', ''], 'Step ' . ($index + 1) . ': ' . $label);
      $lines[] = sprintf('  %s["%s"]', $alias, $label);
      $lines[] = sprintf('  %s --> %s', $previous, $alias);
      $previous = $alias;
    }

    return implode(PHP_EOL, $lines);
  }

  /**
   * Build canonical storyline template summary table.
   */
  protected function buildCanonicalStorylinesTable(array $templates, string $selected_template_id): array {
    $rows = [];
    foreach ($templates as $template) {
      if (!is_array($template)) {
        continue;
      }
      $template_id = (string) ($template['template_id'] ?? '');
      if ($template_id === '') {
        continue;
      }
      $template_data = is_array($template['template_data'] ?? NULL) ? $template['template_data'] : [];
      $chapters = array_values(array_filter(is_array($template_data['chapters'] ?? NULL) ? $template_data['chapters'] : [], 'is_array'));
      $scene_count = 0;
      foreach ($chapters as $chapter) {
        $scene_count += count(array_values(array_filter(is_array($chapter['scenes'] ?? NULL) ? $chapter['scenes'] : [], 'is_array')));
      }
      $quest_count = count(array_values(array_filter(is_array($template_data['linked_quests'] ?? NULL) ? $template_data['linked_quests'] : [])));
      $rows[] = [
        $template_id,
        (string) ($template['name'] ?? $template_id),
        (string) count($chapters),
        (string) $scene_count,
        (string) $quest_count,
        $template_id === $selected_template_id ? (string) $this->t('Yes') : (string) $this->t('No'),
      ];
    }

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['card', 'mb-4']],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card-body']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#attributes' => ['class' => ['h5', 'mb-3']],
          '#value' => (string) $this->t('Canonical Storylines'),
        ],
        'table' => [
          '#type' => 'table',
          '#header' => ['Template ID', 'Name', 'Chapters', 'Scenes', 'Quest Links', 'Selected'],
          '#rows' => $rows,
          '#empty' => $this->t('No canonical storyline templates found.'),
        ],
      ],
    ];
  }

  /**
   * Build validation diagnostics for canonical storyline templates.
   */
  protected function buildValidationSummaryCard(
    string $selected_template_id,
    array $template_data,
    array $graph,
    string $selected_quest_id = '',
    bool $selected_quest_linked = TRUE,
    ?array $diagnostics = NULL
  ): array {
    $diagnostics = is_array($diagnostics)
      ? $diagnostics
      : $this->collectValidationDiagnostics($template_data, $graph, $selected_quest_id);
    $validator_rows = [];
    foreach ($diagnostics['validator_errors'] as $error) {
      $validator_rows[] = [(string) $error];
    }
    $graph_rows = [];
    foreach ($diagnostics['graph_errors'] as $error) {
      $graph_rows[] = [(string) $error];
    }
    $entity_type_rows = [];
    foreach (($diagnostics['entity_type_verification'] ?? []) as $row) {
      if (!is_array($row)) {
        continue;
      }
      $entity_type_rows[] = [
        (string) ($row['entity_type'] ?? ''),
        (string) ((int) ($row['reference_count'] ?? 0)),
        (string) ($row['status'] ?? ''),
        (string) ((int) ($row['error_count'] ?? 0)),
      ];
    }
    $dungeon_room_rows = [];
    foreach (($diagnostics['dungeon_room_validation'] ?? []) as $row) {
      if (!is_array($row)) {
        continue;
      }
      $status = strtoupper(trim((string) ($row['status'] ?? 'UNKNOWN')));
      $badge_class = $status === 'PASS' ? 'text-bg-success' : ($status === 'FAIL' ? 'text-bg-danger' : 'text-bg-secondary');
      $errors = array_values(array_filter(
        array_map('strval', is_array($row['errors'] ?? NULL) ? $row['errors'] : []),
        static fn(string $error): bool => trim($error) !== ''
      ));
      $dungeon_room_rows[] = [
        (string) ($row['dungeon_id'] ?? ''),
        Markup::create('<span class="badge ' . $badge_class . '">' . Html::escape($status) . '</span>'),
        (string) ($row['entry_room'] ?? ''),
        (string) ((int) ($row['room_count'] ?? 0)),
        (string) ((int) ($row['validated_room_count'] ?? 0)),
        (string) count($errors),
        $errors === [] ? '-' : implode('; ', $errors),
      ];
    }
    $quest_template_rows = [];
    foreach (($diagnostics['quest_template_validation'] ?? []) as $row) {
      if (!is_array($row)) {
        continue;
      }
      $status = strtoupper(trim((string) ($row['status'] ?? 'UNKNOWN')));
      $badge_class = $status === 'PASS' ? 'text-bg-success' : ($status === 'FAIL' ? 'text-bg-danger' : 'text-bg-secondary');
      $errors = array_values(array_filter(
        array_map('strval', is_array($row['errors'] ?? NULL) ? $row['errors'] : []),
        static fn(string $error): bool => trim($error) !== ''
      ));
      $quest_template_rows[] = [
        (string) ($row['quest_id'] ?? ''),
        Markup::create('<span class="badge ' . $badge_class . '">' . Html::escape($status) . '</span>'),
        (string) ((int) ($row['phase_count'] ?? 0)),
        (string) ((int) ($row['objective_count'] ?? 0)),
        (string) count($errors),
        $errors === [] ? '-' : implode('; ', $errors),
      ];
    }
    $actor_validation_rows = [];
    foreach (($diagnostics['actor_validation'] ?? []) as $row) {
      if (!is_array($row)) {
        continue;
      }
      $status = strtoupper(trim((string) ($row['status'] ?? 'UNKNOWN')));
      $badge_class = $status === 'PASS' ? 'text-bg-success' : ($status === 'FAIL' ? 'text-bg-danger' : 'text-bg-secondary');
      $actor_id = trim((string) ($row['actor_id'] ?? ''));
      $actor_validation_url = Url::fromRoute('dungeoncrawler_content.analysis_explorer_actors', [], [
        'query' => [
          'selected' => $actor_id,
          'q' => $actor_id,
        ],
      ])->toString();
      $actor_validation_rows[] = [
        $actor_id,
        Markup::create('<span class="badge ' . $badge_class . '">' . Html::escape($status) . '</span>'),
        (string) ($row['anchor_sources'] ?? '-'),
        (string) ((int) ($row['reference_count'] ?? 0)),
        (string) ($row['details'] ?? '-'),
        $actor_id === ''
          ? '-'
          : Markup::create('<a class="btn btn-outline-primary btn-sm" href="' . Html::escape($actor_validation_url) . '">Open actor validation</a>'),
      ];
    }
    $location_validation_rows = [];
    foreach (($diagnostics['location_validation'] ?? []) as $row) {
      if (!is_array($row)) {
        continue;
      }
      $status = strtoupper(trim((string) ($row['status'] ?? 'UNKNOWN')));
      $badge_class = $status === 'PASS' ? 'text-bg-success' : ($status === 'FAIL' ? 'text-bg-danger' : 'text-bg-secondary');
      $location_validation_rows[] = [
        (string) ($row['location_id'] ?? ''),
        Markup::create('<span class="badge ' . $badge_class . '">' . Html::escape($status) . '</span>'),
        (string) ($row['anchor_sources'] ?? '-'),
        (string) ((int) ($row['reference_count'] ?? 0)),
        (string) ($row['details'] ?? '-'),
      ];
    }

    $validator_status = $diagnostics['validator_status'];
    $status_badge = $validator_status === 'pass'
      ? 'text-bg-success'
      : ($validator_status === 'fail' ? 'text-bg-danger' : 'text-bg-secondary');
    $validator_label = strtoupper($validator_status);

    // Per-stage summary rows.
    $summary_rows = [
      ['Template', $selected_template_id !== '' ? $selected_template_id : 'none'],
      ['Quest scope', $selected_quest_id !== '' ? $selected_quest_id : 'all linked quests'],
      ['Quest linkage', $selected_quest_id === '' ? 'all linked quests' : ($selected_quest_linked ? 'linked to selected storyline' : 'not linked to selected storyline')],
      ['Validator (all stages)', Markup::create('<span class="badge ' . $status_badge . '">' . Html::escape($validator_label) . '</span>')],
      ['Graph contracts', $diagnostics['graph_errors'] === [] ? 'PASS' : 'FAIL'],
      ['Node count', (string) count($graph['nodes'] ?? [])],
      ['Edge count', (string) count($graph['edges'] ?? [])],
    ];
    if ($selected_quest_id !== '' && !$selected_quest_linked) {
      $summary_rows[] = ['Storyline-scoped checks', 'SKIPPED (task/entity linkage require storyline attachment)'];
    }
    foreach (($diagnostics['stages'] ?? []) as $stage_name => $stage) {
      $stage_pass = $stage['valid'] ?? FALSE;
      $badge_class = $stage_pass ? 'text-bg-success' : 'text-bg-danger';
      $stage_label = $stage_pass ? 'PASS' : 'FAIL (' . count($stage['errors'] ?? []) . ')';
      $summary_rows[] = [
        Html::escape($stage_name),
        Markup::create('<span class="badge ' . $badge_class . '">' . Html::escape($stage_label) . '</span>'),
      ];
    }
    $validator_reference_rows = $this->buildValidatorReferenceRows($diagnostics);

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['card', 'mb-4']],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card-body']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#attributes' => ['class' => ['h5', 'mb-3']],
          '#value' => (string) $this->t('Storyline Validator Diagnostics'),
        ],
        'summary' => [
          '#type' => 'table',
          '#header' => ['Check', 'Result'],
          '#rows' => $summary_rows,
        ],
        'validator_reference_title' => [
          '#type' => 'html_tag',
          '#tag' => 'h3',
          '#attributes' => ['class' => ['h6', 'mt-3', 'mb-2']],
          '#value' => (string) $this->t('Validator reference map (sub-validator + sub-generator)'),
        ],
        'validator_reference' => [
          '#type' => 'table',
          '#header' => ['Stage', 'Status', 'Sub-validator function', 'Sub-generator function', 'Action when fail'],
          '#rows' => $validator_reference_rows,
          '#empty' => $this->t('No validator stage diagnostics are available.'),
        ],
        'validator_errors_title' => [
          '#type' => 'html_tag',
          '#tag' => 'h3',
          '#attributes' => ['class' => ['h6', 'mt-3', 'mb-2']],
          '#value' => (string) $this->t('Validator errors'),
        ],
        'validator_errors' => [
          '#type' => 'table',
          '#header' => ['Error'],
          '#rows' => $validator_rows,
          '#empty' => $this->t('No validator errors.'),
        ],
        'graph_errors_title' => [
          '#type' => 'html_tag',
          '#tag' => 'h3',
          '#attributes' => ['class' => ['h6', 'mt-3', 'mb-2']],
          '#value' => (string) $this->t('Graph and Mermaid contract errors'),
        ],
        'graph_errors' => [
          '#type' => 'table',
          '#header' => ['Error'],
          '#rows' => $graph_rows,
          '#empty' => $this->t('No graph contract errors.'),
        ],
        'entity_type_verification_title' => [
          '#type' => 'html_tag',
          '#tag' => 'h3',
          '#attributes' => ['class' => ['h6', 'mt-3', 'mb-2']],
          '#value' => (string) $this->t('Entity-type contract verification'),
        ],
        'entity_type_verification' => [
          '#type' => 'table',
          '#header' => ['Entity type', 'Referenced entities', 'Verification status', 'Errors'],
          '#rows' => $entity_type_rows,
          '#empty' => $this->t('No entity-type references detected in this storyline template.'),
        ],
        'actor_validation_title' => [
          '#type' => 'html_tag',
          '#tag' => 'h3',
          '#attributes' => ['class' => ['h6', 'mt-3', 'mb-2']],
          '#value' => (string) $this->t('Actor validation (explicit, full coverage)'),
        ],
        'actor_validation' => [
          '#type' => 'table',
          '#header' => ['Actor ID', 'Status', 'Anchor sources', 'Objective refs', 'Details', 'Review'],
          '#rows' => $actor_validation_rows,
          '#empty' => $this->t('No actor anchors or actor objective references found for this validation scope.'),
        ],
        'location_validation_title' => [
          '#type' => 'html_tag',
          '#tag' => 'h3',
          '#attributes' => ['class' => ['h6', 'mt-3', 'mb-2']],
          '#value' => (string) $this->t('Location validation (explicit, full coverage)'),
        ],
        'location_validation' => [
          '#type' => 'table',
          '#header' => ['Location ID', 'Status', 'Anchor sources', 'Objective refs', 'Details'],
          '#rows' => $location_validation_rows,
          '#empty' => $this->t('No location anchors or location objective references found for this validation scope.'),
        ],
        'dungeon_room_validation_title' => [
          '#type' => 'html_tag',
          '#tag' => 'h3',
          '#attributes' => ['class' => ['h6', 'mt-3', 'mb-2']],
          '#value' => (string) $this->t('Dungeon room contract validation'),
        ],
        'dungeon_room_validation' => [
          '#type' => 'table',
          '#header' => ['Dungeon ID', 'Status', 'Entry room', 'Rooms', 'Validated rooms', 'Errors', 'Details'],
          '#rows' => $dungeon_room_rows,
          '#empty' => $this->t('No dungeon assets are referenced in this storyline template.'),
        ],
        'quest_template_validation_title' => [
          '#type' => 'html_tag',
          '#tag' => 'h3',
          '#attributes' => ['class' => ['h6', 'mt-3', 'mb-2']],
          '#value' => (string) $this->t('Quest template validation'),
        ],
        'quest_template_validation' => [
          '#type' => 'table',
          '#header' => ['Quest template ID', 'Status', 'Objective phases', 'Objectives', 'Errors', 'Details'],
          '#rows' => $quest_template_rows,
          '#empty' => $this->t('No quest templates are linked to this storyline template.'),
        ],
      ],
    ];
  }

  /**
   * Build explorer-facing stage -> sub-validator -> sub-generator reference rows.
   *
   * @return array<int, array<int, string|\Drupal\Component\Render\MarkupInterface>>
   *   Table rows for the validator reference map.
   */
  protected function buildValidatorReferenceRows(array $diagnostics): array {
    $stages = is_array($diagnostics['stages'] ?? NULL) ? $diagnostics['stages'] : [];
    if ($stages === []) {
      return [];
    }

    $reference_map = [
      'raw_definition_contract' => [
        'label' => 'raw_definition_contract',
        'validator' => 'StorylineManagerService::validateStorylineEndToEndContract',
        'generator' => 'StorylineManagerService::instantiateStorylineTemplate',
        'action' => 'Repair template definition contracts and re-instantiate the storyline template.',
      ],
      'entity_type_contracts' => [
        'label' => 'entity_type_contracts',
        'validator' => 'StorylineManagerService::validateEntityTypeContracts',
        'generator' => 'StorylineRealizationService::realizeStorylineNpcs + realizeStorylineAssets',
        'action' => 'Fix unsupported or malformed entity_type entries, then rerun storyline realization.',
      ],
      'task_contracts' => [
        'label' => 'task_contracts',
        'validator' => 'StorylineManagerService::validateTaskContractsStage',
        'generator' => 'QuestGeneratorService::generateQuestFromTemplate',
        'action' => 'Fix task/children/completion_criteria contracts and regenerate runtime quest rows.',
      ],
      'entity_linkage' => [
        'label' => 'entity_linkage',
        'validator' => 'StorylineManagerService::validateEntityLinkageStage',
        'generator' => 'StorylineRealizationService::realizeStorylineNpcs (via StorylineManagerService::finalizePersistedCampaignStoryline)',
        'action' => 'When actor targets are missing (for example tal-mission-handler), add/anchor the actor and rerun NPC realization to register dc_campaign_characters.',
      ],
      'dungeon_room_contracts' => [
        'label' => 'dungeon_room_contracts',
        'validator' => 'StorylineManagerService::validateDungeonRoomContractsStage',
        'generator' => 'StorylineRealizationService::realizeStorylineAssets',
        'action' => 'Fix dungeon/room canonical contracts and rerun storyline asset realization.',
      ],
      'quest_template_contracts' => [
        'label' => 'quest_template_contracts',
        'validator' => 'StorylineExplorerPageController::collectQuestTemplateDiagnostics',
        'generator' => 'QuestGeneratorService::generateQuestFromTemplate',
        'action' => 'Fix objectives_schema in canonical quest templates and regenerate quests from template.',
      ],
      'runtime_instances' => [
        'label' => 'runtime_instances',
        'validator' => 'StorylineExplorerPageController::collectRuntimeInstanceDiagnostics',
        'generator' => 'StorylineManagerService::createCampaignStoryline / instantiateStorylineTemplate',
        'action' => 'Create or refresh campaign runtime instances for this template and rerun validation.',
      ],
      'template_runtime_consistency' => [
        'label' => 'template_runtime_consistency',
        'validator' => 'StorylineExplorerPageController::collectTemplateRuntimeConsistencyDiagnostics',
        'generator' => 'QuestGeneratorService::generateQuestFromTemplate + StorylineManagerService::replaceCampaignStorylineDefinition',
        'action' => 'Realign runtime quest rows with the template quest graph and refresh storyline runtime definition.',
      ],
    ];

    $rows = [];
    foreach ($stages as $stage_name => $stage_data) {
      $stage_key = (string) $stage_name;
      $meta = $reference_map[$stage_key] ?? [
        'label' => $stage_key,
        'validator' => 'StorylineManagerService::validateStorylineEndToEndContract',
        'generator' => 'StorylineManagerService::instantiateStorylineTemplate',
        'action' => 'Inspect this stage errors and rerun storyline instantiation after fixing the referenced contracts.',
      ];

      $stage_pass = !empty($stage_data['valid']);
      $badge_class = $stage_pass ? 'text-bg-success' : 'text-bg-danger';
      $stage_label = $stage_pass ? 'PASS' : 'FAIL';
      $rows[] = [
        (string) $meta['label'],
        Markup::create('<span class="badge ' . $badge_class . '">' . Html::escape($stage_label) . '</span>'),
        (string) $meta['validator'],
        (string) $meta['generator'],
        (string) $meta['action'],
      ];
    }

    return $rows;
  }

  /**
   * Build a top-level validator status summary under the selectors.
   */
  protected function buildTopLevelValidatorStatusCard(array $diagnostics): array {
    $validator_status = strtolower(trim((string) ($diagnostics['validator_status'] ?? 'unavailable')));
    $status_badge = $validator_status === 'pass'
      ? 'text-bg-success'
      : ($validator_status === 'fail' ? 'text-bg-danger' : 'text-bg-secondary');
    $validator_label = strtoupper($validator_status);

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['card', 'mb-4']],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card-body', 'd-flex', 'justify-content-between', 'align-items-center', 'gap-3', 'flex-wrap']],
        'label' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#attributes' => ['class' => ['h6', 'mb-0']],
          '#value' => (string) $this->t('Validator (all stages)'),
        ],
        'status' => [
          '#markup' => Markup::create('<span class="badge ' . $status_badge . ' fs-6">' . Html::escape($validator_label) . '</span>'),
        ],
      ],
    ];
  }

  /**
   * Collect validator and structural graph diagnostics.
   *
   * Returns stage-by-stage results for storyline/quest validator stages plus graph checks.
   *
   * @return array{
   *   validator_status: string,
   *   validator_errors: array<int, string>,
   *   stages: array<string, array{valid: bool, errors: array<int, string>}>,
   *   graph_errors: array<int, string>,
   *   entity_type_verification: array<int, array{entity_type: string, reference_count: int, stage_status: string}>,
   *   actor_validation: array<int, array{actor_id: string, status: string, anchor_sources: string, reference_count: int, details: string}>,
   *   location_validation: array<int, array{location_id: string, status: string, anchor_sources: string, reference_count: int, details: string}>,
   *   dungeon_room_validation: array<int, array{dungeon_id: string, status: string, entry_room: string, room_count: int, validated_room_count: int, errors: array<int, string>}>,
   *   quest_template_validation: array<int, array{quest_id: string, status: string, phase_count: int, objective_count: int, errors: array<int, string>}>,
   *   raw_definition_error_count: int,
   *   runtime_instance_count: int
   * }
   */
  protected function collectValidationDiagnostics(array $template_data, array $graph, string $selected_quest_id = ''): array {
    $validator_status = 'unavailable';
    $validator_errors = [];
    $stages = [];
    $dungeon_room_validation = [];
    $quest_template_validation = [];
    $actor_validation = [];
    $location_validation = [];
    $runtime_instance_count = 0;
    $selected_quest_id = trim($selected_quest_id);

    if ($this->storylineManager instanceof StorylineManagerService) {
      $validator_status = 'pass';
      try {
        $raw_definition_result = $this->storylineManager->validateStorylineEndToEndContract($template_data, 'definition');
        $raw_definition_errors = array_values(array_unique(array_filter(
          array_map('strval', is_array($raw_definition_result['errors'] ?? NULL) ? $raw_definition_result['errors'] : []),
          static fn(string $error): bool => trim($error) !== ''
        )));
        $stages['raw_definition_contract'] = [
          'valid' => $raw_definition_errors === [],
          'errors' => $raw_definition_errors,
        ];
        if ($raw_definition_errors !== []) {
          $validator_status = 'fail';
          foreach ($raw_definition_errors as $error) {
            $validator_errors[] = '[raw_definition_contract] ' . $error;
          }
        }

        $stages = is_array($raw_definition_result['stages'] ?? NULL) ? $raw_definition_result['stages'] : [];
        $stages['raw_definition_contract'] = $stages['raw_definition_contract'] ?? [
          'valid' => $raw_definition_errors === [],
          'errors' => $raw_definition_errors,
        ];

        // Stage 6 — task contract (core canonical validator).
        $task_errors = array_values(array_filter(
          array_map('strval', is_array($stages['task_contracts']['errors'] ?? NULL) ? $stages['task_contracts']['errors'] : (is_array($stages['task_contract']['errors'] ?? NULL) ? $stages['task_contract']['errors'] : [])),
          static fn(string $error): bool => trim($error) !== ''
        ));
        if ($task_errors !== []) {
          $validator_status = 'fail';
          foreach ($task_errors as $error) {
            $validator_errors[] = '[task_contracts] ' . $error;
          }
        }

        // Stage 7 — entity linkage (core canonical validator).
        $entity_errors = array_values(array_filter(
          array_map('strval', is_array($stages['entity_linkage']['errors'] ?? NULL) ? $stages['entity_linkage']['errors'] : []),
          static fn(string $error): bool => trim($error) !== ''
        ));
        if ($entity_errors !== []) {
          $validator_status = 'fail';
          foreach ($entity_errors as $error) {
            $validator_errors[] = '[entity_linkage] ' . $error;
          }
        }
        $entity_registry_diagnostics = $this->collectActorLocationValidationDiagnostics($template_data, $selected_quest_id);
        $actor_validation = is_array($entity_registry_diagnostics['actors'] ?? NULL)
          ? $entity_registry_diagnostics['actors']
          : [];
        $location_validation = is_array($entity_registry_diagnostics['locations'] ?? NULL)
          ? $entity_registry_diagnostics['locations']
          : [];

        // Stage 7b — dungeon->room contract coverage for referenced dungeon assets.
        $dungeon_room_diagnostics = $this->collectDungeonRoomDiagnostics($template_data);
        $dungeon_room_validation = is_array($dungeon_room_diagnostics['rows'] ?? NULL)
          ? $dungeon_room_diagnostics['rows']
          : [];
        $dungeon_room_errors = array_values(array_filter(
          array_map('strval', is_array($stages['dungeon_room_contracts']['errors'] ?? NULL) ? $stages['dungeon_room_contracts']['errors'] : []),
          static fn(string $error): bool => trim($error) !== ''
        ));
        if ($dungeon_room_errors !== []) {
          $validator_status = 'fail';
          foreach ($dungeon_room_errors as $error) {
            $validator_errors[] = '[dungeon_room_contracts] ' . $error;
          }
        }

        // Stage 8 — quest template contracts for each linked quest id.
        $quest_template_validation = $this->collectQuestTemplateDiagnostics($template_data, $selected_quest_id);
        $quest_template_errors = [];
        foreach ($quest_template_validation as $quest_validation_row) {
          if (!is_array($quest_validation_row)) {
            continue;
          }
          $quest_id = trim((string) ($quest_validation_row['quest_id'] ?? ''));
          foreach ((array) ($quest_validation_row['errors'] ?? []) as $error) {
            $quest_template_errors[] = ($quest_id !== '' ? "quest.{$quest_id}: " : '') . (string) $error;
          }
        }
        $quest_template_errors = array_values(array_unique($quest_template_errors));
        $stages['quest_template_contracts'] = [
          'valid' => $quest_template_errors === [],
          'errors' => $quest_template_errors,
        ];
        if ($quest_template_errors !== []) {
          $validator_status = 'fail';
          foreach ($quest_template_errors as $error) {
            $validator_errors[] = '[quest_template_contracts] ' . $error;
          }
        }

        $runtime_diagnostics = $this->collectRuntimeInstanceDiagnostics($template_data);
        $runtime_errors = is_array($runtime_diagnostics['errors'] ?? NULL) ? array_values($runtime_diagnostics['errors']) : [];
        $runtime_instance_count = (int) ($runtime_diagnostics['instance_count'] ?? 0);
        $stages['runtime_instances'] = [
          'valid' => $runtime_errors === [],
          'errors' => $runtime_errors,
        ];
        if ($runtime_errors !== []) {
          $validator_status = 'fail';
          foreach ($runtime_errors as $error) {
            $validator_errors[] = '[runtime_instances] ' . $error;
          }
        }
        elseif ($runtime_instance_count === 0) {
          $validator_status = 'fail';
          $validator_errors[] = '[runtime_instances] No campaign runtime instances were found for this storyline template.';
          $stages['runtime_instances'] = [
            'valid' => FALSE,
            'errors' => ['No campaign runtime instances were found for this storyline template.'],
          ];
        }

        $consistency_errors = $this->collectTemplateRuntimeConsistencyDiagnostics($template_data);
        $stages['template_runtime_consistency'] = [
          'valid' => $consistency_errors === [],
          'errors' => $consistency_errors,
        ];
        if ($consistency_errors !== []) {
          $validator_status = 'fail';
          foreach ($consistency_errors as $error) {
            $validator_errors[] = '[template_runtime_consistency] ' . $error;
          }
        }
      }
      catch (\Throwable $e) {
        $validator_status = 'fail';
        $validator_errors[] = $e->getMessage();
      }
    }

    $graph_errors = [];
    $template_id = trim((string) ($template_data['template_id'] ?? ''));
    if ($template_id === '') {
      $graph_errors[] = 'template_id is required.';
    }
    $chapters = array_values(array_filter(is_array($template_data['chapters'] ?? NULL) ? $template_data['chapters'] : [], 'is_array'));
    if ($chapters === []) {
      $graph_errors[] = 'At least one chapter is required.';
    }

    foreach ($chapters as $chapter) {
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      if ($chapter_id === '') {
        $graph_errors[] = 'A chapter is missing chapter_id.';
      }
      $scenes = array_values(array_filter(is_array($chapter['scenes'] ?? NULL) ? $chapter['scenes'] : [], 'is_array'));
      if ($scenes === []) {
        $graph_errors[] = sprintf('Chapter "%s" has no scenes.', $chapter_id !== '' ? $chapter_id : 'unknown');
      }
      foreach ($scenes as $scene) {
        $scene_id = trim((string) ($scene['scene_id'] ?? ''));
        if ($scene_id === '') {
          $graph_errors[] = sprintf('Chapter "%s" contains a scene without scene_id.', $chapter_id !== '' ? $chapter_id : 'unknown');
        }
      }
    }

    $nodes = is_array($graph['nodes'] ?? NULL) ? $graph['nodes'] : [];
    $edges = is_array($graph['edges'] ?? NULL) ? $graph['edges'] : [];
    foreach ($edges as $edge) {
      $from = (string) ($edge['from'] ?? '');
      $to = (string) ($edge['to'] ?? '');
      if ($from === '' || !isset($nodes[$from])) {
        $graph_errors[] = sprintf('Edge source node missing or unknown: "%s".', $from);
      }
      if ($to === '' || !isset($nodes[$to])) {
        $graph_errors[] = sprintf('Edge target node missing or unknown: "%s".', $to);
      }
    }

    return [
      'validator_status' => $validator_status,
      'validator_errors' => array_values(array_unique($validator_errors)),
      'stages' => $stages,
      'graph_errors' => array_values(array_unique($graph_errors)),
      'entity_type_verification' => $this->buildEntityTypeVerificationRows($template_data, $stages),
      'actor_validation' => $actor_validation,
      'location_validation' => $location_validation,
      'dungeon_room_validation' => $dungeon_room_validation,
      'quest_template_validation' => $quest_template_validation,
      'raw_definition_error_count' => count((array) ($stages['raw_definition_contract']['errors'] ?? [])),
      'runtime_instance_count' => $runtime_instance_count > 0 ? $runtime_instance_count : $this->countRuntimeInstancesForTemplate($template_data),
    ];
  }

  /**
   * Validate runtime storyline instances for one template.
   *
   * @return array{instance_count: int, errors: array<int, string>}
   *   Runtime validation diagnostics.
   */
  protected function collectRuntimeInstanceDiagnostics(array $template_data): array {
    if (!($this->storylineManager instanceof StorylineManagerService)) {
      return ['instance_count' => 0, 'errors' => []];
    }
    $template_id = trim((string) ($template_data['template_id'] ?? ''));
    if ($template_id === '') {
      return ['instance_count' => 0, 'errors' => ['template_id is required for runtime instance validation.']];
    }

    $rows = \Drupal::database()->select('dc_campaign_storylines', 's')
      ->fields('s', ['campaign_id', 'storyline_id', 'storyline_data'])
      ->condition('template_id', $template_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $errors = [];
    foreach ($rows as $row) {
      $campaign_id = (int) ($row['campaign_id'] ?? 0);
      $storyline_id = trim((string) ($row['storyline_id'] ?? ''));
      $runtime = json_decode((string) ($row['storyline_data'] ?? ''), TRUE);
      if (!is_array($runtime)) {
        $errors[] = "campaign {$campaign_id} storyline {$storyline_id}: storyline_data is not valid JSON object.";
        continue;
      }
      $result = $this->storylineManager->validateRuntimeStorylineContract($runtime);
      if (!($result['valid'] ?? FALSE)) {
        foreach ((array) ($result['errors'] ?? []) as $error) {
          $errors[] = "campaign {$campaign_id} storyline {$storyline_id}: " . (string) $error;
        }
      }
    }

    return [
      'instance_count' => count($rows),
      'errors' => array_values(array_unique($errors)),
    ];
  }

  /**
   * Validate consistency between template quest graph and runtime quest rows.
   *
   * @return array<int, string>
   *   Consistency errors.
   */
  protected function collectTemplateRuntimeConsistencyDiagnostics(array $template_data): array {
    $template_id = trim((string) ($template_data['template_id'] ?? ''));
    if ($template_id === '') {
      return ['template_id is required for template/runtime consistency checks.'];
    }

    $expected_quest_ids = array_fill_keys($this->collectTemplateQuestIds($template_data), TRUE);
    $storyline_rows = \Drupal::database()->select('dc_campaign_storylines', 's')
      ->fields('s', ['campaign_id', 'storyline_id'])
      ->condition('template_id', $template_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $errors = [];
    foreach ($storyline_rows as $row) {
      $campaign_id = (int) ($row['campaign_id'] ?? 0);
      $storyline_id = trim((string) ($row['storyline_id'] ?? ''));
      if ($campaign_id <= 0 || $storyline_id === '') {
        continue;
      }

      $quest_rows = \Drupal::database()->select('dc_campaign_quests', 'q')
        ->fields('q', ['source_template_id', 'storyline_id', 'objective_states'])
        ->condition('campaign_id', $campaign_id)
        ->condition('storyline_id', $storyline_id)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);

      foreach ($quest_rows as $quest_row) {
        $source_template_id = trim((string) ($quest_row['source_template_id'] ?? ''));
        if ($source_template_id !== '' && !isset($expected_quest_ids[$source_template_id])) {
          $errors[] = "campaign {$campaign_id} storyline {$storyline_id}: unexpected quest template {$source_template_id} is linked to this storyline.";
        }
        if (!array_key_exists('objective_states', $quest_row) || $quest_row['objective_states'] === NULL) {
          $errors[] = "campaign {$campaign_id} storyline {$storyline_id}: objective_states is NULL for quest template {$source_template_id}.";
        }
      }
    }

    return array_values(array_unique($errors));
  }

  /**
   * Count runtime instances for the selected template.
   */
  protected function countRuntimeInstancesForTemplate(array $template_data): int {
    $template_id = trim((string) ($template_data['template_id'] ?? ''));
    if ($template_id === '') {
      return 0;
    }
    return (int) \Drupal::database()->select('dc_campaign_storylines', 's')
      ->condition('template_id', $template_id)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Build explorer-facing verification rows for entity-type contract coverage.
   *
   * @param array<string, mixed> $template_data
   *   Normalized storyline template definition.
   * @param array<string, array{valid: bool, errors: array<int, string>}> $stages
   *   Validator stage payloads keyed by stage name.
   *
   * @return array<int, array{entity_type: string, reference_count: int, status: string, error_count: int}>
   *   Entity-type verification rows for the diagnostics card.
   */
  protected function buildEntityTypeVerificationRows(array $template_data, array $stages): array {
    $reference_counts = [];

    foreach ((array) ($template_data['asset_references'] ?? []) as $reference) {
      if (!is_array($reference)) {
        continue;
      }
      $asset_type = strtolower(trim((string) ($reference['asset_type'] ?? '')));
      if ($asset_type === '') {
        continue;
      }
      $reference_counts[$asset_type] = ($reference_counts[$asset_type] ?? 0) + 1;
    }

    foreach ((array) ($template_data['contacts'] ?? []) as $contact) {
      if (!is_array($contact)) {
        continue;
      }
      $entity_type = strtolower(trim((string) ($contact['entity_type'] ?? '')));
      if ($entity_type === '') {
        continue;
      }
      $reference_counts[$entity_type] = ($reference_counts[$entity_type] ?? 0) + 1;
    }

    if ($reference_counts === []) {
      return [];
    }

    ksort($reference_counts);
    $entity_stage = is_array($stages['entity_type_contracts'] ?? NULL) ? $stages['entity_type_contracts'] : ['valid' => FALSE, 'errors' => []];
    $stage_is_valid = !empty($entity_stage['valid']);
    $supported_entity_types = $this->storylineManager instanceof StorylineManagerService
      ? array_fill_keys(array_map('strval', $this->storylineManager->getSupportedEntityTypeContractTypes()), TRUE)
      : [];
    $stage_errors = array_values(array_filter(array_map('strval', is_array($entity_stage['errors'] ?? NULL) ? $entity_stage['errors'] : []), static fn(string $error): bool => trim($error) !== ''));
    $errors_by_type = [];
    $typed_error_total = 0;
    foreach ($stage_errors as $error) {
      if (preg_match('/^\[entity_type_contracts:([a-z0-9_:-]+)\]\s/i', $error, $matches) === 1) {
        $type_key = strtolower(trim((string) ($matches[1] ?? '')));
        if ($type_key !== '') {
          $errors_by_type[$type_key] = ($errors_by_type[$type_key] ?? 0) + 1;
          $typed_error_total++;
        }
      }
    }
    $has_untyped_stage_errors = !$stage_is_valid && count($stage_errors) > $typed_error_total;
    $stage_missing = !array_key_exists('entity_type_contracts', $stages);

    $rows = [];
    foreach ($reference_counts as $entity_type => $count) {
      $error_count = (int) ($errors_by_type[$entity_type] ?? 0);
      $type_supported = $supported_entity_types === [] || isset($supported_entity_types[$entity_type]);
      if (!$type_supported) {
        $status = 'UNKNOWN';
      }
      elseif ($stage_missing) {
        $status = 'UNKNOWN';
      }
      elseif ($error_count > 0) {
        $status = 'FAIL';
      }
      elseif ($has_untyped_stage_errors) {
        $status = 'FAIL';
      }
      else {
        $status = 'PASS';
      }
      $rows[] = [
        'entity_type' => (string) $entity_type,
        'reference_count' => (int) $count,
        'status' => $status,
        'error_count' => $error_count,
      ];
    }

    return $rows;
  }

  /**
   * Collect unique quest ids for one storyline template definition.
   *
   * @return array<int, string>
   *   Sorted quest ids.
   */
  protected function collectTemplateQuestIds(array $template_data): array {
    $linked_quest_ids = array_keys($this->extractLinkedQuestMap($template_data));
    $scene_quest_ids = $this->collectSceneQuestIds($template_data);
    $quest_ids = array_values(array_unique(array_merge($linked_quest_ids, $scene_quest_ids)));
    sort($quest_ids);
    return $quest_ids;
  }

  /**
   * Collect per-dungeon room-contract diagnostics for referenced dungeon assets.
   *
   * @return array{
   *   rows: array<int, array{dungeon_id: string, status: string, entry_room: string, room_count: int, validated_room_count: int, errors: array<int, string>}>,
   *   errors: array<int, string>
   * }
   *   Dungeon validation rows and aggregate errors.
   */
  protected function collectDungeonRoomDiagnostics(array $template_data): array {
    if (!($this->storylineManager instanceof StorylineManagerService)) {
      return ['rows' => [], 'errors' => []];
    }

    $dungeon_ids = $this->extractReferencedDungeonIds($template_data);
    $rows = [];
    $aggregate_errors = [];
    foreach ($dungeon_ids as $dungeon_id) {
      $errors = [];
      $entry_room = '';
      $room_ids = [];
      $validated_room_count = 0;

      try {
        $dungeon_row = $this->storylineManager->getCanonicalDungeonTemplate($dungeon_id);
      }
      catch (\Throwable $e) {
        $errors[] = 'failed to load canonical dungeon row — ' . $e->getMessage();
        $dungeon_row = NULL;
      }

      if (!is_array($dungeon_row)) {
        $errors[] = 'canonical dungeon template row not found in dungeoncrawler_content_dungeons.';
      }
      else {
        $dungeon_data = $this->decodeJsonObject($dungeon_row['dungeon_data'] ?? NULL);
        if ($dungeon_data === []) {
          $errors[] = 'dungeon_data contract is required.';
        }
        else {
          $room_contract = $this->storylineManager->resolveCanonicalDungeonRoomContract($dungeon_data);
          $entry_room = $room_contract['entry_room_id'];
          $room_ids = $room_contract['room_ids'];
          if ($room_ids === []) {
            $errors[] = 'dungeon_data must define at least one room.';
          }
          if ($entry_room === '') {
            $errors[] = 'dungeon_data must define an entry room.';
          }
          elseif ($room_ids !== [] && !in_array($entry_room, $room_ids, TRUE)) {
            $errors[] = "entry room '{$entry_room}' must be included in its rooms.";
          }

          foreach ($room_ids as $room_id) {
            try {
              $room_row = $this->storylineManager->getCanonicalRoomTemplate($room_id);
            }
            catch (\Throwable $e) {
              $errors[] = "room '{$room_id}': failed to load canonical room row — " . $e->getMessage();
              continue;
            }

            if (!is_array($room_row)) {
              $errors[] = "room '{$room_id}' is missing from canonical room templates.";
              continue;
            }

            $layout_data = $this->decodeJsonObject($room_row['layout_data'] ?? NULL);
            $contents_data = $this->decodeJsonObject($room_row['contents_data'] ?? NULL);
            if ($layout_data === []) {
              $errors[] = "room '{$room_id}' layout_data contract is required.";
            }
            if ($contents_data === []) {
              $errors[] = "room '{$room_id}' contents_data contract is required.";
            }
            $validated_room_count++;
          }
        }
      }

      foreach ($errors as $error) {
        $aggregate_errors[] = "dungeon '{$dungeon_id}': {$error}";
      }
      $rows[] = [
        'dungeon_id' => $dungeon_id,
        'status' => $errors === [] ? 'PASS' : 'FAIL',
        'entry_room' => $entry_room,
        'room_count' => count($room_ids),
        'validated_room_count' => $validated_room_count,
        'errors' => array_values(array_unique($errors)),
      ];
    }

    usort($rows, static fn(array $a, array $b): int => strcasecmp(
      (string) ($a['dungeon_id'] ?? ''),
      (string) ($b['dungeon_id'] ?? '')
    ));

    return [
      'rows' => $rows,
      'errors' => array_values(array_unique($aggregate_errors)),
    ];
  }

  /**
   * Extract referenced dungeon ids from storyline definition payload.
   *
   * @return array<int, string>
   *   Sorted dungeon ids.
   */
  protected function extractReferencedDungeonIds(array $template_data): array {
    $dungeon_ids = [];
    foreach ((array) ($template_data['asset_references'] ?? []) as $reference) {
      if (!is_array($reference)) {
        continue;
      }
      if (strtolower(trim((string) ($reference['asset_type'] ?? ''))) !== 'dungeon') {
        continue;
      }
      $asset_id = trim((string) ($reference['asset_id'] ?? ''));
      if ($asset_id !== '') {
        $dungeon_ids[$asset_id] = $asset_id;
      }
    }

    $outline = is_array($template_data['metadata']['generated_outline'] ?? NULL)
      ? $template_data['metadata']['generated_outline']
      : [];
    $entry_dungeon_id = trim((string) ($outline['entry_dungeon']['dungeon_id'] ?? ''));
    if ($entry_dungeon_id !== '') {
      $dungeon_ids[$entry_dungeon_id] = $entry_dungeon_id;
    }
    foreach ((array) ($outline['dungeons'] ?? []) as $dungeon) {
      if (!is_array($dungeon)) {
        continue;
      }
      $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
      if ($dungeon_id !== '') {
        $dungeon_ids[$dungeon_id] = $dungeon_id;
      }
    }

    $ids = array_values($dungeon_ids);
    sort($ids);
    return $ids;
  }

  /**
   * Decode JSON/object-ish values to arrays.
   *
   * @param mixed $value
   *   Value to decode.
   *
   * @return array<string, mixed>
   *   Decoded array or [] when unavailable.
   */
  protected function decodeJsonObject(mixed $value): array {
    if (is_array($value)) {
      return $value;
    }
    if (!is_string($value) || trim($value) === '') {
      return [];
    }
    $decoded = json_decode($value, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * Stage 8 — collect per-quest canonical template diagnostics.
   *
   * @return array<int, array{quest_id: string, status: string, phase_count: int, objective_count: int, errors: array<int, string>}>
   *   Per-quest validation rows.
   */
  protected function collectQuestTemplateDiagnostics(array $template_data, string $selected_quest_id = ''): array {
    if (!($this->storylineManager instanceof StorylineManagerService)) {
      return [];
    }

    $selected_quest_id = trim($selected_quest_id);
    $quest_ids = $this->collectTemplateQuestIds($template_data);
    if ($selected_quest_id !== '') {
      if (!in_array($selected_quest_id, $quest_ids, TRUE)) {
        $quest_ids = [$selected_quest_id];
      }
      else {
        $quest_ids = array_values(array_filter($quest_ids, static fn(string $quest_id): bool => $quest_id === $selected_quest_id));
      }
    }

    $rows = [];
    foreach ($quest_ids as $quest_id) {
      $quest_id = trim((string) $quest_id);
      if ($quest_id === '') {
        continue;
      }
      $errors = [];
      $phase_count = 0;
      $objective_count = 0;
      $objective_phases = NULL;
      $load_failed = FALSE;

      try {
        $objective_phases = $this->storylineManager->getCanonicalQuestTemplateObjectivePhases($quest_id);
      }
      catch (\Throwable $e) {
        $load_failed = TRUE;
        $errors[] = 'failed to load objective phases — ' . $e->getMessage();
      }

      if (!$load_failed) {
        if ($objective_phases === NULL) {
          $errors[] = 'canonical quest row not found in dc_canonical_quests.';
        }
        elseif ($objective_phases === []) {
          $errors[] = 'objectives_schema payload is empty.';
        }
        else {
          foreach (array_values($objective_phases) as $phase_index => $phase) {
            if (!is_array($phase)) {
              $errors[] = "phase[{$phase_index}] must be an object.";
              continue;
            }
            $phase_count++;
            $raw_objectives = $phase['objectives'] ?? NULL;
            if (!is_array($raw_objectives)) {
              $errors[] = "phase[{$phase_index}].objectives must be an array.";
              continue;
            }
            if ($raw_objectives === []) {
              $errors[] = "phase[{$phase_index}].objectives is empty.";
              continue;
            }

            foreach (array_values($raw_objectives) as $objective_index => $objective) {
              $path = "phase[{$phase_index}].objectives[{$objective_index}]";
              if (!is_array($objective)) {
                $errors[] = "{$path} must be an object.";
                continue;
              }
              $objective_count++;
              if (trim((string) ($objective['objective_id'] ?? '')) === '') {
                $errors[] = "{$path}.objective_id is required.";
              }
              if (trim((string) ($objective['type'] ?? '')) === '') {
                $errors[] = "{$path}.type is required.";
              }
              if (!is_array($objective['completion_criteria'] ?? NULL)) {
                $errors[] = "{$path}.completion_criteria is required.";
              }
            }
          }
        }
      }

      $rows[] = [
        'quest_id' => $quest_id,
        'status' => $errors === [] ? 'PASS' : 'FAIL',
        'phase_count' => $phase_count,
        'objective_count' => $objective_count,
        'errors' => array_values(array_unique($errors)),
      ];
    }

    return $rows;
  }

  /**
   * Stage 6 — collect task contract errors for the Explorer diagnostic view.
   *
   * Loads DB quest template objective phases for each quest referenced by the
   * storyline and validates task (child) contracts. Returns errors only; does
   * not throw.
   *
   * @return array<int, string>
   */
  protected function collectTaskContractDiagnostics(array $template_data, string $selected_quest_id = ''): array {
    if (!($this->storylineManager instanceof StorylineManagerService)) {
      return [];
    }
    $selected_quest_id = trim($selected_quest_id);
    if ($selected_quest_id !== '' && !in_array($selected_quest_id, $this->collectTemplateQuestIds($template_data), TRUE)) {
      // Unlinked library quest selection is validated via quest-template contracts.
      // Task contracts depend on storyline scene linkage and are therefore skipped.
      return [];
    }
    $errors = [];
    $player_interaction_types = $this->objectiveTypeService?->getPlayerInteractionTypes()
      ?? ObjectiveTypeService::FALLBACK_PLAYER_INTERACTION_TYPES;
    $supports_children_types = $this->objectiveTypeService?->getSupportsChildrenTypes(TRUE)
      ?? ObjectiveTypeService::FALLBACK_SUPPORTS_CHILDREN_TYPES;
    $completion_kinds = $this->objectiveTypeService?->getCompletionKinds()
      ?? ObjectiveTypeService::FALLBACK_COMPLETION_KINDS;

    foreach ((array) ($template_data['chapters'] ?? []) as $chapter) {
      foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
        foreach ((array) ($scene['quest_ids'] ?? []) as $quest_id) {
          $quest_id = trim((string) $quest_id);
          if ($quest_id === '') {
            continue;
          }
          if ($selected_quest_id !== '' && $quest_id !== $selected_quest_id) {
            continue;
          }
          try {
            $phases = $this->storylineManager->getCanonicalQuestTemplateObjectivePhases($quest_id);
          }
          catch (\Throwable $e) {
            $errors[] = "quest.{$quest_id}: failed to load objective phases — " . $e->getMessage();
            continue;
          }
          if ($phases === NULL || $phases === []) {
            continue;
          }
          $task_ids_seen = [];

          foreach ($phases as $phase_index => $phase) {
            if (!is_array($phase)) {
              continue;
            }
            foreach ((array) ($phase['objectives'] ?? []) as $obj_index => $objective) {
              if (!is_array($objective)) {
                continue;
              }
              $children = is_array($objective['children'] ?? NULL) ? $objective['children'] : [];
              $obj_type = strtolower(trim((string) ($objective['type'] ?? '')));
              $obj_path = "quest.{$quest_id}.phase[{$phase_index}].objective[{$obj_index}]";
              if ($children === []) {
                if ($obj_type === 'composite') {
                  $errors[] = "{$obj_path}: composite objectives must include children tasks";
                }
                continue;
              }
              if (!in_array($obj_type, $supports_children_types, TRUE)) {
                $errors[] = "{$obj_path}: type '{$obj_type}' does not support children; use composite or escort";
                continue;
              }
              $criteria_kind = strtolower(trim((string) ($objective['completion_criteria']['kind'] ?? '')));
              if ($criteria_kind !== 'all_children') {
                $errors[] = "{$obj_path}: objective with children must use completion_criteria.kind=all_children";
              }
              foreach ($children as $task_index => $task) {
                if (!is_array($task)) {
                  $errors[] = "{$obj_path}.children[{$task_index}]: task must be an object";
                  continue;
                }
                $task_path = "{$obj_path}.children[{$task_index}]";
                $task_id = trim((string) ($task['objective_id'] ?? ''));
                if ($task_id === '') {
                  $errors[] = "{$task_path}: objective_id (task_id) is required";
                }
                else {
                  $dedup_key = $quest_id . '::' . $task_id;
                  if (isset($task_ids_seen[$dedup_key])) {
                    $errors[] = "{$task_path}: duplicate objective_id '{$task_id}' in quest '{$quest_id}'";
                  }
                  $task_ids_seen[$dedup_key] = TRUE;
                }
                if (trim((string) ($task['description'] ?? '')) === '') {
                  $errors[] = "{$task_path}: description is required";
                }
                $task_criteria = $task['completion_criteria'] ?? NULL;
                if (!is_array($task_criteria)) {
                  $errors[] = "{$task_path}: completion_criteria is required";
                }
                else {
                  $kind = strtolower(trim((string) ($task_criteria['kind'] ?? '')));
                  if (!in_array($kind, $completion_kinds, TRUE)) {
                    $errors[] = "{$task_path}: completion_criteria.kind must be count, flag, or all_children";
                  }
                  if (trim((string) ($task_criteria['metric'] ?? '')) === '') {
                    $errors[] = "{$task_path}: completion_criteria.metric is required";
                  }
                  if (trim((string) ($task_criteria['description'] ?? '')) === '') {
                    $errors[] = "{$task_path}: completion_criteria.description is required";
                  }
                }
                $task_type = strtolower(trim((string) ($task['type'] ?? '')));
                if (in_array($task_type, $player_interaction_types, TRUE) && trim((string) ($task['next_step'] ?? '')) === '') {
                  $errors[] = "{$task_path}: next_step is required for player-interaction task type '{$task_type}'";
                }
              }
            }
          }
        }
      }
    }
    return array_values(array_unique($errors));
  }

  /**
   * Stage 7 — collect entity linkage errors for the Explorer diagnostic view.
   *
   * Builds entity registry from the template definition and validates refs in
   * DB quest template objectives. Returns errors only; does not throw.
   *
   * @return array<int, string>
   */
  protected function collectEntityLinkageDiagnostics(array $template_data, string $selected_quest_id = ''): array {
    if (!($this->storylineManager instanceof StorylineManagerService)) {
      return [];
    }
    $selected_quest_id = trim($selected_quest_id);
    if ($selected_quest_id !== '' && !in_array($selected_quest_id, $this->collectTemplateQuestIds($template_data), TRUE)) {
      // Unlinked library quest selection is validated via quest-template contracts.
      // Entity-linkage checks depend on storyline anchors and are therefore skipped.
      return [];
    }

    // Build entity registry from storyline definition.
    $errors = [];
    $actors = [];
    $locations = [];
    $items = [];
    $target_registry = [];

    foreach ((array) ($template_data['contacts'] ?? []) as $contact) {
      $entity_id = trim((string) ($contact['entity_id'] ?? ''));
      if ($entity_id !== '') {
        $actors[$entity_id] = TRUE;
        $target_registry[$entity_id] = TRUE;
      }
    }
    foreach ((array) ($template_data['asset_references'] ?? []) as $ref) {
      $asset_id = trim((string) ($ref['asset_id'] ?? ''));
      if ($asset_id === '') {
        continue;
      }
      $target_registry[$asset_id] = TRUE;
      $asset_type = strtolower(trim((string) ($ref['asset_type'] ?? '')));
      if ($asset_type === 'npc') {
        $actors[$asset_id] = TRUE;
      }
      elseif (in_array($asset_type, ['room', 'location'], TRUE)) {
        $locations[$asset_id] = TRUE;
      }
      elseif ($asset_type === 'item') {
        $items[$asset_id] = TRUE;
      }
    }
    $outline = is_array($template_data['metadata']['generated_outline'] ?? NULL) ? $template_data['metadata']['generated_outline'] : [];
    $big_boss_id = trim((string) ($outline['big_boss']['boss_id'] ?? ''));
    if ($big_boss_id !== '') {
      $actors[$big_boss_id] = TRUE;
      $target_registry[$big_boss_id] = TRUE;
    }
    foreach ((array) ($outline['sub_bosses'] ?? []) as $boss) {
      $boss_id = trim((string) ($boss['boss_id'] ?? ''));
      if ($boss_id !== '') {
        $actors[$boss_id] = TRUE;
        $target_registry[$boss_id] = TRUE;
      }
    }
    foreach ((array) ($template_data['chapters'] ?? []) as $chapter) {
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      if ($chapter_id !== '') {
        $locations[$chapter_id] = TRUE;
        $target_registry[$chapter_id] = TRUE;
      }
      foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
        $scene_id = trim((string) ($scene['scene_id'] ?? ''));
        if ($scene_id !== '') {
          $locations[$scene_id] = TRUE;
          $target_registry[$scene_id] = TRUE;
        }
      }
    }
    $canonical_index = $this->storylineManager->getCanonicalLocationTemplateIndex();
    foreach ((array) ($canonical_index['errors'] ?? []) as $canonical_error) {
      $errors[] = (string) $canonical_error;
    }
    foreach (array_keys((array) ($canonical_index['room_ids'] ?? [])) as $room_id) {
      $locations[(string) $room_id] = TRUE;
      $target_registry[(string) $room_id] = TRUE;
    }
    foreach (array_keys((array) ($canonical_index['dungeon_ids'] ?? [])) as $dungeon_id) {
      $locations[(string) $dungeon_id] = TRUE;
      $target_registry[(string) $dungeon_id] = TRUE;
    }

    $strict_actor_target_types = $this->objectiveTypeService?->getStrictActorTargetTypes()
      ?? ObjectiveTypeService::FALLBACK_STRICT_ACTOR_TARGET_TYPES;
    $anchored_target_types = $this->objectiveTypeService?->getAnchoredTargetTypes()
      ?? ObjectiveTypeService::FALLBACK_ANCHORED_TARGET_TYPES;

    foreach ((array) ($template_data['chapters'] ?? []) as $chapter) {
      foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
        foreach ((array) ($scene['quest_ids'] ?? []) as $quest_id) {
          $quest_id = trim((string) $quest_id);
          if ($quest_id === '') {
            continue;
          }
          if ($selected_quest_id !== '' && $quest_id !== $selected_quest_id) {
            continue;
          }
          $phases = $this->loadQuestObjectivePhasesForDiagnostics($quest_id, $errors, FALSE);
          if ($phases === NULL || $phases === []) {
            continue;
          }
          foreach ($phases as $phase_index => $phase) {
            if (!is_array($phase)) {
              continue;
            }
            foreach ((array) ($phase['objectives'] ?? []) as $obj_index => $objective) {
              if (!is_array($objective)) {
                continue;
              }
              $obj_path = "quest.{$quest_id}.phase[{$phase_index}].objective[{$obj_index}]";
              $obj_type = strtolower(trim((string) ($objective['type'] ?? '')));
              foreach (['target', 'target_id'] as $field) {
                $target = trim((string) ($objective[$field] ?? ''));
                if ($target === '') {
                  continue;
                }
                if (in_array($obj_type, $strict_actor_target_types, TRUE) && !isset($actors[$target])) {
                  $errors[] = "{$obj_path}: {$field} '{$target}' not in actor registry";
                }
                elseif (in_array($obj_type, $anchored_target_types, TRUE) && !isset($target_registry[$target])) {
                  $errors[] = "{$obj_path}: {$field} '{$target}' not in anchored entity registry";
                }
              }
              foreach (['location', 'location_id', 'destination', 'destination_id'] as $field) {
                $ref = trim((string) ($objective[$field] ?? ''));
                if ($ref !== '' && !isset($locations[$ref])) {
                  $errors[] = "{$obj_path}: {$field} '{$ref}' not in entity registry";
                }
              }
              $item_ref = trim((string) ($objective['item'] ?? ''));
              if ($item_ref !== '' && !isset($items[$item_ref])) {
                $errors[] = "{$obj_path}: item '{$item_ref}' not in entity registry";
              }
              foreach ((array) ($objective['children'] ?? []) as $task_index => $task) {
                if (!is_array($task)) {
                  continue;
                }
                $task_path = "{$obj_path}.children[{$task_index}]";
                $task_type = strtolower(trim((string) ($task['type'] ?? '')));
                foreach (['target', 'target_id'] as $field) {
                  $task_target = trim((string) ($task[$field] ?? ''));
                  if ($task_target === '') {
                    continue;
                  }
                  if (in_array($task_type, $strict_actor_target_types, TRUE) && !isset($actors[$task_target])) {
                    $errors[] = "{$task_path}: {$field} '{$task_target}' not in actor registry";
                  }
                  elseif (in_array($task_type, $anchored_target_types, TRUE) && !isset($target_registry[$task_target])) {
                    $errors[] = "{$task_path}: {$field} '{$task_target}' not in anchored entity registry";
                  }
                }
                foreach (['location', 'location_id', 'destination', 'destination_id'] as $field) {
                  $ref = trim((string) ($task[$field] ?? ''));
                  if ($ref !== '' && !isset($locations[$ref])) {
                    $errors[] = "{$task_path}: {$field} '{$ref}' not in entity registry";
                  }
                }
                $task_item = trim((string) ($task['item'] ?? ''));
                if ($task_item !== '' && !isset($items[$task_item])) {
                  $errors[] = "{$task_path}: item '{$task_item}' not in entity registry";
                }
              }
            }
          }
        }
      }
    }
    return array_values(array_unique($errors));
  }

  /**
   * Collect explicit actor/location validation coverage rows for Explorer tables.
   *
   * @return array{
   *   actors: array<int, array{actor_id: string, status: string, anchor_sources: string, reference_count: int, details: string}>,
   *   locations: array<int, array{location_id: string, status: string, anchor_sources: string, reference_count: int, details: string}>
   * }
   *   Explicit per-actor and per-location validation rows.
   */
  protected function collectActorLocationValidationDiagnostics(array $template_data, string $selected_quest_id = ''): array {
    if (!($this->storylineManager instanceof StorylineManagerService)) {
      return ['actors' => [], 'locations' => []];
    }
    $selected_quest_id = trim($selected_quest_id);
    if ($selected_quest_id !== '' && !in_array($selected_quest_id, $this->collectTemplateQuestIds($template_data), TRUE)) {
      return ['actors' => [], 'locations' => []];
    }

    $actor_anchor_sources = [];
    $location_anchor_sources = [];
    $actor_reference_paths = [];
    $location_reference_paths = [];

    $add_anchor_source = static function (array &$bucket, string $id, string $source): void {
      $id = trim($id);
      $source = trim($source);
      if ($id === '' || $source === '') {
        return;
      }
      if (!isset($bucket[$id])) {
        $bucket[$id] = [];
      }
      $bucket[$id][$source] = TRUE;
    };
    $add_reference_path = static function (array &$bucket, string $id, string $path): void {
      $id = trim($id);
      $path = trim($path);
      if ($id === '' || $path === '') {
        return;
      }
      if (!isset($bucket[$id])) {
        $bucket[$id] = [];
      }
      $bucket[$id][$path] = TRUE;
    };

    foreach ((array) ($template_data['contacts'] ?? []) as $contact_index => $contact) {
      $entity_id = trim((string) (is_array($contact) ? ($contact['entity_id'] ?? '') : ''));
      $add_anchor_source($actor_anchor_sources, $entity_id, "contacts[{$contact_index}]");
    }
    foreach ((array) ($template_data['asset_references'] ?? []) as $asset_index => $ref) {
      if (!is_array($ref)) {
        continue;
      }
      $asset_id = trim((string) ($ref['asset_id'] ?? ''));
      if ($asset_id === '') {
        continue;
      }
      $asset_type = strtolower(trim((string) ($ref['asset_type'] ?? '')));
      if ($asset_type === 'npc') {
        $add_anchor_source($actor_anchor_sources, $asset_id, "asset_references[{$asset_index}]");
      }
      elseif (in_array($asset_type, ['room', 'location', 'dungeon'], TRUE)) {
        $add_anchor_source($location_anchor_sources, $asset_id, "asset_references[{$asset_index}]");
      }
    }

    $outline = is_array($template_data['metadata']['generated_outline'] ?? NULL) ? $template_data['metadata']['generated_outline'] : [];
    $big_boss_id = trim((string) ($outline['big_boss']['boss_id'] ?? ''));
    $add_anchor_source($actor_anchor_sources, $big_boss_id, 'metadata.generated_outline.big_boss');
    foreach ((array) ($outline['sub_bosses'] ?? []) as $boss_index => $boss) {
      $boss_id = trim((string) (is_array($boss) ? ($boss['boss_id'] ?? '') : ''));
      $add_anchor_source($actor_anchor_sources, $boss_id, "metadata.generated_outline.sub_bosses[{$boss_index}]");
    }
    $entry_dungeon_id = trim((string) ($outline['entry_dungeon']['dungeon_id'] ?? ''));
    $entry_room_id = trim((string) ($outline['entry_dungeon']['entrance_room_id'] ?? ''));
    $add_anchor_source($location_anchor_sources, $entry_dungeon_id, 'metadata.generated_outline.entry_dungeon.dungeon_id');
    $add_anchor_source($location_anchor_sources, $entry_room_id, 'metadata.generated_outline.entry_dungeon.entrance_room_id');
    foreach ((array) ($outline['dungeons'] ?? []) as $dungeon_index => $dungeon) {
      if (!is_array($dungeon)) {
        continue;
      }
      $dungeon_id = trim((string) ($dungeon['dungeon_id'] ?? ''));
      $add_anchor_source($location_anchor_sources, $dungeon_id, "metadata.generated_outline.dungeons[{$dungeon_index}].dungeon_id");
      foreach ((array) ($dungeon['rooms'] ?? []) as $room_index => $room) {
        $room_id = trim((string) (is_array($room) ? ($room['room_id'] ?? '') : ''));
        $add_anchor_source($location_anchor_sources, $room_id, "metadata.generated_outline.dungeons[{$dungeon_index}].rooms[{$room_index}].room_id");
      }
    }

    foreach ((array) ($template_data['chapters'] ?? []) as $chapter_index => $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      $add_anchor_source($location_anchor_sources, $chapter_id, "chapters[{$chapter_index}].chapter_id");
      foreach ((array) ($chapter['scenes'] ?? []) as $scene_index => $scene) {
        $scene_id = trim((string) (is_array($scene) ? ($scene['scene_id'] ?? '') : ''));
        $add_anchor_source($location_anchor_sources, $scene_id, "chapters[{$chapter_index}].scenes[{$scene_index}].scene_id");
      }
    }

    $canonical_index = $this->storylineManager->getCanonicalLocationTemplateIndex();
    $canonical_location_ids = [];
    foreach (array_keys((array) ($canonical_index['room_ids'] ?? [])) as $room_id) {
      $canonical_location_ids[(string) $room_id] = TRUE;
    }
    foreach (array_keys((array) ($canonical_index['dungeon_ids'] ?? [])) as $dungeon_id) {
      $canonical_location_ids[(string) $dungeon_id] = TRUE;
    }

    $strict_actor_target_types = $this->objectiveTypeService?->getStrictActorTargetTypes()
      ?? ObjectiveTypeService::FALLBACK_STRICT_ACTOR_TARGET_TYPES;
    foreach ((array) ($template_data['chapters'] ?? []) as $chapter) {
      foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
        foreach ((array) ($scene['quest_ids'] ?? []) as $quest_id) {
          $quest_id = trim((string) $quest_id);
          if ($quest_id === '') {
            continue;
          }
          if ($selected_quest_id !== '' && $quest_id !== $selected_quest_id) {
            continue;
          }
          $phases = $this->loadQuestObjectivePhasesForDiagnostics($quest_id, $location_reference_paths, TRUE);
          if (!is_array($phases) || $phases === []) {
            continue;
          }

          foreach ($phases as $phase_index => $phase) {
            if (!is_array($phase)) {
              continue;
            }
            foreach ((array) ($phase['objectives'] ?? []) as $obj_index => $objective) {
              if (!is_array($objective)) {
                continue;
              }
              $obj_path = "quest.{$quest_id}.phase[{$phase_index}].objective[{$obj_index}]";
              $obj_type = strtolower(trim((string) ($objective['type'] ?? '')));
              foreach (['target', 'target_id'] as $field) {
                $target = trim((string) ($objective[$field] ?? ''));
                if ($target !== '' && in_array($obj_type, $strict_actor_target_types, TRUE)) {
                  $add_reference_path($actor_reference_paths, $target, "{$obj_path}.{$field}");
                }
              }
              foreach (['location', 'location_id', 'destination', 'destination_id'] as $field) {
                $location_ref = trim((string) ($objective[$field] ?? ''));
                if ($location_ref !== '') {
                  $add_reference_path($location_reference_paths, $location_ref, "{$obj_path}.{$field}");
                }
              }

              foreach ((array) ($objective['children'] ?? []) as $task_index => $task) {
                if (!is_array($task)) {
                  continue;
                }
                $task_path = "{$obj_path}.children[{$task_index}]";
                $task_type = strtolower(trim((string) ($task['type'] ?? '')));
                foreach (['target', 'target_id'] as $field) {
                  $task_target = trim((string) ($task[$field] ?? ''));
                  if ($task_target !== '' && in_array($task_type, $strict_actor_target_types, TRUE)) {
                    $add_reference_path($actor_reference_paths, $task_target, "{$task_path}.{$field}");
                  }
                }
                foreach (['location', 'location_id', 'destination', 'destination_id'] as $field) {
                  $task_location_ref = trim((string) ($task[$field] ?? ''));
                  if ($task_location_ref !== '') {
                    $add_reference_path($location_reference_paths, $task_location_ref, "{$task_path}.{$field}");
                  }
                }
              }
            }
          }
        }
      }
    }

    if (\Drupal::hasService('database')) {
      $database = \Drupal::database();
      $schema = $database->schema();
      $template_id = trim((string) ($template_data['template_id'] ?? ''));
      if (
        $template_id !== ''
        && $schema->tableExists('dc_campaign_storylines')
        && $schema->tableExists('dc_campaign_objective_refs')
        && $schema->tableExists('dc_campaign_locations')
      ) {
        $runtime_scopes = $database->select('dc_campaign_storylines', 's')
          ->fields('s', ['campaign_id', 'storyline_id'])
          ->condition('template_id', $template_id)
          ->execute()
          ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        foreach ($runtime_scopes as $scope) {
          $campaign_id = (int) ($scope['campaign_id'] ?? 0);
          $runtime_storyline_id = trim((string) ($scope['storyline_id'] ?? ''));
          if ($campaign_id <= 0 || $runtime_storyline_id === '') {
            continue;
          }

          if ($schema->tableExists('dc_campaign_characters')) {
            $character_rows = $database->select('dc_campaign_characters', 'c')
              ->fields('c', ['instance_id'])
              ->condition('campaign_id', $campaign_id)
              ->condition('type', 'npc')
              ->execute()
              ->fetchCol() ?: [];
            foreach ($character_rows as $instance_id) {
              $instance_id = trim((string) $instance_id);
              if ($instance_id !== '') {
                $add_anchor_source($actor_anchor_sources, $instance_id, "runtime_campaign_characters[{$campaign_id}]");
              }
            }
          }

          $runtime_ref_rows = $database->select('dc_campaign_objective_refs', 'r')
            ->fields('r', ['quest_id', 'objective_path', 'ref_type', 'ref_id'])
            ->condition('campaign_id', $campaign_id)
            ->condition('storyline_id', $runtime_storyline_id)
            ->execute()
            ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
          foreach ($runtime_ref_rows as $runtime_ref_row) {
            $ref_type = trim((string) ($runtime_ref_row['ref_type'] ?? ''));
            $ref_id = trim((string) ($runtime_ref_row['ref_id'] ?? ''));
            if ($ref_id === '') {
              continue;
            }
            $ref_path = 'runtime.' . $campaign_id . '.' . $runtime_storyline_id . '.'
              . trim((string) ($runtime_ref_row['quest_id'] ?? '')) . '.'
              . trim((string) ($runtime_ref_row['objective_path'] ?? ''));
            if ($ref_type === 'target') {
              $add_reference_path($actor_reference_paths, $ref_id, $ref_path);
            }
            elseif ($ref_type === 'location') {
              $add_reference_path($location_reference_paths, $ref_id, $ref_path);
            }
          }

          $runtime_location_rows = $database->select('dc_campaign_locations', 'l')
            ->fields('l', ['location_id', 'source_type'])
            ->condition('campaign_id', $campaign_id)
            ->condition('storyline_id', $runtime_storyline_id)
            ->execute()
            ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
          foreach ($runtime_location_rows as $runtime_location_row) {
            $location_id = trim((string) ($runtime_location_row['location_id'] ?? ''));
            if ($location_id === '') {
              continue;
            }
            $source_type = trim((string) ($runtime_location_row['source_type'] ?? ''));
            $add_anchor_source(
              $location_anchor_sources,
              $location_id,
              'runtime_location_registry[' . $campaign_id . ':' . $runtime_storyline_id . ':' . ($source_type !== '' ? $source_type : 'unknown') . ']'
            );
          }
        }
      }
    }

    $actor_ids = array_values(array_unique(array_merge(array_keys($actor_anchor_sources), array_keys($actor_reference_paths))));
    sort($actor_ids);
    $actor_rows = [];
    foreach ($actor_ids as $actor_id) {
      $sources = array_keys($actor_anchor_sources[$actor_id] ?? []);
      sort($sources);
      $refs = array_keys($actor_reference_paths[$actor_id] ?? []);
      sort($refs);
      $actor_rows[] = [
        'actor_id' => $actor_id,
        'status' => $refs !== [] && $sources === [] ? 'FAIL' : 'PASS',
        'anchor_sources' => $sources === [] ? '-' : implode(', ', $sources),
        'reference_count' => count($refs),
        'details' => $refs === [] ? 'No strict actor objective references in current scope.' : implode('; ', $refs),
      ];
    }

    $location_ids = array_values(array_unique(array_merge(array_keys($location_anchor_sources), array_keys($location_reference_paths))));
    sort($location_ids);
    $location_rows = [];
    foreach ($location_ids as $location_id) {
      $sources = array_keys($location_anchor_sources[$location_id] ?? []);
      if (isset($canonical_location_ids[$location_id])) {
        $sources[] = 'canonical_location_index';
      }
      $sources = array_values(array_unique($sources));
      sort($sources);
      $refs = array_keys($location_reference_paths[$location_id] ?? []);
      sort($refs);
      $location_rows[] = [
        'location_id' => $location_id,
        'status' => $refs !== [] && $sources === [] ? 'FAIL' : 'PASS',
        'anchor_sources' => $sources === [] ? '-' : implode(', ', $sources),
        'reference_count' => count($refs),
        'details' => $refs === [] ? 'No location objective references in current scope.' : implode('; ', $refs),
      ];
    }

    return [
      'actors' => $actor_rows,
      'locations' => $location_rows,
    ];
  }

  /**
   * Load canonical quest objective phases for diagnostics with explicit policy.
   *
   * @param array<int|string, mixed> $errors
   *   Error collector for non-throwing mode.
   * @param bool $throw_on_error
   *   When true, raise RuntimeException instead of appending diagnostics.
   *
   * @return array<int, mixed>|null
   *   Objective phases, or NULL if unavailable in non-throwing mode.
   */
  protected function loadQuestObjectivePhasesForDiagnostics(string $quest_id, array &$errors, bool $throw_on_error): ?array {
    try {
      return $this->storylineManager->getCanonicalQuestTemplateObjectivePhases($quest_id);
    }
    catch (\Throwable $e) {
      if ($throw_on_error) {
        throw new \RuntimeException(
          sprintf(
            'Failed to load canonical quest template objective phases for "%s": %s',
            $quest_id,
            $e->getMessage()
          ),
          0,
          $e
        );
      }
      $errors[] = sprintf(
        'quest.%s: failed to load canonical quest template objective phases: %s',
        $quest_id,
        $e->getMessage()
      );
      return NULL;
    }
  }

  /**
   * Build canonical process-flow table for chapter/scene/quest progression.
   */
  protected function buildCanonicalProcessFlowTable(string $selected_template_id, array $template_data): array {
    $rows = [];
    $step = 1;
    $chapters = array_values(array_filter(is_array($template_data['chapters'] ?? NULL) ? $template_data['chapters'] : [], 'is_array'));
    foreach ($chapters as $chapter) {
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      $scenes = array_values(array_filter(is_array($chapter['scenes'] ?? NULL) ? $chapter['scenes'] : [], 'is_array'));
      foreach ($scenes as $scene) {
        $scene_id = trim((string) ($scene['scene_id'] ?? ''));
        $quest_ids = array_values(array_filter(array_map('strval', is_array($scene['quest_ids'] ?? NULL) ? $scene['quest_ids'] : [])));
        $rows[] = [
          (string) $step++,
          $chapter_id,
          $scene_id,
          $quest_ids !== [] ? implode(', ', $quest_ids) : '-',
        ];
      }
    }

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['card', 'mb-4']],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card-body']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#attributes' => ['class' => ['h5', 'mb-3']],
          '#value' => (string) $this->t('Canonical Process Flow (@template)', ['@template' => $selected_template_id !== '' ? $selected_template_id : 'none']),
        ],
        'table' => [
          '#type' => 'table',
          '#header' => ['Step', 'Chapter', 'Scene', 'Scene quest_ids'],
          '#rows' => $rows,
          '#empty' => $this->t('No chapter/scene flow is defined for this template.'),
        ],
      ],
    ];
  }

  /**
   * Build a collapsible parent/child trace of the full storyline flow.
   */
  protected function buildStorylineTraceAccordion(string $selected_template_id, array $template_data): array {
    $normalized = $template_data;
    $normalization_error = '';
    if ($this->storylineManager instanceof StorylineManagerService) {
      try {
        $normalized = $this->storylineManager->normalizeStorylineDefinition($template_data);
      }
      catch (\Throwable $e) {
        $normalization_error = $e->getMessage();
      }
    }

    $chapters = array_values(array_filter(is_array($normalized['chapters'] ?? NULL) ? $normalized['chapters'] : [], 'is_array'));
    $linked_quests = $this->extractLinkedQuestMap($normalized);
    $scene_quest_ids = $this->collectSceneQuestIds($normalized);
    $all_quest_ids = array_values(array_unique(array_merge(array_keys($linked_quests), $scene_quest_ids)));
    sort($all_quest_ids);

    $quest_phase_map = [];
    $quest_phase_errors = [];
    foreach ($all_quest_ids as $quest_id) {
      if (!($this->storylineManager instanceof StorylineManagerService)) {
        $quest_phase_errors[$quest_id] = 'Storyline manager service unavailable for objective lookup.';
        continue;
      }
      try {
        $quest_phase_map[$quest_id] = $this->storylineManager->getCanonicalQuestTemplateObjectivePhases($quest_id);
      }
      catch (\Throwable $e) {
        $quest_phase_errors[$quest_id] = $e->getMessage();
      }
    }

    $scene_count = 0;
    foreach ($chapters as $chapter) {
      $scene_count += count(array_values(array_filter(is_array($chapter['scenes'] ?? NULL) ? $chapter['scenes'] : [], 'is_array')));
    }

    $chapter_nodes = [];
    foreach ($chapters as $chapter) {
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      $chapter_name = trim((string) ($chapter['name'] ?? ''));
      $chapter_label = $chapter_name !== '' ? $chapter_name : $chapter_id;
      if ($chapter_label === '') {
        $chapter_label = 'Unnamed chapter';
      }

      $scene_nodes = [];
      $scenes = array_values(array_filter(is_array($chapter['scenes'] ?? NULL) ? $chapter['scenes'] : [], 'is_array'));
      foreach ($scenes as $scene) {
        $scene_id = trim((string) ($scene['scene_id'] ?? ''));
        $scene_name = trim((string) ($scene['name'] ?? ''));
        $scene_label = $scene_name !== '' ? $scene_name : $scene_id;
        if ($scene_label === '') {
          $scene_label = 'Unnamed scene';
        }

        $scene_quests = array_values(array_filter(array_map('strval', is_array($scene['quest_ids'] ?? NULL) ? $scene['quest_ids'] : []), static fn(string $id): bool => trim($id) !== ''));
        $quest_nodes = [];
        foreach ($scene_quests as $quest_id) {
          $quest_id = trim($quest_id);
          if ($quest_id === '') {
            continue;
          }
          $quest_nodes[] = $this->buildQuestTraceNode(
            $quest_id,
            $linked_quests[$quest_id] ?? [],
            $quest_phase_map[$quest_id] ?? NULL,
            $quest_phase_errors[$quest_id] ?? ''
          );
        }
        if ($quest_nodes === []) {
          $quest_nodes[] = '<div class="text-muted small mb-2">No quests linked to this scene.</div>';
        }

        $scene_nodes[] = $this->renderTraceDetails(
          "Scene: {$scene_label}",
          [
            $this->buildTraceKeyValueTable([
              'scene_id' => $scene_id,
              'name' => $scene_name,
              'quest_count' => count($scene_quests),
            ]),
            $this->renderTraceDetails('Quest flow', $quest_nodes, FALSE),
          ],
          FALSE
        );
      }
      if ($scene_nodes === []) {
        $scene_nodes[] = '<div class="text-muted small mb-2">No scenes configured.</div>';
      }

      $chapter_nodes[] = $this->renderTraceDetails(
        "Chapter: {$chapter_label}",
        [
          $this->buildTraceKeyValueTable([
            'chapter_id' => $chapter_id,
            'name' => $chapter_name,
            'scene_count' => count($scenes),
          ]),
          $this->renderTraceDetails('Scenes', $scene_nodes, FALSE),
        ],
        FALSE
      );
    }
    if ($chapter_nodes === []) {
      $chapter_nodes[] = '<div class="text-muted small mb-2">No chapters configured.</div>';
    }

    $linked_quest_nodes = [];
    foreach ($all_quest_ids as $quest_id) {
      $linked_quest_nodes[] = $this->buildQuestTraceNode(
        $quest_id,
        $linked_quests[$quest_id] ?? [],
        $quest_phase_map[$quest_id] ?? NULL,
        $quest_phase_errors[$quest_id] ?? ''
      );
    }
    if ($linked_quest_nodes === []) {
      $linked_quest_nodes[] = '<div class="text-muted small mb-2">No linked quests configured.</div>';
    }

    $contact_nodes = [];
    $contacts = array_values(array_filter(is_array($normalized['contacts'] ?? NULL) ? $normalized['contacts'] : [], 'is_array'));
    foreach ($contacts as $contact) {
      $contact_label = trim((string) ($contact['display_name'] ?? ''));
      if ($contact_label === '') {
        $contact_label = trim((string) ($contact['contact_id'] ?? ''));
      }
      if ($contact_label === '') {
        $contact_label = 'Unnamed contact';
      }
      $contact_nodes[] = $this->renderTraceDetails(
        "Contact: {$contact_label}",
        [
          $this->buildTraceKeyValueTable([
            'contact_id' => (string) ($contact['contact_id'] ?? ''),
            'entity_id' => (string) ($contact['entity_id'] ?? ''),
            'entity_type' => (string) ($contact['entity_type'] ?? ''),
            'role' => (string) ($contact['role'] ?? ''),
            'chapter_id' => (string) ($contact['chapter_id'] ?? ''),
            'scene_id' => (string) ($contact['scene_id'] ?? ''),
            'availability' => $contact['availability'] ?? '',
            'relationship_state' => $contact['relationship_state'] ?? '',
            'introduces_to' => $contact['introduces_to'] ?? [],
          ]),
        ],
        FALSE
      );
    }
    if ($contact_nodes === []) {
      $contact_nodes[] = '<div class="text-muted small mb-2">No contacts configured.</div>';
    }

    $asset_nodes = [];
    $assets = array_values(array_filter(is_array($normalized['asset_references'] ?? NULL) ? $normalized['asset_references'] : [], 'is_array'));
    foreach ($assets as $asset) {
      $asset_id = trim((string) ($asset['asset_id'] ?? ''));
      $asset_type = trim((string) ($asset['asset_type'] ?? 'asset'));
      $asset_label = $asset_id !== '' ? "{$asset_type}: {$asset_id}" : 'Unnamed asset';
      $asset_nodes[] = $this->renderTraceDetails(
        $asset_label,
        [
          $this->buildTraceKeyValueTable([
            'asset_id' => $asset_id,
            'asset_type' => $asset_type,
            'asset_role' => (string) ($asset['asset_role'] ?? ''),
            'chapter_id' => (string) ($asset['chapter_id'] ?? ''),
            'scene_id' => (string) ($asset['scene_id'] ?? ''),
            'source_scope' => $asset['source_scope'] ?? '',
            'notes' => $asset['notes'] ?? '',
            'link_data' => $asset['link_data'] ?? [],
          ]),
        ],
        FALSE
      );
    }
    if ($asset_nodes === []) {
      $asset_nodes[] = '<div class="text-muted small mb-2">No asset references configured.</div>';
    }

    $root_children = [];
    if ($normalization_error !== '') {
      $root_children[] = '<div class="alert alert-warning py-2 px-3 mb-2">'
        . Html::escape('Normalization warning: ' . $normalization_error)
        . '</div>';
    }
    $root_children[] = $this->buildTraceKeyValueTable([
      'template_id' => (string) ($normalized['template_id'] ?? $selected_template_id),
      'name' => (string) ($normalized['name'] ?? ''),
      'schema_version' => (string) ($normalized['schema_version'] ?? ''),
      'storyline_type' => (string) ($normalized['storyline_type'] ?? ''),
      'level_range' => (string) ($normalized['level_range'] ?? ''),
      'chapter_count' => count($chapters),
      'scene_count' => $scene_count,
      'quest_count' => count($all_quest_ids),
      'tags' => $normalized['tags'] ?? [],
    ]);
    $root_children[] = $this->renderTraceDetails('Chapter → Scene → Quest process flow', $chapter_nodes, TRUE);
    $root_children[] = $this->renderTraceDetails('Linked quest registry', $linked_quest_nodes, FALSE);
    $root_children[] = $this->renderTraceDetails('Contacts', $contact_nodes, FALSE);
    $root_children[] = $this->renderTraceDetails('Asset references', $asset_nodes, FALSE);

    $summary = $selected_template_id !== '' ? "Storyline Trace: {$selected_template_id}" : 'Storyline Trace';
    $trace_markup = $this->renderTraceDetails($summary, $root_children, TRUE);

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['card', 'mb-4']],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card-body']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#attributes' => ['class' => ['h5', 'mb-3']],
          '#value' => (string) $this->t('Storyline Accordion Trace'),
        ],
        'summary' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#attributes' => ['class' => ['text-muted', 'mb-3']],
          '#value' => (string) $this->t('Trace the complete parent/child storyline flow from chapters and scenes to DB-authoritative quest objective phases.'),
        ],
        'trace' => [
          '#markup' => Markup::create($trace_markup),
        ],
      ],
    ];
  }

  /**
   * Extract linked quest metadata indexed by quest id.
   *
   * @return array<string, array<string, mixed>>
   *   Linked quest map keyed by quest id.
   */
  protected function extractLinkedQuestMap(array $template_data): array {
    $linked_quests = [];
    $raw = is_array($template_data['linked_quests'] ?? NULL) ? $template_data['linked_quests'] : [];
    foreach ($raw as $entry_key => $entry) {
      if (is_string($entry) && trim($entry) !== '') {
        $linked_quests[trim($entry)] = ['quest_id' => trim($entry)];
        continue;
      }
      if (!is_array($entry)) {
        continue;
      }
      $quest_id = trim((string) ($entry['quest_id'] ?? (is_string($entry_key) ? $entry_key : '')));
      if ($quest_id === '') {
        continue;
      }
      $linked_quests[$quest_id] = $entry + ['quest_id' => $quest_id];
    }
    return $linked_quests;
  }

  /**
   * Collect quest ids attached to chapter scenes.
   *
   * @return array<int, string>
   *   Unique quest ids.
   */
  protected function collectSceneQuestIds(array $template_data): array {
    $quest_ids = [];
    $chapters = array_values(array_filter(is_array($template_data['chapters'] ?? NULL) ? $template_data['chapters'] : [], 'is_array'));
    foreach ($chapters as $chapter) {
      $scenes = array_values(array_filter(is_array($chapter['scenes'] ?? NULL) ? $chapter['scenes'] : [], 'is_array'));
      foreach ($scenes as $scene) {
        foreach ((is_array($scene['quest_ids'] ?? NULL) ? $scene['quest_ids'] : []) as $quest_id) {
          $quest_id = trim((string) $quest_id);
          if ($quest_id === '') {
            continue;
          }
          $quest_ids[$quest_id] = $quest_id;
        }
      }
    }
    return array_values($quest_ids);
  }

  /**
   * Build one quest trace node including DB-backed objective-phase detail.
   */
  protected function buildQuestTraceNode(string $quest_id, array $quest_meta, ?array $objective_phases, string $error_message = ''): string {
    $children = [
      $this->buildTraceKeyValueTable([
        'quest_id' => $quest_id,
        'status' => (string) ($quest_meta['status'] ?? ''),
        'chapter_id' => (string) ($quest_meta['chapter_id'] ?? ''),
        'scene_id' => (string) ($quest_meta['scene_id'] ?? ''),
      ]),
    ];

    if ($error_message !== '') {
      $children[] = '<div class="alert alert-danger py-2 px-3 mb-2">'
        . Html::escape($error_message)
        . '</div>';
    }
    elseif ($objective_phases === NULL) {
      $children[] = '<div class="text-warning small mb-2">'
        . Html::escape("No canonical quest row found for '{$quest_id}' in dc_canonical_quests.")
        . '</div>';
    }
    elseif ($objective_phases === []) {
      $children[] = '<div class="text-warning small mb-2">'
        . Html::escape("Quest '{$quest_id}' has an empty objectives_schema payload.")
        . '</div>';
    }
    else {
      $phase_nodes = [];
      foreach (array_values($objective_phases) as $phase_index => $phase) {
        if (!is_array($phase)) {
          continue;
        }
        $phase_label = trim((string) ($phase['phase'] ?? ''));
        if ($phase_label === '') {
          $phase_label = 'phase-' . ($phase_index + 1);
        }
        $objective_nodes = [];
        $objectives = array_values(array_filter(is_array($phase['objectives'] ?? NULL) ? $phase['objectives'] : [], 'is_array'));
        foreach ($objectives as $objective) {
          $objective_id = trim((string) ($objective['objective_id'] ?? ''));
          if ($objective_id === '') {
            $objective_id = 'unnamed-objective';
          }
          $action = $this->resolveObjectiveAction($objective);
          $location = $this->resolveObjectiveLocation($objective, $quest_meta);
          $completion_trigger = $this->resolveObjectiveCompletionTrigger($objective);
          $how_to_trigger = $this->resolveObjectiveHowToTrigger($objective, $quest_meta);
          $objective_nodes[] = $this->renderTraceDetails(
            "Objective: {$objective_id}",
            [
              $this->buildTraceKeyValueTable([
                'objective_id' => $objective_id,
                'action' => $action,
                'location' => $location,
                'completion_trigger' => $completion_trigger,
                'how_to_trigger' => $how_to_trigger,
                'type' => (string) ($objective['type'] ?? ''),
                'description' => (string) ($objective['description'] ?? ''),
                'target' => $objective['target'] ?? '',
                'item' => $objective['item'] ?? '',
                'target_count' => $objective['target_count'] ?? '',
                'location_field' => $objective['location'] ?? '',
                'location_id' => $objective['location_id'] ?? '',
                'destination' => $objective['destination'] ?? '',
                'destination_id' => $objective['destination_id'] ?? '',
                'item_id' => $objective['item_id'] ?? '',
                'depends_on' => $objective['depends_on'] ?? [],
                'unlocks_to' => $objective['unlocks_to'] ?? [],
                'next_step' => $objective['next_step'] ?? '',
                'completion_criteria' => $objective['completion_criteria'] ?? [],
              ]),
            ],
            FALSE
          );
        }
        if ($objective_nodes === []) {
          $objective_nodes[] = '<div class="text-muted small mb-2">No objectives listed in this phase.</div>';
        }

        $phase_nodes[] = $this->renderTraceDetails(
          'Phase: ' . $phase_label,
          [
            $this->buildTraceKeyValueTable([
              'phase' => $phase_label,
              'objective_count' => count($objectives),
            ]),
            $this->renderTraceDetails('Objectives', $objective_nodes, FALSE),
          ],
          FALSE
        );
      }

      if ($phase_nodes === []) {
        $phase_nodes[] = '<div class="text-muted small mb-2">No objective phases available.</div>';
      }
      $children[] = $this->renderTraceDetails('Objective phases (DB source of truth)', $phase_nodes, FALSE);
    }

    return $this->renderTraceDetails("Quest: {$quest_id}", $children, FALSE);
  }

  /**
   * Resolve a user-facing objective action summary.
   */
  protected function resolveObjectiveAction(array $objective): string {
    $type = strtolower(trim((string) ($objective['type'] ?? '')));
    $description = trim((string) ($objective['description'] ?? ''));
    $target = trim((string) (
      $objective['target']
      ?? $objective['item']
      ?? $objective['item_id']
      ?? $objective['location_id']
      ?? $objective['destination_id']
      ?? $objective['location']
      ?? $objective['destination']
      ?? ''
    ));

    $verb = match ($type) {
      'investigate' => 'Investigate',
      'explore' => 'Explore',
      'interact' => 'Interact',
      'collect' => 'Collect',
      'kill' => 'Defeat',
      'escort' => 'Escort',
      'composite' => 'Complete child objectives for',
      default => $type !== '' ? ucfirst($type) : 'Complete',
    };

    if ($target !== '' && $description !== '') {
      return "{$verb} {$target} — {$description}";
    }
    if ($target !== '') {
      return "{$verb} {$target}";
    }
    if ($description !== '') {
      return "{$verb} — {$description}";
    }

    return $verb;
  }

  /**
   * Resolve a user-facing location summary for an objective.
   */
  protected function resolveObjectiveLocation(array $objective, array $quest_meta): string {
    foreach (['location_id', 'destination_id', 'location', 'destination'] as $field) {
      $value = trim((string) ($objective[$field] ?? ''));
      if ($value !== '') {
        return $value;
      }
    }

    $chapter_id = trim((string) ($quest_meta['chapter_id'] ?? ''));
    $scene_id = trim((string) ($quest_meta['scene_id'] ?? ''));
    if ($chapter_id !== '' && $scene_id !== '') {
      return "{$chapter_id} / {$scene_id}";
    }
    if ($scene_id !== '') {
      return $scene_id;
    }
    if ($chapter_id !== '') {
      return $chapter_id;
    }

    return 'unspecified';
  }

  /**
   * Resolve a readable completion trigger for an objective.
   */
  protected function resolveObjectiveCompletionTrigger(array $objective): string {
    $criteria = is_array($objective['completion_criteria'] ?? NULL) ? $objective['completion_criteria'] : [];
    $criteria_description = trim((string) ($criteria['description'] ?? ''));
    $kind = strtolower(trim((string) ($criteria['kind'] ?? '')));
    $metric = trim((string) ($criteria['metric'] ?? ''));

    $rule = '';
    switch ($kind) {
      case 'count':
        $target_count = max(1, (int) ($criteria['target_count'] ?? $objective['target_count'] ?? 1));
        $metric_label = $metric !== '' ? $metric : 'progress';
        $rule = "{$metric_label} >= {$target_count}";
        break;

      case 'all_children':
        $rule = 'all child objectives complete';
        break;

      case 'flag':
      default:
        $metric_label = $metric !== '' ? $metric : 'completed';
        $required_value = array_key_exists('required_value', $criteria)
          ? ((bool) $criteria['required_value'] ? 'true' : 'false')
          : 'true';
        $rule = "{$metric_label} == {$required_value}";
        break;
    }

    if ($criteria_description !== '') {
      return "{$criteria_description} ({$rule})";
    }

    return $rule !== '' ? $rule : 'completed == true';
  }

  /**
   * Resolve how the player triggers one objective action.
   */
  protected function resolveObjectiveHowToTrigger(array $objective, array $quest_meta = []): string {
    $next_step = trim((string) ($objective['next_step'] ?? ''));
    if ($next_step !== '') {
      return $next_step;
    }

    $type = strtolower(trim((string) ($objective['type'] ?? '')));
    $target = trim((string) (
      $objective['target']
      ?? $objective['item']
      ?? $objective['item_id']
      ?? $objective['destination']
      ?? $objective['destination_id']
      ?? ''
    ));
    $location = $this->resolveObjectiveLocation($objective, $quest_meta);

    return match ($type) {
      'investigate' => $target !== ''
        ? "Use investigation/search interactions on {$target} at {$location}."
        : "Use investigation/search interactions at {$location}.",
      'explore' => "Use movement/navigation to reach {$location}.",
      'interact' => $target !== ''
        ? "Use Interact on {$target} at {$location}."
        : "Use Interact at {$location}.",
      'collect' => $target !== ''
        ? "Use Search/Loot and collect {$target} at {$location}."
        : "Use Search/Loot actions at {$location}.",
      'kill' => $target !== ''
        ? "Initiate combat and defeat {$target}."
        : 'Initiate combat and defeat the encounter target.',
      'escort' => $target !== ''
        ? "Start escort flow for {$target} and travel to {$location}."
        : "Start escort flow and travel to {$location}.",
      default => "Perform the objective action at {$location}.",
    };
  }

  /**
   * Render one trace details node.
   */
  protected function renderTraceDetails(string $summary, array $children, bool $open = FALSE): string {
    $content = implode('', array_values(array_filter($children, static fn($value): bool => is_string($value) && $value !== '')));
    if ($content === '') {
      $content = '<div class="text-muted small mb-2">No data.</div>';
    }
    return '<details class="border rounded p-2 mb-2"' . ($open ? ' open' : '') . '>'
      . '<summary class="fw-semibold">' . Html::escape($summary) . '</summary>'
      . '<div class="mt-2 ms-2">' . $content . '</div>'
      . '</details>';
  }

  /**
   * Render a compact key/value table for trace nodes.
   */
  protected function buildTraceKeyValueTable(array $rows): string {
    $pairs = [];
    foreach ($rows as $label => $value) {
      if ($value === NULL || $value === '' || $value === []) {
        continue;
      }
      $pairs[] = '<tr><th class="pe-3 text-nowrap align-top">'
        . Html::escape((string) $label)
        . '</th><td>'
        . $this->renderTraceValue($value)
        . '</td></tr>';
    }
    if ($pairs === []) {
      return '';
    }
    return '<table class="table table-sm table-borderless mb-2"><tbody>'
      . implode('', $pairs)
      . '</tbody></table>';
  }

  /**
   * Render trace table values with safe string/JSON formatting.
   */
  protected function renderTraceValue(mixed $value): string {
    if (is_bool($value)) {
      return Html::escape($value ? 'true' : 'false');
    }
    if (is_scalar($value)) {
      return Html::escape((string) $value);
    }
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (!is_string($json) || $json === '') {
      return Html::escape((string) $this->t('[unrenderable]'));
    }
    return '<pre class="small mb-0">' . Html::escape($json) . '</pre>';
  }

  /**
   * Convert nodes/edges into Mermaid graph syntax.
   */
  protected function buildMermaidDiagram(array $nodes, array $edges): string {
    if ($nodes === []) {
      return 'graph TD' . PHP_EOL . '  A["No storyline template selected"]';
    }

    $aliases = [];
    $index = 1;
    foreach (array_keys($nodes) as $node_id) {
      $aliases[$node_id] = 'N' . $index++;
    }

    $lines = ['graph TD'];
    foreach ($nodes as $node_id => $node) {
      $label = trim((string) ($node['label'] ?? $node_id));
      $type = trim((string) ($node['type'] ?? 'node'));
      $escaped = str_replace(['"', "\n", "\r"], ['\"', ' ', ''], "{$type}: {$label}");
      $lines[] = sprintf('  %s["%s"]', $aliases[$node_id], $escaped);
    }
    foreach ($edges as $edge) {
      $from = (string) ($edge['from'] ?? '');
      $to = (string) ($edge['to'] ?? '');
      if (!isset($aliases[$from], $aliases[$to])) {
        continue;
      }
      $relation = str_replace(['"', "\n", "\r"], ['\"', ' ', ''], (string) ($edge['relation'] ?? 'linked_to'));
      $lines[] = sprintf('  %s -->|%s| %s', $aliases[$from], $relation, $aliases[$to]);
    }

    return implode(PHP_EOL, $lines);
  }

  /**
   * Build the graph nodes table.
   */
  protected function buildNodesTable(array $nodes, string $title = 'Nodes'): array {
    $rows = [];
    foreach ($nodes as $node_id => $node) {
      $rows[] = [
        $node_id,
        (string) ($node['type'] ?? ''),
        (string) ($node['label'] ?? ''),
      ];
    }

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['card', 'mb-4']],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card-body']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#attributes' => ['class' => ['h5', 'mb-3']],
          '#value' => $title,
        ],
        'table' => [
          '#type' => 'table',
          '#header' => ['Node ID', 'Type', 'Label'],
          '#rows' => $rows,
          '#empty' => $this->t('No nodes available.'),
        ],
      ],
    ];
  }

  /**
   * Build the graph edges table.
   */
  protected function buildEdgesTable(array $edges, string $title = 'Edges'): array {
    $rows = [];
    foreach ($edges as $edge) {
      $rows[] = [
        (string) ($edge['from'] ?? ''),
        (string) ($edge['relation'] ?? ''),
        (string) ($edge['to'] ?? ''),
      ];
    }

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['card', 'mb-4']],
      'body' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['card-body']],
        'title' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#attributes' => ['class' => ['h5', 'mb-3']],
          '#value' => $title,
        ],
        'table' => [
          '#type' => 'table',
          '#header' => ['From', 'Relation', 'To'],
          '#rows' => $rows,
          '#empty' => $this->t('No edges available.'),
        ],
      ],
    ];
  }

}
