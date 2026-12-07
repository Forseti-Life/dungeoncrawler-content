<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Builds canonical quest/storyline awareness context for one actor.
 */
class ActorNarrativeContextService {

  protected const CONTEXT_VERSION = 'actor-narrative-context-v3';

  protected Connection $database;
  protected ?RelationshipManagerService $relationshipManager;
  protected ?StorylineManagerService $storylineManager;
  protected array $schemaFieldCache = [];

  public function __construct(
    Connection $database,
    ?RelationshipManagerService $relationship_manager = NULL,
    ?StorylineManagerService $storyline_manager = NULL,
  ) {
    $this->database = $database;
    $this->relationshipManager = $relationship_manager;
    $this->storylineManager = $storyline_manager;
  }

  /**
   * Build a normalized narrative-awareness envelope for one actor.
   */
  public function buildContextEnvelope(int $campaign_id, string $entity_ref, string $room_id = ''): array {
    $entity_ref = trim($entity_ref);
    if ($campaign_id <= 0 || $entity_ref === '') {
      return [];
    }

    $actor_row = $this->resolveCampaignActorRow($campaign_id, $entity_ref);
    $actor_id = (int) ($actor_row['id'] ?? 0);
    $actor_name = trim((string) ($actor_row['name'] ?? ''));
    $received_information = $this->loadReceivedInformation($campaign_id, $actor_id);

    $quest_links_as_giver = $this->loadQuestLinksAsGiver($campaign_id, $actor_id, $room_id);
    $quest_links_as_contact = $this->loadQuestLinksAsContact(
      $campaign_id, (string) ($actor_row['instance_id'] ?? ''), $actor_id,
    );
    $storyline_links = $this->loadStorylineLinks(
      $campaign_id, $entity_ref, $actor_name, (string) ($actor_row['instance_id'] ?? ''),
    );
    $branch_context = [];
    $instance_id = trim((string) ($actor_row['instance_id'] ?? ''));
    if ($this->storylineManager && $instance_id !== '') {
      $branch_context = $this->storylineManager->getCampaignStorylineBranchContext(
        $campaign_id,
        '',
        [$instance_id],
      );
    }

    $knows_active_objectives = $quest_links_as_giver !== [] || $quest_links_as_contact !== [];
    $has_offerable_work = count(array_filter($quest_links_as_giver, static function (array $quest): bool {
      $status = strtolower(trim((string) ($quest['status'] ?? '')));
      return in_array($status, ['lead', 'offered', 'available'], TRUE);
    })) > 0;

    return [
      'context_version' => self::CONTEXT_VERSION,
      'entity_ref' => $entity_ref,
      'campaign_character_id' => $actor_id > 0 ? $actor_id : NULL,
      'display_name' => $actor_name !== '' ? $actor_name : NULL,
      'quest_links' => [
        'as_giver' => $quest_links_as_giver,
        'as_contact' => $quest_links_as_contact,
      ],
      'storyline_links' => $storyline_links,
      'received_information' => $received_information,
      'storyline_branch_context' => $branch_context,
      'knowledge_directives' => [
        'knows_linked_objectives' => $knows_active_objectives,
        'can_offer_linked_work' => $has_offerable_work,
      ],
      'prompt_context' => $this->buildScopedPromptContext(
        $actor_name !== '' ? $actor_name : $entity_ref,
        $quest_links_as_giver,
        $quest_links_as_contact,
        $storyline_links,
        $branch_context,
        $received_information,
      ),
    ];
  }

