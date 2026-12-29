<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\dungeoncrawler_content\Service\InstitutionNormalizationService;
use Drupal\dungeoncrawler_content\Service\RelationshipAttitudeService;
use Drupal\Component\Utility\Html;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Link;
use Drupal\Core\Render\Markup;
use Drupal\dungeoncrawler_content\Form\SchemaDrivenDefinitionForm;
use Drupal\dungeoncrawler_content\Render\EditorPageShell;
use Drupal\dungeoncrawler_content\Render\StorylineReviewPage;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Consolidated Game Master storyline builder and process map page.
 */
class GmStorylineBuilderController extends ControllerBase {

  public function __construct(
    protected StorylineManagerService $storylineManager,
    protected StorylineAuthoringDraftService $storylineDrafts,
    protected RoomEditorService $roomEditor,
    protected DungeonEditorService $dungeonEditor,
    protected CanonicalDefinitionService $definitions,
    protected ?CsrfTokenGenerator $csrfToken = NULL,
    protected ?GeneratedImageRepository $generatedImages = NULL,
    protected ?Connection $database = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dungeoncrawler_content.storyline_manager'),
      $container->get('dungeoncrawler_content.storyline_authoring_drafts'),
      $container->get('dungeoncrawler_content.room_editor'),
      $container->get('dungeoncrawler_content.dungeon_editor'),
      $container->get('dungeoncrawler_content.canonical_definitions'),
      $container->get('csrf_token'),
      $container->get('dungeoncrawler_content.generated_image_repository'),
      $container->get('database'),
    );
  }

  /**
   * Render the GM storyline builder process map.
   */
  /**
   * Scene workspace for one draft, in authored order.
   */
  public function sceneReview(\Symfony\Component\HttpFoundation\Request $request): array {
    $draft = $this->reviewDraft($request);
    $draft_id = (string) $draft['draft_id'];
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $flow = is_array($payload['process_flow'] ?? NULL) ? $payload['process_flow'] : [];
    $rows = static fn(mixed $value): array => array_values(array_filter((array) $value, 'is_array'));
    $list = static fn(mixed $value): array => array_values(array_filter(array_map(
      'trim',
      is_array($value) ? array_map('strval', $value) : explode(',', (string) $value),
    ), static fn(string $entry): bool => $entry !== ''));

    // A character links to its review page when the draft defines it; a room
    // links to the room editor when the room exists there.
    $actors = [];
    foreach ($rows($payload['objects']['actors']['generation_specs'] ?? []) as $actor) {
      $actor_id = trim((string) ($actor['actor_id'] ?? ''));
      if ($actor_id === '') {
        continue;
      }
      $entry = [
        'name' => trim((string) ($actor['display_name'] ?? '')) ?: StorylineManagerService::humanizeIdentifier($actor_id),
        'role' => str_replace('_', ' ', trim((string) ($actor['role'] ?? ''))),
        'url' => Url::fromRoute('dungeoncrawler_content.actor_view', ['actor_id' => $actor_id], ['query' => ['draft_id' => $draft_id]])->toString(),
      ];
      $actors[$actor_id] = $entry;
      $contact_id = trim((string) ($actor['contact_id'] ?? ''));
      if ($contact_id !== '') {
        $actors[$contact_id] = $entry;
      }
    }
    $built_rooms = array_column($this->roomEditor->listRooms(), 'name', 'room_id');
    $room_entry = static fn(string $room_id): array => isset($built_rooms[$room_id])
      ? [
        'name' => trim((string) $built_rooms[$room_id]) ?: StorylineManagerService::humanizeIdentifier($room_id),
        'url' => Url::fromRoute('dungeoncrawler_content.room_editor_edit', ['room_id' => $room_id])->toString(),
      ]
      : ['name' => StorylineManagerService::humanizeIdentifier($room_id), 'url' => ''];
    $task_goals = [];
    foreach ($rows($flow['tasks'] ?? []) as $task) {
      $goal = is_array($task['goal'] ?? NULL) ? $task['goal'] : [];
      $task_goals[(string) ($task['task_id'] ?? '')] = trim((string) ($goal['text'] ?? ''));
    }
    $objectives_by_task = [];
    foreach ($rows($flow['objectives'] ?? []) as $objective) {
      $description = trim((string) ($objective['description'] ?? ''));
      if ($description !== '') {
        $objectives_by_task[(string) ($objective['task_id'] ?? '')][] = $description;
      }
    }
    $choices_by_task = [];
    $storyline_choices = [];
    foreach ($rows($flow['branch_choices'] ?? []) as $choice) {
      $target = (string) ($choice['target_task_id'] ?? '');
      $entry = [
        'label' => trim((string) ($choice['label'] ?? '')),
        'condition' => trim((string) ($choice['trigger']['condition'] ?? '')),
        'terminal' => !empty($choice['terminal']),
        'leads_to' => $task_goals[$target] ?? '',
      ];
      $source = (string) ($choice['source_task_id'] ?? '');
      if ($source === '') {
        $storyline_choices[] = $entry;
      }
      else {
        $choices_by_task[$source][] = $entry;
      }
    }

    $scenes = [];
    $scene_rows = is_array($flow['scenes'] ?? NULL) && $flow['scenes'] !== []
      ? $flow['scenes']
      : ($flow['journal_entries'] ?? []);
    foreach ($rows($scene_rows) as $scene) {
      $scene_id = (string) ($scene['scene_id'] ?? '');
      $trigger_raw = $scene['trigger'] ?? '';
      if (is_array($trigger_raw)) {
        $trigger_type = trim((string) ($trigger_raw['type'] ?? ''));
        $trigger_detail = trim((string) ($trigger_raw['condition'] ?? $trigger_raw['ref_id'] ?? ''));
        $trigger = trim($trigger_type . ($trigger_detail !== '' ? ' — ' . $trigger_detail : ''));
      } else {
        $trigger = trim((string) $trigger_raw);
      }
      $tasks = [];
      foreach ($rows($flow['tasks'] ?? []) as $task) {
        if ((string) ($task['scene_id'] ?? '') !== $scene_id) {
          continue;
        }
        $task_id = (string) ($task['task_id'] ?? '');
        $tasks[] = [
          'task_id' => $task_id,
          'name' => trim((string) ($task['name'] ?? $task['title'] ?? '')) ?: StorylineManagerService::humanizeIdentifier($task_id),
          'goal' => trim((string) ($task['goal']['text'] ?? '')),
          'gm_notes' => trim((string) ($task['gm_notes'] ?? '')),
          'objectives' => $objectives_by_task[$task_id] ?? [],
          'choices' => $choices_by_task[$task_id] ?? [],
        ];
      }
      $rooms = [];
      foreach ($rows($payload['objects']['rooms']['generation_specs'] ?? []) as $room) {
        if ((string) ($room['scene_id'] ?? '') === $scene_id) {
          $rooms[] = trim((string) ($room['room_id'] ?? ''));
        }
      }
      $scenes[] = [
        'scene_id' => $scene_id,
        'title' => trim((string) ($scene['title'] ?? '')),
        'summary' => trim((string) ($scene['summary'] ?? '')),
        'trigger' => $trigger,
        'central_conflict' => trim((string) ($scene['central_conflict'] ?? '')),
        'dramatic_function' => trim((string) ($scene['dramatic_function'] ?? '')),
        'themes' => $list($scene['themes'] ?? ''),
        'characters' => array_map(static fn(string $id): array => $actors[$id] ?? ['name' => StorylineManagerService::humanizeIdentifier($id), 'role' => '', 'url' => ''], $list($scene['character_ids'] ?? '')),
        'rooms' => array_map($room_entry, array_values(array_unique(array_merge($list($scene['room_ids'] ?? ''), array_filter($rooms))))),
        'tasks' => $tasks,
      ];
    }

    $page = [
      '#type' => 'inline_template',
      '#cache' => ['max-age' => 0],
      '#attached' => ['library' => ['dungeoncrawler_content/gm-storyline-scene-review']],
      '#context' => [
        'title' => trim((string) ($payload['title'] ?? '')),
        'revision' => (int) ($draft['revision'] ?? 0),
        'back_url' => Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], ['query' => ['draft_id' => $draft_id]])->toString(),
        'scenes' => $scenes,
        'storyline_choices' => $storyline_choices,
      ],
      '#template' => <<<'TWIG'
<div class="scene-review">
  <header class="scene-review__header">
    <h2 class="scene-review__title">{{ title ?: 'Untitled storyline' }}</h2>
    <p class="scene-review__meta">Revision {{ revision }} · {{ scenes|length }} scenes · saved draft</p>
    <p class="scene-review__legend">Characters and rooms open in a new tab. A dashed name has nothing to open yet: the room is not built, or the character is not an actor in this draft.</p>
  </header>
  {% if scenes is empty %}<p>This draft has no scenes yet.</p>{% endif %}
  {% macro choices(rows) %}
    <ul class="scene-review__choices">{% for choice in rows %}
      <li>
        <span class="scene-review__choice-label">{{ choice.label ?: 'Unnamed choice' }}</span>
        {% if choice.condition %}<span class="scene-review__choice-when">{{ choice.condition }}</span>{% endif %}
        <span class="scene-review__leads">→ {{ choice.terminal ? 'Ends the storyline' : (choice.leads_to ?: 'No destination set') }}</span>
      </li>
    {% endfor %}</ul>
  {% endmacro %}
  <div class="scene-review__layout scene-review__layout--full">
    <div class="scene-review__body">
      {% if storyline_choices %}
        <section class="scene-review__scene">
          <h3 class="scene-review__scene-title">At any point in the story</h3>
          {{ _self.choices(storyline_choices) }}
        </section>
      {% endif %}
      {% for scene in scenes %}
        <section class="scene-review__scene" id="scene-{{ loop.index }}" data-scene-id="{{ scene.scene_id }}">
          <p class="scene-review__number">Scene {{ loop.index }} of {{ scenes|length }}</p>
          <h3 class="scene-review__scene-title">{{ scene.title ?: 'Untitled scene' }}</h3>
          {% if scene.dramatic_function %}<p class="scene-review__function">{{ scene.dramatic_function }}</p>{% endif %}
          {% if scene.summary %}<p class="scene-review__summary">{{ scene.summary }}</p>{% endif %}
          <dl class="scene-review__facts">
            {% if scene.trigger %}<dt>Starts when</dt><dd>{{ scene.trigger }}</dd>{% endif %}
            {% if scene.central_conflict %}<dt>Conflict</dt><dd>{{ scene.central_conflict }}</dd>{% endif %}
            <dt>Characters</dt>
            <dd>{% for character in scene.characters %}
              {% if character.url %}<a class="scene-review__chip" href="{{ character.url }}" target="_blank" rel="noopener" title="{{ character.role }}">{{ character.name }}</a>
              {% else %}<span class="scene-review__chip scene-review__chip--plain" title="Not defined as an actor in this draft">{{ character.name }}</span>{% endif %}
            {% else %}<span class="scene-review__none">None named</span>{% endfor %}</dd>
            <dt>Rooms</dt>
            <dd>{% for room in scene.rooms %}
              {% if room.url %}<a class="scene-review__chip" href="{{ room.url }}" target="_blank" rel="noopener">{{ room.name }}</a>
              {% else %}<span class="scene-review__chip scene-review__chip--plain" title="Not built in the room editor yet">{{ room.name }}</span>{% endif %}
            {% else %}<span class="scene-review__none">None assigned</span>{% endfor %}</dd>
            {% if scene.themes %}<dt>Themes</dt><dd>{{ scene.themes|join(', ') }}</dd>{% endif %}
          </dl>
          <h4 class="scene-review__label">Tasks</h4>
          {% for task in scene.tasks %}
            <article class="scene-review__task">
              <p class="scene-review__task-number">Task {{ loop.index }}</p>
              {% if task.goal %}<p class="scene-review__goal">{{ task.goal }}</p>
              {% else %}<p class="scene-review__goal scene-review__goal--missing">No goal written for {{ task.name }}</p>{% endif %}
              {% if task.gm_notes %}<p class="scene-review__notes"><span>GM notes</span> {{ task.gm_notes }}</p>{% endif %}
              {% if task.objectives %}<p class="scene-review__label">Objectives</p>
                <ul class="scene-review__objectives">{% for objective in task.objectives %}<li>{{ objective }}</li>{% endfor %}</ul>{% endif %}
              {% if task.choices %}<p class="scene-review__label">Choices</p>{{ _self.choices(task.choices) }}{% endif %}
            </article>
          {% else %}
            <p class="scene-review__none">No tasks in this scene.</p>
          {% endfor %}
        </section>
      {% endfor %}
    </div>
  </div>
