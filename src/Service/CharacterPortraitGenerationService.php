<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Generates and persists character portrait images.
 *
 * Validation pair: no dedicated validator service; relies on image integration
 * provider contracts and generated-image repository persistence checks.
 */
class CharacterPortraitGenerationService {

  /**
   * Image generation integration service.
   */
  protected ImageGenerationIntegrationService $integrationService;

  /**
   * Generated image repository.
   */
  protected GeneratedImageRepository $generatedImageRepository;

  /**
   * Prompt builder.
   */
  protected CharacterImagePromptBuilder $promptBuilder;

  /**
   * Database connection for legacy compatibility mirrors.
   */
  protected Connection $database;

  /**
   * Logger channel.
   */
  protected $logger;

  /**
   * Character validation authority, when available.
   */
  protected ?CharacterCreationGmService $characterCreationGm;

  /**
   * Constructs the service.
   */
  public function __construct(
    ImageGenerationIntegrationService $integration_service,
    GeneratedImageRepository $generated_image_repository,
    CharacterImagePromptBuilder $prompt_builder,
    Connection $database,
    LoggerChannelFactoryInterface $logger_factory,
    ?CharacterCreationGmService $character_creation_gm = NULL
  ) {
    $this->integrationService = $integration_service;
    $this->generatedImageRepository = $generated_image_repository;
    $this->promptBuilder = $prompt_builder;
    $this->database = $database;
    $this->logger = $logger_factory->get('dungeoncrawler_content');
    $this->characterCreationGm = $character_creation_gm;
  }

  /**
   * Generates a portrait for a character and persists it when possible.
   *
   * @param array $character_data
   *   Character data payload.
   * @param int $character_id
   *   Character record id.
   * @param int $owner_uid
   *   Owner user id.
   * @param int|null $campaign_id
   *   Campaign id (if available).
   * @param array $options
   *   Overrides (generate, user_prompt, style, aspect_ratio).
   *
   * @return array
   *   Generation summary, including raw provider result and storage info.
   */
  public function generatePortrait(array $character_data, int $character_id, int $owner_uid, ?int $campaign_id = NULL, array $options = []): array {
    if ($character_id <= 0) {
      return [
        'attempted' => FALSE,
        'reason' => 'missing_character_id',
      ];
    }

    $should_generate = $this->normalizeBoolean($options['generate'] ?? ($character_data['portrait_generate'] ?? NULL));
    if (!$should_generate) {
      return [
        'attempted' => FALSE,
        'reason' => 'disabled',
      ];
    }

    $this->withWritablePortraitActor($character_id, static fn() => NULL);
    $force_regenerate = !empty($options['force_regenerate']);
    if (!$force_regenerate && $this->hasExistingPortrait($character_id, $campaign_id)) {
      $synced = $this->withWritablePortraitActor(
        $character_id,
        fn(): array => $this->syncExistingPortraitUrl($character_id, $campaign_id, $owner_uid),
      );
      if ($synced['changed']) {
        $this->refreshValidationAfterPortraitChange($character_id);
      }
      return [
        'attempted' => FALSE,
        'reason' => 'already_exists',
        'storage' => [
          'url' => $synced['url'],
        ],
      ];
    }

    $integration_status = $this->integrationService->getIntegrationStatus();
    $requested_provider = strtolower(trim((string) ($options['provider'] ?? '')));
    $configured_provider = strtolower(trim((string) ($integration_status['configured_provider'] ?? $integration_status['default_provider'] ?? 'gemini')));
    $provider = $requested_provider !== '' ? $requested_provider : $configured_provider;
    if (!in_array($provider, ['gemini', 'vertex'], TRUE)) {
      $provider = $configured_provider;
    }
    $provider_status = is_array($integration_status['providers'][$provider] ?? NULL)
      ? $integration_status['providers'][$provider]
      : [];
    $has_credentials = !empty($provider_status['has_credentials']) || !empty($provider_status['has_api_key']);
    if (empty($provider_status['enabled']) || !$has_credentials) {
      $this->logger->warning('Character portrait generation unavailable for character @character_id: provider @provider is not fully configured.', [
        '@character_id' => $character_id,
        '@provider' => $provider,
      ]);
      return [
        'attempted' => FALSE,
        'reason' => 'provider_unavailable',
        'provider' => $provider,
        'provider_status' => $provider_status,
      ];
    }

    $user_prompt = (string) ($options['user_prompt'] ?? ($character_data['portrait_prompt'] ?? ''));
    $prompt = $this->promptBuilder->buildPortraitPrompt($character_data, $user_prompt);

    $payload = [
      'prompt' => $prompt,
      'style' => (string) ($options['style'] ?? 'portrait'),
      'aspect_ratio' => (string) ($options['aspect_ratio'] ?? '3:4'),
      'campaign_context' => (string) ($options['campaign_context'] ?? 'character_creation'),
      'requested_by_uid' => $owner_uid,
    ];

    try {
      $result = $this->integrationService->generateImage($payload, $provider);
    }
    catch (\Throwable $e) {
      $this->logger->error('Character portrait generation failed: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [
        'attempted' => TRUE,
        'reason' => 'exception',
      ];
    }
    if (empty($result['success'])) {
      return [
        'attempted' => TRUE,
        'reason' => 'generation_failed',
        'provider' => $provider,
        'result' => $result,
        'storage' => [
          'stored' => FALSE,
          'reason' => 'generation_failed',
          'message' => trim((string) ($result['message'] ?? '')),
          'status' => trim((string) ($result['status'] ?? 'failed')),
        ],
      ];
    }
    $output = is_array($result['output'] ?? NULL) ? $result['output'] : [];
    if (
      trim((string) ($output['image_url'] ?? '')) === ''
      && trim((string) ($output['image_data_uri'] ?? '')) === ''
    ) {
      return [
        'attempted' => TRUE,
        'reason' => 'provider_response_without_image',
        'provider' => $provider,
        'result' => $result,
        'storage' => [
          'stored' => FALSE,
          'reason' => 'provider_response_without_image',
          'message' => sprintf(
            '%s returned a completed response without an image. No portrait was saved.',
            strtoupper($provider),
          ),
          'status' => 'failed',
        ],
      ];
    }
    [$storage, $portrait_changed] = $this->withWritablePortraitActor($character_id, function () use ($result, $payload, $character_id, $owner_uid, $campaign_id): array {
      $reused_storage = $this->reuseCachedPromptImage($result, $payload, $character_id, $owner_uid, $campaign_id);
      if (is_array($reused_storage)) {
        $changed = $this->syncLegacyPortraitColumn($character_id, (string) ($reused_storage['url'] ?? ''), $owner_uid);
        return [$reused_storage, $changed];
      }
      $storage = $this->generatedImageRepository->persistGeneratedImage($result, [
        'owner_uid' => $owner_uid,
        'scope_type' => 'campaign',
        'campaign_id' => $campaign_id,
        'table_name' => 'dc_campaign_characters',
        'object_id' => (string) $character_id,
        'slot' => 'portrait',
        'variant' => 'original',
        'visibility' => 'owner',
        'is_primary' => 1,
      ]);
      $changed = $this->syncLegacyPortraitColumn($character_id, (string) ($storage['url'] ?? ''), $owner_uid);
      return [$storage, $changed];
    });
    if ($portrait_changed) {
      $this->refreshValidationAfterPortraitChange($character_id);
    }
    return [
      'attempted' => TRUE,
      'provider' => $provider,
      'result' => $result,
      'storage' => $storage,
    ];
  }

