<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\DungeonEditorFindingsInterface;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Canonical Dungeon Editor page and JSON API.
 *
 * Mirrors RoomEditorController: permission gate, initial read model, and the
 * URL map the shell needs. All domain logic lives in DungeonEditorService.
 */
class DungeonEditorController extends ControllerBase {

  private const DRAFT_PLACEHOLDER = '00000000-0000-4000-8000-000000000000';

  public function __construct(
    protected DungeonEditorService $dungeonEditor,
    protected CsrfTokenGenerator $csrfToken,
    protected CacheBackendInterface $loadProgressCache,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dungeoncrawler_content.dungeon_editor'),
      $container->get('csrf_token'),
      $container->get('cache.default'),
    );
  }

  /**
   * Renders the editor shell.
   */
  public function page(Request $request, ?string $dungeon_id = NULL): array {
    $dungeons = $this->dungeonEditor->listDungeons();
    $back_url = Url::fromRoute('dungeoncrawler_content.dungeon_management')->toString();
    $back_label = 'Back to Dungeon Manager';
    $selected_storyline_draft_id = trim((string) $request->query->get('storyline_draft_id', ''));
    if ($dungeon_id !== NULL) {
      $storylines = $this->dungeonEditor->storylineParents($dungeon_id);
      $requested = $selected_storyline_draft_id;
      $parent = $requested !== ''
        ? array_values(array_filter($storylines, static fn(array $story): bool => (string) ($story['draft_id'] ?? '') === $requested))
        : [];
      if ($parent === []) {
        $editing = array_values(array_filter($storylines, static fn(array $story): bool => (string) ($story['status'] ?? '') === 'editing'));
        $parent = $editing !== [] ? [$editing[0]] : ($storylines !== [] ? [$storylines[0]] : []);
      }
      if (count($parent) === 1) {
        $back_url = Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], [
          'query' => ['draft_id' => (string) $parent[0]['draft_id']],
        ])->toString();
        $back_label = 'Back to Storyline Editor';
      }
    }
    return [
      '#theme' => 'dungeon_editor',
      // Carries a session-bound CSRF token, so it must never be cached.
      '#cache' => ['max-age' => 0],
      '#dungeons' => $dungeons,
      '#selected_dungeon_id' => $dungeon_id,
      '#back_url' => $back_url,
      '#back_label' => $back_label,
      '#attached' => [
        'library' => ['dungeoncrawler_content/dungeon-editor'],
        'drupalSettings' => [
          'dungeoncrawlerContent' => [
            'dungeonEditor' => [
              'dungeons' => $dungeons,
              'selectedDungeonId' => $dungeon_id,
              'selectedStorylineDraftId' => $selected_storyline_draft_id,
              'csrfToken' => $this->csrfToken->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
              'urls' => [
                'create' => Url::fromRoute('dungeoncrawler_content.dungeon_editor_draft_create')->toString(),
                'open' => str_replace('placeholder-dungeon', '{dungeon_id}', Url::fromRoute('dungeoncrawler_content.dungeon_editor_open', ['dungeon_id' => 'placeholder-dungeon'])->toString()),
                'draft' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_get'),
                'describe' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_describe'),
                'loadProgress' => Url::fromRoute('dungeoncrawler_content.dungeon_editor_rooms')->toString(),
                'rooms' => Url::fromRoute('dungeoncrawler_content.dungeon_editor_rooms')->toString(),
                'command' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_command'),
                'simulate' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_simulate'),
                'validate' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_validate'),
                'publishReadiness' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_publish_readiness'),
                'publish' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_draft_publish'),
                'placeImage' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_place_image'),
                'objectImage' => str_replace(
                  ['dungeon', 'placeholder-image-object'],
                  ['{kind}', '{object_id}'],
                  Url::fromRoute('dungeoncrawler_content.object_image', [
                    'kind' => 'dungeon',
                    'object_id' => 'placeholder-image-object',
                  ])->toString(),
                ),
                'gm' => $this->draftUrl('dungeoncrawler_content.dungeon_editor_gm_describe'),
                'roomEditor' => str_replace('placeholder-room', '{room_id}', Url::fromRoute('dungeoncrawler_content.room_editor_edit', ['room_id' => 'placeholder-room'])->toString()),
              ],
            ],
          ],
        ],
      ],
    ];
  }

  /**
   * Creates a draft from a published dungeon or a blank level.
   */
  public function createDraft(Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }

    try {
      $this->enableLoadProgress($request);
      $body = $this->decodeBody($request);
      $dungeon_id = array_key_exists('dungeon_id', $body) && $body['dungeon_id'] !== NULL
        ? (string) $body['dungeon_id']
        : NULL;
      return new JsonResponse(['data' => $this->dungeonEditor->createDraft($dungeon_id)], 201);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Opens a dungeon, reports its current status, or lists version history.
   */
  public function openDungeon(string $dungeon_id, Request $request): JsonResponse {
    try {
      if ($request->query->get('status') === '1') {
        $response = new JsonResponse(['data' => $this->dungeonEditor->validationStatus($dungeon_id)]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
      }
      $this->enableLoadProgress($request);
      if ($request->query->get('history') === '1') {
        return new JsonResponse(['data' => $this->dungeonEditor->history($dungeon_id)]);
      }
      $expected_version = trim((string) $request->query->get('version_id', ''));
      $dungeon = $this->dungeonEditor->openDungeon(
        $dungeon_id,
        $request->query->get('published') === '1',
        $expected_version !== '' ? $expected_version : NULL,
      );
      return new JsonResponse(['data' => $dungeon]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns one draft with its validation result.
   */
  public function getDraft(string $draft_id, Request $request): JsonResponse {
    try {
      $this->enableLoadProgress($request);
      $this->dungeonEditor->syncPublishedRoomPins($draft_id);
      return new JsonResponse(['data' => $this->dungeonEditor->getDraft($draft_id)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns the resolved read model of one draft.
   */
  public function describe(string $draft_id, Request $request): JsonResponse {
    try {
      $this->enableLoadProgress($request);
      $this->dungeonEditor->syncPublishedRoomPins($draft_id);
      return new JsonResponse(['data' => $this->dungeonEditor->describe($draft_id)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns progress only for the current user's requested load.
   */
  private function loadProgress(string $token): JsonResponse {
    if (!preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $token)) {
      throw new \InvalidArgumentException('load_token_invalid');
    }
    $item = $this->loadProgressCache->get($this->loadProgressKey($token));
    $response = new JsonResponse(['data' => $item ? $item->data : NULL]);
    $response->headers->set('Cache-Control', 'private, no-store');
    return $response;
  }

  private function enableLoadProgress(Request $request): void {
    $token = $request->query->get('load_token');
    if ($token === NULL) {
      return;
    }
    if (!is_string($token) || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $token)) {
      throw new \InvalidArgumentException('load_token_invalid');
    }
    $key = $this->loadProgressKey($token);
    $this->loadProgressCache->set($key, ['phase' => 'preparing', 'completed' => 0, 'total' => NULL, 'rooms' => NULL], time() + 300);
    $this->dungeonEditor->setLoadProgressCallback(function (array $progress) use ($key): void {
      $this->loadProgressCache->set($key, $progress, time() + 300);
    });
  }

  private function loadProgressKey(string $token): string {
    return 'dungeon_editor_load:' . (int) $this->currentUser()->id() . ':' . $token;
  }

  /**
   * Applies one authoring command; the response carries the new read model.
   */
  public function command(string $draft_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $result = $this->dungeonEditor->applyCommand($draft_id, $this->decodeBody($request));
      return new JsonResponse(['data' => $result], $result['idempotent'] ? 200 : 201);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Projects a command list without persisting.
   */
  public function simulate(string $draft_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      $commands = $body['commands'] ?? NULL;
      if (!is_array($commands)) {
        throw new \InvalidArgumentException('dungeon_command_list_invalid');
      }
      $profile = $body['profile'] ?? 'editing';
      if (!is_string($profile)) {
        throw new \InvalidArgumentException('validation_profile_invalid');
      }
      return new JsonResponse(['data' => $this->dungeonEditor->simulateCommands($draft_id, $commands, $profile)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Validates a draft at `?profile=editing|publication`.
   */
  public function validate(string $draft_id, Request $request): JsonResponse {
    try {
      $profile = $request->query->get('profile', 'editing');
      if (!is_string($profile)) {
        throw new \InvalidArgumentException('validation_profile_invalid');
      }
      return new JsonResponse(['data' => $this->dungeonEditor->validateDraft($draft_id, $profile)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns publication-profile readiness and active-campaign blockers.
   */
  public function publishReadiness(string $draft_id): JsonResponse {
    try {
      return new JsonResponse(['data' => $this->dungeonEditor->publicationReadiness($draft_id)]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Publishes a canonical dungeon version and connector projection.
   */
  public function publish(string $draft_id, Request $request): JsonResponse {
    if ($csrf = $this->validateCsrf($request)) {
      return $csrf;
    }
    try {
      $body = $this->decodeBody($request);
      if (!is_int($body['expected_revision'] ?? NULL)) {
        throw new \InvalidArgumentException('expected_revision_required');
      }
      $result = $this->dungeonEditor->publish($draft_id, (int) $body['expected_revision'], (int) $this->currentUser()->id(), $body);
      return new JsonResponse(['data' => $result], 201);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  /**
   * Returns the published room library for the author drawer.
   */
  public function rooms(Request $request): JsonResponse {
    try {
      $token = $request->query->get('load_progress_token');
      if ($token !== NULL) {
        if (!is_string($token)) {
          throw new \InvalidArgumentException('load_token_invalid');
        }
        return $this->loadProgress($token);
      }
      return new JsonResponse(['data' => $this->dungeonEditor->roomLibrary()]);
    }
    catch (\Throwable $exception) {
      return $this->errorResponse($exception);
    }
  }

  private function draftUrl(string $route): string {
    return str_replace(
      self::DRAFT_PLACEHOLDER,
      '{draft_id}',
      Url::fromRoute($route, ['draft_id' => self::DRAFT_PLACEHOLDER])->toString()
    );
  }

  /**
   * Decodes a strict JSON object request body.
   */
  private function decodeBody(Request $request): array {
    if (!str_starts_with((string) $request->headers->get('Content-Type'), 'application/json')) {
      throw new \InvalidArgumentException('content_type_must_be_json');
    }
    $content = (string) $request->getContent();
    $body = $content === '' ? [] : json_decode($content, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($body) || ($body !== [] && array_is_list($body))) {
      throw new \InvalidArgumentException('json_object_required');
    }
    return $body;
  }

  /**
   * Validates Drupal's REST CSRF header token.
   */
  private function validateCsrf(Request $request): ?JsonResponse {
    $token = $request->headers->get('X-CSRF-Token');
    if (!$token || !$this->csrfToken->validate($token, CsrfRequestHeaderAccessCheck::TOKEN_KEY)) {
      return new JsonResponse([
        'error' => [
          'code' => 'csrf_token_invalid',
          'message' => 'A valid X-CSRF-Token is required.',
        ],
      ], 403);
    }
    return NULL;
  }

  /**
   * Maps domain failures to the stable codes in 12-api-and-error-contracts.md.
   */
  private function errorResponse(\Throwable $exception): JsonResponse {
    $code = $exception->getMessage();
    $error = ['code' => $code, 'message' => str_replace('_', ' ', ucfirst(strtok($code, ':')))];
    if ($exception instanceof DungeonEditorFindingsInterface) {
      $error['findings'] = $exception->getFindings();
    }
    $status = match (TRUE) {
      $exception instanceof \JsonException,
      $exception instanceof \InvalidArgumentException => 400,
      $exception instanceof \OutOfBoundsException => 404,
      $exception instanceof \UnexpectedValueException => 403,
      in_array($code, [
        'revision_conflict', 'idempotency_conflict', 'base_version_conflict',
        'connector_identity_conflict', 'publication_blocked_by_active_campaign',
        'dungeon_draft_creation_in_progress', 'published_dungeon_version_changed',
      ], TRUE) => 409,
      $exception instanceof \DomainException => 422,
      default => 500,
    };
    if ($status === 500) {
      $this->getLogger('dungeoncrawler_content')->error('Dungeon Editor failure: @message', ['@message' => $exception->getMessage()]);
      $error = ['code' => 'dungeon_editor_internal_error', 'message' => 'Dungeon editor internal error'];
    }
    return new JsonResponse(['error' => $error], $status);
  }

}
