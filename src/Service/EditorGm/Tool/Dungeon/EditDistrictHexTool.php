<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Edits one room-local hex from the District Editor and repins its placements.
 */
final class EditDistrictHexTool implements EditorGmToolInterface {

  public function __construct(
    private readonly UuidInterface $uuid,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'edit_district_hex',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Edit terrain, elevation, or lighting for one selected district hex as trusted draft metadata; canonical room versions are not published until district publication.',
      TRUE,
      'DungeonEditorService::applyCommand(set_district_hex_properties)',
      [
        EditorGmToolDefinition::argument('expected_revision', 'integer', TRUE, 'Current district draft revision.'),
        EditorGmToolDefinition::argument('placement_id', 'string', TRUE, 'Placement containing the selected district hex.'),
        EditorGmToolDefinition::argument('q', 'integer', TRUE, 'Room-local q coordinate.'),
        EditorGmToolDefinition::argument('r', 'integer', TRUE, 'Room-local r coordinate.'),
        EditorGmToolDefinition::argument('terrain_type', 'string', FALSE, 'Canonical terrain type.'),
        EditorGmToolDefinition::argument('elevation_ft', 'integer', FALSE, 'Hex elevation from -20 to 20.'),
        EditorGmToolDefinition::argument('lighting', 'string', FALSE, 'bright_light, dim_light, darkness, or magical_darkness.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = DungeonEditorGmToolContext::of($context);
    $draft = $context->draft();
    $expected_revision = EditorGmToolContext::requireInt($arguments, 'expected_revision');
    if ((int) $draft['revision'] !== $expected_revision) {
      throw new \DomainException('district_draft_revision_conflict');
    }
    $placement_id = EditorGmToolContext::requireString($arguments, 'placement_id');
    $placement = NULL;
    foreach ((array) $context->model()['placements'] ?? [] as $candidate) {
      if (($candidate['placement_id'] ?? NULL) === $placement_id) {
        $placement = $candidate;
        break;
      }
    }
    if (!is_array($placement)) {
      throw new \DomainException('district_hex_placement_missing:' . $placement_id);
    }
    $local = [
      'q' => EditorGmToolContext::requireInt($arguments, 'q'),
      'r' => EditorGmToolContext::requireInt($arguments, 'r'),
    ];
    $key = RoomPlacementTransformer::hexKey($local);
    $hex = NULL;
    foreach ((array) ($placement['room']['hexes'] ?? []) as $candidate) {
      if (RoomPlacementTransformer::hexKey($candidate) === $key) {
        $hex = $candidate;
        break;
      }
    }
    if (!is_array($hex)) {
      throw new \DomainException('district_hex_not_found:' . $key);
    }
    $terrain = array_key_exists('terrain_type', $arguments)
      ? trim((string) $arguments['terrain_type'])
      : NULL;
    $elevation = array_key_exists('elevation_ft', $arguments)
      ? EditorGmToolContext::requireInt($arguments, 'elevation_ft')
      : NULL;
    $lighting = array_key_exists('lighting', $arguments)
      ? trim((string) $arguments['lighting'])
      : NULL;
    if ($terrain === NULL && $elevation === NULL && $lighting === NULL) {
      throw new \InvalidArgumentException('district_hex_changes_required');
    }
    $changes = [];
    if ($terrain !== NULL && $terrain !== '') {
      $changes['terrain_type'] = $terrain;
    }
    if ($elevation !== NULL) {
      $changes['elevation_ft'] = $elevation;
    }
    if ($lighting !== NULL && $lighting !== '') {
      $changes['lighting'] = $lighting;
    }
    $receipt = $context->dungeonEditor->applyCommand($context->draftId, [
      'command_id' => $this->uuid->generate(),
      'expected_revision' => $expected_revision,
      'type' => 'set_district_hex_properties',
      'payload' => [
        'placement_id' => $placement_id,
        'q' => $local['q'],
        'r' => $local['r'],
        'changes' => $changes,
      ],
      'issued_at' => gmdate(DATE_RFC3339),
    ]);
    $context->invalidate();
    return [
      'state' => 'district_hex_updated',
      'placement_id' => $placement_id,
      'room_id' => (string) ($placement['room_id'] ?? ''),
      'hex' => $local,
      'changes' => $changes,
      'final_revision' => (int) $receipt['result_revision'],
      'assistant_response' => sprintf('Updated draft hex (%d, %d). Publication is still deferred to the district draft.', $local['q'], $local['r']),
      'next_steps' => ['Continue editing the district.'],
    ];
  }

}
