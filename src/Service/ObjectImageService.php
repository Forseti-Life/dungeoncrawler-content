<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * One image-generation contract for canonical object families.
 */
final class ObjectImageService {

  public function __construct(
    private readonly ImageGenerationIntegrationService $images,
    private readonly GeneratedImageRepository $repository,
    private readonly CanonicalDefinitionService $definitions,
    private readonly ?InstitutionLibraryService $institutions = NULL,
    private readonly ?StorylineAuthoringDraftService $storylines = NULL,
    private readonly ?TerrainImageGenerationService $terrainImages = NULL,
    private readonly ?ObjectImageTargetResolver $targets = NULL,
  ) {}

  /**
   * @return array<int, array<string, mixed>>
   */
  public function versions(string $type, string $object_id): array {
    [$table_name, $linked_object_id, $slot, $variant] = $this->target($type, $object_id);
    $rows = $this->loadTargetRows($type, $table_name, $linked_object_id, $slot, $variant);
    $versions = [];
    foreach ($rows as $row) {
      $url = trim((string) ($this->repository->resolveClientUrl($row) ?? ''));
      if ($url === '') {
        continue;
      }
      $versions[] = [
        'image_id' => (int) ($row['image_id'] ?? 0),
        'image_uuid' => (string) ($row['image_uuid'] ?? ''),
        'version_number' => (int) ($row['version_number'] ?? 1),
        'is_primary' => !empty($row['is_primary']),
        'url' => $url,
        'provider' => (string) ($row['provider'] ?? ''),
        'provider_model' => (string) ($row['provider_model'] ?? ''),
        'created' => (int) ($row['image_created'] ?? $row['created'] ?? 0),
        'table_name' => $table_name,
        'object_id' => $linked_object_id,
        'slot' => $slot,
        'variant' => $variant,
      ];
    }
    return $versions;
  }

  /**
   * Evaluates the current asset state for an object image target.
   *
   * This is the read-only map asset path: it never drops unresolved rows.
   * Every outcome is an explicit available/missing result that satisfies the
   * map-scene-v1 asset contract.
   *
   * @return array<string, mixed>
   *   Asset evaluation with status, URL/metadata or explicit missing_reason,
   *   plus diagnostic provenance (detail, image_uuid, version_number, slot,
   *   variant, table_name, object_id).
   */
  public function evaluate(string $type, string $object_id): array {
    [$table_name, $linked_object_id, $slot, $variant] = $this->target($type, $object_id);
    $rows = $this->loadTargetRows($type, $table_name, $linked_object_id, $slot, $variant);
    $base = [
      'source' => 'generated_image',
      'slot' => $slot,
      'variant' => $variant,
      'table_name' => $table_name,
      'object_id' => $linked_object_id,
    ];
    if ($rows === []) {
      return $base + [
        'status' => 'missing',
        'missing_reason' => 'unset',
        'url' => NULL,
        'width' => NULL,
        'height' => NULL,
        'mime_type' => NULL,
        'hash' => NULL,
        'detail' => 'no_generated_image_rows',
        'image_uuid' => NULL,
        'version_number' => NULL,
      ];
    }

    $saw_temporary_uri = FALSE;
    foreach ($rows as $row) {
      $file_uri = (string) ($row['file_uri'] ?? '');
      if (str_starts_with($file_uri, 'temporary://')) {
        $saw_temporary_uri = TRUE;
      }
      $url = trim((string) ($this->repository->resolveClientUrl($row) ?? ''));
      if ($url === '') {
        continue;
      }
      $mime_type = trim((string) ($row['mime_type'] ?? ''));
      $width = (int) ($row['width'] ?? 0);
      $height = (int) ($row['height'] ?? 0);
      if ($mime_type === '' || $width <= 0 || $height <= 0) {
        return $base + [
          'status' => 'missing',
          'missing_reason' => 'load_failed',
          'url' => NULL,
          'width' => NULL,
          'height' => NULL,
          'mime_type' => NULL,
          'hash' => NULL,
          'detail' => 'image_metadata_incomplete',
          'image_uuid' => (string) ($row['image_uuid'] ?? ''),
          'version_number' => (int) ($row['version_number'] ?? 1),
        ];
      }
      $hash = strtolower(trim((string) ($row['sha256'] ?? '')));
      if ($hash !== '' && !preg_match('/^[0-9a-f]{64}$/', $hash)) {
        throw new \UnexpectedValueException(sprintf(
          'object_image_hash_invalid: %s/%s image %s has malformed sha256',
          $table_name,
          $linked_object_id,
          (string) ($row['image_uuid'] ?? ''),
        ));
      }
      return $base + [
        'status' => 'available',
        'missing_reason' => NULL,
        'url' => $url,
        'width' => $width,
        'height' => $height,
        'mime_type' => $mime_type,
        'hash' => $hash !== '' ? $hash : NULL,
        'detail' => NULL,
        'image_uuid' => (string) ($row['image_uuid'] ?? ''),
        'version_number' => (int) ($row['version_number'] ?? 1),
      ];
    }

    return $base + [
      'status' => 'missing',
      'missing_reason' => $saw_temporary_uri ? 'unsupported_type' : 'file_missing',
      'url' => NULL,
      'width' => NULL,
      'height' => NULL,
      'mime_type' => NULL,
      'hash' => NULL,
      'detail' => $saw_temporary_uri ? 'temporary_stream_uri' : 'image_url_unresolved',
      'image_uuid' => (string) ($rows[0]['image_uuid'] ?? ''),
      'version_number' => (int) ($rows[0]['version_number'] ?? 1),
    ];
  }

