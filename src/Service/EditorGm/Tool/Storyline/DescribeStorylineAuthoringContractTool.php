<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\CanonicalSiteTopologyContract;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;

/**
 * Returns the schema that is shared by the UI and GM authoring paths.
 */
final class DescribeStorylineAuthoringContractTool implements EditorGmToolInterface {

  public function __construct(private ?ObjectiveTypeService $objectiveTypes = NULL) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'describe_storyline_authoring_contract',
      EditorGmToolDefinition::FAMILY_CONTEXT,
      'Return the complete storyline draft, operation, branching, and canonical site-topology contracts.',
      FALSE,
      'config/schemas/storyline_authoring_draft.schema.json',
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $path = dirname(__DIR__, 5) . '/config/schemas/storyline_authoring_draft.schema.json';
    $schema = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
    $objective_types = $this->objectiveTypes ?? $this->resolveObjectiveTypeService();
    if ($objective_types instanceof ObjectiveTypeService) {
      $options = array_values(array_filter(
        $objective_types->getObjectiveTypeOptionsWithMetadata(TRUE),
        static fn(array $option): bool => empty($option['deprecated'])
      ));
      $provenance = $objective_types->describeObjectiveTypeCatalogProvenance();
      $provenance['stale'] = (bool) ($objective_types->describeObjectiveTypeCatalogStaleness(
        $provenance['set_version'] ?? NULL,
        $provenance['schema_version'] ?? NULL,
        $provenance['source_hash'] ?? NULL
      )['stale'] ?? FALSE);
      $provenance['items'] = $objective_types->getObjectiveTypeCatalogItems(TRUE);
      $objective_contract = [
        'objective_type_options' => $options,
        'objective_type_authoring_allowed' => $objective_types->getAuthoringObjectiveTypeSlugs(),
        'objective_type_deprecated' => $objective_types->getDeprecatedObjectiveTypes(),
        'objective_type_handlers' => $objective_types->getObjectiveTypeHandlerMap(),
        'objective_type_completion_kinds' => $objective_types->getCompletionKinds(),
        'objective_type_catalog' => $provenance,
      ];
    }
    else {
      $objective_contract = [
        'objective_type_options' => [],
        'objective_type_authoring_allowed' => [],
        'objective_type_deprecated' => [],
        'objective_type_handlers' => [],
        'objective_type_completion_kinds' => [],
        'objective_type_catalog' => [
          'source' => NULL,
          'set_version' => NULL,
          'stale' => NULL,
          'items' => [],
          'error' => 'objective_type_service_unavailable',
        ],
      ];
    }
    return [
      'schema' => $schema,
      'operations' => StorylineAuthoringDraftService::OPERATION_CONTRACT,
      'operation_contract_description' => StorylineAuthoringDraftService::operationContractDescription(),
      'collection_contracts' => StorylineAuthoringDraftService::collectionAuthoringContract(),
      'identity_contract' => StorylineAuthoringDraftService::identityAuthoringContract(),
      'branching_contract' => StorylineAuthoringDraftService::branchAuthoringContract(),
      'site_topology_contract' => CanonicalSiteTopologyContract::describe(),
      'path_format' => 'RFC 6901 JSON pointer rooted at the draft payload.',
      'immutable_paths' => ['/canonical_template'],
      'collection_identity_fields' => [
        '/process_flow/journal_entries' => 'scene_id',
        '/process_flow/tasks' => 'task_id',
        '/process_flow/branch_choices' => 'choice_id',
        '/process_flow/objectives' => 'objective_id',
        '/process_flow/conflicts' => 'conflict_id',
        '/objects/actors/generation_specs' => 'contact_id',
        '/objects/dungeons/generation_specs' => 'dungeon_id',
        '/objects/rooms/generation_specs' => [
          'room_id',
          'chapter_id',
          'scene_id',
          'narrative',
        ],
        '/objects/items/generation_specs' => 'item_id',
      ],
    ] + $objective_contract;
  }

  private function resolveObjectiveTypeService(): ?ObjectiveTypeService {
    if (!\Drupal::hasContainer()) {
      return NULL;
    }
    try {
      $service = \Drupal::service('dungeoncrawler_content.objective_type');
    }
    catch (\Throwable) {
      return NULL;
    }
    return $service instanceof ObjectiveTypeService ? $service : NULL;
  }

}
