<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Validates additive overlays against the canonical definition authority.
 */
final class StorylineDefinitionOverlayService {

  public function __construct(
    private readonly StorylineAdditiveOverlayService $overlays,
    private readonly CanonicalDefinitionService $definitions,
  ) {}

  /**
   * Applies an overlay to a hash-verified definition snapshot.
   *
   * This checks the definition schema, not publication attestation, ownership,
   * cross-object compatibility, or runtime composition.
   */
  public function apply(string $family, string $definition_id, string $version, array $pin, array $operations): array {
    $snapshot = $pin['snapshot'] ?? NULL;
    $hash = $pin['snapshot_hash'] ?? NULL;
    if (!in_array($family, CanonicalDefinitionService::FAMILIES, TRUE)
      || $definition_id === '' || trim($definition_id) !== $definition_id
      || $version === '' || trim($version) !== $version
      || !is_array($snapshot) || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1
      || !CanonicalDefinitionService::placementSnapshotMatches($snapshot, $family, $definition_id, $version)) {
      throw new \UnexpectedValueException('storyline_overlay_definition_pin_invalid:' . $family . ':' . $definition_id);
    }
    $actual = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    if (!hash_equals($hash, $actual)) {
      throw new \UnexpectedValueException('storyline_overlay_definition_pin_integrity_invalid:' . $family . ':' . $definition_id);
    }
    $payload = $snapshot['payload'];
    $id_field = $this->definitions->idProperty($family);
    if (($payload[$id_field] ?? NULL) !== $definition_id) {
      throw new \UnexpectedValueException('storyline_overlay_definition_identity_invalid:' . $family . ':' . $definition_id);
    }
    $this->assertValid($family, $definition_id, $payload);
    $result = $this->overlays->apply($payload, $operations);
    if (($result[$id_field] ?? NULL) !== $definition_id) {
      throw new \UnexpectedValueException('storyline_overlay_definition_identity_invalid:' . $family . ':' . $definition_id);
    }
    $this->assertValid($family, $definition_id, $result);
    return $result;
  }

  private function assertValid(string $family, string $definition_id, array $payload): void {
    $findings = $this->definitions->validateDefinition($family, $payload);
    if ($findings !== []) {
      $finding = $findings[0];
      throw new \DomainException(sprintf(
        'storyline_overlay_definition_invalid:%s:%s:%s:%s',
        $family,
        $definition_id,
        $finding['pointer'],
        $finding['message'],
      ));
    }
  }

}
