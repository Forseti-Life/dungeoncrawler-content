<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\QuestValidatorService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;

/**
 * Inspects reference-bearing fields in currently stored quest sources.
 */
final class InspectStorylineQuestReferencesTool implements EditorGmToolInterface {

  public function __construct(
    private readonly Connection $database,
    private readonly CanonicalQuestTemplateService $quests,
    private readonly StorylineRealizationService $realization,
    private readonly QuestValidatorService $questValidator,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'inspect_storyline_quest_references',
      EditorGmToolDefinition::FAMILY_CONTEXT,
      'Inspect unresolved actor, item, institution, location, target, prerequisite and loot-table references in the current quest sources linked by this storyline draft. This is not a published manifest or an ownership decision.',
      FALSE,
      'CanonicalQuestTemplateService::describeStorylineQuestReferences()',
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    $draft = $context->draft();
    $assets = $this->realization->describeStorylineAssets(
      $context->drafts->previewTemplateDefinition($context->draftId)
    );
    $results = [];
    foreach ($assets['quests'] as $quest) {
      $id = $quest['quest_id'];
      $versions = $this->database->select(CanonicalQuestTemplateService::CANONICAL_TABLE, 'q')
        ->fields('q', ['version'])
        ->condition('template_id', $id)
        ->range(0, 2)
        ->execute()
        ->fetchCol();
      if ($versions === []) {
        $results[] = [
          'quest_id' => $id,
          'issue' => 'No current canonical quest source exists; draft task content may not yet be published.',
        ];
        continue;
      }
      if (count($versions) !== 1) {
        $results[] = ['quest_id' => $id, 'issue' => 'More than one canonical quest version exists; an exact version must be selected.'];
        continue;
      }
      if ($this->quests->isQuarantined($id)) {
        $results[] = ['quest_id' => $id, 'issue' => 'The canonical quest is quarantined and cannot be used.'];
        continue;
      }
      $version = $versions[0];
      if (!is_string($version) || $version === '' || trim($version) !== $version) {
        throw new \UnexpectedValueException('storyline_quest_reference_version_invalid:' . $id);
      }
      $pin = $this->quests->describeStorylineQuestSource($id, $version);
      $results[] = [
        'quest_id' => $id,
        'version' => $version,
        'observed_source_hash' => $pin['snapshot_hash'],
        'ownership_evidence' => $this->quests->describeStorylineQuestOwnership($id, $pin),
        'references' => CanonicalQuestTemplateService::describeStorylineQuestReferences($id, $pin),
        'unresolved_prerequisite_references' => $this->questValidator->describePrerequisiteReferences(
          CanonicalQuestTemplateService::storylineQuestPrerequisites($id, $pin)
        ),
      ];
    }
    if ((int) ($draft['revision'] ?? -1) !== (int) ($context->drafts->getDraft($context->draftId)['revision'] ?? -1)) {
      throw new \RuntimeException('storyline_quest_reference_draft_revision_changed');
    }
    return [
      'quests' => $results,
      'complete' => FALSE,
      'note' => 'These are unresolved references from current canonical quest rows, not pins or ownership. The observed source hash identifies only what was read; it is not proof of publication. Ownership evidence is a current comparison, not a transfer or permission to depend. Completed quest IDs refer to campaign quests, and item prerequisites refer to campaign inventory items, not necessarily canonical definitions. Targets and locations may not name canonical objects, and text in braces is a placeholder. Publishing draft tasks may change the quest sources.',
    ];
  }

}
