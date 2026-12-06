<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Collects exact candidate storyline inputs using their existing authorities.
 */
final class StorylineObjectManifestService {

  public function __construct(
    private readonly StorylineRealizationService $realization,
    private readonly StorylineDungeonManifestService $dungeons,
    private readonly CanonicalDefinitionService $definitions,
    private readonly CanonicalQuestTemplateService $quests,
    private readonly InstitutionLibraryService $institutions,
    private readonly QuestGeneratorService $questGenerator,
    private readonly QuestValidatorService $questValidator,
    private readonly InstitutionMembershipService $institutionMembership,
    private readonly InventoryManagementService $inventory,
  ) {}

  /**
   * Builds a partial candidate, not an attested complete publication.
   *
   * Both lists must cover every direct site and quest. Quest pins may also
   * include explicitly selected quests from frozen room actor defaults or
   * item quest associations. An optional source hash selects recorded quest
   * history instead of the current mutable row; it does not attest publication.
   * A published definition's task captures select their recorded sources.
   * Item source and definition pins likewise select recorded history without
   * attesting publication.
   *
   * @param array $definition
   *   Candidate storyline definition.
   * @param array<int, array{dungeon_id:string,version_id:string}> $site_pins
   *   Exact published site versions.
   * @param array<int, array{quest_id:string,version:string,source_hash?:string}> $quest_pins
   *   Quest versions and optional recorded source hashes. Direct quests with
   *   captures in the definition need no separate pin.
   * @param array<int, array{item_id:string,source_hash:string}> $item_source_pins
   *   Optional recorded source hashes for referenced inventory items.
   * @param array<int, array{item_id:string,snapshot_hash:string}> $item_definition_pins
   *   Optional recorded placement snapshot hashes for referenced items.
   * @param array<int, array{actor_id:string,source_hash:string}> $actor_source_pins
   *   Optional recorded library source hashes for directly referenced actors.
   * @param array<int, array{actor_id:string,snapshot_hash:string}> $actor_definition_pins
   *   Optional recorded placement snapshot hashes for directly referenced actors.
   */
  public function describeCandidate(array $definition, array $site_pins, array $quest_pins, array $item_source_pins = [], array $item_definition_pins = [], array $actor_source_pins = [], array $actor_definition_pins = []): array {
    $template_id = $definition['template_id'] ?? NULL;
    if (!is_string($template_id) || $template_id === '' || trim($template_id) !== $template_id) {
      throw new \InvalidArgumentException('storyline_object_manifest_template_invalid');
    }
    $assets = $this->realization->describeStorylineAssets($definition);
    $sites = $this->indexPins($site_pins, 'dungeon_id', 'version_id');
    $quest_versions = $this->indexPins($quest_pins, 'quest_id', 'version');
    $item_source_hashes = $this->indexPins($item_source_pins, 'item_id', 'source_hash');
    $item_definition_hashes = $this->indexPins($item_definition_pins, 'item_id', 'snapshot_hash');
    $actor_source_hashes = $this->indexPins($actor_source_pins, 'actor_id', 'source_hash');
    $actor_definition_hashes = $this->indexPins($actor_definition_pins, 'actor_id', 'snapshot_hash');
    foreach ($item_source_hashes as $id => $hash) {
      if (preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
        throw new \InvalidArgumentException('storyline_object_manifest_item_source_hash_invalid:' . $id);
      }
    }
    foreach ($item_definition_hashes as $id => $hash) {
      if (preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
        throw new \InvalidArgumentException('storyline_object_manifest_item_definition_hash_invalid:' . $id);
      }
    }
    foreach ($actor_source_hashes as $id => $hash) {
      if (preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
        throw new \InvalidArgumentException('storyline_object_manifest_actor_source_hash_invalid:' . $id);
      }
    }
    foreach ($actor_definition_hashes as $id => $hash) {
      if (preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
        throw new \InvalidArgumentException('storyline_object_manifest_actor_definition_hash_invalid:' . $id);
      }
    }
    $captures = $definition['metadata']['quest_source_captures'] ?? [];
    if (!is_array($captures) || !array_is_list($captures)) {
      throw new \UnexpectedValueException('storyline_object_manifest_quest_captures_invalid');
    }
    $captured_versions = $this->indexPins($captures, 'quest_id', 'version');
    $captured_hashes = $this->indexPins(array_values(array_filter(
      $captures,
      static fn(array $capture): bool => array_key_exists('source_hash', $capture),
    )), 'quest_id', 'source_hash');
    $quest_source_hashes = [];
    foreach ($quest_pins as $pin) {
      $id = $pin['quest_id'];
      if (($definition['metadata']['quest_capture_contract'] ?? '') === 'published-v1'
        && isset($captured_versions[$id]) && !isset($captured_hashes[$id])) {
        continue;
      }
      if (array_key_exists('source_hash', $pin)) {
        if (!is_string($pin['source_hash']) || preg_match('/^[a-f0-9]{64}$/D', $pin['source_hash']) !== 1) {
          throw new \InvalidArgumentException('storyline_object_manifest_quest_source_hash_invalid:' . $id);
        }
        $quest_source_hashes[$id] = $pin['source_hash'];
      }
    }
    foreach ($captured_versions as $id => $version) {
      $hash = $captured_hashes[$id] ?? NULL;
      if (($hash === NULL && ($definition['metadata']['quest_capture_contract'] ?? '') !== 'published-v1')
        || ($hash !== NULL && preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1)) {
        throw new \UnexpectedValueException('storyline_object_manifest_quest_capture_invalid:' . $id);
      }
      if (!isset($quest_versions[$id])) {
        continue;
      }
      if ($quest_versions[$id] !== $version
        || ($hash !== NULL && isset($quest_source_hashes[$id]) && $quest_source_hashes[$id] !== $hash)) {
        throw new \UnexpectedValueException('storyline_object_manifest_quest_capture_conflict:' . $id);
      }
      if ($hash !== NULL) {
        $quest_source_hashes[$id] = $hash;
      }
      elseif (($definition['metadata']['quest_capture_contract'] ?? '') === 'published-v1') {
        unset($quest_source_hashes[$id]);
      }
    }
    $this->assertExactIdentities($assets['dungeons'], 'dungeon_id', $sites, 'site');
    $site_set = $this->dungeons->describeSet(array_map(
      static fn($id, string $version): array => ['dungeon_id' => (string) $id, 'version_id' => $version],
      array_keys($sites),
      array_values($sites),
    ));
    $site_quest_references = [];
    $site_item_quest_references = [];
    foreach ($site_set['dungeons'] as $site) {
      foreach ($site['snapshot_actor_quest_defaults'] as $actor_defaults) {
        foreach (['quests', 'starter_quests'] as $list) {
          foreach ($actor_defaults[$list] ?? [] as $quest) {
            $site_quest_references[$quest['quest_id']][] = [
              'dungeon_id' => $site['dungeon_id'],
              'room_placement_id' => $actor_defaults['room_placement_id'],
              'actor_instance_id' => $actor_defaults['actor_instance_id'],
              'actor_id' => $actor_defaults['actor_id'],
              'list' => $list,
            ];
          }
        }
      }
      foreach ($site['unresolved_item_quest_associations'] as $association) {
        $site_item_quest_references[$association['quest_id']][] = [
          'dungeon_id' => $site['dungeon_id'],
          'room_placement_id' => $association['room_placement_id'],
          'item_instance_id' => $association['item_instance_id'],
          'item_id' => $association['item_id'],
        ];
      }
    }
    ksort($site_quest_references, SORT_STRING);
    ksort($site_item_quest_references, SORT_STRING);
    $direct_quests = [];
    foreach ($assets['quests'] as $asset) {
      $id = $asset['quest_id'] ?? NULL;
      if (!is_string($id) || $id === '' || isset($direct_quests[$id])) {
        throw new \UnexpectedValueException('storyline_object_manifest_identity_invalid:quest');
      }
      $direct_quests[$id] = TRUE;
      if (!isset($quest_versions[$id]) && isset($captured_versions[$id])) {
        $quest_versions[$id] = $captured_versions[$id];
        if (isset($captured_hashes[$id])) {
          $quest_source_hashes[$id] = $captured_hashes[$id];
        }
      }
    }
    if (array_diff_key($direct_quests, $quest_versions) !== []
      || array_diff_key($quest_versions, $direct_quests, $site_quest_references, $site_item_quest_references) !== []) {
      throw new \UnexpectedValueException('storyline_object_manifest_pins_incomplete:quest');
    }
    $site_index = array_column($site_set['dungeons'], NULL, 'dungeon_id');
    foreach ($assets['rooms'] as $room) {
      $dungeon_id = (string) $room['dungeon_id'];
      $room_id = (string) $room['room_id'];
      $placements = $site_index[$dungeon_id]['rooms_by_placement'] ?? NULL;
      if (!is_array($placements)) {
        throw new \UnexpectedValueException('storyline_object_manifest_room_site_missing:' . $dungeon_id . ':' . $room_id);
      }
      $matches = array_filter($placements, static fn(array $pin): bool => $pin['room_id'] === $room_id);
      if (count($matches) !== 1) {
        throw new \UnexpectedValueException('storyline_object_manifest_room_binding_invalid:' . $dungeon_id . ':' . $room_id);
      }
    }

    $actors = [];
    $items = [];
    $direct_definitions = [];
    foreach ($assets['actors'] as $actor) {
      $id = (string) $actor['entity_ref'];
      if ($id === '' || isset($actors[$id])) {
        throw new \UnexpectedValueException('storyline_object_manifest_actor_invalid:' . $id);
      }
      $definition_snapshot = isset($actor_definition_hashes[$id])
        ? $this->definitions->describeRecordedStorylineActorDefinition($id, $actor_definition_hashes[$id])['snapshot']
        : $this->definitions->placementSnapshot('actor', $id);
      $runtime_source = isset($actor_source_hashes[$id])
        ? $this->realization->describeRecordedStorylineActorSource($id, $actor_source_hashes[$id])
        : $this->realization->describeStorylineActorSource($id);
      $this->realization->assertStorylineActorSourcePin($id, $runtime_source);
      $this->definitions->assertActorSnapshotMatchesSource($id, $definition_snapshot, $runtime_source['snapshot']['source']);
      $direct_definitions[] = $definition_snapshot;
      $actors[$id] = [
        'runtime_source' => $runtime_source,
        'definition_snapshot' => $definition_snapshot,
      ];
    }
    if (array_diff_key($actor_source_hashes, $actors) !== []) {
      throw new \UnexpectedValueException('storyline_object_manifest_actor_source_pins_unreferenced');
    }
    if (array_diff_key($actor_definition_hashes, $actors) !== []) {
      throw new \UnexpectedValueException('storyline_object_manifest_actor_definition_pins_unreferenced');
    }
    foreach ($assets['items'] as $item) {
      $id = (string) $item['content_id'];
      if ($id === '' || isset($items[$id])) {
        throw new \UnexpectedValueException('storyline_object_manifest_item_invalid:' . $id);
      }
      $items[$id] = $this->itemDefinitionSnapshot($id, $item_definition_hashes);
      $direct_definitions[] = $items[$id];
    }
    $quests = [];
    $quest_ownership_evidence = [];
    $quest_references = [];
    $quest_prerequisite_references = [];
    $quest_goal_sources = [];
    $quest_institutions = [];
    $loot_tables = [];
    $loot_items = [];
    $reward_inventory_ids = [];
    $prerequisite_inventory_ids = [];
    foreach ($quest_versions as $id => $version) {
      $id = (string) $id;
      if (isset($quest_source_hashes[$id])) {
        $quests[$id] = $this->quests->describeRecordedStorylineQuestSource($id, $version, $quest_source_hashes[$id]);
      }
      elseif (($definition['metadata']['quest_capture_contract'] ?? '') === 'published-v1'
        && isset($captured_versions[$id])) {
        $quests[$id] = $this->quests->describePublishedStorylineQuestSource($id, $version);
      }
      else {
        $quests[$id] = $this->quests->describeStorylineQuestSource($id, $version);
      }
      $quest_ownership_evidence[$id] = $this->quests->describeStorylineQuestOwnership($id, $quests[$id]);
      $quest_goal_sources[$id] = QuestGoalContract::describeStorylineGoalSource($definition, (string) $id, $quests[$id]);
      $quest_references[$id] = array_merge(
        CanonicalQuestTemplateService::describeStorylineQuestReferences($id, $quests[$id]),
        $quest_goal_sources[$id]['snapshot']['unresolved_reward_references'],
      );
      $quest_prerequisite_references[$id] = $this->questValidator->describePrerequisiteReferences(
        CanonicalQuestTemplateService::storylineQuestPrerequisites($id, $quests[$id]),
      );
      foreach ($quest_prerequisite_references[$id] as $reference) {
        if ($reference['kind'] === 'institution') {
          $quest_institutions[$reference['value']] = TRUE;
        }
        elseif ($reference['kind'] === 'inventory_item') {
          $prerequisite_inventory_ids[$reference['value']] = TRUE;
        }
      }
      foreach ($quest_references[$id] as $reference) {
        if ($reference['kind'] === 'institution') {
          $quest_institutions[trim($reference['value'])] = TRUE;
        }
        if ($reference['kind'] === 'item' && (str_starts_with($reference['path'], 'rewards_schema.items')
          || str_contains($reference['path'], '.rewards.items'))) {
          $reward_inventory_ids[trim($reference['value'])] = TRUE;
        }
        if ($reference['kind'] !== 'loot_table') {
          continue;
        }
        $table_id = $reference['value'];
        if (!isset($loot_tables[$table_id])) {
          $pin = $this->questGenerator->describeStorylineQuestLootTableSource($table_id);
          foreach (QuestGeneratorService::requireStorylineQuestLootTableSourcePin($table_id, $pin) as $entry) {
            $item_id = $entry['item_id'];
            $reward_inventory_ids[$item_id] = TRUE;
            if (!isset($loot_items[$item_id])) {
              $loot_items[$item_id] = $this->itemDefinitionSnapshot($item_id, $item_definition_hashes);
              $direct_definitions[] = $loot_items[$item_id];
            }
          }
          $loot_tables[$table_id] = $pin;
        }
      }
    }
    $affiliation_inputs = $this->describeActorAffiliationInputs($definition, $actors);
    $affiliation_library_references = [];
    foreach ($affiliation_inputs['actor_sources'] as $inputs) {
      $this->collectAffiliationLibraryReferences($inputs, $affiliation_library_references);
    }
    foreach ($affiliation_inputs['storyline_contacts'] as $contact) {
      $this->collectAffiliationLibraryReferences($contact['inputs'], $affiliation_library_references);
    }
    ksort($affiliation_library_references, SORT_STRING);
    $institution_references = [];
    $institution_rows = $definition['metadata']['storyline_builder']['institutions'] ?? [];
    if (!is_array($institution_rows) || !array_is_list($institution_rows)) {
      throw new \UnexpectedValueException('storyline_object_manifest_institutions_invalid');
    }
    foreach ($institution_rows as $row) {
      if (!is_array($row) || !is_string($row['institution_id'] ?? NULL) || $row['institution_id'] === '') {
        throw new \UnexpectedValueException('storyline_object_manifest_institution_invalid');
      }
      $institution_references[] = $row['institution_id'];
    }
    $institution_references = array_values(array_unique(array_merge(
      $institution_references,
      array_map('strval', array_keys($quest_institutions)),
      array_map('strval', array_keys($affiliation_library_references)),
    )));
    $institution_sources = $this->institutions->describeStorylineInstitutionSources($institution_references);
    $giver_policy_source = $quests === [] ? NULL : $this->questGenerator->describeStorylineQuestGiverPolicySource();
    $objective_type_source = $quests === [] ? NULL : $this->questGenerator->describeStorylineObjectiveTypeSource();
    if ($giver_policy_source !== NULL) {
      $this->questGenerator->requireStorylineQuestGiverPolicySource($giver_policy_source);
    }
    ksort($actors, SORT_STRING);
    ksort($items, SORT_STRING);
    ksort($loot_tables, SORT_STRING);
    ksort($loot_items, SORT_STRING);
    $inventory_inputs = $this->describeActorInventoryInputs($actors);
    $actor_inventory_ids = [];
    $site_items = [];
    foreach ($site_set['dungeons'] as $site) {
      foreach ($site['placed_definitions']['item'] ?? [] as $item) {
        $site_items[$item['definition_id']] = TRUE;
      }
    }
    foreach ($inventory_inputs as $layers) {
      foreach ($layers as $entries) {
        foreach ($entries as $entry) {
          $actor_inventory_ids[$entry['item']['id']] = TRUE;
        }
      }
    }
    $direct_item_ids = array_fill_keys(array_keys($items), TRUE);
    $all_inventory_ids = $actor_inventory_ids + $reward_inventory_ids + $prerequisite_inventory_ids
      + $direct_item_ids + $site_items;
    ksort($all_inventory_ids, SORT_STRING);
    if (array_diff_key($item_source_hashes, $all_inventory_ids) !== []) {
      throw new \UnexpectedValueException('storyline_object_manifest_item_source_pins_unreferenced');
    }
    if (array_diff_key($item_definition_hashes, $all_inventory_ids) !== []) {
      throw new \UnexpectedValueException('storyline_object_manifest_item_definition_pins_unreferenced');
    }
    $all_inventory_sources = [];
    $all_inventory_definitions = [];
    foreach ($all_inventory_ids as $item_id => $_) {
      $item_id = (string) $item_id;
      $source = isset($item_source_hashes[$item_id])
        ? $this->inventory->describeRecordedStorylineInventoryItemSource($item_id, $item_source_hashes[$item_id])
        : $this->inventory->describeStorylineInventoryItemSource($item_id);
      $template = $this->inventory->requireStorylineInventoryItemSource($item_id, $source);
      $definition_snapshot = $items[$item_id] ?? $loot_items[$item_id] ?? NULL;
      if ($definition_snapshot === NULL && ($template !== NULL || isset($item_definition_hashes[$item_id]))) {
        $definition_snapshot = $this->itemDefinitionSnapshot($item_id, $item_definition_hashes);
      }
      if (($template === NULL && isset($site_items[$item_id]))
        || ($definition_snapshot !== NULL && ($template === NULL
        || $template['name'] !== ($definition_snapshot['placeable']['label'] ?? NULL)
        || $template['schema'] !== $definition_snapshot['payload']))) {
        throw new \UnexpectedValueException('storyline_inventory_definition_source_conflict:' . $item_id);
      }
      if ($definition_snapshot !== NULL) {
        $all_inventory_definitions[$item_id] = $definition_snapshot;
        $direct_definitions[] = $definition_snapshot;
      }
      $all_inventory_sources[$item_id] = $source;
    }
    $this->dungeons->assertDirectDefinitionCompatibility($site_set, $direct_definitions);

    $candidate = [
      'schema_version' => 'storyline-object-candidate-v1',
      'template_id' => $template_id,
      'template_hash' => hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
      'template_content_hash' => hash('sha256', json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
      'site_manifests' => $site_set,
      'actors' => $actors,
      'items' => $items,
      'quests' => $quests,
      'unresolved_quest_ownership_evidence' => $quest_ownership_evidence,
      'unresolved_site_actor_quest_references' => $site_quest_references,
      'unresolved_site_item_quest_references' => $site_item_quest_references,
      'unresolved_quest_references' => $quest_references,
      'unresolved_quest_prerequisite_references' => $quest_prerequisite_references,
      'unresolved_quest_goal_sources' => $quest_goal_sources,
      'quest_loot_tables' => $loot_tables,
      'quest_loot_items' => $loot_items,
      'unresolved_quest_giver_policy_source' => $giver_policy_source,
      'unresolved_objective_type_source' => $objective_type_source,
      'institutions' => $institution_sources,
      'unresolved_actor_relationship_references' => $this->describeActorRelationshipReferences($definition, $actors),
      'unresolved_actor_affiliation_inputs' => $affiliation_inputs,
      'unresolved_actor_affiliation_library_references' => array_map('strval', array_keys($affiliation_library_references)),
      'unresolved_actor_inventory_inputs' => $inventory_inputs,
      'unresolved_actor_inventory_registry_sources' => array_intersect_key($all_inventory_sources, $actor_inventory_ids),
      'unresolved_actor_inventory_item_definitions' => array_intersect_key($all_inventory_definitions, $actor_inventory_ids),
      'unresolved_direct_item_inventory_registry_sources' => array_intersect_key($all_inventory_sources, $direct_item_ids),
      'unresolved_site_item_inventory_registry_sources' => array_intersect_key($all_inventory_sources, $site_items),
      'unresolved_reward_inventory_registry_sources' => array_intersect_key($all_inventory_sources, $reward_inventory_ids),
      'unresolved_reward_inventory_item_definitions' => array_intersect_key($all_inventory_definitions, $reward_inventory_ids),
      'unresolved_prerequisite_inventory_registry_sources' => array_intersect_key($all_inventory_sources, $prerequisite_inventory_ids),
      'unresolved_prerequisite_inventory_item_definitions' => array_intersect_key($all_inventory_definitions, $prerequisite_inventory_ids),
      'other_direct_references' => $this->realization->describeStorylineReferenceIdentities($definition),
      'complete' => FALSE,
    ];
    if ($item_definition_hashes !== []) {
      $candidate['unresolved_item_definition_history_pins'] = $item_definition_hashes;
    }
    if ($actor_source_hashes !== []) {
      $candidate['unresolved_actor_source_history_pins'] = $actor_source_hashes;
    }
    if ($actor_definition_hashes !== []) {
      $candidate['unresolved_actor_definition_history_pins'] = $actor_definition_hashes;
    }
    $candidate['candidate_content_hash'] = hash('sha256', json_encode($candidate, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    return $candidate;
  }

  /**
   * Resolves the selected history or the current placement definition.
   */
  private function itemDefinitionSnapshot(string $item_id, array $history_hashes): array {
    return isset($history_hashes[$item_id])
      ? $this->definitions->describeRecordedStorylineItemDefinition($item_id, $history_hashes[$item_id])['snapshot']
      : $this->definitions->placementSnapshot('item', $item_id);
  }

  /**
   * Lists raw source-layer inventory inputs, not effective campaign inventory.
   */
  private function describeActorInventoryInputs(array $actors): array {
    $result = [];
    foreach ($actors as $id => $actor) {
      $source = $actor['runtime_source']['snapshot']['source'] ?? NULL;
      if (!is_array($source)) {
        throw new \UnexpectedValueException('storyline_actor_inventory_source_invalid:' . $id);
      }
      foreach (['default_character_data', 'character_data', 'state_data'] as $field) {
        $data = $source[$field] ?? NULL;
        if ($data === NULL || $data === '') {
          $decoded = [];
        }
        elseif (is_string($data)) {
          $decoded = json_decode($data, TRUE, 512, JSON_THROW_ON_ERROR);
          if (!is_array($decoded)) {
            throw new \UnexpectedValueException('storyline_actor_inventory_source_invalid:' . $id . ':' . $field);
          }
        }
        else {
          throw new \UnexpectedValueException('storyline_actor_inventory_source_invalid:' . $id . ':' . $field);
        }
        $result[$id][$field] = InventoryManagementService::describeCharacterInventorySeed($decoded);
      }
    }
    ksort($result, SORT_STRING);
    return $result;
  }

  /**
   * Collects explicitly library-backed affiliations, not campaign subjects.
   */
  private function collectAffiliationLibraryReferences(array $inputs, array &$references): void {
    foreach ($inputs as $input) {
      if (($input['source_asset_type'] ?? NULL) === InstitutionLibraryService::CAMPAIGN_SOURCE_ASSET_TYPE) {
        $references[$input['source_asset_id']] = TRUE;
      }
    }
  }

  private function describeActorAffiliationInputs(array $definition, array $actors): array {
    $sources = [];
    foreach ($actors as $id => $actor) {
      $data = $actor['runtime_source']['snapshot']['source']['character_data'] ?? NULL;
      if ($data === NULL || $data === '') {
        $data = '{}';
      }
      if (!is_string($data)) {
        throw new \UnexpectedValueException('storyline_actor_affiliation_source_invalid:' . $id);
      }
      $decoded = json_decode($data, TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($decoded)) {
        throw new \UnexpectedValueException('storyline_actor_affiliation_source_invalid:' . $id);
      }
      $sources[$id] = $this->institutionMembership->describeStructuredAffiliationInputs($decoded, 'npc_creation');
    }
    $contacts = [];
    foreach (($definition['contacts'] ?? []) as $index => $contact) {
      $selections = $contact['relationship_state']['affiliations'] ?? [];
      if ($selections === []) {
        continue;
      }
      if (!is_array($selections)) {
        throw new \UnexpectedValueException('storyline_actor_affiliations_invalid:' . $index);
      }
      $actor_id = trim($contact['entity_id']);
      $source = $actors[$actor_id]['runtime_source']['snapshot']['source'] ?? NULL;
      $contacts[] = [
        'actor_id' => $actor_id,
        'source_captured' => is_array($source),
        'inputs' => $this->institutionMembership->describeStructuredAffiliationInputs(
          [InstitutionMembershipService::INSTITUTION_REFS_FIELD => array_values($selections)],
          'npc_creation'
        ),
        'source_only_membership_inputs' => is_array($source)
          ? $this->institutionMembership->describeStorylineContactMembershipInputs($source, $selections)
          : NULL,
        'campaign_membership_context_unresolved' => TRUE,
      ];
    }
    ksort($sources, SORT_STRING);
    return ['actor_sources' => $sources, 'storyline_contacts' => $contacts];
  }

  private function describeActorRelationshipReferences(array $definition, array $actors): array {
    $contacts = $definition['contacts'] ?? [];
    if (!is_array($contacts) || !array_is_list($contacts)) {
      throw new \UnexpectedValueException('storyline_object_manifest_contacts_invalid');
    }
    $references = [];
    foreach ($contacts as $index => $contact) {
      if (!is_array($contact) || !is_string($contact['entity_id'] ?? NULL) || trim($contact['entity_id']) === '') {
        throw new \UnexpectedValueException('storyline_object_manifest_contact_invalid:' . $index);
      }
      $introductions = $contact['introduces_to'] ?? [];
      if (!is_array($introductions) || !array_is_list($introductions)) {
        throw new \UnexpectedValueException('storyline_object_manifest_relationships_invalid:' . $index);
      }
      foreach ($introductions as $link_index => $introduction) {
        if (!is_array($introduction) || !is_string($introduction['entity_id'] ?? NULL)
          || trim($introduction['entity_id']) === '' || !is_string($introduction['entity_type'] ?? NULL)
          || !in_array(strtolower(trim($introduction['entity_type'])), ['campaign_npc', 'npc_template'], TRUE)) {
          throw new \UnexpectedValueException('storyline_object_manifest_relationship_invalid:' . $index . ':' . $link_index);
        }
        $target = trim($introduction['entity_id']);
        $references[] = [
          'source_actor_id' => trim($contact['entity_id']),
          'target_actor_id' => $target,
          'target_type' => strtolower(trim($introduction['entity_type'])),
          'target_source_captured' => isset($actors[$target]),
          'path' => 'contacts[' . $index . '].introduces_to[' . $link_index . ']',
        ];
      }
    }
    return $references;
  }

  private function indexPins(array $pins, string $id_field, string $version_field): array {
    if (!array_is_list($pins)) {
      throw new \InvalidArgumentException('storyline_object_manifest_pins_invalid:' . $id_field);
    }
    $result = [];
    foreach ($pins as $pin) {
      if (!is_array($pin) || !is_string($pin[$id_field] ?? NULL) || $pin[$id_field] === ''
        || trim($pin[$id_field]) !== $pin[$id_field]
        || !is_string($pin[$version_field] ?? NULL) || $pin[$version_field] === ''
        || trim($pin[$version_field]) !== $pin[$version_field]
        || isset($result[$pin[$id_field]])) {
        throw new \InvalidArgumentException('storyline_object_manifest_pin_invalid:' . $id_field);
      }
      $result[$pin[$id_field]] = $pin[$version_field];
    }
    ksort($result, SORT_STRING);
    return $result;
  }

  private function assertExactIdentities(array $assets, string $field, array $pins, string $family): void {
    $expected = [];
    foreach ($assets as $asset) {
      $id = $asset[$field] ?? NULL;
      if (!is_string($id) || $id === '' || isset($expected[$id])) {
        throw new \UnexpectedValueException('storyline_object_manifest_identity_invalid:' . $family);
      }
      $expected[$id] = TRUE;
    }
    if (array_diff_key($expected, $pins) !== [] || array_diff_key($pins, $expected) !== []) {
      throw new \UnexpectedValueException('storyline_object_manifest_pins_incomplete:' . $family);
    }
  }

}