  /**
   * @return array<int, array<string, mixed>>
   *   Image rows for the resolved target, newest first across storylines.
   */
  private function loadTargetRows(string $type, string $table_name, string $linked_object_id, string $slot, string $variant): array {
    // A storyline's cover belongs to the storyline, not one draft: covers are
    // stored on the draft they were generated for and read across every draft
    // of the same storyline, newest first.
    $object_ids = $type === 'storyline'
      ? self::storylineLineageDraftIds(\Drupal::database(), $linked_object_id)
      : [$linked_object_id];
    $rows = [];
    foreach ($object_ids as $lineage_id) {
      array_push($rows, ...$this->repository->loadImagesForObject($table_name, $lineage_id, NULL, $slot, $variant));
    }
    if (count($object_ids) > 1) {
      usort($rows, static fn(array $a, array $b): int => ((int) ($b['created'] ?? 0)) <=> ((int) ($a['created'] ?? 0)));
    }
    return $rows;
  }

  /**
   * @return array<int, string>
   *   Draft IDs sharing the given draft's storyline, the draft itself first.
   */
  public static function storylineLineageDraftIds(\Drupal\Core\Database\Connection $database, string $draft_id): array {
    $draft_id = trim($draft_id);
    $template_id = (string) $database->query(
      'SELECT COALESCE(published_template_id, source_template_id) FROM {dungeoncrawler_content_storyline_authoring_drafts} WHERE draft_id = :d',
      [':d' => $draft_id]
    )->fetchField();
    if ($template_id === '') {
      return [$draft_id];
    }
    $ids = $database->query(
      'SELECT draft_id FROM {dungeoncrawler_content_storyline_authoring_drafts} WHERE published_template_id = :t OR source_template_id = :t',
      [':t' => $template_id]
    )->fetchCol();
    return array_values(array_unique(array_merge([$draft_id], $ids)));
  }

  public function generate(string $type, string $object_id, string $prompt, int $owner_uid): array {
    [$table_name, $linked_object_id, $slot, $variant] = $this->target($type, $object_id);
    if ($type === 'terrain') {
      if ($this->terrainImages === NULL) {
        throw new \LogicException('terrain_image_service_unavailable');
      }
      $result = $this->terrainImages->generateTerrainImage([
        'entity_type' => 'floortile',
        'terrain_type' => $object_id,
        'tile_id' => $object_id,
        'notes' => '',
        'prompt_override' => $prompt,
        'requested_by_uid' => $owner_uid,
        'tileable' => TRUE,
        'link_context' => [
          'owner_uid' => $owner_uid,
          'scope_type' => 'global',
          'campaign_id' => NULL,
          'table_name' => $table_name,
          'object_id' => $linked_object_id,
          'slot' => $slot,
          'variant' => $variant,
          'visibility' => 'owner',
          'is_primary' => 1,
        ],
      ], ['force_regenerate' => TRUE]);
      $stored = is_array($result['storage'] ?? NULL) ? $result['storage'] : [];
      if (!empty($stored['stored'])) {
        $stored['versions'] = $this->versions($type, $object_id);
      }
      return $stored + [
        'reason' => (string) ($result['reason'] ?? 'terrain_generation_failed'),
        'message' => (string) ($result['result']['message'] ?? ''),
      ];
    }
    $result = $this->images->generateImage([
      'prompt' => $prompt !== '' ? $prompt : $this->defaultPrompt($type, $object_id),
      'style' => $type === 'actor' ? 'portrait fantasy illustration' : ($type === 'storyline' ? 'cinematic fantasy cover illustration' : 'top-down fantasy game art'),
      'aspect_ratio' => $type === 'actor' ? '3:4' : ($type === 'storyline' ? '16:9' : '1:1'),
      'negative_prompt' => 'text, captions, watermark, logo, user interface, labels, collage',
      'campaign_context' => 'canonical_object_image',
      'requested_by_uid' => $owner_uid,
    ]);
    if (empty($result['success'])) {
      return [
        'stored' => FALSE,
        'reason' => (string) ($result['status'] ?? 'generation_failed'),
        'message' => (string) ($result['message'] ?? 'Image provider returned no image.'),
      ];
    }
    $stored = $this->repository->persistGeneratedImage($result, [
      'owner_uid' => $owner_uid,
      'scope_type' => 'global',
      'campaign_id' => NULL,
      'table_name' => $table_name,
      'object_id' => $linked_object_id,
      'slot' => $slot,
      'variant' => $variant,
      'visibility' => 'owner',
      'is_primary' => 1,
    ]);
    if (!empty($stored['stored'])) {
      $stored['versions'] = $this->versions($type, $object_id);
    }
    return $stored;
  }

