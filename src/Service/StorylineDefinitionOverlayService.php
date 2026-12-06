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
   * Applies an overlay to the selected definition version.
   *
   * This checks the definition schema, not publication attestation, ownership,
   * cross-object compatibility, or runtime composition.
   */
  public function apply(string $family, string $definition_id, string $version, array $pin, array $operations): array {
    $snapshot = $pin['snapshot'] ?? NULL;
    if (!in_array($family, CanonicalDefinitionService::FAMILIES, TRUE)
      || $definition_id === '' || trim($definition_id) !== $definition_id
      || $version === '' || trim($version) !== $version
      || !is_array($snapshot)
      || ($snapshot['family'] ?? NULL) !== $family
      || ($snapshot['definition_id'] ?? NULL) !== $definition_id
      || ($snapshot['definition_version'] ?? NULL) !== $version
      || !is_array($snapshot['payload'] ?? NULL)) {
      throw new \UnexpectedValueException('storyline_overlay_definition_pin_invalid:' . $family . ':' . $definition_id);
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
