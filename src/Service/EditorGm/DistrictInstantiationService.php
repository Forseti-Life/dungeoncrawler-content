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
   * Attaches an existing district to a storyline draft without modifying it.
   *
   * Linking a district that is already part of the storyline is a successful
   * no-op so navigation can continue.
   *
   * @return array{district: array<string, mixed>, storyline: array<string, mixed>}
   */
  public function attachExistingDistrict(string $dungeon_id, string $storyline_draft_id): array {
    $district = NULL;
    foreach ($this->dungeons->listDungeons() as $candidate) {
      if ((string) ($candidate['dungeon_id'] ?? '') === $dungeon_id
        && ($candidate['kind'] ?? NULL) === 'district') {
        $district = $candidate;
        break;
      }
    }
    if ($district === NULL) {
      throw new \OutOfBoundsException('district_not_found');
    }

    $draft = $this->storylines->getDraft($storyline_draft_id);
    if (($draft['status'] ?? '') !== 'editing') {
      throw new \DomainException('storyline_draft_not_editable');
    }
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $chapter_id = (string) ($payload['process_flow']['chapters'][0]['chapter_id']
      ?? '');
    if ($chapter_id === '') {
      foreach ((array) ($payload['process_flow']['scenes'] ?? []) as $scene) {
        if (is_array($scene) && is_string($scene['chapter_id'] ?? NULL) && $scene['chapter_id'] !== '') {
          $chapter_id = $scene['chapter_id'];
          break;
        }
      }
    }
    if ($chapter_id === '') {
      foreach ((array) ($payload['process_flow']['journal_entries'] ?? []) as $entry) {
        if (is_array($entry) && is_string($entry['chapter_id'] ?? NULL) && $entry['chapter_id'] !== '') {
          $chapter_id = $entry['chapter_id'];
          break;
        }
      }
    }
    if ($chapter_id === '') {
      $storyline_id = trim((string) ($payload['storyline_id'] ?? ''));
      $chapter_id = ($storyline_id !== '' ? $storyline_id : 'storyline-' . $storyline_draft_id) . '-chapter';
    }

    $revision = (int) ($draft['revision'] ?? 0);
    $operations = [[
      'type' => 'append',
      'path' => '/objects/dungeons/generation_specs',
      'value' => [
        'dungeon_id' => $dungeon_id,
        'chapter_id' => $chapter_id,
      ],
    ]];
    $planned = $this->storylines->planDraftOperations($storyline_draft_id, $revision, $operations);
    $changed = ($planned['has_changes'] ?? FALSE) === TRUE;
    $operation_id = NULL;
    $result_revision = (int) ($planned['result_revision'] ?? $revision);
    if ($changed) {
      $operation_id = 'district-attach-' . $this->uuid->generate();
      $storyline = $this->storylines->applyDraftOperations(
        $storyline_draft_id,
        $revision,
        $operation_id,
        $operations,
      );
      $result_revision = (int) ($storyline['result_revision'] ?? $result_revision);
    }

    return [
      'district' => [
        'dungeon_id' => $dungeon_id,
        'name' => (string) ($district['name'] ?? $dungeon_id),
        'published' => ($district['publication_status'] ?? '') === 'published',
      ],
      'storyline' => [
        'draft_id' => $storyline_draft_id,
        'chapter_id' => $chapter_id,
        'result_revision' => $result_revision,
        'operation_id' => $operation_id,
        'already_present' => !$changed,
        'published' => FALSE,
      ],
    ];
  }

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
