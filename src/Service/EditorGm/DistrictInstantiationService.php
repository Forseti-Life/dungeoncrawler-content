<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;

/**
 * Atomically creates a located district and attaches it to a storyline draft.
 */
final class DistrictInstantiationService {

  public function __construct(
    private readonly Connection $database,
    private readonly DungeonEditorService $dungeons,
    private readonly StorylineAuthoringDraftService $storylines,
    private readonly UuidInterface $uuid,
  ) {}

  /**
   * @return array{district: array<string, mixed>, storyline: array<string, mixed>}
   */
  public function createAndAttach(
    string $cell,
    string $map_context_id,
    string $name,
    string $world_id,
    int $level_id,
    string $storyline_draft_id,
    int $expected_revision,
    string $chapter_id,
    string $purpose,
  ): array {
    $operation = [
      'type' => 'append',
      'path' => '/objects/dungeons/generation_specs',
      'value' => [
        'dungeon_id' => 'district-preflight-' . $this->uuid->generate(),
        'chapter_id' => $chapter_id,
        'purpose' => $purpose,
      ],
    ];
    $preflight = $this->storylines->planDraftOperations(
      $storyline_draft_id,
      $expected_revision,
      [$operation],
    );
    if (($preflight['has_changes'] ?? FALSE) !== TRUE) {
      throw new \DomainException('district_storyline_attachment_preflight_no_change');
    }

    $transaction = $this->database->startTransaction();
    try {
      $district = $this->dungeons->createLocatedDistrictDraft(
        $cell,
        $map_context_id,
        $name,
        $world_id,
        $level_id,
      );
      $dungeon_id = (string) ($district['dungeon']['dungeon_id'] ?? '');
      if ($dungeon_id === '') {
        throw new \UnexpectedValueException('created_district_identity_missing');
      }

      $operations = [[
        'type' => 'append',
        'path' => '/objects/dungeons/generation_specs',
        'value' => [
          'dungeon_id' => $dungeon_id,
          'chapter_id' => $chapter_id,
          'purpose' => $purpose,
        ],
      ]];
      $operation_id = 'district-create-' . $this->uuid->generate();
      $storyline = $this->storylines->applyDraftOperations(
        $storyline_draft_id,
        $expected_revision,
        $operation_id,
        $operations,
      );
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);

    return [
      'district' => $district + [
        'dungeon_id' => $dungeon_id,
        'world_id' => $world_id,
        'level_id' => $level_id,
        'h3_cell' => $cell,
        'map_context_id' => $map_context_id,
        'published' => FALSE,
      ],
      'storyline' => [
        'draft_id' => $storyline_draft_id,
        'chapter_id' => $chapter_id,
        'result_revision' => (int) ($storyline['result_revision'] ?? $expected_revision),
        'operation_id' => $operation_id,
        'published' => FALSE,
      ],
    ];
  }

}
