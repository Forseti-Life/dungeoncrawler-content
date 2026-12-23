<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;

/**
 * Projects institution-editor draft state into the GM context snapshot.
 */
final class InstitutionEditorGmContextAssembler implements EditorGmContextAssemblerInterface {

  public const AUTHORITY_BOUNDARY = [
    'draft_source_of_truth' => 'dungeoncrawler_content_storyline_authoring_drafts',
    'publish_authority' => 'StorylineManagerService::saveTemplate() through StorylineAuthoringDraftService',
    'campaign_runtime_mutation' => 'forbidden',
    'scope' => 'one institution row in /objects/institutions of one storyline draft',
  ];

  public function __construct(
    private readonly EditorGmToolRegistry $registry,
    private readonly EditorGmIntentParser $intentParser,
  ) {}

  public function assemble(EditorGmToolContext $context): array {
    $context = InstitutionEditorGmToolContext::of($context);
    $draft = $context->draft();
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $validation = $context->validation();
    $status = $context->status();
    $institution = $context->institution();
    $institution_status = NULL;
    try {
      $institution_status = $context->drafts->institutionStatus($context->draftId, $context->institutionId);
    }
    catch (\OutOfBoundsException) {
      $institution_status = NULL;
    }
    $contracts = StorylineAuthoringDraftService::collectionAuthoringContract();
    $institution_contract = is_array($contracts['/objects/institutions'] ?? NULL)
      ? ['/objects/institutions' => $contracts['/objects/institutions']]
      : [];

    return [
      'tool_id' => InstitutionEditorGmSurface::ID,
      'scope' => [
        'draft_id' => $context->draftId,
        'institution_id' => $context->institutionId,
      ],
      'draft' => [
        'draft_id' => (string) ($draft['draft_id'] ?? ''),
        'revision' => (int) ($draft['revision'] ?? 0),
        'status' => (string) ($draft['status'] ?? ''),
        'updated_at' => (int) ($draft['updated_at'] ?? 0),
      ],
      'institution' => $institution,
      'institution_status' => $institution_status,
      'storyline' => $payload,
      'current_state' => $status,
      'troubleshooting' => StorylineValidationTroubleshootingGuide::packet($payload, $validation, $status),
      'authoring_workflow' => [
        'scope_contract' => 'This surface is scoped to one institution row in /objects/institutions. Edit that row through plan_storyline_draft_operations and apply_storyline_draft_operations; do not publish or restructure unrelated storyline sections unless the author explicitly asks.',
        'institution_rules' => [
          'Before defining a new institution, use find_existing_institutions to look for a same-domain, same-name match and reuse its exact domain and name.',
          'The institution_id is derived from the domain and name; never write one by hand. Reference new rows with $draft_ref.',
          'The five domains are state, place, kin, organization and faith. Nesting uses parent_institution_id rather than new domains.',
          'Membership is inherited upward; tie cast members to their innermost institution only.',
        ],
        'plan_tool' => 'plan_storyline_draft_operations',
        'apply_tool' => 'apply_storyline_draft_operations',
        'updates_apply_immediately' => TRUE,
        'revision_conflicts_are_rejected' => FALSE,
        'mutation_requests_must_use_plan_apply' => TRUE,
        'collection_contracts' => $institution_contract,
        'identity_contract' => StorylineAuthoringDraftService::identityAuthoringContract(),
      ],
      'validation_summary' => [
        'valid' => (bool) ($validation['valid'] ?? FALSE),
        'error_count' => count((array) ($validation['errors'] ?? [])),
        'warning_count' => count((array) ($validation['warnings'] ?? [])),
        'errors' => array_values((array) ($validation['errors'] ?? [])),
        'warnings' => array_values((array) ($validation['warnings'] ?? [])),
        'pending_publication' => array_values((array) ($validation['pending_publication'] ?? [])),
        'stages' => array_values(array_filter((array) ($validation['stages'] ?? []), 'is_array')),
      ],
      'authority_boundary' => self::AUTHORITY_BOUNDARY,
      'assistant' => [
        'natural_language_available' => $this->intentParser->isAvailable(),
        'natural_language_may_mutate' => TRUE,
        'must_complete_requested_work' => TRUE,
        'must_return_next_steps' => TRUE,
        'vague_object_creation_requires_options' => 3,
        'detailed_object_requests_execute_immediately' => TRUE,
      ],
      'tools' => $this->registry->manifest(),
    ];
  }

}