</div>
TWIG,
    ];
    $build = StorylineReviewPage::wrap($page, $draft, 'scenes', $this->buildStorylineGmMarkup(TRUE), self::STATUS_CARD_MARKUP);
    $build['#attached'] = $this->storylineEditorAttachments();
    return $build;
  }

  /**
   * Places a storyline review page in the shared editor page.
   *
   * @param string $active
   *   Which page this is: scenes, actors or institutions.
   */
  private function inStorylinePage(array $page, array $draft, string $active): array {
    return StorylineReviewPage::wrap($page, $draft, $active);
  }

  /**
   * The saved draft a read-only review page is about.
   */
  private function reviewDraft(\Symfony\Component\HttpFoundation\Request $request): array {
    $draft_id = (string) $request->query->get('draft_id', '');
    if (preg_match('/^[0-9a-f-]{36}$/', $draft_id) !== 1) {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }
    try {
      return $this->storylineDrafts->getDraftForViewing($draft_id);
    }
    catch (\OutOfBoundsException) {
      throw new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException();
    }
  }

  /**
   * Read-only review of one draft's institutions and the cast tied to them.
   */
  public function institutionReview(\Symfony\Component\HttpFoundation\Request $request): array {
    $draft = $this->reviewDraft($request);
    $draft_id = (string) $draft['draft_id'];
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $rows = static fn(mixed $value): array => array_values(array_filter((array) $value, 'is_array'));
    $cast = $rows($payload['objects']['actors']['generation_specs'] ?? []);
    $institutions = array_column($rows($payload['objects']['institutions'] ?? []), NULL, 'institution_id');

    $actors = [];
    foreach ($cast as $actor) {
      $actor_id = trim((string) ($actor['actor_id'] ?? ''));
      $actors[$actor_id] = [
        'name' => trim((string) ($actor['display_name'] ?? '')) ?: StorylineManagerService::humanizeIdentifier($actor_id),
        'role' => str_replace('_', ' ', trim((string) ($actor['role'] ?? ''))),
        'url' => Url::fromRoute('dungeoncrawler_content.actor_view', ['actor_id' => $actor_id], ['query' => ['draft_id' => $draft_id]])->toString(),
      ];
    }
    // The hierarchy as the institution framework holds it: each institution
    // names the one it sits inside; those with the same parent are peers.
    $parent_of = static fn(string $id): string => isset($institutions[$id]) ? trim((string) ($institutions[$id]['parent_institution_id'] ?? '')) : '';
    $children = array_fill_keys(array_keys($institutions), []);
    $roots = [];
    foreach (array_keys($institutions) as $id) {
      $parent = $parent_of((string) $id);
      if ($parent !== '' && isset($institutions[$parent])) {
        $children[$parent][] = (string) $id;
      }
      else {
        $roots[] = (string) $id;
      }
    }
    $type_order = array_flip(array_keys(InstitutionNormalizationService::AUTHORABLE_DOMAINS));
    $by_name = static fn(string $a, string $b): int => strcasecmp((string) $institutions[$a]['name'], (string) $institutions[$b]['name']);
    usort($roots, static fn(string $a, string $b): int => [$type_order[(string) $institutions[$a]['domain']], mb_strtolower((string) $institutions[$a]['name'])] <=> [$type_order[(string) $institutions[$b]['domain']], mb_strtolower((string) $institutions[$b]['name'])]);
    foreach ($children as &$list) {
      usort($list, $by_name);
    }
    unset($list);
    // Depth-first, so a part follows the whole it belongs to.
    $ordered = [];
    $walk = static function (string $id, int $depth) use (&$walk, &$ordered, $children): void {
      $ordered[$id] = $depth;
      foreach ($children[$id] as $child) {
        $walk($child, $depth + 1);
      }
    };
    foreach ($roots as $root) {
      $walk($root, 0);
    }
    $link = static fn(string $id): array => ['name' => trim((string) $institutions[$id]['name']), 'anchor' => 'institution-' . Html::getClass($id)];

    // Leaders first, then those who belong, then those who stand outside.
    $members = array_fill_keys(array_keys($institutions), ['leader' => [], 'member' => [], 'inherited' => [], 'ally' => [], 'exile' => []]);
    $untied = [];
    foreach ($cast as $actor) {
      $entry = $actors[trim((string) ($actor['actor_id'] ?? ''))];
      $affiliations = $rows($actor['affiliations'] ?? []);
      if ($affiliations === []) {
        $untied[] = $entry;
      }
      $direct = [];
      foreach ($affiliations as $affiliation) {
        $members[(string) $affiliation['institution_id']][(string) ($affiliation['standing'] ?? 'member')][] = $entry;
        $direct[(string) $affiliation['institution_id']] = TRUE;
      }
      // A member of a part belongs to every institution above it.
      foreach (StorylineAuthoringDraftService::institutionsBelongedTo($actor, $institutions) as $id) {
        if (!isset($direct[$id])) {
          $members[$id]['inherited'][] = $entry;
        }
      }
    }
    $regarded_by = array_fill_keys(array_keys($institutions), []);
    foreach ($institutions as $id => $institution) {
      foreach ($rows($institution['stances'] ?? []) as $stance) {
        $regarded_by[(string) $stance['toward_institution_id']][] = [
          'by' => $link((string) $id),
          'attitude' => (string) $stance['attitude'],
          'reason' => trim((string) ($stance['reason'] ?? '')),
        ];
      }
    }

    $standing_labels = ['leader' => 'Leaders', 'member' => 'Members', 'inherited' => 'Members through its parts', 'ally' => 'Allies', 'exile' => 'Exiles'];
    $review = [];
    $by_type = array_fill_keys(array_keys(InstitutionNormalizationService::AUTHORABLE_DOMAINS), 0);
    foreach ($ordered as $id => $depth) {
      $institution = $institutions[$id];
      $by_type[(string) $institution['domain']]++;
      $leader = trim((string) ($institution['leader_actor_id'] ?? ''));
      $path = [];
      for ($ancestor = $parent_of($id); $ancestor !== '' && isset($institutions[$ancestor]) && count($path) < count($institutions); $ancestor = $parent_of($ancestor)) {
        array_unshift($path, $link($ancestor));
      }
      $parent = $parent_of($id);
      $siblings = $parent !== '' && isset($institutions[$parent]) ? $children[$parent] : $roots;
      $stances = [];
      foreach ($rows($institution['stances'] ?? []) as $stance) {
        $stances[] = [
          'toward' => $link((string) $stance['toward_institution_id']),
          'attitude' => (string) $stance['attitude'],
          'reason' => trim((string) ($stance['reason'] ?? '')),
        ];
      }
      $groups = [];
      foreach (array_filter($members[$id]) as $standing => $entries) {
        $groups[] = ['label' => $standing_labels[$standing], 'actors' => $entries];
      }
      $review[] = $link($id) + [
        'depth' => $depth,
        'kind' => InstitutionNormalizationService::AUTHORABLE_DOMAINS[(string) $institution['domain']],
        'edit_url' => Url::fromRoute(
          'dungeoncrawler_content.gm_storyline_institution_editor',
          ['institution_id' => $id],
          ['query' => ['draft_id' => $draft_id]],
        )->toString(),
        'description' => trim((string) ($institution['description'] ?? '')),
        'purpose' => trim((string) ($institution['purpose'] ?? '')),
        'seat' => trim((string) ($institution['seat_id'] ?? '')),
        // A leader outside the cast is a validation finding; it is shown as written.
        'leader' => $leader === '' ? NULL : ($actors[$leader] ?? ['name' => $leader, 'role' => '', 'url' => '']),
        'path' => $path,
        'contains' => array_map($link, $children[$id]),
        // Top-level institutions are peers only of their own type.
        'peers' => array_map($link, array_values(array_filter($siblings, static fn(string $other): bool => $other !== $id
          && ($parent !== '' || $institutions[$other]['domain'] === $institution['domain'])))),
        'stances' => $stances,
        'regarded_by' => $regarded_by[$id],
        'member_count' => count($members[$id]['leader']) + count($members[$id]['member']) + count($members[$id]['inherited']),
        'groups' => $groups,
      ];
    }
    $types = [];
    foreach ($by_type as $domain => $count) {
      $types[] = ['label' => InstitutionNormalizationService::AUTHORABLE_DOMAINS[$domain], 'hint' => InstitutionNormalizationService::DOMAIN_HINTS[$domain], 'count' => $count];
    }

    $page = [
      '#type' => 'inline_template',
      '#cache' => ['max-age' => 0],
      '#attached' => ['library' => ['dungeoncrawler_content/gm-storyline-scene-review']],
      '#context' => [
        'title' => trim((string) ($payload['title'] ?? '')),
        'revision' => (int) ($draft['revision'] ?? 0),
        'back_url' => Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], ['query' => ['draft_id' => $draft_id]])->toString(),
        'graph_url' => Url::fromRoute('dungeoncrawler_content.gm_storyline_actor_graph', [], ['query' => ['draft_id' => $draft_id]])->toString(),
        'institutions' => $review,
        'types' => $types,
        'cast_count' => count($cast),
        'untied' => $untied,
      ],
      '#template' => <<<'TWIG'
<div class="scene-review">
  <header class="scene-review__header">
    <h2 class="scene-review__title">{{ title ?: 'Untitled storyline' }}</h2>
    <p class="scene-review__meta">Revision {{ revision }} · {{ institutions|length }} institutions · {{ cast_count - untied|length }} of {{ cast_count }} cast members tied · read-only view of the saved draft</p>
    <p class="scene-review__meta">{% for type in types %}<span title="{{ type.hint }}">{{ type.label }} {{ type.count }}</span>{% if not loop.last %} · {% endif %}{% endfor %}</p>
    <p class="scene-review__legend">An institution is listed under the one it sits inside. A member of a part is a member of the whole. Cast members open their actor page in a new tab. <a href="{{ graph_url }}">Open the actor relationship graph</a>.</p>
  </header>
  {% if institutions is empty %}<p>This draft has no institutions yet.</p>{% endif %}
  {% macro actor(entry) %}
    {% if entry.url %}<a class="scene-review__chip" href="{{ entry.url }}" target="_blank" rel="noopener" title="{{ entry.role }}">{{ entry.name }}</a>
    {% else %}<span class="scene-review__chip scene-review__chip--plain" title="Not a cast member of this draft">{{ entry.name }}</span>{% endif %}
  {% endmacro %}
  {% macro links(list) %}{% for item in list %}<a href="#{{ item.anchor }}">{{ item.name }}</a>{% if not loop.last %}, {% endif %}{% endfor %}{% endmacro %}
  <div class="scene-review__layout">
    <nav class="scene-review__index" aria-label="Institutions">
      <p class="scene-review__label">Institutions</p>
      <ul class="scene-review__tree">
        {% for institution in institutions %}<li style="margin-left: {{ institution.depth * 14 }}px"><a href="#{{ institution.anchor }}">{{ institution.name }}</a> <span class="scene-review__count">{{ institution.member_count }}</span></li>{% endfor %}
        <li><a href="#untied-cast">Cast tied to no institution ({{ untied|length }})</a></li>
      </ul>
    </nav>
    <div class="scene-review__body">
      {% for institution in institutions %}
        <section class="scene-review__scene scene-review__scene--depth-{{ min(institution.depth, 3) }}" id="{{ institution.anchor }}" style="margin-left: {{ min(institution.depth, 3) * 24 }}px">
          <p class="scene-review__number">{{ institution.kind }}{% for step in institution.path %} · in <a href="#{{ step.anchor }}">{{ step.name }}</a>{% endfor %}</p>
          <h3 class="scene-review__scene-title">{{ institution.name }}</h3>
          {% if institution.edit_url %}
            <p><a class="btn btn-secondary btn-sm" href="{{ institution.edit_url }}">Edit institution</a></p>
          {% endif %}
          {% if institution.description %}<p class="scene-review__summary">{{ institution.description }}</p>{% endif %}
          <dl class="scene-review__facts">
            <dt>Purpose</dt><dd>{{ institution.purpose ?: 'Not written' }}</dd>
            <dt>Seat</dt><dd>{% if institution.seat %}<code>{{ institution.seat }}</code>{% else %}<span class="scene-review__none">None set</span>{% endif %}</dd>
            <dt>Leader</dt><dd>{% if institution.leader %}{{ _self.actor(institution.leader) }}{% else %}<span class="scene-review__none">None named</span>{% endif %}</dd>
            <dt>Part of</dt><dd>{% if institution.path %}{{ _self.links(institution.path|reverse) }}{% else %}<span class="scene-review__none">Nothing: it stands at the top</span>{% endif %}</dd>
            <dt>Contains</dt><dd>{% if institution.contains %}{{ _self.links(institution.contains) }}{% else %}<span class="scene-review__none">No smaller institution</span>{% endif %}</dd>
            <dt>Peers</dt><dd>{% if institution.peers %}{{ _self.links(institution.peers) }}{% else %}<span class="scene-review__none">None</span>{% endif %}</dd>
          </dl>
          <h4 class="scene-review__label">Its stance toward others</h4>
          {% if institution.stances %}
            <ul class="scene-review__choices">{% for stance in institution.stances %}
              <li>
                <span class="scene-review__choice-label">{{ stance.attitude|capitalize }} toward <a href="#{{ stance.toward.anchor }}">{{ stance.toward.name }}</a></span>
                {% if stance.reason %}<span class="scene-review__choice-when">{{ stance.reason }}</span>{% endif %}
              </li>
            {% endfor %}</ul>
          {% else %}<p class="scene-review__none">No stance toward another institution.</p>{% endif %}
          {% if institution.regarded_by %}
            <h4 class="scene-review__label">How others regard it</h4>
            <ul class="scene-review__choices">{% for stance in institution.regarded_by %}
              <li>
                <span class="scene-review__choice-label"><a href="#{{ stance.by.anchor }}">{{ stance.by.name }}</a> is {{ stance.attitude }}</span>
                {% if stance.reason %}<span class="scene-review__choice-when">{{ stance.reason }}</span>{% endif %}
              </li>
            {% endfor %}</ul>
          {% endif %}
          {% for group in institution.groups %}
            <h4 class="scene-review__label">{{ group.label }} ({{ group.actors|length }})</h4>
            <p>{% for entry in group.actors %}{{ _self.actor(entry) }}{% endfor %}</p>
          {% else %}
            <h4 class="scene-review__label">Cast</h4>
            <p class="scene-review__none">No cast member is tied to this institution.</p>
          {% endfor %}
        </section>
      {% endfor %}
      <section class="scene-review__scene" id="untied-cast">
        <h3 class="scene-review__scene-title">Cast tied to no institution</h3>
        <p>{% for entry in untied %}{{ _self.actor(entry) }}{% else %}<span class="scene-review__none">Every cast member is tied to an institution.</span>{% endfor %}</p>
      </section>
    </div>
  </div>