  public function promote(string $type, string $object_id, string $image_uuid): array {
    [$table_name, $linked_object_id, $slot, $variant] = $this->target($type, $object_id);
    $stored = $this->repository->promoteImageVersion(
      $table_name,
      $linked_object_id,
      NULL,
      $slot,
      $variant,
      $image_uuid,
      'global',
      'owner',
    );
    $stored['versions'] = $this->versions($type, $object_id);
    return $stored;
  }

  public function defaultPrompt(string $type, string $object_id): string {
    if (in_array($type, ['actor', 'item', 'obstacle', 'trap', 'hazard'], TRUE)) {
      $payload = $this->definitions->definitionPayload($type, $object_id);
      $label = (string) ($payload['name'] ?? $payload['label'] ?? $payload['display_name'] ?? $object_id);
      $description = (string) ($payload['description'] ?? $payload['summary'] ?? $payload['appearance'] ?? '');
      return $type === 'actor'
        ? "Create an original fantasy portrait for {$label}. {$description} No text or third-party likeness."
        : "Create an original top-down hexmap token for {$label}, a canonical {$type}. {$description} Keep the silhouette readable at small scale, no text.";
    }

    if ($type === 'institution') {
      $row = $this->institutions?->loadRow($object_id);
      $payload = is_array($row) ? json_decode((string) ($row['normalized_payload_json'] ?? '{}'), TRUE) : [];
      return sprintf(
        'Create an original emblematic establishing image for %s, %s. No readable text or third-party insignia.',
        (string) ($payload['canonicalLabel'] ?? $object_id),
        (string) ($payload['summary'] ?? 'a fantasy institution'),
      );
    }
    if ($type === 'storyline') {
      $draft = $this->storylines?->getDraft($object_id);
      if (!is_array($draft)) {
        throw new \OutOfBoundsException('storyline_image_target_missing');
      }
      return sprintf(
        'Create an original fantasy cover image for the storyline "%s". %s Premise: %s. No readable text, logos, UI, or third-party characters.',
        (string) ($draft['payload']['title'] ?? $draft['payload']['storyline_id'] ?? $object_id),
        (string) ($draft['payload']['description'] ?? ''),
        (string) ($draft['payload']['premise'] ?? ''),
      );
    }
    return sprintf(
      'Create an original seamless top-down fantasy tile for canonical terrain type %s. No text, grid, characters, or UI.',
      $object_id,
    );
  }

  /**
   * Resolves storage targets that depend only on the object identity and payload.
   *
   * @return array{string,string,string,string}
   */
  public static function deterministicTarget(string $type, string $object_id, array $payload = []): array {
    return ObjectImageTargetResolver::deterministicTarget($type, $object_id, $payload);
  }

  /**
   * Public target resolution shared by every object family.
   *
   * @return array{string,string,string,string}
   *   Table name, linked object ID, slot, and variant.
   */
  public function resolveTarget(string $type, string $object_id, array $payload = []): array {
    return $this->target($type, $object_id, $payload);
  }

  /**
   * Canonical institution library image target.
   *
   * @return array{string,string,string,string}
   */
  public static function institutionTarget(InstitutionLibraryService $institutions, string $object_id): array {
    return ObjectImageTargetResolver::institutionTarget($institutions, $object_id);
  }

  /**
   * @return array{string,string,string,string}
   */
  private function target(string $type, string $object_id, array $payload = []): array {
    $type = strtolower(trim($type));
    $object_id = trim($object_id);
    if ($payload === [] && in_array($type, ['item', 'obstacle', 'trap', 'hazard'], TRUE)) {
      $payload = $this->definitions->definitionPayload($type, $object_id);
    }
    if ($this->targets === NULL) {
      throw new \LogicException('object_image_target_resolver_unavailable');
    }
    return $this->targets->resolve($type, $object_id, $payload);
  }

}