  /**
   * Deliver an attached storyline's authored knowledge to its recipients.
   */
  public function deliverStorylineInformation(int $campaign_id, array $storyline, array $world_time): int {
    if (!$this->database->schema()->tableExists('dc_actor_received_information')) {
      throw new \RuntimeException('Storyline attachment requires the actor received-information schema update.');
    }
    $storyline_id = trim((string) ($storyline['storyline_id'] ?? ''));
    $template_id = trim((string) ($storyline['template_id'] ?? ''));
    $version = trim((string) ($storyline['template_version'] ?? ''));
    $contract_hash = trim((string) ($storyline['storyline_data']['metadata']['campaign_attachment']['template_contract_hash'] ?? ''));
    if ($campaign_id <= 0 || $storyline_id === '' || $template_id === '' || $version === '') {
      throw new \InvalidArgumentException('Storyline information delivery requires campaign, storyline, template and version identities.');
    }
    $count = 0;
    foreach ((array) ($storyline['storyline_data']['contacts'] ?? []) as $contact) {
      if (!is_array($contact)) {
        continue;
      }
      $content = trim((string) ($contact['relationship_state']['authored_details']['knowledge'] ?? ''));
      if ($content === '') {
        continue;
      }
      $entity_id = trim((string) ($contact['entity_id'] ?? ''));
      $contact_id = trim((string) ($contact['contact_id'] ?? '')) ?: $entity_id;
      $instance_id = trim((string) ($contact['runtime_entity_id'] ?? ''));
      if ($entity_id === '' || $contact_id === '' || $instance_id === '') {
        throw new \RuntimeException('Storyline information recipient lacks a resolved actor or contact identity.');
      }
      $actor_id = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('instance_id', $instance_id)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if (!$actor_id) {
        throw new \RuntimeException(sprintf('Storyline information recipient %s was not realized in campaign %d.', $instance_id, $campaign_id));
      }
      $event_id = hash('sha256', json_encode([$campaign_id, $storyline_id, $contact_id, (int) $actor_id, 'knowledge'], JSON_THROW_ON_ERROR));
      $existing = $this->database->select('dc_actor_received_information', 'i')
        ->fields('i', ['event_id'])
        ->condition('event_id', $event_id)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($existing !== FALSE && $existing !== NULL) {
        continue;
      }
      $this->database->insert('dc_actor_received_information')->fields([
        'event_id' => $event_id,
        'campaign_id' => $campaign_id,
        'campaign_character_id' => (int) $actor_id,
        'storyline_id' => $storyline_id,
        'template_id' => $template_id,
        'template_version' => $version,
        'template_contract_hash' => $contract_hash,
        'contact_id' => $contact_id,
        'delivery_type' => 'unattributed_report',
        'visibility' => 'actor_private',
        'status' => 'received',
        'world_time' => $world_time === [] ? NULL : json_encode($world_time, JSON_THROW_ON_ERROR),
        'content' => $content,
        'created_at' => time(),
      ])->execute();
      $count++;
    }
    return $count;
  }

  protected function loadReceivedInformation(int $campaign_id, int $actor_id): array {
    if ($actor_id <= 0 || !$this->database->schema()->tableExists('dc_actor_received_information')) {
      return [];
    }
    return $this->database->select('dc_actor_received_information', 'i')
      ->fields('i', ['event_id', 'storyline_id', 'template_id', 'template_version', 'template_contract_hash', 'delivery_type', 'world_time', 'content', 'created_at'])
      ->condition('campaign_id', $campaign_id)
      ->condition('campaign_character_id', $actor_id)
      ->condition('visibility', 'actor_private')
      ->condition('status', 'received')
      ->orderBy('created_at')
      ->orderBy('event_id')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
  }