</div>
TWIG,
    ];
    return $this->inStorylinePage($page, $draft, 'institutions');
  }

  /**
   * Actor relationship graph for one storyline draft.
   *
   * The page only names the draft's API endpoints; the graph script loads
   * and saves the draft through them, under the same access checks.
   */
  public function actorGraph(\Symfony\Component\HttpFoundation\Request $request): array {
    $draft = $this->reviewDraft($request);
    $draft_id = (string) $draft['draft_id'];
    $draft_route = ['draft_id' => $draft_id];
    $actor_url = Url::fromRoute('dungeoncrawler_content.actor_view', ['actor_id' => 'ACTORID'], ['query' => $draft_route])->toString();

    $page = [
      '#type' => 'container',
      '#attributes' => ['class' => ['actor-graph'], 'data-actor-graph-root' => ''],
      '#cache' => ['max-age' => 0],
      '#attached' => [
        'library' => ['dungeoncrawler_content/gm-storyline-actor-graph'],
        'drupalSettings' => [
          'dungeoncrawlerStorylineActorGraph' => [
            'placedActors' => $this->placedActorGraphRows($draft['payload']),
            'loadUrl' => Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_get', $draft_route)->toString(),
            'saveUrl' => Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_save', $draft_route)->toString(),
            'portraitUrlTemplate' => str_replace('ACTORID', '{actor_id}', Url::fromRoute(
              'dungeoncrawler_content.gm_storyline_actor_portrait',
              $draft_route + ['actor_id' => 'ACTORID'],
            )->toString()),
            'actorUrlTemplate' => str_replace('ACTORID', '{actor_id}', $actor_url),
            // The institution and relationship engines' own vocabularies.
            'domains' => InstitutionNormalizationService::AUTHORABLE_DOMAINS,
            'derivedDomains' => InstitutionNormalizationService::DERIVED_DOMAINS,
            'attitudes' => RelationshipAttitudeService::ATTITUDES,
          ],
        ],
      ],
      'bar' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['actor-graph__bar']],
        'group' => ['#markup' => '<div class="actor-graph__group" data-actor-graph-group></div>'],
        'status' => ['#markup' => '<p class="actor-graph__status" data-actor-graph-status aria-live="polite"></p>'],
      ],
      'layout' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['actor-graph__layout']],
        'canvas' => ['#markup' => '<div class="actor-graph__canvas" data-actor-graph-canvas></div>'],
        'panel' => ['#markup' => '<aside class="actor-graph__panel" data-actor-graph-panel aria-label="Selected actor"></aside>'],
      ],
    ];
    return $this->inStorylinePage($page, $draft, 'actors');
  }

  /**
   * Projects creature placements for cast discovery and location display.
   */
  private function placedActorGraphRows(array $payload): array {
    $rooms = [];
    $available = array_column($this->dungeonEditor->listDungeons(), NULL, 'dungeon_id');
    foreach ($payload['objects']['dungeons']['generation_specs'] ?? [] as $site) {
      $id = (string) $site['dungeon_id'];
      $draft_id = $this->dungeonEditor->latestAccessibleDraftId($id);
      if ($draft_id === NULL && empty($available[$id]['published_version_id'])) {
        continue;
      }
      $view = $draft_id !== NULL
        ? $this->dungeonEditor->getDraft($draft_id)
        : $this->dungeonEditor->openDungeon($id, TRUE);
      foreach ($view['dungeon']['room_placements'] as $placement) {
        $room_id = (string) $placement['room_id'];
        if (isset($rooms[$room_id])) {
          continue;
        }
        $rooms[$room_id] = $this->roomEditor->openRoom($room_id)['room'];
      }
    }
    $included_room_ids = array_column($rooms, 'room_id');
    foreach ($payload['objects']['rooms']['generation_specs'] ?? [] as $spec) {
      $id = (string) $spec['room_id'];
      if (in_array($id, $included_room_ids, TRUE)) {
        continue;
      }
      try {
        $rooms[$id] = $this->roomEditor->openRoom($id)['room'];
      }
      catch (\OutOfBoundsException $exception) {
        if ($exception->getMessage() !== 'room_not_found') {
          throw $exception;
        }
      }
      $included_room_ids[] = $id;
    }
    $actors = [];
    foreach ($rooms as $room) {
      foreach ($room['placements'] ?? [] as $placement) {
        if (($placement['definition_ref']['family'] ?? '') !== 'actor') {
          continue;
        }
        $id = (string) $placement['definition_ref']['definition_id'];
        $snapshot = $placement['definition_snapshot']['payload']
          ?? $this->definitions->definitionPayload('actor', $id);
        $state = $snapshot['state_data'] ?? [];
        $portrait_url = trim((string) (
          $state['portrait_url']
          ?? $state['portrait']
          ?? ''
        ));
        if ($portrait_url === '' && $this->generatedImages !== NULL) {
          $portrait_rows = $this->generatedImages->loadImagesForObject(
            'dc_canonical_actors',
            $id,
            NULL,
            'portrait',
            'original',
          );
          if (!empty($portrait_rows)) {
            $portrait_url = (string) ($this->generatedImages->resolveClientUrl($portrait_rows[0]) ?? '');
          }
        }
        if ($portrait_url === '' && $this->database !== NULL) {
          $template = $this->database->select('dc_campaign_characters', 'c')
            ->fields('c', ['id', 'portrait'])
            ->condition('campaign_id', 0)
            ->condition('instance_id', $id)
            ->condition('lifecycle_state', 'canonical_template')
            ->range(0, 1)
            ->execute()
            ->fetchAssoc();
          if ($template) {
            $portrait_url = trim((string) ($template['portrait'] ?? ''));
            if ($portrait_url === '' && $this->generatedImages !== NULL) {
              $portrait_rows = $this->generatedImages->loadImagesForObject(
                'dc_campaign_characters',
                (string) $template['id'],
                NULL,
                'portrait',
                'original',
              );
              if (!empty($portrait_rows)) {
                $portrait_url = (string) ($this->generatedImages->resolveClientUrl($portrait_rows[0]) ?? '');
              }
            }
          }
        }
        if (strtolower(trim((string) ($state['class'] ?? ''))) !== 'creature') {
          continue;
        }
        if (!isset($actors[$id])) {
          $actors[$id] = [
            'actor_id' => $id,
            'definition_id' => $id,
            'display_name' => $snapshot['display_name'] ?? $state['name'] ?? $id,
            'role' => 'placed_actor',
            'class' => $state['class'] ?? '',
            'ancestry' => $state['ancestry'] ?? '',
            'alignment' => $state['alignment'] ?? '',
            'motivation' => $state['motivations'] ?? '',
            'portrait_url' => $portrait_url !== '' ? $portrait_url : NULL,
            'affiliations' => [],
            'cast_spec' => [
              'contact_id' => $id,
              'actor_id' => $id,
              'display_name' => $snapshot['display_name'] ?? $state['name'] ?? $id,
              'role' => 'creature',
              'class' => 'creature',
              'motivation' => $state['motivations'] ?? '',
              'location_id' => $room['room_id'],
              'affiliations' => [],
            ],
            'placed_in_rooms' => [],
          ];
          foreach (['ancestry', 'alignment'] as $field) {
            if (!empty($state[$field])) {
              $actors[$id]['cast_spec'][$field] = $state[$field];
            }
          }
        }
        $actors[$id]['placed_in_rooms'][(string) $room['room_id']] = [
          'room_id' => $room['room_id'],
          'name' => $room['name'],
        ];
      }
    }
    foreach ($actors as &$actor) {
      $actor['placed_in_rooms'] = array_values($actor['placed_in_rooms']);
    }
    unset($actor);
    return array_values($actors);
  }

  /** The nine stage buttons of the left column. */
  private const STAGE_TABS_MARKUP = '
        <div class="character-setup-page__tabs" data-gm-storyline-step-tabs>
          <button type="button" class="character-setup-page__tab is-active" data-step-tab="1" title="Define the storyline identity, premise, player hook, entry point, level range, and intended ending."><span class="character-setup-page__tab-number">1</span><span class="character-setup-page__tab-copy"><span class="character-setup-page__tab-name">Title, Description, Premise</span><span class="character-setup-page__tab-description">Core identity and narrative premise.</span></span></button>
          <div class="gm-storyline-step">
            <button type="button" class="character-setup-page__tab" id="storyline-step-2" data-step-tab="2" title="Organize chapters, scenes, goals, completion objectives, branches, and outcomes."><span class="character-setup-page__tab-number">2</span><span class="character-setup-page__tab-copy"><span class="character-setup-page__tab-name">Story Structure &amp; Flow</span><span class="character-setup-page__tab-description">Scenes, goals, objectives, branches, and outcomes.</span></span></button>
            <ul class="character-setup-page__quick-links gm-storyline-step__links" data-storyline-stage-links="2" aria-labelledby="storyline-step-2" hidden></ul>
          </div>
          <div class="gm-storyline-step">
            <button type="button" class="character-setup-page__tab" id="storyline-step-3" data-step-tab="3" title="Define the groups the story is about: clans, families, settlements, factions, guards and guilds, with their purpose, seat, leader and stances."><span class="character-setup-page__tab-number">3</span><span class="character-setup-page__tab-copy"><span class="character-setup-page__tab-name">Institutions</span><span class="character-setup-page__tab-description">The groups the cast belongs to.</span></span></button>
            <ul class="character-setup-page__quick-links gm-storyline-step__links" data-storyline-stage-links="3" aria-labelledby="storyline-step-3" hidden></ul>
          </div>
          <div class="gm-storyline-step">
            <button type="button" class="character-setup-page__tab" id="storyline-step-4" data-step-tab="4" title="Connect canonical actors to scenes, roles, motivations, dialogue, knowledge, attitudes, and locations."><span class="character-setup-page__tab-number">4</span><span class="character-setup-page__tab-copy"><span class="character-setup-page__tab-name">Actors Framework</span><span class="character-setup-page__tab-description">Generate/validate actors and role bindings.</span></span></button>
            <ul class="character-setup-page__quick-links gm-storyline-step__links" data-storyline-stage-links="4" aria-labelledby="storyline-step-4" hidden></ul>
          </div>
          <div class="gm-storyline-step">
            <button type="button" class="character-setup-page__tab" id="storyline-step-5" data-step-tab="5" title="Build and validate linked district objects."><span class="character-setup-page__tab-number">5</span><span class="character-setup-page__tab-copy"><span class="character-setup-page__tab-name">Districts</span><span class="character-setup-page__tab-description">Build and validate linked sites.</span></span></button>
            <ul class="character-setup-page__quick-links gm-storyline-step__links" data-storyline-stage-links="5" aria-labelledby="storyline-step-5" hidden></ul>
          </div>
          <div class="gm-storyline-step">
            <button type="button" class="character-setup-page__tab" id="storyline-step-6" data-step-tab="6" title="Connect canonical items to scenes, quests, actors, acquisition requirements, prerequisites, and rewards."><span class="character-setup-page__tab-number">6</span><span class="character-setup-page__tab-copy"><span class="character-setup-page__tab-name">Items Framework</span><span class="character-setup-page__tab-description">Generate/validate rewards and dependencies.</span></span></button>
            <ul class="character-setup-page__quick-links gm-storyline-step__links" data-storyline-stage-links="6" aria-labelledby="storyline-step-6" hidden></ul>
          </div>
          <button type="button" class="character-setup-page__tab" data-step-tab="7" title="Review the automatically generated canonical definition and any remaining validation findings."><span class="character-setup-page__tab-number">7</span><span class="character-setup-page__tab-copy"><span class="character-setup-page__tab-name">Automatic Validation</span><span class="character-setup-page__tab-description">No input needed. Review any remaining findings.</span></span></button>
          <button type="button" class="character-setup-page__tab" data-step-tab="8" title="Review story progression, choices, and validation before publishing."><span class="character-setup-page__tab-number">8</span><span class="character-setup-page__tab-copy"><span class="character-setup-page__tab-name">Review Storyline</span><span class="character-setup-page__tab-description">Visual story review and publication.</span></span></button>
        </div>';

  /** Compact current state for the combined process menu. */
  private const STATUS_CARD_MARKUP = '
        <div class="gm-storyline-status gm-storyline-status--menu" data-storyline-status aria-label="Current storyline state">
          <div class="gm-storyline-status__score"><strong data-storyline-status-percent>0%</strong><span>authoring complete</span></div>
          <progress data-storyline-status-progress max="100" value="0">0%</progress>
          <dl>
            <div><dt>Validity</dt><dd data-storyline-status-validity>No draft</dd></div>
            <div><dt>Linked-object publication</dt><dd data-storyline-status-attestation>Not evaluated</dd></div>
            <div><dt>Current focus</dt><dd data-storyline-status-focus>Stage 1 of 9: Title, Description, Premise</dd></div>
            <div><dt>Objects</dt><dd data-storyline-status-counts>0 scenes · 0 actors · 0 placed rooms</dd></div>
          </dl>
          <p class="gm-storyline-status__label"><strong>Next action</strong></p>
          <ul data-storyline-status-next><li>Create or load a draft.</li></ul>
          <p class="gm-storyline-status__label"><strong>Pending publication</strong></p>
          <ul data-storyline-status-pending><li>No draft objects are pending publication.</li></ul>
          <p class="gm-storyline-status__label"><strong>Recommended Content</strong></p>
          <ul data-storyline-status-missing><li>Create or load a draft.</li></ul>
        </div>';

  private function storylineEditorAttachments(): array {
    $initial_fields = $this->loadInitialWizardFields();
    $account = $this->currentUser();
    $can_review_all = $account->hasPermission('administer dungeoncrawler content')
      || $account->hasPermission('publish canonical dungeoncrawler dungeons');
    $draft_names = [];
    foreach ($this->dungeonEditor->listDrafts($can_review_all ? NULL : (int) $account->id()) as $draft) {
      if ($draft['dungeon_id'] && $draft['name'] !== '' && !isset($draft_names[$draft['dungeon_id']])) {
        $draft_names[$draft['dungeon_id']] = $draft['name'];
      }
    }
    return [
        'library' => [
          'dungeoncrawler_content/character-setup-tabs',
          'dungeoncrawler_content/gm-storyline-builder',
        ],
        'drupalSettings' => [
          'dungeoncrawlerGmStorylineBuilder' => [
            'initialFields' => $initial_fields,
            'dungeonStatusUrlTemplate' => str_replace('placeholder-dungeon', '{dungeon_id}', Url::fromRoute(
              'dungeoncrawler_content.dungeon_editor_open',
              ['dungeon_id' => 'placeholder-dungeon'],
              ['query' => ['status' => '1']],
            )->toString()),
            'objectLabels' => [
              'dungeon' => $draft_names + array_column($this->dungeonEditor->listDungeons(), 'name', 'dungeon_id'),
              'room' => array_column($this->roomEditor->listRooms(), 'name', 'room_id'),
            ],
            'assistant' => [
              'describeUrlTemplate' => str_replace('00000000-0000-4000-8000-000000000000', '{draft_id}', Url::fromRoute('dungeoncrawler_content.storyline_builder_gm_describe', ['draft_id' => '00000000-0000-4000-8000-000000000000'])->toString()),
              'executeUrlTemplate' => str_replace('00000000-0000-4000-8000-000000000000', '{draft_id}', Url::fromRoute('dungeoncrawler_content.storyline_builder_gm_execute', ['draft_id' => '00000000-0000-4000-8000-000000000000'])->toString()),
            ],
            'drafts' => [
              'createUrl' => Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_create')->toString(),
              'listUrl' => Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_list')->toString(),
              'loadUrlTemplate' => str_replace('00000000-0000-4000-8000-000000000000', '{draft_id}', Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_get', ['draft_id' => '00000000-0000-4000-8000-000000000000'])->toString()),
              'revisionsUrlTemplate' => str_replace('00000000-0000-4000-8000-000000000000', '{draft_id}', Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_revision_list', ['draft_id' => '00000000-0000-4000-8000-000000000000'])->toString()),
              'revisionUrlTemplate' => str_replace(
                ['00000000-0000-4000-8000-000000000000', '/999999'],
                ['{draft_id}', '/{revision}'],
                Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_revision_get', [
                  'draft_id' => '00000000-0000-4000-8000-000000000000',
                  'revision' => 999999,
                ])->toString()
              ),
              'actorGraphUrl' => Url::fromRoute('dungeoncrawler_content.gm_storyline_actor_graph')->toString(),
              'sceneReviewUrl' => Url::fromRoute('dungeoncrawler_content.gm_storyline_scene_review')->toString(),
              'institutionReviewUrl' => Url::fromRoute('dungeoncrawler_content.gm_storyline_institution_review')->toString(),
              'saveUrlTemplate' => str_replace('00000000-0000-4000-8000-000000000000', '{draft_id}', Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_save', ['draft_id' => '00000000-0000-4000-8000-000000000000'])->toString()),
              'districtUsage' => $this->storylineDrafts->districtUsageIndex(),
              'deleteUrlTemplate' => str_replace('00000000-0000-4000-8000-000000000000', '{draft_id}', Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_delete', ['draft_id' => '00000000-0000-4000-8000-000000000000'])->toString()),
              'renameIdentityUrlTemplate' => str_replace('00000000-0000-4000-8000-000000000000', '{draft_id}', Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_identity_rename', ['draft_id' => '00000000-0000-4000-8000-000000000000'])->toString()),
              'removeIdentityUrlTemplate' => str_replace('00000000-0000-4000-8000-000000000000', '{draft_id}', Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_identity_remove', ['draft_id' => '00000000-0000-4000-8000-000000000000'])->toString()),
            ],
            'publish' => [
              'publishUrlTemplate' => str_replace('00000000-0000-4000-8000-000000000000', '{draft_id}', Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_publish', ['draft_id' => '00000000-0000-4000-8000-000000000000'])->toString()),
              'validateUrlTemplate' => str_replace('00000000-0000-4000-8000-000000000000', '{draft_id}', Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_validate', ['draft_id' => '00000000-0000-4000-8000-000000000000'])->toString()),
            ],
            'actorPortraitUrlTemplate' => str_replace(
              ['00000000-0000-4000-8000-000000000000', 'ACTORID'],
              ['{draft_id}', '{actor_id}'],
              Url::fromRoute(
                'dungeoncrawler_content.gm_storyline_actor_portrait',
                [
                  'draft_id' => '00000000-0000-4000-8000-000000000000',
                  'actor_id' => 'ACTORID',
                ],
              )->toString(),
            ),
            'objectImageUrlTemplate' => str_replace(
              ['/actor/', 'OBJECTID'],
              ['/{kind}/', '{object_id}'],
              Url::fromRoute(
                'dungeoncrawler_content.object_image',
                [
                  'kind' => 'actor',
                  'object_id' => 'OBJECTID',
                ],
              )->toString(),
            ),
            'storylineObjectImageUrlTemplate' => str_replace(
              ['00000000-0000-4000-8000-000000000000', '/room/', 'OBJECTID'],
              ['{draft_id}', '/{kind}/', '{object_id}'],
              Url::fromRoute(
                'dungeoncrawler_content.gm_storyline_object_image',
                [
                  'draft_id' => '00000000-0000-4000-8000-000000000000',
                  'kind' => 'room',
                  'object_id' => 'OBJECTID',
                ],
              )->toString(),
            ),
            'objectEditors' => [
              'actor' => $this->editorUrlTemplate(
                'dungeoncrawler_content.actor_view',
                ['actor_id' => 'storyline-object-placeholder'],
                'storyline-object-placeholder'
              ),
              'item' => $this->editorUrlTemplate(
                'dungeoncrawler_content.gm_storyline_item_editor',
                ['definition_id' => 'storyline-object-placeholder'],
                'storyline-object-placeholder'
              ),
              'room' => $this->editorUrlTemplate(
                'dungeoncrawler_content.room_editor_edit',
                ['room_id' => 'storyline-object-placeholder'],
                'storyline-object-placeholder'
              ),
              'dungeon' => $this->editorUrlTemplate(
                'dungeoncrawler_content.dungeon_editor_edit',
                ['dungeon_id' => 'storyline-object-placeholder'],
                'storyline-object-placeholder'
              ),
              'itemCreate' => $this->createUrlTemplate(
                'dungeoncrawler_content.gm_storyline_item_create',
                []
              ),
            ],
          ],
        ],
    ];
  }

  /**
   * Dedicated institution editor in the shared editor page format.
   */
  public function institutionEditor(Request $request, string $institution_id): array {
    $draft_id = trim((string) $request->query->get('draft_id', ''));
    if ($draft_id === '') {
      throw new \OutOfBoundsException('storyline_draft_id_required');
    }
    $draft = $this->storylineDrafts->getDraft($draft_id);
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $institution = NULL;
    foreach ((array) ($payload['objects']['institutions'] ?? []) as $candidate) {
      if (is_array($candidate) && (string) ($candidate['institution_id'] ?? '') === $institution_id) {
        $institution = $candidate;
        break;
      }
    }
    if (!is_array($institution)) {
      throw new \OutOfBoundsException('storyline_institution_not_found:' . $institution_id);
    }
    $status = $this->storylineDrafts->institutionStatus($draft_id, $institution_id);

    $draft_route = ['draft_id' => $draft_id];
    $back_url = Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], [
      'query' => ['draft_id' => $draft_id],
    ])->toString();
    $review_url = Url::fromRoute(
      'dungeoncrawler_content.gm_storyline_institution_review',
      [],
      ['query' => ['draft_id' => $draft_id]],
    )->toString();
    $load_url = Url::fromRoute(
      'dungeoncrawler_content.api.storyline_builder_draft_get',
      $draft_route,
    )->toString();
    $save_url = Url::fromRoute(
      'dungeoncrawler_content.api.storyline_builder_draft_save',
      $draft_route,
    )->toString();
    $image_endpoint = Url::fromRoute('dungeoncrawler_content.object_image', [
      'kind' => 'institution',
      'object_id' => $institution_id,
    ])->toString();
    $gm_describe_url = Url::fromRoute(
      'dungeoncrawler_content.institution_editor_gm_describe',
      $draft_route,
      ['query' => ['institution_id' => $institution_id]],
    )->toString();
    $gm_execute_url = Url::fromRoute(
      'dungeoncrawler_content.institution_editor_gm_execute',
      $draft_route,
      ['query' => ['institution_id' => $institution_id]],
    )->toString();

    $actors = array_values(array_filter(
      (array) ($payload['objects']['actors']['generation_specs'] ?? []),
      'is_array',
    ));
    $rooms = array_values(array_filter(
      (array) ($payload['objects']['rooms']['generation_specs'] ?? []),
      'is_array',
    ));
    $institutions = array_values(array_filter(
      (array) ($payload['objects']['institutions'] ?? []),
      'is_array',
    ));

    $institution_label = trim((string) ($institution['name'] ?? ''));
    if ($institution_label === '') {
      $institution_label = $institution_id;
    }
    $domain = trim((string) ($institution['domain'] ?? ''));
    $domain_label = (string) (InstitutionNormalizationService::AUTHORABLE_DOMAINS[$domain] ?? ($domain !== '' ? $domain : $this->t('Not set')));
    $leader_id = trim((string) ($institution['leader_actor_id'] ?? ''));
    $leader_label = $leader_id !== '' ? $leader_id : (string) $this->t('Not set');
    foreach ($actors as $actor) {
      if ((string) ($actor['actor_id'] ?? '') === $leader_id) {
        $leader_label = trim((string) ($actor['display_name'] ?? '')) ?: $leader_id;
        break;
      }
    }
    $seat_id = trim((string) ($institution['seat_id'] ?? ''));
    $seat_label = $seat_id !== '' ? $seat_id : (string) $this->t('Not set');
    foreach ($rooms as $room) {
      if ((string) ($room['room_id'] ?? '') === $seat_id) {
        $seat_label = trim((string) ($room['narrative'] ?? '')) ?: $seat_id;
        break;
      }
    }
    $parent_id = trim((string) ($institution['parent_institution_id'] ?? ''));
    $parent_label = $parent_id !== '' ? $parent_id : (string) $this->t('None');
    foreach ($institutions as $candidate) {
      if ((string) ($candidate['institution_id'] ?? '') === $parent_id) {
        $parent_label = trim((string) ($candidate['name'] ?? '')) ?: $parent_id;
        break;
      }
    }
    $stances = is_array($institution['stances'] ?? NULL) ? $institution['stances'] : [];

    $facts = [
      ['label' => $this->t('Institution'), 'value' => $institution_label],
      ['label' => $this->t('Domain'), 'value' => $domain_label],
      ['label' => $this->t('Revision'), 'value' => (string) ($draft['revision'] ?? 0)],
      ['label' => $this->t('Stances'), 'value' => (string) count($stances)],
      ['label' => $this->t('Leader'), 'value' => $leader_label],
      ['label' => $this->t('Seat'), 'value' => $seat_label],
      ['label' => $this->t('Parent institution'), 'value' => $parent_label],
    ];
    $quick_links = [
      ['label' => $this->t('Canonical Library'), 'url' => Url::fromRoute('dungeoncrawler_content.definition_index')->toString()],
      ['label' => $this->t('Storyline Manager'), 'url' => Url::fromRoute('dungeoncrawler_content.storyline_management')->toString()],
      ['label' => $this->t('Dungeon Manager'), 'url' => Url::fromRoute('dungeoncrawler_content.dungeon_management')->toString()],
      ['label' => $this->t('Room Manager'), 'url' => Url::fromRoute('dungeoncrawler_content.room_management')->toString()],
    ];
    $here_links = [
      ['label' => $this->t('Storyline Builder'), 'url' => $back_url],
      ['label' => $this->t('Storyline institutions and members'), 'url' => $review_url],
    ];

    $csrf_token = $this->csrfToken?->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY) ?? '';
    $page = EditorPageShell::split('@dungeoncrawler_content/storyline-institution-editor-page.html.twig', [
      'title' => $this->t('Storyline Institution Editor'),
      'intro' => $this->t('Edit one institution and its image in the shared storyline editor format.'),
      'back_url' => $back_url,
      'back_label' => $this->t('Back to Storyline Builder'),
      'stages_title' => $this->t('Institution validation checks'),
      'panel_meta' => $this->t('Ask the Game Master Agent, or edit the fields below'),
      'heading' => $institution_label,
      'percent' => (int) ($status['percent_complete'] ?? 0),
      'pass_fail' => (string) ($status['pass_fail'] ?? 'FAIL'),
      'status_label' => (string) ($status['status_label'] ?? 'Error'),
      'error_count' => (int) ($status['error_count'] ?? 0),
      'warning_count' => (int) ($status['warning_count'] ?? 0),
      'checks' => $status['checks'] ?? [],
      'needed' => $status['needed'] ?? [],
      'needed_items' => $status['needed_items'] ?? [],
      'facts' => $facts,
      'quick_links' => $quick_links,
      'here_links' => $here_links,
      'institution_id' => $institution_id,
      'draft_id' => $draft_id,
      'institution' => $institution,
      'institution_label' => $institution_label,
      'image_endpoint' => $image_endpoint,
      'csrf_token' => $csrf_token,
      'actors' => $actors,
      'rooms' => $rooms,
      'institutions' => $institutions,
      'domains' => InstitutionNormalizationService::AUTHORABLE_DOMAINS,
      'attitudes' => RelationshipAttitudeService::ATTITUDES,
    ]);

    return [
      '#type' => 'container',
      '#attached' => [
        'library' => [
          'dungeoncrawler_content/institution-editor',
          'dungeoncrawler_content/character-setup-tabs',
        ],
        'drupalSettings' => [
          'dungeoncrawlerInstitutionEditor' => [
            'draftId' => $draft_id,
            'institutionId' => $institution_id,
            'loadUrl' => $load_url,
            'saveUrl' => $save_url,
            'csrfToken' => $csrf_token,
            'gmDescribeUrl' => $gm_describe_url,
            'gmExecuteUrl' => $gm_execute_url,
          ],
        ],
      ],
      '#cache' => ['max-age' => 0],
      '#prefix' => Markup::create($page['prefix']),
      '#suffix' => Markup::create($page['suffix']),
    ];
  }

  /**
   * Storyline-native item editor page in the shared editor page format.
   */
  public function itemEditor(string $definition_id = ''): array {
    $form = $definition_id === ''
      ? $this->formBuilder()->getForm(SchemaDrivenDefinitionForm::class, 'item')
      : $this->formBuilder()->getForm(SchemaDrivenDefinitionForm::class, 'item', $definition_id);

    $back_url = Url::fromRoute('dungeoncrawler_content.gm_storyline_builder')->toString();
    $query_destination = trim((string) \Drupal::request()->query->get('destination', ''));
    if ($query_destination !== '' && str_starts_with($query_destination, '/game-master/storyline-builder')) {
      $back_url = $query_destination;
    }

    $payload = is_array($form['#storyline_item_payload'] ?? NULL) ? $form['#storyline_item_payload'] : [];
    $context = SchemaDrivenDefinitionForm::storylineItemContextFromQuery('item');
    $status = is_array($form['#storyline_item_status'] ?? NULL)
      ? $form['#storyline_item_status']
      : SchemaDrivenDefinitionForm::storylineContextStatus($payload, [], $context);
    $version = $form['#storyline_item_version'] ?? NULL;
    $affected = is_array($form['#storyline_item_affected'] ?? NULL) ? $form['#storyline_item_affected'] : [];
    $item_label = (string) ($form['#storyline_item_label'] ?? ($definition_id === '' ? $this->t('New item') : $definition_id));

    $storyline_label = trim((string) ($context['storyline_title'] ?? ''));
    if ($storyline_label === '') {
      $storyline_label = trim((string) ($payload['storyline_id'] ?? ''));
    }
    $quest_association = trim((string) ($payload['quest_association'] ?? $context['quest_association'] ?? ''));
    $schema_value = $status['error_count'] > 0
      ? (string) $this->formatPlural($status['error_count'], '1 error', '@count errors')
      : ($status['warning_count'] > 0
        ? (string) $this->formatPlural($status['warning_count'], '1 warning', '@count warnings')
        : (string) $this->t('Conforms'));
    $facts = [
      ['label' => $this->t('Family'), 'value' => (string) $this->t('Item')],
      ['label' => $this->t('Version'), 'value' => $version === NULL ? (string) $this->t('not saved yet') : (string) $version],
      ['label' => $this->t('Schema'), 'value' => $schema_value],
      ['label' => $this->t('Used by published rooms'), 'value' => (string) count($affected)],
      ['label' => $this->t('Storyline'), 'value' => $storyline_label !== '' ? $storyline_label : (string) $this->t('Not attached')],
      ['label' => $this->t('Quest association'), 'value' => $quest_association !== '' ? $quest_association : (string) $this->t('Not set')],
    ];

    $quick_links = [
      ['label' => $this->t('Canonical Library'), 'url' => Url::fromRoute('dungeoncrawler_content.definition_index')->toString()],
      ['label' => $this->t('Storyline Manager'), 'url' => Url::fromRoute('dungeoncrawler_content.storyline_management')->toString()],
      ['label' => $this->t('Dungeon Manager'), 'url' => Url::fromRoute('dungeoncrawler_content.dungeon_management')->toString()],
      ['label' => $this->t('Room Manager'), 'url' => Url::fromRoute('dungeoncrawler_content.room_management')->toString()],
    ];
    $here_links = [
      ['label' => $this->t('Storyline Builder'), 'url' => $back_url],
      [
        'label' => $definition_id === ''
          ? $this->t('Definition Editor: item family')
          : (string) $this->t('Definition Editor: @label', ['@label' => $item_label]),
        'url' => $definition_id === ''
          ? Url::fromRoute('dungeoncrawler_content.definition_family', ['family' => 'item'])->toString()
          : Url::fromRoute('dungeoncrawler_content.definition_edit', ['family' => 'item', 'definition_id' => $definition_id])->toString(),
      ],
    ];

    $is_create = $definition_id === '';
    $page = EditorPageShell::split('@dungeoncrawler_content/storyline-item-editor-page.html.twig', [
      'title' => $is_create ? $this->t('Storyline Item Create') : $this->t('Storyline Item Editor'),
      'intro' => $is_create
        ? $this->t('Create a new item for this storyline in the same editor format as the Definition Editor and Storyline Builder.')
        : $this->t('Create and maintain the item linked from the Storyline Builder in the same editor format as the Definition Editor.'),
      'back_url' => $back_url,
      'back_label' => $this->t('Back to Storyline Builder'),
      'stages_title' => $this->t('Item validation checks'),
      'panel_meta' => $this->t('Ask the Game Master Agent, or edit the fields below'),
      'heading' => $item_label,
      'percent' => (int) ($status['percent_complete'] ?? 0),
      'pass_fail' => (string) ($status['pass_fail'] ?? 'FAIL'),
      'status_label' => (string) ($status['status_label'] ?? 'Error'),
      'error_count' => (int) ($status['error_count'] ?? 0),
      'warning_count' => (int) ($status['warning_count'] ?? 0),
      'checks' => $status['checks'] ?? [],
      'needed' => $status['needed'] ?? [],
      'needed_items' => $status['needed_items'] ?? [],
      'facts' => $facts,
      'quick_links' => $quick_links,
      'here_links' => $here_links,
    ]);

    $form['#prefix'] = Markup::create($page['prefix']);
    $form['#suffix'] = Markup::create($page['suffix']);
    $form['#cache'] = ['max-age' => 0];
    $form['#attached']['library'][] = 'dungeoncrawler_content/character-setup-tabs';
    return $form;
  }

  public function page(): array {
    $build = [
      '#attached' => $this->storylineEditorAttachments(),
      '#cache' => ['max-age' => 0],
    ];

    // The page layout comes from the template every editor page embeds;
    // this page fills in its own stages, state card, links and workspace.
    $build['page'] = [
      '#type' => 'inline_template',
      '#context' => [
        'surface' => 'storyline-editor',
        'thing' => $this->t('storyline'),
        'title' => $this->t('GM Storyline Builder'),
        'intro' => $this->t('Build storylines with one consolidated process flow showing available generation and validation tools at each stage.'),
        'back_url' => Url::fromRoute('dungeoncrawler_content.storyline_management')->toString(),
        'back_label' => $this->t('Back to Storyline Manager'),
        'stages_title' => $this->t('Storyline process and current state'),
      ],
      '#template' => "{% embed '@dungeoncrawler_content/editor-page-shell.html.twig' %}"
        . '{% block stages %}' . self::STATUS_CARD_MARKUP . self::STAGE_TABS_MARKUP . '{% endblock %}'
        . '{% block state %}{% endblock %}'
        . '{% block sidebar_links %}{% endblock %}'
        . '{% block heading %}<h2 class="character-setup-page__panel-title" data-storyline-heading>{{ "New storyline"|t }}</h2>{% endblock %}'
        . '{% block frame %}' . $this->buildWizardMarkup() . '{% endblock %}'
        . '{% endembed %}',
    ];

    return $build;
  }

  /**
   * Build initial wizard field values from template_id query param.
   */
  private function loadInitialWizardFields(): array {
    $template_id = trim((string) \Drupal::request()->query->get('template_id', ''));
    if ($template_id === '') {
      return [];
    }

    $template = $this->storylineManager->getTemplate($template_id);
    if ($template === NULL) {
      return [];
    }

    $data = is_array($template['template_data'] ?? NULL) ? $template['template_data'] : [];
    $process_flow = is_array($data['process_flow'] ?? NULL) ? $data['process_flow'] : [];
    $objects = is_array($data['objects'] ?? NULL) ? $data['objects'] : [];
    $actors = is_array($objects['actors'] ?? NULL) ? $objects['actors'] : [];
    $dungeons = is_array($objects['dungeons'] ?? NULL) ? $objects['dungeons'] : [];
    $rooms = is_array($objects['rooms'] ?? NULL) ? $objects['rooms'] : [];
    $items = is_array($objects['items'] ?? NULL) ? $objects['items'] : [];
    $orchestration = is_array($data['orchestration'] ?? NULL) ? $data['orchestration'] : [];
    $chapters = is_array($data['chapters'] ?? NULL) ? $data['chapters'] : [];
    $linked_quests = is_array($data['linked_quests'] ?? NULL) ? $data['linked_quests'] : [];
    $contacts = is_array($data['contacts'] ?? NULL) ? $data['contacts'] : [];
    $asset_references = is_array($data['asset_references'] ?? NULL) ? $data['asset_references'] : [];
    $metadata = is_array($data['metadata'] ?? NULL) ? $data['metadata'] : [];
    $identity = is_array($metadata['storyline_builder']['identity'] ?? NULL) ? $metadata['storyline_builder']['identity'] : [];
    $entry_point = is_array($metadata['generated_outline']['entry_point'] ?? NULL) ? $metadata['generated_outline']['entry_point'] : [];

    $journal_flow_rows = [];
    $room_flow_rows = [];
    $dungeon_flow_rows = [];
    foreach ($chapters as $chapter_index => $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      $chapter_name = trim((string) ($chapter['name'] ?? $chapter_id));
      if ($chapter_id !== '') {
        $dungeon_flow_rows[] = $chapter_id . ' | ' . ($chapter_name !== '' ? $chapter_name : 'chapter');
      }
      $scenes = is_array($chapter['scenes'] ?? NULL) ? $chapter['scenes'] : [];
      foreach ($scenes as $scene_index => $scene) {
        if (!is_array($scene)) {
          continue;
        }
        $order = (string) ($scene['order'] ?? ($scene_index + 1));
        $scene_name = trim((string) ($scene['name'] ?? $scene['scene_id'] ?? 'Scene'));
        $gate = is_array($scene['gates'][0] ?? NULL) ? $scene['gates'][0] : [];
        $trigger = trim((string) ($gate['trigger'] ?? ''));
        $journal_flow_rows[] = $order . ' | ' . $scene_name . ' | ' . $trigger;
        $asset_refs = is_array($scene['asset_references'] ?? NULL) ? $scene['asset_references'] : [];
        foreach ($asset_refs as $ref) {
          if (!is_array($ref)) {
            continue;
          }
          if (strtolower(trim((string) ($ref['asset_type'] ?? ''))) !== 'room') {
            continue;
          }
          $room_id = trim((string) ($ref['asset_id'] ?? ''));
          if ($room_id === '') {
            continue;
          }
          $room_flow_rows[] = $chapter_id . ' | ' . $room_id . ' | ' . $scene_name;
        }
      }
    }

    $task_rows = [];
    foreach ($linked_quests as $quest_id => $quest) {
      if (!is_array($quest)) {
        continue;
      }
      $owner = trim((string) ($quest['owner'] ?? 'party'));
      $requirement = trim((string) ($quest['description'] ?? $quest['goal'] ?? $quest['summary'] ?? ''));
      $task_rows[] = trim((string) $quest_id) . ' | ' . $owner . ' | ' . $requirement;
    }

    $actor_rows = [];
    foreach ($contacts as $contact) {
      if (!is_array($contact)) {
        continue;
      }
      $entity_id = trim((string) ($contact['entity_id'] ?? ''));
      if ($entity_id === '') {
        continue;
      }
      $role = trim((string) ($contact['role'] ?? 'contact'));
      $notes = trim((string) ($contact['notes'] ?? ''));
      $actor_rows[] = $entity_id . ' | ' . $role . ' | ' . $notes;
    }

    $item_rows = [];
    foreach ($asset_references as $reference) {
      if (!is_array($reference)) {
        continue;
      }
      $asset_type = strtolower(trim((string) ($reference['asset_type'] ?? '')));
      if ($asset_type !== 'item') {
        continue;
      }
      $item_id = trim((string) ($reference['asset_id'] ?? ''));
      if ($item_id === '') {
        continue;
      }
      $role = trim((string) ($reference['asset_role'] ?? 'storyline-item'));
      $notes = trim((string) ($reference['notes'] ?? ''));
      $item_rows[] = $item_id . ' | ' . $role . ' | ' . $notes;
    }

    return [
      'storyline_id' => (string) ($data['template_id'] ?? $template_id),
      'storyline_title' => (string) ($data['name'] ?? $template['name'] ?? $template_id),
      'storyline_description' => (string) ($data['description'] ?? $data['synopsis'] ?? $template['synopsis'] ?? ''),
      'storyline_premise' => (string) ($data['premise'] ?? $data['goal'] ?? $metadata['goal'] ?? ''),
      'storyline_level_range' => (string) ($data['level_range'] ?? ''),
      'storyline_tags' => implode(', ', array_values(array_filter((array) ($data['tags'] ?? []), 'is_string'))),
      'storyline_player_hook' => (string) ($identity['player_hook'] ?? ''),
      'storyline_entry_actor' => (string) ($entry_point['primary_quest_giver_id'] ?? ''),
      'storyline_entry_broker' => (string) ($entry_point['broker_id'] ?? ''),
      'storyline_entry_introduction_path' => (string) ($entry_point['introduction_path'] ?? 'direct'),
      'storyline_entry_location' => (string) ($entry_point['primary_location_id'] ?? ''),
      'storyline_ending' => (string) ($identity['ending'] ?? ''),
      'journal_flow' => $this->stringifyMultiline($process_flow['scenes'] ?? $process_flow['journal_entries'] ?? $journal_flow_rows),
      'task_flow' => $this->stringifyMultiline($process_flow['tasks'] ?? $task_rows),
      'objective_criteria' => $this->stringifyMultiline($process_flow['objectives'] ?? []),
      'actor_specs' => $this->stringifyMultiline($actors['generation_specs'] ?? $data['supporting_actors'] ?? $actor_rows),
      'actor_validation' => $this->stringifyMultiline($actors['validation_criteria'] ?? []),
      'dungeon_specs' => $this->stringifyMultiline($dungeons['generation_specs'] ?? $data['dungeons'] ?? $dungeon_flow_rows),
      'room_specs' => $this->stringifyMultiline($rooms['generation_specs'] ?? $data['rooms'] ?? $room_flow_rows),
      'room_validation' => $this->stringifyMultiline($rooms['validation_criteria'] ?? []),
      'item_specs' => $this->stringifyMultiline($items['generation_specs'] ?? $data['items'] ?? $item_rows),
      'item_validation' => $this->stringifyMultiline($items['validation_criteria'] ?? []),
      'generation_orchestration' => $this->stringifyMultiline($orchestration['generation'] ?? []),
      'validation_orchestration' => $this->stringifyMultiline($orchestration['validation'] ?? []),
    ];
  }

  /**
   * Normalize lists/objects/strings into newline-separated text.
   */
  private function stringifyMultiline(mixed $value): string {
    if (is_string($value)) {
      return trim($value);
    }
    if (!is_array($value)) {
      return '';
    }
    $lines = [];
    foreach ($value as $entry) {
      if (is_scalar($entry)) {
        $line = trim((string) $entry);
      }
      elseif (is_array($entry)) {
        $line = trim(json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
      }
      else {
        $line = '';
      }
      if ($line !== '') {
        $lines[] = $line;
      }
    }
    return implode("\n", $lines);
  }

  /**
   * Build a route link string.
   */
  private function routeLink(string $label, string $route_name): array {
    return Link::fromTextAndUrl($this->t($label), Url::fromRoute($route_name))->toRenderable();
  }

  /**
   * Build an object editor URL template only when its route is accessible.
   */
  private function editorUrlTemplate(string $route_name, array $route_params, string $placeholder): string {
    $url = Url::fromRoute($route_name, $route_params);
    if (!$url->access($this->currentUser())) {
      return '';
    }
    return str_replace($placeholder, '{object_id}', $url->toString());
  }

  /**
   * Build a route URL only when the current user may access it.
   */
  private function createUrlTemplate(string $route_name, array $route_params): string {
    $url = Url::fromRoute($route_name, $route_params);
    return $url->access($this->currentUser()) ? $url->toString() : '';
  }

  /**
   * Build escaped <option> markup from value/label pairs.
   */
  private function renderSelectOptions(array $value_labels): string {
    $options = '';
    foreach ($value_labels as $value => $label) {
      $options .= '<option value="' . Html::escape((string) $value) . '">' . Html::escape($label) . '</option>';
    }
    return $options;
  }

  /**
   * Build wizard markup for storyline authoring flow.
   */
  private function buildStorylineGmMarkup(bool $scene_editor = FALSE): string {
    $intro = $scene_editor
      ? 'Ask about scenes, quests, tasks, or objectives, or request changes to the shared storyline draft.'
      : 'Describe the storyline you want, ask for critique, or request structured changes. Clear requests update the draft immediately and remain editable.';
    $first_label = $scene_editor ? 'Review this scene' : 'Create a storyline';
    $first_prompt = $scene_editor
      ? 'Review the current scene and explain its most important outstanding finding. Recommend one manageable next action.'
      : 'Help me create a new storyline. Ask me for the most important missing decisions one at a time.';
    $help = $scene_editor
      ? 'Choose a scene in the left sidebar to give the agent its context. The saved scene view appears below; use the storyline draft for structured fields.'
      : 'Explore the interface: hover over the numbered sections in the left sidebar to learn what each stage controls. The structured fields below this conversation let you inspect and refine the exact storyline data.';
    return <<<HTML
        <section class="gm-storyline-wizard__assistant-panel gm-storyline-wizard__assistant-panel--primary" data-gm-assistant-panel aria-labelledby="gm-storyline-assistant-title">
          <div class="gm-storyline-wizard__assistant-header">
            <div>
              <p class="gm-storyline-wizard__assistant-eyebrow">Primary storyline interface</p>
              <h3 id="gm-storyline-assistant-title">Game Master Agent</h3>
              <p>{$intro}</p>
            </div>
          </div>
          <div class="gm-storyline-wizard__assistant-prompts" aria-label="Suggested requests">
            <button type="button" class="btn btn-secondary btn-sm" data-gm-assistant-prompt="{$first_prompt}">{$first_label}</button>
            <button type="button" class="btn btn-secondary btn-sm" data-gm-assistant-prompt="Review the saved storyline and explain its most important outstanding finding. Recommend one manageable next action.">Review current work</button>
            <button type="button" class="btn btn-secondary btn-sm" data-gm-assistant-prompt="Propose the next scene-level progression improvement for the current premise. Recommend one coherent action rather than a whole-story checklist.">Plan progression</button>
          </div>
          <h4 class="gm-storyline-wizard__assistant-log-title">GM conversation</h4>
          <ul class="gm-storyline-wizard__assistant-log" data-gm-assistant-log aria-live="polite" aria-relevant="additions">
            <li class="gm-storyline-wizard__assistant-item gm-storyline-wizard__assistant-item--assistant gm-storyline-wizard__assistant-item--welcome">
              <strong>Welcome to the Storyline Builder. Let’s build a complete, connected story together.</strong>
              <span>Building a strong storyline is hard. It requires a coherent premise, meaningful progression, consistent characters and relationships, connected locations and objects, and an ending that follows from the choices players make.</span>
              <span>I’m your Game Master Agent. I will apply clear requests directly to the draft in manageable, saved batches and recommend one next action. If a creative decision is needed, I will ask one question with three alternative directions.</span>
              <span>{$help}</span>
            </li>
            <li class="gm-storyline-wizard__assistant-item gm-storyline-wizard__assistant-item--status" data-gm-assistant-status role="status" aria-live="polite">Connecting to the Game Master Agent…</li>
          </ul>
          <div class="gm-storyline-wizard__assistant-composer">
            <label for="gm-storyline-assistant-input">Ask the Game Master Agent</label>
            <textarea id="gm-storyline-assistant-input" class="form-textarea" rows="4" data-gm-assistant-input placeholder="Describe the storyline, ask for an analysis, or request a structured change."></textarea>
            <div class="gm-storyline-wizard__assistant-composer-actions">
              <span>Enter to send · Shift + Enter for a new line</span>
              <button type="button" class="btn btn-primary" data-gm-assistant-send>Send to GM</button>
            </div>
          </div>
        </section>
HTML;
  }

  private function buildDeferrableCheckControls(): string {
    $labels = StorylineAuthoringDraftService::deferrableCheckLabels();
    $groups = [
      'Story structure and flow' => [
        'content_scenes', 'content_tasks', 'content_objectives', 'content_conflicts', 'content_decisions',
        'definition_synopsis', 'definition_level_range', 'definition_goal', 'definition_chapter', 'definition_scene',
        'narrative_beat_inciting_incident', 'narrative_beat_threshold_of_no_return', 'narrative_beat_progressive_complications',
        'narrative_beat_crisis', 'narrative_beat_climax', 'narrative_beat_denouement',
        'adventure_requirement_physical_quest', 'adventure_requirement_antagonistic_force',
        'adventure_requirement_mentor_guide', 'adventure_requirement_boon_macguffin',
        'flow_branch_triggers', 'flow_scene_rows', 'flow_task_rows', 'flow_task_scene_links', 'flow_task_unlocks',
        'flow_tasks_have_objectives', 'flow_objective_links', 'flow_objective_contracts', 'flow_objective_actions',
        'flow_choice_contracts', 'flow_validation',
      ],
      'Cast and institutions' => [
        'content_institutions', 'content_institution_members', 'content_institution_seats', 'content_institution_leaders',
        'content_actors', 'content_actor_institutions', 'content_actor_sheets',
      ],
      'Places and items' => [
        'content_dungeons', 'content_room_bindings', 'content_scene_district_links', 'world_district_placement',
        'content_items', 'content_items_canonical',
      ],
      'Validation' => ['canonical_validation'],
    ];
    $assigned = [];
    $markup = '';
    foreach ($groups as $heading => $ids) {
      $items = '';
      foreach ($ids as $id) {
        if (!isset($labels[$id])) {
          continue;
        }
        $assigned[$id] = TRUE;
        $items .= '<label><input type="checkbox" data-defer-check="' . Html::escape($id) . '"> Defer ' . Html::escape($labels[$id]) . '</label>';
      }
      if ($items !== '') {
        $markup .= '<fieldset class="gm-storyline-wizard__defer-group"><legend>' . Html::escape($heading) . '</legend><div class="gm-storyline-wizard__fields">' . $items . '</div></fieldset>';
      }
    }
    $remaining = '';
    foreach ($labels as $id => $label) {
      if (!isset($assigned[$id])) {
        $remaining .= '<label><input type="checkbox" data-defer-check="' . Html::escape($id) . '"> Defer ' . Html::escape($label) . '</label>';
      }
    }
    if ($remaining !== '') {
      $markup .= '<fieldset class="gm-storyline-wizard__defer-group"><legend>Other checks</legend><div class="gm-storyline-wizard__fields">' . $remaining . '</div></fieldset>';
    }
    return $markup;
  }

  private function buildWizardMarkup(): string {
    $editor_suite = '';
    $storyline_explorer = $this->buildToolLinkIfAccessible('Storyline Explorer', 'dungeoncrawler_content.storyline_explorer');
    $actor_library = $this->buildToolLinkIfAccessible('Actor Library', 'dungeoncrawler_content.definition_family', ['family' => 'actor']);
    $item_library = $this->buildToolLinkIfAccessible('Item Library', 'dungeoncrawler_content.definition_family', ['family' => 'item']);
    $world_management = $this->buildToolLinkIfAccessible('World Editor', 'dungeoncrawler_content.world_management');
    $trigger_type_options = $this->renderSelectOptions([
      'player_choice' => 'Player choice',
      'action' => 'Action',
      'objective_result' => 'Objective result',
      'skill_result' => 'Skill result',
      'actor_state' => 'Actor state',
      'environment_state' => 'Environment state',
      'item_state' => 'Item state',
      'timer' => 'Timer',
      'gm_decision' => 'GM decision',
    ]);
    $trigger_interaction_options = $this->renderSelectOptions([
      StorylineManagerService::STORYLINE_BRANCH_INTERACTIONS[0] => 'Other interaction',
      StorylineManagerService::STORYLINE_BRANCH_INTERACTIONS[1] => 'Actor is attacked',
      StorylineManagerService::STORYLINE_BRANCH_INTERACTIONS[2] => 'Actor is killed',
    ]);
    $actor_interaction_options = $this->renderSelectOptions([
      StorylineManagerService::STORYLINE_BRANCH_INTERACTIONS[0] => 'Other interaction',
      StorylineManagerService::STORYLINE_BRANCH_INTERACTIONS[1] => 'Attacked',
      StorylineManagerService::STORYLINE_BRANCH_INTERACTIONS[2] => 'Killed',
    ]);
    $environment_target_type_options = $this->renderSelectOptions([
      StorylineManagerService::STORYLINE_BRANCH_ENVIRONMENT_TARGET_TYPES[0] => 'Room',
      StorylineManagerService::STORYLINE_BRANCH_ENVIRONMENT_TARGET_TYPES[1] => 'District',
      StorylineManagerService::STORYLINE_BRANCH_ENVIRONMENT_TARGET_TYPES[2] => 'Location',
      StorylineManagerService::STORYLINE_BRANCH_ENVIRONMENT_TARGET_TYPES[3] => 'World',
    ]);
    $storyline_target_type_options = $this->renderSelectOptions([
      StorylineManagerService::STORYLINE_BRANCH_TARGET_TYPES[0] => 'Task',
      StorylineManagerService::STORYLINE_BRANCH_TARGET_TYPES[1] => 'Scene',
      StorylineManagerService::STORYLINE_BRANCH_TARGET_TYPES[2] => 'Conflict',
      StorylineManagerService::STORYLINE_BRANCH_TARGET_TYPES[3] => 'Chapter',
      StorylineManagerService::STORYLINE_BRANCH_TARGET_TYPES[4] => 'Storyline',
    ]);
    $institution_domain_options = '';
    foreach (InstitutionNormalizationService::AUTHORABLE_DOMAINS as $domain => $label) {
      $institution_domain_options .= '<option value="' . Html::escape($domain) . '" data-short="' . Html::escape($label) . '">'
        . Html::escape($label . ' — ' . InstitutionNormalizationService::DOMAIN_HINTS[$domain]) . '</option>';
    }
    $attitude_options = $this->renderSelectOptions(array_combine(
      RelationshipAttitudeService::ATTITUDES,
      array_map('ucfirst', RelationshipAttitudeService::ATTITUDES),
    ));
    $storyline_operation_options = $this->renderSelectOptions([
      StorylineManagerService::STORYLINE_BRANCH_OPERATIONS[0] => 'Unlock',
      StorylineManagerService::STORYLINE_BRANCH_OPERATIONS[1] => 'Lock',
      StorylineManagerService::STORYLINE_BRANCH_OPERATIONS[2] => 'Reveal',
      StorylineManagerService::STORYLINE_BRANCH_OPERATIONS[3] => 'Conceal',
      StorylineManagerService::STORYLINE_BRANCH_OPERATIONS[4] => 'Redirect',
      StorylineManagerService::STORYLINE_BRANCH_OPERATIONS[5] => 'Escalate',
      StorylineManagerService::STORYLINE_BRANCH_OPERATIONS[6] => 'Resolve',
      StorylineManagerService::STORYLINE_BRANCH_OPERATIONS[7] => 'Set state',
    ]);

    $defer_controls = $this->buildDeferrableCheckControls();
    $assistant_markup = $this->buildStorylineGmMarkup();
    return <<<HTML
      <div class="gm-storyline-wizard" data-gm-storyline-wizard aria-busy="true" inert>
        {$assistant_markup}

        <section class="object-image-panel" data-object-image-panel data-storyline-image-panel>
          <h3>Storyline cover image</h3>
          <img class="object-image-panel__preview" data-object-image-preview alt="Storyline cover preview" hidden>
          <p data-object-image-placeholder>No cover image has been generated for this storyline draft.</p>
          <p data-object-image-status aria-live="polite">Load a saved draft to generate its cover.</p>
          <div class="object-image-panel__actions">
            <label>Prompt override<textarea data-object-image-prompt rows="2" placeholder="Leave blank to use the storyline title, description, and premise"></textarea></label>
            <select data-object-image-version aria-label="Storyline cover image version"></select>
            <button type="button" class="btn btn-secondary btn-sm" data-object-image-promote>Use selected as current</button>
            <button type="button" class="btn btn-primary btn-sm" data-object-image-generate>Generate / Regenerate</button>
          </div>
        </section>
        <div class="gm-storyline-wizard__structured-header">
          <div>
            <p class="gm-storyline-wizard__structured-eyebrow">Structured authoring, validation, and review</p>
            <h3 data-gm-storyline-active-step-title>Step 1 · Title, Description, Premise</h3>
          </div>
          <p data-gm-storyline-active-step-meta>Step 1 of 9</p>
        </div>
        <section class="gm-storyline-wizard__step" data-step-panel="1">
          <h3>Step 1 · Title, Description, Premise</h3>
          <p>Write the public-facing identity and story premise. Identifiers are handled automatically.</p>
          <div class="gm-storyline-wizard__tools"><strong>Canonical output:</strong> these fields become the public storyline definition and are validated before creation.</div>
          <div class="gm-storyline-wizard__link-chips">{$storyline_explorer} {$editor_suite}</div>
          <input type="hidden" data-field="storyline_id">
          <label>Title <input type="text" class="form-text" data-field="storyline_title" placeholder="The Wardfall Crisis"></label>
          <label>Description <textarea class="form-textarea" rows="3" data-field="storyline_description" placeholder="Public-facing summary for this storyline."></textarea></label>
          <label>Premise <textarea class="form-textarea" rows="4" data-field="storyline_premise" placeholder="Inciting situation, core conflict, and expected player role."></textarea></label>
          <label>Level range <input type="text" class="form-text" data-field="storyline_level_range" placeholder="1-4"></label>
          <label>Tags <input type="text" class="form-text" data-field="storyline_tags" placeholder="mystery, urban, political"></label>
          <label>Player hook <textarea class="form-textarea" rows="2" data-field="storyline_player_hook" placeholder="What players know and why they engage."></textarea></label>
          <label>Entry quest giver (optional) <select class="form-select" data-field="storyline_entry_actor" data-reference-key="storyline_entry_actor" data-blank-label="— none —"><option value="">— none —</option></select></label>
          <label>Introduction path <select class="form-select" data-field="storyline_entry_introduction_path"><option value="direct">Direct</option><option value="brokered">Brokered</option></select></label>
          <label data-entry-broker-field hidden>Entry broker <select class="form-select" data-field="storyline_entry_broker" data-reference-key="storyline_entry_broker" data-blank-label="— none —"><option value="">— none —</option></select></label>
          <label>Entry location <select class="form-select" data-field="storyline_entry_location" data-reference-key="storyline_entry_location" data-blank-label="— none —"><option value="">— none —</option></select></label>
          <div class="gm-storyline-wizard__section-help">
            <p>Publishing requires an Entry location: choose an attached district or one of its rooms. The entry district also needs a Campaign start location. To set it, open the district in the District Editor, right-click the tactical hex where the party starts, and check <strong>Campaign start location</strong>.</p>
          </div>
          <label>Ending <textarea class="form-textarea" rows="2" data-field="storyline_ending" placeholder="Public-facing completion state and outcome."></textarea></label>
        </section>

        <section class="gm-storyline-wizard__step" data-step-panel="2" hidden>
          <h3>Step 2 · Story structure, goals, and outcomes</h3>
          <p>Build the playable hierarchy first: chapter, scene, quest goal, way of achieving it, completion objectives, branch/effects, and final outcome. Narrative framing and raw IDs remain available below the main structure.</p>
          <div class="gm-storyline-wizard__tools"><strong>Canonical output:</strong> narrative beats, adventure requirements, chapters, scenes, quest dependencies, completion criteria, and conflicts.</div>
          <div class="gm-storyline-wizard__link-chips">{$editor_suite}</div>
          <details class="gm-storyline-wizard__collection">
            <summary>Defer optional validation checks</summary>
            <p>Every validation check is optional until you publish. Defer any check the draft does not need yet; deferred checks are excluded from progress instead of being marked complete, and they can be restored at any time. Save the draft to apply changes.</p>
            <button type="button" class="btn btn-secondary btn-sm" data-defer-all>Defer all optional checks</button>
            <button type="button" class="btn btn-secondary btn-sm" data-restore-all>Restore all optional checks</button>
            {$defer_controls}
          </details>
          <details class="gm-storyline-wizard__collection gm-storyline-wizard__narrative-section">
            <summary>Optional story framing · narrative beats</summary>
            <p>Describe both parts of each applicable beat, or defer it above. The scene and object records below remain the canonical implementation of those beats.</p>
            <div class="gm-storyline-wizard__fields">
              <label>Inciting incident: disruption <textarea class="form-textarea" rows="3" data-field="narrative_inciting_disruption" placeholder="What shatters the characters' status quo?"></textarea></label>
              <label>Inciting incident: stakes <textarea class="form-textarea" rows="3" data-field="narrative_inciting_stakes" placeholder="Why must the characters answer the call?"></textarea></label>
              <label>Threshold crossing <textarea class="form-textarea" rows="3" data-field="narrative_threshold_crossing" placeholder="How do the characters enter the special world?"></textarea></label>
              <label>Point of no return <textarea class="form-textarea" rows="3" data-field="narrative_point_of_no_return" placeholder="What makes retreat impossible or unacceptable?"></textarea></label>
              <label>Road of trials <textarea class="form-textarea" rows="3" data-field="narrative_road_of_trials" placeholder="How do obstacles escalate and test the party?"></textarea></label>
              <label>Midpoint shift <textarea class="form-textarea" rows="3" data-field="narrative_midpoint_shift" placeholder="What revelation, reversal, or false victory changes the quest?"></textarea></label>
              <label>All hope is lost <textarea class="form-textarea" rows="3" data-field="narrative_dark_night" placeholder="How does the plan fail at the story's lowest point?"></textarea></label>
              <label>Psychological pivot <textarea class="form-textarea" rows="3" data-field="narrative_psychological_pivot" placeholder="What must the characters understand or change to continue?"></textarea></label>
              <label>Central confrontation <textarea class="form-textarea" rows="3" data-field="narrative_central_confrontation" placeholder="What is the final emotional and physical ordeal?"></textarea></label>
              <label>Resolution of the premise <textarea class="form-textarea" rows="3" data-field="narrative_premise_resolution" placeholder="How is the central dramatic question answered?"></textarea></label>
              <label>New equilibrium <textarea class="form-textarea" rows="3" data-field="narrative_new_equilibrium" placeholder="What world exists after the climax?"></textarea></label>
              <label>Internal shift <textarea class="form-textarea" rows="3" data-field="narrative_internal_shift" placeholder="How are the characters permanently changed?"></textarea></label>
            </div>
          </details>
          <details class="gm-storyline-wizard__collection gm-storyline-wizard__narrative-section">
            <summary>Adventure genre requirements</summary>
            <p>Name the concrete engines that make this an adventure rather than only a sequence of events.</p>
            <div class="gm-storyline-wizard__fields">
              <label>Defined physical quest <textarea class="form-textarea" rows="3" data-field="adventure_physical_quest" placeholder="What spatial journey drives the plot from point A to point B?"></textarea></label>
              <label>Antagonistic force <textarea class="form-textarea" rows="3" data-field="adventure_antagonistic_force" placeholder="Who or what actively opposes the journey?"></textarea></label>
              <label>Mentor or guide <textarea class="form-textarea" rows="3" data-field="adventure_mentor_guide" placeholder="Who supplies the initial knowledge, map, or tool?"></textarea></label>
              <label>Boon or MacGuffin <textarea class="form-textarea" rows="3" data-field="adventure_boon_macguffin" placeholder="What tangible object of desire drives the quest?"></textarea></label>
            </div>
          </details>
            <h4 class="gm-storyline-wizard__section-title">Scenes, conflicts, and relationships</h4>
            <div class="gm-storyline-wizard__collection" data-collection="chapters">
            <div class="gm-storyline-wizard__collection-header"><h4>Chapters</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="chapters">Add chapter</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="chapters"></div>
            <template data-row-template="chapters"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--analysis">
              <input type="hidden" data-col-field="chapter_id">
              <input type="hidden" data-col-field="order">
              <input type="text" class="form-text" placeholder="Chapter title" aria-label="Chapter title" data-col-field="title">
              <input type="text" class="form-text" placeholder="Chapter summary" aria-label="Chapter summary" data-col-field="summary">
              <input type="text" class="form-text" placeholder="Themes (comma separated)" aria-label="Chapter themes" data-col-field="themes">
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <div class="gm-storyline-wizard__collection" data-collection="scenes">
            <div class="gm-storyline-wizard__collection-header"><h4>Scenes</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="scenes">Add scene</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="scenes"></div>
            <template data-row-template="scenes"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--analysis">
              <input type="hidden" data-col-field="scene_id">
              <input type="hidden" data-col-field="order">
              <select class="form-select" aria-label="Scene chapter" data-col-field="chapter_id" data-reference-key="chapter_id" data-blank-label="— no chapter —"></select>
              <input type="text" class="form-text" placeholder="Scene title" aria-label="Scene title" data-col-field="title">
              <input type="text" class="form-text" placeholder="Scene summary" aria-label="Scene summary" data-col-field="summary">
              <input type="text" class="form-text" placeholder="Entry text" aria-label="Scene entry text" data-col-field="entry_text">
              <select class="form-select" aria-label="Scene trigger" data-col-field="trigger">
                <option value="">Default trigger</option>
                <option value="storyline_entry">Begin the storyline</option>
                <option value="previous_scene_complete">Complete the previous scene</option>
              </select>
              <input type="text" class="form-text" placeholder="Trigger note (optional)" aria-label="Scene trigger note" data-col-field="trigger_condition">
              <select class="form-select" multiple aria-label="Scene rooms" data-col-field="room_ids" data-reference-key="room_ids"></select>
              <input type="text" class="form-text" placeholder="Central conflict" aria-label="Scene central conflict" data-col-field="central_conflict">
              <input type="text" class="form-text" placeholder="Dramatic function" aria-label="Scene dramatic function" data-col-field="dramatic_function">
              <input type="text" class="form-text" placeholder="Themes (comma separated)" aria-label="Scene themes" data-col-field="themes">
              <select class="form-select" multiple aria-label="Scene actors" data-col-field="character_ids" data-reference-key="character_ids"></select>
              <select class="form-select" aria-label="Foreshadows scene" data-col-field="foreshadows_scene_id" data-reference-key="foreshadows_scene_id" data-blank-label="— none —"></select>
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <div class="gm-storyline-wizard__collection" data-collection="conflict_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Conflict arcs</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="conflict_entries">Add conflict</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="conflict_entries"></div>
            <template data-row-template="conflict_entries"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--analysis">
              <input type="hidden" data-col-field="conflict_id">
              <input type="text" class="form-text" placeholder="Conflict title" aria-label="Conflict title" data-col-field="title">
              <select class="form-select" multiple aria-label="Conflict actors" data-col-field="actor_ids" data-reference-key="actor_ids"></select>
              <select class="form-select" aria-label="Conflict introduced scene" data-col-field="introduced_scene_id" data-reference-key="introduced_scene_id" data-blank-label="— no scene —"></select>
              <select class="form-select" multiple aria-label="Conflict escalation scenes" data-col-field="escalation_scene_ids" data-reference-key="escalation_scene_ids"></select>
              <select class="form-select" aria-label="Conflict resolved scene" data-col-field="resolved_scene_id" data-reference-key="resolved_scene_id" data-blank-label="— unresolved —"></select>
              <select class="form-select" multiple aria-label="Alternative resolution scenes" data-col-field="resolved_scene_ids" data-reference-key="resolved_scene_ids"></select>
              <select class="form-select" multiple aria-label="Intentional open-thread scenes" data-col-field="open_thread_scene_ids" data-reference-key="open_thread_scene_ids"></select>
              <select aria-label="Conflict status" data-col-field="status"><option value="active">Active</option><option value="resolved">Resolved</option><option value="intentional_open_thread">Intentional open thread</option><option value="branching">Resolved or open, depending on branch</option></select>
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <div class="gm-storyline-wizard__collection" data-collection="relationship_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Relationship changes</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="relationship_entries">Add relationship change</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="relationship_entries"></div>
            <template data-row-template="relationship_entries"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--analysis">
              <select class="form-select" aria-label="Relationship change scene" data-col-field="scene_id" data-reference-key="scene_id" data-blank-label="— no scene —"></select>
              <select class="form-select" aria-label="Relationship source actor" data-col-field="source_actor_id" data-reference-key="source_actor_id" data-blank-label="— actor —"></select>
              <select class="form-select" aria-label="Relationship target actor" data-col-field="target_actor_id" data-reference-key="target_actor_id" data-blank-label="— actor —"></select>
              <input type="number" class="form-number" min="-100" max="100" placeholder="Before" aria-label="Relationship score before" data-col-field="before">
              <input type="number" class="form-number" min="-100" max="100" placeholder="After" aria-label="Relationship score after" data-col-field="after">
              <input type="text" class="form-text" placeholder="Reason for change" aria-label="Relationship change reason" data-col-field="reason">
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <div class="gm-storyline-wizard__quest-outline">
            <h4 class="gm-storyline-wizard__section-title">Quests</h4>
            <p>One card per quest. Write the <strong>goal</strong> — what the players are trying to achieve, not how — then add each <strong>way</strong> of achieving it: who knows about it, how it is achieved, what players read afterwards, and where the story goes next. “All fields” opens the full row for IDs, scenes, triggers and consequences.</p>
            <div data-quest-outline aria-live="polite"></div>
          </div>
          <details class="gm-storyline-wizard__advanced">
          <summary>Advanced quest settings</summary>
          <div class="gm-storyline-wizard__collection" data-collection="task_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Quests, goals and scene placement</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="task_entries">Add quest</button></div>
            <p>Quest order supplies the default linear path. Authored decisions below replace outgoing edges with conditional choices.</p>
            <p>Give a quest a <strong>goal</strong> when there is more than one way to finish it: write what the players are trying to achieve (“End the goblin threat”), not how. Then add each <strong>way</strong> of achieving it below. GM notes are never shown to players.</p>
            <div class="gm-storyline-wizard__rows" data-rows="task_entries"></div>
            <template data-row-template="task_entries"><div class="gm-storyline-wizard__row">
              <input type="hidden" data-col-field="task_id">
              <input type="hidden" data-col-field="goal_id">
              <select class="form-select" aria-label="Quest chapter" data-col-field="chapter_id" data-reference-key="chapter_id" data-blank-label="— no chapter —"></select>
              <select class="form-select" aria-label="Quest scene" data-col-field="scene_id" data-reference-key="scene_id" data-blank-label="— no scene —"></select>
              <select class="form-select" aria-label="Quest status" data-col-field="status"><option value="available">Available</option><option value="active">Active</option><option value="completed">Completed</option><option value="locked">Locked</option></select>
              <input type="text" class="form-text" placeholder="Goal: what the players are trying to achieve" aria-label="Quest goal" data-col-field="goal_text">
              <input type="text" class="form-text" placeholder="GM notes on the goal (never shown to players)" aria-label="GM notes" data-col-field="gm_notes">
              <select class="form-select" aria-label="Quest assignment" data-col-field="assignment_mode"><option value="available">Available when attached</option><option value="offered">Offered at the scene</option><option value="lead">Lead only</option><option value="locked">Locked</option><option value="auto_at_attachment">Automatically assigned at attachment</option></select>
              <select class="form-select" aria-label="Quest type" data-col-field="quest_type" data-blank-label="— storyline default —"><option value="">Storyline default</option><option value="module_story">Module story</option></select>
              <input type="number" min="1" max="20" class="form-number" placeholder="Minimum level" aria-label="Minimum quest level" data-col-field="level_min">
              <input type="number" min="1" max="20" class="form-number" placeholder="Maximum level" aria-label="Maximum quest level" data-col-field="level_max">
              <input type="number" min="1" class="form-number" placeholder="Estimated duration in minutes" aria-label="Quest duration" data-col-field="estimated_duration_minutes">
              <input type="text" class="form-text" placeholder="Quest tags, comma separated" aria-label="Quest tags" data-col-field="tags">
              <input type="number" min="0" class="form-number" placeholder="Reward XP" aria-label="Quest reward XP" data-col-field="reward_xp">
              <input type="number" min="0" class="form-number" placeholder="Reward gold" aria-label="Quest reward gold" data-col-field="reward_gold">
              <select class="form-select" multiple aria-label="Quests this one leads to" title="Used when the quest has no ways or choices. Blank: the next quest in the list." data-col-field="unlocks_to" data-reference-key="unlocks_to"></select>
              <select class="form-select" aria-label="When several quests lead here" data-col-field="prerequisite_mode"><option value="any">Opens after any one quest that leads here</option><option value="all">Opens only after every quest that leads here</option></select>
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <div class="gm-storyline-wizard__collection" data-collection="approach_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Ways of achieving quest goals</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="approach_entries">Add way</button></div>
            <p>Each way belongs to one quest and is authored from that quest’s card. Finishing any one way finishes the quest. A way links to a decision choice only when both point at each other.</p>
            <div class="gm-storyline-wizard__rows" data-rows="approach_entries"></div>
            <template data-row-template="approach_entries"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--analysis">
              <input type="text" class="form-text" placeholder="Way, as players read it" aria-label="Way label" data-col-field="label">
              <select class="form-select" aria-label="Way visibility" data-col-field="visibility"><option value="known">Known to players from the start</option><option value="discoverable">Hidden until discovered</option><option value="secret">Secret until used</option></select>
              <input type="text" class="form-text" placeholder="Discovered when: objective:ID or event:TYPE:REF" aria-label="Way reveal condition" data-col-field="reveal_when">
              <select class="form-select" multiple aria-label="Way objectives" data-col-field="objective_ids" data-reference-key="objective_ids"></select>
              <input type="text" class="form-text" placeholder="Outcome players read afterwards" aria-label="Way outcome label" data-col-field="outcome_label">
              <input type="number" min="0" class="form-text" placeholder="Reward XP for this way" aria-label="Way reward XP" data-col-field="reward_xp">
              <input type="number" min="0" class="form-text" placeholder="Reward gold for this way" aria-label="Way reward gold" data-col-field="reward_gold">
              <select class="form-select" aria-label="Way target quest" data-col-field="target_task_id" data-reference-key="target_task_id" data-blank-label="— ends the storyline —"></select>
              <input type="hidden" data-col-field="approach_id">
              <input type="hidden" data-col-field="task_id">
              <input type="hidden" data-col-field="target_scene_id">
              <input type="hidden" data-col-field="terminal">
              <input type="hidden" data-col-field="decision_choice_id">
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          </details>
          <h4 class="gm-storyline-wizard__section-title">Player decisions and consequences</h4>
          <div class="gm-storyline-wizard__section-help">
            <p>These records become executable branch contracts in the published storyline, not standalone tools.</p>
            <ol>
              <li>Define the trigger that makes each choice of a decision eligible. A decision with one choice is a fixed outcome; add more only when the players really choose.</li>
              <li>Author a <strong>way of achieving the quest goal</strong> on the quest card to make resolving it complete the quest. A way that also appears as a story decision links to that choice. Players see known ways in their journal, discover hidden ones in play, and never see secret ones before they are used.</li>
              <li>Publication compiles the choices into runtime questline nodes and exposes their decision and choice IDs.</li>
              <li>During play, the GM receives current decisions in its prompt context and can inspect or resolve them through the standard GM tools. Other runtime callers may submit the same decision/choice pair through storyline advancement.</li>
              <li>The engine records the selection, applies actor/environment/storyline state changes, moves to the target task or scene, and completes terminal branches.</li>
            </ol>
            <p>Action, skill, state, timer, and GM-decision triggers tell the gameplay GM when a choice is eligible. They are not background polling jobs; the GM or another runtime caller resolves the matching choice after play establishes the outcome.</p>
          </div>
          <details class="gm-storyline-wizard__advanced">
          <summary>Advanced choice settings</summary>
          <div class="gm-storyline-wizard__collection" data-collection="branch_choice_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Choices, approaches and triggers</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="branch_choice_entries">Add choice</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="branch_choice_entries"></div>
            <template data-row-template="branch_choice_entries"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--analysis">
              <input type="hidden" data-col-field="decision_id">
              <select class="form-select" aria-label="Source quest; leave empty for a storyline-wide choice" data-col-field="source_task_id" data-reference-key="source_task_id" data-blank-label="— any quest —"></select>
              <input type="hidden" data-col-field="choice_id">
              <input type="text" class="form-text" placeholder="Player-facing choice" aria-label="Choice label" data-col-field="label">
              <select class="form-select" aria-label="Trigger type" data-col-field="trigger_type">{$trigger_type_options}</select>
              <select class="form-select" aria-label="Actor interaction" data-col-field="trigger_interaction">{$trigger_interaction_options}</select>
              <input type="text" class="form-text" placeholder="Trigger condition" aria-label="Trigger condition" data-col-field="trigger_condition">
              <select class="form-select" aria-label="Affected actor" data-col-field="trigger_source_id" data-reference-key="trigger_source_id" data-blank-label="— choose an actor —"></select>
              <details class="gm-storyline-wizard__advanced">
                <summary>Story-state condition (optional)</summary>
                <input type="text" class="form-text" placeholder='e.g. {"subject_type":"institution","subject_id":"…","measure":"members_lost","at_least":0.5}' aria-label="Measurable story state that resolves this choice on its own" title="When this state comes true in play, the engine resolves the choice by itself. Institution: members_lost with at_least (share of members dead or fled). Actor: dead, fled or lost. Task: completed, failed or superseded." data-col-field="trigger_when">
              </details>
              <input type="text" class="form-text" placeholder="Effect summary" aria-label="Effect summary" data-col-field="effect_summary">
              <select class="form-select" aria-label="Target quest" data-col-field="target_task_id" data-reference-key="target_task_id" data-blank-label="— no quest —"></select>
              <select class="form-select" aria-label="Target scene" data-col-field="target_scene_id" data-reference-key="target_scene_id" data-blank-label="— terminal / no scene —"></select>
              <select class="form-select" aria-label="Terminal outcome" data-col-field="terminal"><option value="false">Continues story</option><option value="true">Terminal ending</option></select>
              <input type="hidden" data-col-field="approach_id">
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          </details>
          <div class="gm-storyline-wizard__collection" data-collection="branch_actor_effect_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Actor effects</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="branch_actor_effect_entries">Add actor effect</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="branch_actor_effect_entries"></div>
            <template data-row-template="branch_actor_effect_entries"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--effect">
              <select class="form-select" aria-label="Decision choice this effect belongs to" data-col-field="choice_id" data-reference-key="choice_id" data-blank-label="— choose a decision —"></select>
              <select class="form-select" aria-label="Affected actor" data-col-field="actor_id" data-reference-key="actor_id" data-blank-label="— choose an actor —"></select>
              <select class="form-select" aria-label="Actor interaction" data-col-field="interaction">{$actor_interaction_options}</select>
              <input type="text" class="form-text" placeholder="How does this actor react?" aria-label="Actor reaction" data-col-field="reaction">
              <input type="text" class="form-text" placeholder="What changes for the actor?" aria-label="Actor effect" data-col-field="effect">
              <details class="gm-storyline-wizard__advanced">
                <summary>State changes (optional)</summary>
                <textarea class="form-textarea" rows="2" placeholder="State changes: key | operation | value" aria-label="Actor state changes" data-col-field="state_changes"></textarea>
              </details>
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <div class="gm-storyline-wizard__collection" data-collection="branch_environment_effect_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Environment effects</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="branch_environment_effect_entries">Add environment effect</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="branch_environment_effect_entries"></div>
            <template data-row-template="branch_environment_effect_entries"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--effect">
              <select class="form-select" aria-label="Decision choice this effect belongs to" data-col-field="choice_id" data-reference-key="choice_id" data-blank-label="— choose a decision —"></select>
              <select class="form-select" aria-label="Environment target type" data-col-field="target_type">{$environment_target_type_options}</select>
              <select class="form-select" aria-label="Environment target" data-col-field="target_id" data-reference-key="target_id" data-reference-context="target_type"></select>
              <input type="text" class="form-text" placeholder="What changes in the environment?" aria-label="Environment effect" data-col-field="effect">
              <details class="gm-storyline-wizard__advanced">
                <summary>State changes (optional)</summary>
                <textarea class="form-textarea" rows="2" placeholder="State changes: key | operation | value" aria-label="Environment state changes" data-col-field="state_changes"></textarea>
              </details>
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <div class="gm-storyline-wizard__collection" data-collection="branch_storyline_effect_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Storyline implications</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="branch_storyline_effect_entries">Add storyline implication</button></div>
            <p>Required whenever a choice changes an actor or the environment.</p>
            <div class="gm-storyline-wizard__rows" data-rows="branch_storyline_effect_entries"></div>
            <template data-row-template="branch_storyline_effect_entries"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--effect">
              <select class="form-select" aria-label="Decision choice this implication belongs to" data-col-field="choice_id" data-reference-key="choice_id" data-blank-label="— choose a decision —"></select>
              <select class="form-select" aria-label="Storyline target type" data-col-field="target_type">{$storyline_target_type_options}</select>
              <select class="form-select" aria-label="Storyline target" data-col-field="target_id" data-reference-key="target_id" data-reference-context="target_type"></select>
              <select class="form-select" aria-label="Source actor (required if killed)" data-col-field="source_actor_id" data-reference-key="source_actor_id" data-blank-label="— no source actor —"></select>
              <select class="form-select" aria-label="Storyline operation" data-col-field="operation">{$storyline_operation_options}</select>
              <input type="text" class="form-text" placeholder="Storyline implication" aria-label="Storyline implication" data-col-field="effect">
              <select class="form-select" aria-label="Follow-up required" data-col-field="follow_up_required"><option value="false">No follow-up</option><option value="true">Follow-up required</option></select>
              <details class="gm-storyline-wizard__advanced">
                <summary>State changes (optional)</summary>
                <textarea class="form-textarea" rows="2" placeholder="State changes: key | operation | value" aria-label="Storyline state changes" data-col-field="state_changes"></textarea>
              </details>
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <p>Each objective belongs to one quest and is named by the way that achieves it. A quest with a goal is completed by one of its ways; each way lists the objectives that achieve it.</p>
          <div class="gm-storyline-wizard__collection" data-collection="objective_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Objectives</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="objective_entries">Add objective</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="objective_entries"></div>
            <template data-row-template="objective_entries"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--objective">
              <input type="hidden" data-col-field="objective_id">
              <select class="form-select" aria-label="Quest this objective belongs to" data-col-field="task_id" data-reference-key="task_id" data-blank-label="— choose a quest —"></select>
              <select class="form-select" aria-label="What the players do" data-col-field="type"><option value="">Type…</option><option value="collect" data-completion-kind="count">Collect items</option><option value="kill" data-completion-kind="count">Defeat targets</option><option value="investigate" data-completion-kind="count">Investigate a lead</option><option value="explore" data-completion-kind="flag">Explore a location</option><option value="escort" data-completion-kind="flag">Escort to a destination</option><option value="interact" data-completion-kind="flag">Interact with a target</option><option value="composite" data-completion-kind="all_children">Composite (all child objectives)</option></select>
              <input type="text" class="form-text" placeholder="Objective description" aria-label="Objective description" data-col-field="description">
              <input type="text" class="form-text" placeholder="What the players do next" aria-label="What the players do next" data-col-field="next_step">
              <select class="form-select" aria-label="Objective target" data-col-field="target" data-reference-key="target" data-reference-context="type" data-blank-label="— choose a target —"></select>
              <input type="text" class="form-text" placeholder="Player-facing target label" aria-label="Player-facing target label" data-col-field="target_label">
              <input type="text" class="form-text" placeholder="Target aliases (comma separated)" aria-label="Target aliases (comma separated)" data-col-field="target_aliases">
              <select class="form-select" aria-label="Item to collect" data-col-field="item" data-reference-key="item" data-blank-label="— choose an item —"></select>
              <select class="form-select" aria-label="Location" data-col-field="location" data-reference-key="location" data-reference-context="type" data-blank-label="— choose a location —"></select>
              <input type="hidden" data-col-field="location_id">
              <select class="form-select" aria-label="Destination" data-col-field="destination" data-reference-key="destination" data-reference-context="type" data-blank-label="— choose a destination —"></select>
              <input type="text" class="form-text" placeholder="Count needed" aria-label="Count needed" data-col-field="required">
              <select class="form-select" aria-label="Check the target must agree to (interact)" data-col-field="requires_check"><option value="">Completes on talking</option><option value="request">Needs a successful Request (Diplomacy)</option></select>
              <input type="text" class="form-text" maxlength="1000" placeholder="Fixed discovery text for an explicit Search" aria-label="Fixed discovery text for an explicit Search" data-col-field="search_narration">
              <input type="text" class="form-text" maxlength="1000" placeholder="Wayfinding hint" aria-label="Wayfinding hint" data-col-field="wayfinding_hint">
              <input type="hidden" data-col-field="kind">
              <input type="hidden" data-col-field="metric">
              <details class="gm-storyline-wizard__advanced">
                <summary>Child objectives (composite)</summary>
                <textarea class="form-textarea" rows="2" placeholder='Children JSON: [{"objective_id":"...","type":"...","description":"..."}]' aria-label="Child objectives (JSON)" data-col-field="children"></textarea>
              </details>
              <input type="hidden" data-col-field="approach_id">
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <div class="gm-storyline-wizard__actions"><button type="button" class="btn btn-secondary" data-step-back="1">Back</button></div>
        </section>

        <section class="gm-storyline-wizard__step" data-step-panel="3" hidden>
          <h3>Step 3 · Institutions</h3>
          <p>Define the groups the story is about (clans, families, settlements, factions, guards, guilds) before the cast. Cast members are tied to them in Step 4.</p>
          <div class="gm-storyline-wizard__tools"><strong>Canonical output:</strong> institutions with their purpose, seat, leader, parent and stances; cast members belong to them through their affiliations.</div>
          <div class="gm-storyline-wizard__collection" data-collection="institution_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Institutions</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="institution_entries">Add institution</button></div>
            <p>Save a new institution before choosing it as a parent, in a stance, or on a cast member.</p>
            <div class="gm-storyline-wizard__rows" data-rows="institution_entries"></div>
            <template data-row-template="institution_entries"><div class="gm-storyline-wizard__row gm-storyline-wizard__row--analysis">
              <select class="form-select" aria-label="Kind of institution" data-col-field="domain"><option value="">Kind of institution…</option>{$institution_domain_options}</select>
              <input type="text" class="form-text" placeholder="Name (Blackroot Clan)" aria-label="Institution name" data-col-field="name">
              <input type="hidden" data-col-field="institution_id">
              <textarea class="form-textarea" rows="2" placeholder="Description: what the institution is" aria-label="Institution description" data-col-field="description"></textarea>
              <textarea class="form-textarea" rows="2" placeholder="Purpose: what it wants in this story" aria-label="Institution purpose" data-col-field="purpose"></textarea>
              <select class="form-select" aria-label="Seat: room or site of this storyline" data-col-field="seat_id" data-reference-key="seat_id" data-blank-label="— choose a seat —"></select>
              <select class="form-select" aria-label="Leader: a cast member" data-col-field="leader_actor_id" data-reference-key="leader_actor_id" data-blank-label="— choose a leader —"></select>
              <select class="form-select" aria-label="Parent institution" data-col-field="parent_institution_id" data-institution-options><option value="">Part of no other institution</option></select>
              <div class="gm-storyline-wizard__subrows" data-subrows="stances">
                <div class="gm-storyline-wizard__collection-header"><strong>Stances toward other institutions</strong><button type="button" class="btn btn-secondary btn-sm" data-add-subrow>Add stance</button></div>
                <div class="gm-storyline-wizard__rows" data-subrow-list></div>
              </div>
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
            <template data-subrow-template="stances"><div class="gm-storyline-wizard__subrow">
              <select class="form-select" aria-label="Stance toward institution" data-sub-field="toward_institution_id" data-institution-options><option value="">Toward which institution…</option></select>
              <select class="form-select" aria-label="Attitude" data-sub-field="attitude">{$attitude_options}</select>
              <input type="text" class="form-text" placeholder="Reason" aria-label="Reason for the stance" data-sub-field="reason">
              <button type="button" class="btn btn-secondary btn-sm" data-remove-subrow>Remove</button>
            </div></template>
            <datalist id="gm-storyline-place-ids" data-reference-list="places"></datalist>
            <datalist id="gm-storyline-cast-ids" data-reference-list="cast"></datalist>
          </div>
          <div class="gm-storyline-wizard__actions"><button type="button" class="btn btn-secondary" data-step-back="2">Back</button></div>
        </section>

        <section class="gm-storyline-wizard__step" data-step-panel="4" hidden>
          <h3>Step 4 · Actor Object Generation + Validation</h3>
          <p>Define actor objects and validation expectations with existing actor frameworks.</p>
          <div class="gm-storyline-wizard__tools"><strong>Canonical output:</strong> actor contacts, placements, knowledge, dialogue guidance, and relationship anchors.</div>
          <div class="gm-storyline-wizard__link-chips">{$actor_library} {$editor_suite}</div>
          <div class="gm-storyline-wizard__collection" data-collection="actor_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Actors in storyline</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="actor_entries">Add actor</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="actor_entries"></div>
            <template data-row-template="actor_entries"><div class="gm-storyline-wizard__row">
              <input type="hidden" data-col-field="contact_id">
              <input type="hidden" data-col-field="actor_id">
              <input type="text" class="form-text" placeholder="Role" data-col-field="role">
              <input type="text" class="form-text" placeholder="Display name" data-col-field="display_name">
              <input type="text" class="form-text" placeholder="Motivation" data-col-field="motivation">
              <input type="text" class="form-text" placeholder="Dialogue guidance" data-col-field="dialogue">
              <input type="text" class="form-text" placeholder="Knowledge" data-col-field="knowledge">
              <select class="form-select" aria-label="Alignment" data-col-field="alignment"><option value="">Alignment not set (Neutral)</option><option value="LG">Lawful Good</option><option value="NG">Neutral Good</option><option value="CG">Chaotic Good</option><option value="LN">Lawful Neutral</option><option value="N">Neutral</option><option value="CN">Chaotic Neutral</option><option value="LE">Lawful Evil</option><option value="NE">Neutral Evil</option><option value="CE">Chaotic Evil</option></select>
              <select class="form-select" aria-label="Initial attitude" data-col-field="attitude"><option value="indifferent">Indifferent</option><option value="friendly">Friendly</option><option value="helpful">Helpful</option><option value="hostile">Hostile</option></select>
              <input type="text" class="form-text" placeholder="Availability" data-col-field="availability">
              <select class="form-select" aria-label="Chapter" data-col-field="chapter_id" data-reference-key="chapter_id" data-blank-label="— any chapter —"></select>
              <select class="form-select" aria-label="Scene" data-col-field="scene_id" data-reference-key="scene_id" data-blank-label="— any scene —"></select>
              <select class="form-select" aria-label="Location" data-col-field="location_id" data-reference-key="location_id" data-blank-label="— any location —"></select>
              <div class="gm-storyline-wizard__subrows" data-subrows="affiliations">
                <div class="gm-storyline-wizard__collection-header"><strong>Institutions this actor is tied to</strong><button type="button" class="btn btn-secondary btn-sm" data-add-subrow>Add institution tie</button></div>
                <div class="gm-storyline-wizard__rows" data-subrow-list></div>
              </div>
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
            <template data-subrow-template="affiliations"><div class="gm-storyline-wizard__subrow">
              <select class="form-select" aria-label="Institution" data-sub-field="institution_id" data-institution-options><option value="">Institution…</option></select>
              <select class="form-select" aria-label="Standing in the institution" data-sub-field="standing"><option value="member">Member</option><option value="leader">Leader</option><option value="exile">Exile</option><option value="ally">Ally</option></select>
              <button type="button" class="btn btn-secondary btn-sm" data-remove-subrow>Remove</button>
            </div></template>
          </div>
          <div class="gm-storyline-wizard__actions"><button type="button" class="btn btn-secondary" data-step-back="3">Back</button></div>
        </section>

        <section class="gm-storyline-wizard__step" data-step-panel="5" hidden>
          <h3>Step 5 · Districts</h3>
          <div class="gm-storyline-wizard__section-help">
            <p>Attach the district where the story begins, then choose it (or one of its rooms) as the Entry location in Step 1. That district must have a Campaign start location: open it in the District Editor, right-click the tactical hex where the party starts, and check <strong>Campaign start location</strong>. The storyline cannot publish until both are set.</p>
          </div>
          <ul class="gm-storyline-wizard__district-links" data-storyline-district-links>
            <li>No districts or sites linked to this storyline.</li>
          </ul>
          <div class="gm-storyline-wizard__collection" data-collection="dungeon_entries" hidden>
            <div class="gm-storyline-wizard__rows" data-rows="dungeon_entries"></div>
            <template data-row-template="dungeon_entries"><div class="gm-storyline-wizard__row">
              <input type="hidden" data-col-field="dungeon_id">
              <input type="hidden" data-col-field="chapter_id">
              <input type="hidden" data-col-field="purpose">
              <input type="hidden" data-col-field="entrance_room">
            </div></template>
          </div>
          <div class="gm-storyline-wizard__collection" data-collection="room_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Room placements</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="room_entries">Add room placement</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="room_entries"></div>
            <template data-row-template="room_entries"><div class="gm-storyline-wizard__row">
              <select class="form-select" aria-label="District" data-col-field="dungeon_id" data-reference-key="dungeon_id" data-blank-label="— choose a district —"></select>
              <select class="form-select" aria-label="Chapter" data-col-field="chapter_id" data-reference-key="chapter_id" data-blank-label="— any chapter —"></select>
              <select class="form-select" aria-label="Scene" data-col-field="scene_id" data-reference-key="scene_id" data-blank-label="— any scene —"></select>
              <input type="hidden" data-col-field="room_id">
              <input type="text" class="form-text" placeholder="Narrative beat" data-col-field="narrative">
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <h4>World placement</h4>
          <div class="gm-storyline-wizard__link-chips" data-storyline-world-link>{$world_management}</div>
          <section class="gm-storyline-wizard__section-validation" data-storyline-world-status aria-live="polite">
            <p>Load a saved draft to inspect world placement.</p>
          </section>
          <div class="gm-storyline-wizard__actions"><button type="button" class="btn btn-secondary" data-step-back="4">Back</button></div>
        </section>

        <section class="gm-storyline-wizard__step" data-step-panel="6" hidden>
          <h3>Step 6 · Item Object Generation + Validation</h3>
          <p>Define canonical items and validate their links to objectives/tasks/journal flow.</p>
          <div class="gm-storyline-wizard__tools"><strong>Canonical output:</strong> item acquisition, reward, prerequisite, quest, actor, and location associations.</div>
          <div class="gm-storyline-wizard__link-chips">{$item_library} {$editor_suite}</div>
          <div class="gm-storyline-wizard__collection" data-collection="item_entries">
            <div class="gm-storyline-wizard__collection-header"><h4>Items</h4><button type="button" class="btn btn-secondary btn-sm" data-add-row="item_entries">Add item</button></div>
            <div class="gm-storyline-wizard__rows" data-rows="item_entries"></div>
            <template data-row-template="item_entries"><div class="gm-storyline-wizard__row">
              <input type="hidden" data-col-field="item_id">
              <input type="text" class="form-text" placeholder="Purpose" data-col-field="purpose">
              <input type="text" class="form-text" placeholder="Acquisition step" data-col-field="acquisition">
              <select class="form-select" aria-label="Chapter" data-col-field="chapter_id" data-reference-key="chapter_id" data-blank-label="— any chapter —"></select>
              <select class="form-select" aria-label="Scene" data-col-field="scene_id" data-reference-key="scene_id" data-blank-label="— any scene —"></select>
              <select class="form-select" aria-label="Quest" data-col-field="quest_id" data-reference-key="quest_id" data-blank-label="— any quest —"></select>
              <select class="form-select" aria-label="Actor" data-col-field="actor_id" data-reference-key="actor_id" data-blank-label="— any actor —"></select>
              <select class="form-select" multiple aria-label="Prerequisite items" data-col-field="prerequisite_ids" data-reference-key="prerequisite_ids" data-blank-label="— none —"></select>
              <input type="text" class="form-text" placeholder="Reward use" data-col-field="reward">
              <input type="number" min="1" step="1" class="form-number" placeholder="Quantity" aria-label="Item quantity" data-col-field="quantity">
              <input type="text" class="form-text" placeholder="Storyline H3 location" data-col-field="storyline_location_h3">
              <select class="form-select" aria-label="Inventory actor" data-col-field="inventory_actor_id" data-reference-key="actor_id" data-blank-label="— no actor inventory —"></select>
              <input type="text" class="form-text" placeholder="Storage object id" data-col-field="storage_object_id">
              <button type="button" class="btn btn-secondary btn-sm" data-remove-row>Remove</button>
            </div></template>
          </div>
          <div class="gm-storyline-wizard__actions"><button type="button" class="btn btn-secondary" data-step-back="5">Back</button></div>
        </section>

        <section class="gm-storyline-wizard__step" data-step-panel="7" hidden>
          <h3>Step 7 · Automatic Validation</h3>
          <p>Nothing to fill in here. The builder assembles one canonical storyline and runs every validation stage automatically without changing campaign state.</p>
          <div class="gm-storyline-wizard__tools"><strong>Runs automatically:</strong> save the canonical contract, validate its stages, and generate the campaign storyline runtime. Review any findings listed below.</div>
          <p>Resolve blocking errors for your creative choices in the earlier steps, then continue to Review Storyline to revalidate and publish.</p>
          <input type="hidden" data-field="generation_orchestration">
          <input type="hidden" data-field="validation_orchestration">
          <div class="gm-storyline-wizard__actions">
            <button type="button" class="btn btn-secondary" data-step-back="6">Back</button>
            <button type="button" class="btn btn-primary" data-step-next="8">Continue to review</button>
          </div>
        </section>

        <section class="gm-storyline-wizard__step" data-step-panel="8" hidden>
          <h3>Step 8 · Review Your Storyline</h3>
          <p>Follow the story from scene to scene, inspect its choices, and review validation before publishing.</p>
          <section class="gm-storyline-wizard__review-summary" data-storyline-review-summary aria-label="Storyline overview"></section>
          <section class="gm-storyline-wizard__analysis" aria-labelledby="gm-storyline-analysis-title">
            <h4 id="gm-storyline-analysis-title">Story progression</h4>
            <p data-gm-template-analysis-summary>The chart shows the saved storyline. Revalidate after editing to refresh it.</p>
            <div class="gm-storyline-wizard__analysis-graph" data-gm-template-analysis-graph role="group" aria-label="Interactive story timeline and conflict relationship graph"></div>
          </section>
          <p class="gm-storyline-wizard__publish-status" data-gm-template-publish-status role="status"></p>
          <p class="gm-storyline-wizard__validation-summary" data-gm-template-validation-summary></p>
          <details class="gm-storyline-wizard__review-validation">
            <summary>Validation details</summary>
            <ul class="gm-storyline-wizard__validation-list" data-gm-template-validation-list></ul>
          </details>
          <div class="gm-storyline-wizard__actions"><button type="button" class="btn btn-secondary" data-step-back="7">Back</button><button type="button" class="btn btn-secondary" data-gm-template-validate>Revalidate storyline</button><button type="button" class="btn btn-primary" data-gm-template-publish>Publish storyline</button></div>
        </section>

      </div>
HTML;
  }

  /**
   * Render a styled tool chip that links when the route is accessible.
   */
  private function buildToolLinkIfAccessible(string $label, string $route_name, array $route_params = []): string {
    $url = Url::fromRoute($route_name, $route_params);
    $safe_label = Html::escape($label);
    if ($url->access($this->currentUser())) {
      $href = Html::escape($url->toString());
      return '<a class="gm-storyline-wizard__tool-chip" href="' . $href . '">' . $safe_label . '</a>';
    }
    return '<span class="gm-storyline-wizard__tool-chip gm-storyline-wizard__tool-chip--disabled">' . $safe_label . ' (unavailable)</span>';
  }

}
