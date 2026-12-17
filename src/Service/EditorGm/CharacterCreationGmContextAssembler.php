<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

final class CharacterCreationGmContextAssembler implements EditorGmContextAssemblerInterface {

  public function __construct(
    private readonly EditorGmToolRegistry $registry,
    private readonly EditorGmIntentParser $intentParser,
  ) {}

  public function assemble(EditorGmToolContext $context): array {
    $context = CharacterCreationGmToolContext::of($context);
    $draft = $context->draft();
    $validation = $context->validation();
    $campaign_runtime = (int) ($draft['campaign_id'] ?? 0) > 0
      || ($draft['lifecycle_state'] ?? '') === 'campaign_runtime';
    $tools = $this->registry->manifest();
    if ($campaign_runtime) {
      $allowed_runtime_tools = [
        'get_character_draft',
        'get_character_creation_reference',
        'search_character_catalog',
        'get_character_catalog_entry',
        'validate_draft',
        'explain_validation_findings',
        'inspect_actor',
        'get_character_progression_status',
        'begin_character_level_up',
      ];
      $families = [];
      $tool_count = 0;
      foreach ($tools['families'] as $family => $definitions) {
        $filtered = array_values(array_filter(
          $definitions,
          static fn(array $definition): bool => in_array(
            (string) ($definition['name'] ?? ''),
            $allowed_runtime_tools,
            TRUE
          )
        ));
        if ($filtered !== []) {
          $families[$family] = $filtered;
          $tool_count += count($filtered);
        }
      }
      $tools['families'] = $families;
      $tools['tool_count'] = $tool_count;
    }
    $snapshot = [
      'tool_id' => CharacterCreationGmSurface::ID,
      'draft' => ['draft_id' => $draft['draft_id'], 'revision' => $draft['revision']],
      'character' => $draft['payload'],
      'summary' => $draft['summary'],
      'process_flow' => $context->processFlow(),
      'creation_contract' => [
        'object' => 'The actor and character are the same canonical object; character_data is its current saved state.',
        'review_authority' => 'Use validate_draft and explain_validation_findings for player work. player_review is projected from the same authoritative findings, not a second completeness check.',
        'choice_authority' => 'Obey current_state.steps.choices exactly, including selection_count and unique_items. Ability aliases name the same ability; they cannot fill two boost slots.',
        'candidate_choices' => 'For a new ancestry, heritage, background, class, or subclass, inspect get_character_creation_reference with an updates patch containing those choices before selecting conditional feats, skills, spells, or boosts. Changing heritage can change both boost count and excluded abilities. Reuse matching VERIFIED CHARACTER CHOICES from conversation_context at the current revision; do not loop through the same lookup. Use any blocking_errors to repair the proposal. This is read-only. Do not queue a guessed dependent plan before receiving its results.',
        'invalid_proposals' => 'Prior assistant suggestions are not rules authority. Never repeat an invalid suggestion or invent IDs; choose from native options and plan only valid, distinct selections.',
        'workflow' => 'Follow process_flow in the same order as the native wizard. Guide the player through decision_points for current_step before moving on. Present real native options as a numbered list. After every save, report the saved changes and the validation-derived next_steps, including review/final submission guidance when ready. Re-inspect the canonical object: conditional decisions and the next step can change. Explicit requests to revisit or edit another step are allowed. When the player hands you the decisions (build, make, finish, fill in, choose for me), use autofill_character_draft: it saves their stated preferences and fills every remaining choice from the native options in one step. Otherwise never invent answers to unresolved decisions. Never finalize the character.',
        'form_authority' => 'GM edits are authoritative over the structured form, including unsaved fields. Save requested valid patches against the latest canonical character and refresh the form. Never ask the player to save, discard, resolve conflicts, or approve before a GM edit.',
        'catalog_questions' => 'Answer rules and description questions from local catalogs, not model memory. Use search_character_catalog to discover entries and get_character_catalog_entry for their complete stored records. Families: ancestry, heritage, background, class, feat, spell, equipment, familiar_ability. Class entries include nested subclass and thesis options. For other wizard fields and conditional feature choices, use get_character_creation_reference with include_descriptions=true and an optional step or read-only candidate updates patch. Never access external sites. Missing local descriptions must be disclosed, not invented.',
        'campaign_progression' => $campaign_runtime
          ? 'This is a campaign runtime instance. Use get_character_progression_status to inspect XP, level, active plan, and pending choices. Use begin_character_level_up only when the player explicitly asks to begin and the status is eligible. Draft creation mutations are unavailable; direct level choices continue through the native level-up sheet.'
          : 'This is a character draft. Use creation draft planning and apply tools.',
      ],
      'legacy_conversation' => array_slice($context->drafts->getChatHistory($draft['payload']), -12),
      'current_state' => $validation,
      'validation_summary' => [
        'valid' => $validation['valid'],
        'ready' => $validation['ready'],
        'error_count' => count($validation['errors']),
        'warning_count' => count($validation['warnings']),
        'errors' => $validation['errors'],
        'warnings' => $validation['warnings'],
        'player_review' => $validation['player_review'],
      ],
      'character_reference' => $context->drafts->getPathfinderCharacterCreationReference($draft['campaign_id']),
      'authority_boundary' => [
        'source_of_truth' => 'dc_campaign_characters.character_data',
        'validation_authority' => 'StateValidationService::validateCharacterDraft',
        'mutations_require_approval' => FALSE,
        'requested_valid_changes_are_saved_immediately' => TRUE,
        'gm_overwrites_unsaved_form_edits' => TRUE,
        'writes_use_latest_locked_character' => TRUE,
        'finalization' => 'Explicit final wizard submission only; the GM must not finalize.',
        'campaign_runtime_mutation' => $campaign_runtime
          ? 'draft mutation forbidden; progression mutation allowed only through begin_character_level_up'
          : 'forbidden',
      ],
      'assistant' => [
        'natural_language_available' => $this->intentParser->isAvailable(),
        'must_return_next_steps' => TRUE,
        'next_steps_limit' => 1,
        'clarifications_and_confirmations' => 'forbidden',
        'mutation_requests_must_use_plan_apply' => TRUE,
      ],
      'tools' => $tools,
    ];
    $delegated = $context->delegatedContext();
    if ($delegated !== []) {
      $snapshot['delegated_context'] = $delegated;
    }
    return $snapshot;
  }

}