  /**
   * Locks an actor across portrait link and legacy mirror writes.
   */
  private function withWritablePortraitActor(int $character_id, callable $operation): mixed {
    $transaction = $this->database->startTransaction();
    try {
      $actor = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['id', 'state_data'])
        ->condition('id', $character_id)
        ->forUpdate()->execute()->fetchAssoc();
      if (!is_array($actor)) {
        throw new \OutOfBoundsException('storyline_actor_portrait_actor_missing:' . $character_id);
      }
      return $operation();
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Reuse an existing stored image when provider returns a prompt-cache hit.
   *
   * @return array<string,mixed>|null
   *   Storage summary when reuse succeeds; NULL otherwise.
   */
  private function reuseCachedPromptImage(array $generation_result, array $payload, int $character_id, int $owner_uid, ?int $campaign_id): ?array {
    if (
      empty($generation_result['success'])
      || strtolower(trim((string) ($generation_result['mode'] ?? ''))) !== 'cache'
      || !$this->database->schema()->tableExists('dc_generated_images')
      || !$this->database->schema()->tableExists('dc_generated_image_links')
    ) {
      return NULL;
    }

    $provider = strtolower(trim((string) ($generation_result['provider'] ?? '')));
    $provider_model = trim((string) ($generation_result['provider_model'] ?? ''));
    $prompt_text = trim((string) ($payload['prompt'] ?? ''));
    if ($provider === '' || $prompt_text === '' || $character_id <= 0 || $owner_uid <= 0) {
      return NULL;
    }

    $negative_prompt = trim((string) ($payload['negative_prompt'] ?? ''));

    $query = $this->database->select('dc_generated_images', 'i')
      ->fields('i', ['id', 'public_url', 'file_uri'])
      ->condition('i.provider', $provider)
      ->condition('i.owner_uid', $owner_uid)
      ->condition('i.prompt_text', $prompt_text)
      ->condition('i.negative_prompt', $negative_prompt)
      ->condition('i.status', 'ready')
      ->condition('i.deleted', 0)
      ->orderBy('i.created', 'DESC')
      ->range(0, 1);
    if ($provider_model !== '') {
      $query->condition('i.provider_model', $provider_model);
    }

    $image = $query->execute()->fetchAssoc();
    if (!is_array($image) || (int) ($image['id'] ?? 0) <= 0) {
      return NULL;
    }

    $existing_link = $this->database->select('dc_generated_image_links', 'l')
      ->fields('l', ['id'])
      ->condition('l.image_id', (int) $image['id'])
      ->condition('l.table_name', 'dc_campaign_characters')
      ->condition('l.object_id', (string) $character_id)
      ->condition('l.slot', 'portrait')
      ->condition('l.variant', 'original')
      ->range(0, 1)
      ->execute()
      ->fetchField();

    if ($existing_link === FALSE) {
      $now = time();
      $this->database->insert('dc_generated_image_links')
        ->fields([
          'image_id' => (int) $image['id'],
          'scope_type' => 'campaign',
          'campaign_id' => $campaign_id,
          'table_name' => 'dc_campaign_characters',
          'object_id' => (string) $character_id,
          'slot' => 'portrait',
          'variant' => 'original',
          'is_primary' => 1,
          'sort_weight' => 0,
          'visibility' => 'owner',
          'created' => $now,
          'updated' => $now,
        ])
        ->execute();
    }

    return [
      'stored' => TRUE,
      'reused' => TRUE,
      'image_id' => (int) $image['id'],
      'url' => $this->generatedImageRepository->resolveClientUrl($image),
    ];
  }

  /**
   * Checks for existing portrait images.
   */
  private function hasExistingPortrait(int $character_id, ?int $campaign_id): bool {
    $images = $this->generatedImageRepository->loadImagesForObject(
      'dc_campaign_characters',
      (string) $character_id,
      $campaign_id,
      'portrait',
      'original'
    );
    if (!empty($images)) {
      return TRUE;
    }

    if ($campaign_id !== NULL && $campaign_id > 0) {
      $global_images = $this->generatedImageRepository->loadImagesForObject(
        'dc_campaign_characters',
        (string) $character_id,
        NULL,
        'portrait',
        'original'
      );
      if (!empty($global_images)) {
        return TRUE;
      }
    }

    $legacy_portrait = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc', ['portrait'])
      ->condition('cc.id', $character_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    if (trim((string) $legacy_portrait) !== '') {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Sync an existing generated portrait URL into the legacy portrait column.
   *
   * @return array{url:string,changed:bool}
   *   The resolved URL and whether the actor revision changed.
   */
  private function syncExistingPortraitUrl(int $character_id, ?int $campaign_id, int $owner_uid): array {
    $images = $this->generatedImageRepository->loadImagesForObject(
      'dc_campaign_characters',
      (string) $character_id,
      $campaign_id,
      'portrait',
      'original'
    );
    $url = '';
    if (!empty($images[0]['public_url']) && is_string($images[0]['public_url'])) {
      $url = $images[0]['public_url'];
    }
    elseif (!empty($images[0]['url']) && is_string($images[0]['url'])) {
      $url = $images[0]['url'];
    }

    $changed = $this->syncLegacyPortraitColumn($character_id, $url, $owner_uid);
    return ['url' => $url, 'changed' => $changed];
  }

  /**
   * Writes the generated portrait URL into the legacy character row.
   */
  private function syncLegacyPortraitColumn(int $character_id, string $portrait_url, int $owner_uid): bool {
    $portrait_url = trim($portrait_url);
    if ($character_id <= 0 || $portrait_url === '') {
      return FALSE;
    }

    $actor = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['uuid', 'version', 'portrait'])
      ->condition('id', $character_id)->forUpdate()->execute()->fetchAssoc();
    if (!$actor) {
      throw new \OutOfBoundsException('storyline_actor_portrait_actor_missing:' . $character_id);
    }
    if ((string) ($actor['portrait'] ?? '') === $portrait_url) {
      return FALSE;
    }
    $principal = \Drupal::entityTypeManager()->getStorage('user')->load($owner_uid);
    if (!$principal) {
      throw new \UnexpectedValueException('actor_portrait_principal_missing:' . $owner_uid);
    }
    \Drupal::service('dungeoncrawler_content.actor_command_processor')->commitPrepared(
      (string) $actor['uuid'], (int) $actor['version'], 'actor.portrait.update', ['portrait' => $portrait_url], $principal
    );
    return TRUE;
  }

  /**
   * Refreshes character validation after a portrait-only revision bump.
   */
  private function refreshValidationAfterPortraitChange(int $character_id): void {
    if ($this->characterCreationGm === NULL) {
      return;
    }
    try {
      $this->characterCreationGm->refreshValidation($character_id);
    }
    catch (\Throwable $exception) {
      $this->logger->warning('Character validation refresh failed after portrait update for @character_id: @message', [
        '@character_id' => $character_id,
        '@message' => $exception->getMessage(),
      ]);
    }
  }

  /**
   * Normalizes a boolean-like value.
   */
  private function normalizeBoolean($value): bool {
    if (is_bool($value)) {
      return $value;
    }

    if (is_numeric($value)) {
      return ((int) $value) === 1;
    }

    if (is_string($value)) {
      $normalized = strtolower(trim($value));
      return in_array($normalized, ['1', 'true', 'yes', 'on'], TRUE);
    }

    return FALSE;
  }

}