  /**
   * Resolve a campaign runtime actor by instance identity.
   */
  protected function resolveCampaignActorRow(int $campaign_id, string $entity_ref): ?array {
    if (!$this->database->schema()->tableExists('dc_campaign_characters')) {
      return NULL;
    }

    $ref_candidates = $this->buildEntityRefCandidates($entity_ref);
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'name', 'instance_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $ref_candidates, 'IN');
    $query->addExpression('CASE WHEN c.instance_id = :actor_ref THEN 0 ELSE 1 END', 'identity_rank', [':actor_ref' => strtolower(trim($entity_ref))]);
    $rows = $query
      ->orderBy('identity_rank')
      ->orderBy('updated', 'DESC')
      ->orderBy('id', 'DESC')
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      return NULL;
    }
    if ((int) $rows[0]['identity_rank'] !== 0 && count($rows) > 1) {
      throw new \UnexpectedValueException('campaign_actor_context_identity_ambiguous:' . $entity_ref);
    }
    unset($rows[0]['identity_rank']);
    return $rows[0];
  }

  /**
   * Build normalized identity candidates for cross-table storyline/quest joins.
   *
   * @return array<int, string>
   *   Candidate identifiers.
   */
  protected function buildEntityRefCandidates(string $entity_ref): array {
    $normalized = strtolower(trim($entity_ref));
    if ($normalized === '') {
      return [];
    }

    $candidates = [$normalized];
    if (str_starts_with($normalized, 'npc_')) {
      $candidates[] = substr($normalized, 4);
    }
    if (str_starts_with($normalized, 'npc-')) {
      $candidates[] = substr($normalized, 4);
    }
    $base = str_starts_with($normalized, 'npc_')
      ? substr($normalized, 4)
      : (str_starts_with($normalized, 'npc-') ? substr($normalized, 4) : $normalized);
    if ($base !== '') {
      $candidates[] = 'npc_' . $base;
      $candidates[] = 'npc-' . $base;
    }

    return array_values(array_unique(array_filter(array_map('trim', $candidates), static fn(string $value): bool => $value !== '')));
  }

  /**
   * Load quests directly owned by this actor as quest giver.
   *
   * @return array<int, array<string, mixed>>
   *   Linked quest summaries.
   */
  protected function loadQuestLinksAsGiver(int $campaign_id, int $actor_id, string $room_id = ''): array {
    if (
      $campaign_id <= 0
      || $actor_id <= 0
      || !$this->database->schema()->tableExists('dc_campaign_quests')
      || !$this->database->schema()->fieldExists('dc_campaign_quests', 'giver_npc_id')
    ) {
      return [];
    }

    $phase_column = $this->firstExistingField('dc_campaign_quests', ['current_phase', 'phase', 'phase_index']);
    $order_column = $this->firstExistingField('dc_campaign_quests', ['updated_at', 'created_at', 'available_at', 'id']) ?? 'id';

    $query = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q', ['quest_id', 'quest_name', 'quest_description', 'generated_objectives', 'status', 'location_id', 'storyline_id', 'storyline_chapter_id', 'storyline_scene_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('giver_npc_id', $actor_id)
      ->condition('status', ['lead', 'offered', 'available', 'active', 'ready_for_turn_in', 'completed'], 'IN');
    $query->addExpression("CASE WHEN q.status = 'completed' THEN 1 ELSE 0 END", 'history_order');
    $query->orderBy('history_order')->orderBy($order_column, 'DESC')->range(0, 8);
    if ($phase_column !== NULL) {
      $query->addExpression('q.' . $phase_column, 'resolved_phase');
    }
    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    return array_map(function (array $row) use ($campaign_id): array {
      $progress = $this->loadQuestProgressContext($campaign_id, $row);
      return [
        'quest_id' => (string) ($row['quest_id'] ?? ''),
        'quest_name' => (string) ($row['quest_name'] ?? ''),
        'quest_description' => (string) ($row['quest_description'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'current_phase' => $progress['current_phase'],
        'location_id' => (string) ($row['location_id'] ?? ''),
        'storyline_id' => (string) ($row['storyline_id'] ?? ''),
        'storyline_chapter_id' => (string) ($row['storyline_chapter_id'] ?? ''),
        'storyline_scene_id' => (string) ($row['storyline_scene_id'] ?? ''),
        'link_role' => 'quest_giver',
      ];
    }, $rows);
  }

  /**
   * Load quests where this actor appears in objective target metadata.
   *
   * @return array<int, array<string, mixed>>
   *   Linked quest summaries.
   */
  protected function loadQuestLinksAsContact(int $campaign_id, string $instance_id, int $actor_id): array {
    if ($campaign_id <= 0 || $instance_id === '' || $actor_id <= 0 || !$this->database->schema()->tableExists('dc_campaign_quests')) {
      return [];
    }

    $actor_refs = [strtolower(trim($instance_id)), (string) $actor_id];

    $phase_column = $this->firstExistingField('dc_campaign_quests', ['current_phase', 'phase', 'phase_index']);
    $order_column = $this->firstExistingField('dc_campaign_quests', ['updated_at', 'created_at', 'available_at', 'id']) ?? 'id';

    $query = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q', ['quest_id', 'quest_name', 'status', 'location_id', 'storyline_id', 'storyline_chapter_id', 'storyline_scene_id', 'generated_objectives'])
      ->condition('campaign_id', $campaign_id)
      ->condition('status', ['lead', 'offered', 'available', 'active', 'ready_for_turn_in', 'completed'], 'IN');
    $query->addExpression("CASE WHEN q.status = 'completed' THEN 1 ELSE 0 END", 'history_order');
    $query->orderBy('history_order')->orderBy($order_column, 'DESC');
    if ($phase_column !== NULL) {
      $query->addExpression('q.' . $phase_column, 'resolved_phase');
    }
    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    $linked = [];
    $storyline_actor_ids = [];
    $progress_by_quest = [];
    if ($rows !== []) {
      $progress_rows = $this->database->select('dc_campaign_quest_progress', 'p')
        ->fields('p', ['quest_id', 'current_phase', 'objective_states'])
        ->condition('campaign_id', $campaign_id)
        ->orderBy('last_updated', 'DESC')
        ->orderBy('id', 'DESC')
        ->execute();
      foreach ($progress_rows as $progress_row) {
        $quest_id = (string) $progress_row->quest_id;
        if (!isset($progress_by_quest[$quest_id])) {
          $progress_by_quest[$quest_id] = (array) $progress_row;
        }
      }
    }
    foreach ($rows as $row) {
      $storyline_id = (string) ($row['storyline_id'] ?? '');
      if (!array_key_exists($storyline_id, $storyline_actor_ids)) {
        $storyline_actor_ids[$storyline_id] = $this->loadStorylineContactActorIds($campaign_id, $storyline_id);
      }
      $progress = $this->decodeQuestProgressContext($campaign_id, $row, $progress_by_quest[(string) $row['quest_id']] ?? NULL);
      $matched_objectives = $this->collectActorContactObjectives(
        $progress['objectives'],
        $actor_refs,
        $storyline_actor_ids[$storyline_id],
        $progress['current_phase'],
      );
      if ($matched_objectives === []) {
        continue;
      }

      $linked[] = [
        'quest_id' => (string) ($row['quest_id'] ?? ''),
        'quest_name' => (string) ($row['quest_name'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'current_phase' => $progress['current_phase'],
        'location_id' => (string) ($row['location_id'] ?? ''),
        'storyline_id' => (string) ($row['storyline_id'] ?? ''),
        'storyline_chapter_id' => (string) ($row['storyline_chapter_id'] ?? ''),
        'storyline_scene_id' => (string) ($row['storyline_scene_id'] ?? ''),
        'link_role' => 'objective_contact',
        'matched_objectives' => $matched_objectives,
      ];
      if (count($linked) >= 16) {
        break;
      }
    }

    return array_values($linked);
  }

  /**
   * Use tracked visibility/completion without advancing or restarting a quest.
   */
  protected function loadQuestProgressContext(int $campaign_id, array $quest): array {
    $progress = $this->database->select('dc_campaign_quest_progress', 'p')
      ->fields('p', ['current_phase', 'objective_states'])
      ->condition('campaign_id', $campaign_id)
      ->condition('quest_id', $quest['quest_id'])
      ->orderBy('last_updated', 'DESC')
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    return $this->decodeQuestProgressContext($campaign_id, $quest, is_array($progress) ? $progress : NULL);
  }

  protected function decodeQuestProgressContext(int $campaign_id, array $quest, ?array $progress): array {
    $source = is_array($progress) ? 'objective_states' : 'generated_objectives';
    try {
      $objectives = json_decode((string) ($progress[$source] ?? $quest[$source] ?? '[]'), TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $error) {
      throw new \RuntimeException(sprintf(
        'Actor quest context contract violation: invalid %s for campaign_id=%d quest_id=%s.',
        $source,
        $campaign_id,
        $quest['quest_id'],
      ), 0, $error);
    }
    if (!is_array($objectives)) {
      throw new \RuntimeException(sprintf(
        'Actor quest context contract violation: objectives must be an array for campaign_id=%d quest_id=%s.',
        $campaign_id,
        $quest['quest_id'],
      ));
    }
    return [
      'current_phase' => max(1, (int) ($progress['current_phase'] ?? $quest['resolved_phase'] ?? 1)),
      'objectives' => $objectives,
    ];
  }

  /**
   * Match objective identities, not phase wrappers or incidental prose mentions.
   */
  protected function collectActorContactObjectives(array $nodes, array $actor_refs, array $contact_actor_ids, int $current_phase): array {
    $matched = [];
    foreach ($nodes as $node) {
      if (!is_array($node)) {
        throw new \RuntimeException('Actor quest context contract violation: objective node must be an array.');
      }
      if ((!empty($node['hidden']) || (isset($node['revealed']) && !$node['revealed'])) && empty($node['completed'])) {
        continue;
      }
      if (isset($node['objectives'])) {
        if ((int) ($node['phase'] ?? 1) <= $current_phase) {
          $matched = array_merge($matched, $this->collectActorContactObjectives($node['objectives'], $actor_refs, $contact_actor_ids, $current_phase));
        }
        continue;
      }
      if ($this->objectiveMatchesActor($node, $actor_refs, $contact_actor_ids)) {
        $matched[] = [
          'objective_id' => (string) ($node['objective_id'] ?? ''),
          'description' => (string) ($node['description'] ?? ''),
          'target' => (string) ($node['target'] ?? ''),
          'npc_id' => (string) ($node['npc_id'] ?? ''),
          'next_step' => (string) ($node['next_step'] ?? ''),
          'completed' => !empty($node['completed']),
        ];
      }
      if (!empty($node['children'])) {
        $matched = array_merge($matched, $this->collectActorContactObjectives($node['children'], $actor_refs, $contact_actor_ids, $current_phase));
      }
    }
    return $matched;
  }

  /**
   * Check objective payload for actor identity matches.
   */
  protected function objectiveMatchesActor(array $objective, array $actor_refs, array $contact_actor_ids): bool {
    $npc_id = trim((string) ($objective['npc_id'] ?? ''));
    if ($npc_id !== '' && $npc_id !== '0') {
      $npc_id = strtolower($npc_id);
      return in_array(ctype_digit($npc_id) ? $npc_id : ($contact_actor_ids[$npc_id] ?? $npc_id), $actor_refs, TRUE);
    }
    $target = strtolower(trim((string) ($objective['entity_ref'] ?? '')));
    if ($target === '') {
      $target = strtolower(trim((string) ($objective['npc_ref'] ?? '')));
    }
    if ($target === '') {
      $target = strtolower(trim((string) ($objective['target'] ?? '')));
    }
    return $target !== '' && in_array($contact_actor_ids[$target] ?? $target, $actor_refs, TRUE);
  }

  /**
   * Resolve authored contact references within the quest's storyline only.
   */
  protected function loadStorylineContactActorIds(int $campaign_id, string $storyline_id): array {
    if ($storyline_id === '' || !$this->database->schema()->tableExists('dc_campaign_storylines')) {
      return [];
    }
    $payload = $this->database->select('dc_campaign_storylines', 's')
      ->fields('s', ['storyline_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('storyline_id', $storyline_id)
      ->execute()
      ->fetchField();
    if ($payload === FALSE || $payload === NULL) {
      return [];
    }
    $data = json_decode((string) $payload, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
      throw new \UnexpectedValueException('storyline_contact_actor_data_invalid:' . $storyline_id);
    }
    return StorylineManagerService::storylineContactActorIds($data);
  }

  /**
   * Load storyline links where this actor appears in contact graph metadata.
   *
   * @return array<int, array<string, mixed>>
   *   Storyline link summaries.
   */
  protected function loadStorylineLinks(int $campaign_id, string $entity_ref, string $actor_name, string $instance_id = ''): array {
    if ($campaign_id <= 0 || $instance_id === '' || !$this->database->schema()->tableExists('dc_campaign_storylines')) {
      return [];
    }

    $query = $this->database->select('dc_campaign_storylines', 's')
      ->fields('s', ['storyline_id', 'template_id', 'name', 'status', 'storyline_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('status', ['bootstrapping', 'available', 'active'], 'IN')
      ->orderBy('priority', 'DESC')
      ->orderBy('created_at', 'ASC')
      ->range(0, 25);
    $rows = $query
      ->condition('storyline_data', '%' . $this->database->escapeLike($instance_id) . '%', 'LIKE')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    $links = [];
    foreach ($rows as $row) {
      $storyline_data = json_decode((string) ($row['storyline_data'] ?? '{}'), TRUE);
      if (!is_array($storyline_data)) {
        continue;
      }
      $contacts = array_values(array_filter((array) ($storyline_data['contacts'] ?? []), 'is_array'));
      foreach ($contacts as $contact) {
        $runtime_id = trim((string) ($contact['runtime_entity_id'] ?? ''));
        if ($runtime_id !== $instance_id) {
          continue;
        }
        $link = [
          'storyline_id' => (string) ($row['storyline_id'] ?? ''),
          'template_id' => (string) ($row['template_id'] ?? ''),
          'name' => (string) ($row['name'] ?? ''),
          'status' => (string) ($row['status'] ?? ''),
          'contact_role' => (string) ($contact['role'] ?? ''),
          'contact_display_name' => (string) ($contact['display_name'] ?? ''),
          'contact_entity_id' => (string) ($contact['entity_id'] ?? ''),
          'contact_runtime_entity_id' => (string) ($contact['runtime_entity_id'] ?? ''),
          'current_chapter_id' => (string) ($storyline_data['current_chapter_id'] ?? ''),
          'current_scene_id' => (string) ($storyline_data['current_scene_id'] ?? ''),
        ];
        $attributes = $contact['relationship_state']['storyline_attributes'] ?? NULL;
        if ($runtime_id !== '' && $runtime_id === $instance_id && is_array($attributes)) {
          $link['additional_attributes'] = $attributes;
        }
        $links[] = $link;
      }
    }

    return array_values($links);
  }

  /**
   * Build role-scoped, spoiler-safe narrative context for actor prompts.
   */
  protected function buildScopedPromptContext(
    string $actor_name,
    array $quests_as_giver,
    array $quests_as_contact,
    array $storyline_links,
    array $branch_context,
    array $received_information,
  ): string {
    $lines = ['=== ACTOR NARRATIVE CONTEXT (ROLE-SCOPED) ==='];
    $lines[] = 'Only use these facts as this actor would reasonably know them. Do not reveal hidden future beats.';
    $lines[] = 'Your established experiences and relationships take precedence over contradictory reports. Do not invent work, contacts, or item locations.';
    $lines[] = 'Completed tasks are history, not new offers. Remember the handoff without restarting it, awarding rewards again, or claiming the entire storyline is finished.';
    if ($received_information !== []) {
      $lines[] = '- You received these unattributed reports. They are claims, not verified facts or personal memories; keep them private unless you choose to share them:';
      foreach ($received_information as $report) {
        $lines[] = '  - ' . json_encode((string) $report['content'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      }
    }

    $offerable = array_values(array_filter($quests_as_giver, static function (array $quest): bool {
      $status = strtolower(trim((string) ($quest['status'] ?? '')));
      return in_array($status, ['lead', 'offered', 'available'], TRUE);
    }));
    $active_giver = array_values(array_filter($quests_as_giver, static function (array $quest): bool {
      return in_array(strtolower(trim((string) ($quest['status'] ?? ''))), ['active', 'ready_for_turn_in'], TRUE);
    }));

    if ($offerable !== []) {
      $lines[] = '- You can offer or discuss these current leads:';
      foreach (array_slice($offerable, 0, 3) as $quest) {
        $lines[] = '  - ' . $this->formatQuestLine($quest, FALSE);
      }
    }
    if ($active_giver !== []) {
      $lines[] = '- You can provide status nudges for these active assignments:';
      foreach (array_slice($active_giver, 0, 3) as $quest) {
        $lines[] = '  - ' . $this->formatQuestLine($quest, FALSE);
      }
    }

    if ($quests_as_contact !== []) {
      $lines[] = '- You are a contact in these objectives (share only contact-relevant guidance):';
      foreach (array_slice($quests_as_contact, 0, 3) as $quest) {
        $lines[] = '  - ' . $this->formatQuestLine($quest, TRUE);
      }

    }

    $completed_giver = array_values(array_filter($quests_as_giver, static fn(array $quest): bool => ($quest['status'] ?? '') === 'completed'));
    if ($completed_giver !== []) {
      $lines[] = '- You remember these completed assignments (history only):';
      foreach (array_slice($completed_giver, 0, 3) as $quest) {
        $lines[] = '  - ' . $this->formatQuestLine($quest, FALSE);
      }
    }

    if ($storyline_links !== []) {
      $lines[] = '- Storyline role links (high-level only):';
      foreach (array_slice($storyline_links, 0, 3) as $link) {
        $role = trim((string) ($link['contact_role'] ?? 'contact'));
        $name = trim((string) ($link['name'] ?? $link['storyline_id'] ?? ''));
        $status = trim((string) ($link['status'] ?? ''));
        $clause = '- [' . ($role !== '' ? $role : 'contact') . '] ' . ($name !== '' ? $name : 'Storyline');
        if ($status !== '') {
          $clause .= ' (status: ' . $status . ')';
        }
        $lines[] = '  ' . $clause;
      }
      foreach ($storyline_links as $link) {
        if (empty($link['additional_attributes'])) {
          continue;
        }
        $lines[] = '  - Story-specific additions from ' . (string) $link['name']
          . ' (do not replace established actor facts): '
          . json_encode($link['additional_attributes'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      }
    }

    if ($branch_context !== []) {
      $lines[] = '- Resolved storyline consequences this actor knows and must portray:';
      foreach (array_slice($branch_context, 0, 3) as $storyline) {
        $storyline_name = trim((string) ($storyline['name'] ?? $storyline['storyline_id'] ?? 'Storyline'));
        foreach (array_slice((array) ($storyline['resolved_choices'] ?? []), 0, 3) as $choice) {
          if (!is_array($choice)) {
            continue;
          }
          foreach (array_values(array_filter((array) ($choice['effects']['actors'] ?? []), 'is_array')) as $effect) {
            $reaction = trim((string) ($effect['reaction'] ?? ''));
            $consequence = trim((string) ($effect['effect'] ?? ''));
            $detail = trim(implode(' ', array_filter([$reaction, $consequence])));
            if ($detail !== '') {
              $lines[] = '  - ' . $storyline_name . ': ' . $detail;
            }
          }
        }
        foreach ((array) ($storyline['actor_state'] ?? []) as $state) {
          if (is_array($state) && $state !== []) {
            $lines[] = '  - ' . $storyline_name . ' current state: '
              . json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
          }
        }
      }
    }

    if (
      $offerable === []
      && $active_giver === []
      && $completed_giver === []
      && $quests_as_contact === []
      && $storyline_links === []
      && $branch_context === []
      && $received_information === []
    ) {
      $lines[] = '- No linked quest/storyline obligations are currently known for ' . $actor_name . '.';
    }

    $lines[] = 'Never reveal unrevealed outcomes, hidden future objectives, or GM-only storyline internals.';
    return implode("\n", $lines);
  }

  /**
   * Format one quest line for prompt consumption.
   */
  protected function formatQuestLine(array $quest, bool $include_contact_objective): string {
    $name = trim((string) ($quest['quest_name'] ?? $quest['quest_id'] ?? 'Quest'));
    $status = trim((string) ($quest['status'] ?? ''));
    $phase = max(1, (int) ($quest['current_phase'] ?? 1));
    $line = $name . ' (internal topic summary — describe naturally in your own words without reciting this label verbatim; status: ' . ($status !== '' ? $status : 'unknown') . ', phase: ' . $phase . ')';
    if ($include_contact_objective) {
      $matched = array_values(array_filter((array) ($quest['matched_objectives'] ?? []), 'is_array'));
      foreach (array_slice($matched, 0, 3) as $contact) {
        $objective = trim((string) ($contact['description'] ?? ''));
        if ($objective !== '') {
          $line .= '; contact scope: ' . $objective;
        }
        $next_step = trim((string) ($contact['next_step'] ?? ''));
        if ($next_step !== '' && empty($contact['completed'])) {
          $line .= '; contact next step: ' . $next_step;
        }
      }
    }
    elseif (trim((string) ($quest['quest_description'] ?? '')) !== '') {
      $line .= '; assignment: ' . trim($quest['quest_description']);
    }
    return $line;
  }

  /**
   * Get first schema field that exists on table.
   */
  protected function firstExistingField(string $table, array $candidates): ?string {
    foreach ($candidates as $candidate) {
      if ($this->tableFieldExists($table, (string) $candidate)) {
        return (string) $candidate;
      }
    }
    return NULL;
  }

  /**
   * Cached table field existence checks.
   */
  protected function tableFieldExists(string $table, string $field): bool {
    $key = $table . ':' . $field;
    if (array_key_exists($key, $this->schemaFieldCache)) {
      return (bool) $this->schemaFieldCache[$key];
    }
    $exists = $this->database->schema()->tableExists($table) && $this->database->schema()->fieldExists($table, $field);
    $this->schemaFieldCache[$key] = $exists;
    return $exists;
  }

}
