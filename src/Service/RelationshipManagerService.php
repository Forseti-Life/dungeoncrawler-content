<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Manages default library relationships and campaign runtime relationship state.
 */
class RelationshipManagerService {

  protected Connection $database;
  protected LoggerInterface $logger;
  protected CampaignStateService $campaignStateService;
  protected ?StorylineManagerService $storylineManager;

  public function __construct(
    Connection $database,
    LoggerChannelFactoryInterface $logger_factory,
    CampaignStateService $campaign_state_service,
    ?StorylineManagerService $storyline_manager = NULL
  ) {
    $this->database = $database;
    $this->logger = $logger_factory->get('dungeoncrawler_content');
    $this->campaignStateService = $campaign_state_service;
    $this->storylineManager = $storyline_manager;
  }

  /**
   * Returns whether relationship storage is installed.
   */
  public function isRelationshipStorageReady(): bool {
    return $this->database->schema()->tableExists(
      'dungeoncrawler_content_relationships'
    );
  }

  /**
   * Seeds campaign runtime relationships from library defaults.
   */
  public function seedLibraryRelationships(int $campaign_id): int {
    return 0;
  }

  /**
   * Seeds storyline-specific runtime relationships from normalized contacts.
   */
  public function seedStorylineContacts(int $campaign_id, array $storyline, array $context = []): array {
    $attaching = trim((string) ($context['attachment_plan_id'] ?? '')) !== '';
    if ($attaching && !$this->database->inTransaction()) {
      throw new \LogicException('Storyline attachment relationships require an active transaction.');
    }
    if (!$this->isRelationshipStorageReady()) {
      if ($attaching) {
        throw new \RuntimeException('Storyline attachment relationship storage is not installed.');
      }
      return [];
    }

    $storyline_id = (string) ($storyline['storyline_id'] ?? '');
    $storyline_data = $storyline['storyline_data'] ?? [];
    if (!is_array($storyline_data)) {
      $storyline_data = $this->decodeJsonColumn($storyline['storyline_data'] ?? NULL);
    }

    if ($storyline_id === '' || !is_array($storyline_data)) {
      return [];
    }

    $template_id = (string) ($storyline['template_id'] ?? ($storyline_data['metadata']['template_id'] ?? ''));
    $contacts = array_values(is_array($storyline_data['contacts'] ?? NULL) ? $storyline_data['contacts'] : []);
    $seeded = [];

    foreach ($contacts as $contact) {
      if (!is_array($contact)) {
        continue;
      }

      $role = $this->normalizeIdentifier((string) ($contact['role'] ?? 'contact'));
      $entity_type = $this->normalizeIdentifier((string) ($contact['entity_type'] ?? ''));
      $entity_id = trim((string) ($contact['entity_id'] ?? ''));
      if ($entity_type === '' || $entity_id === '') {
        continue;
      }
      if (!in_array($entity_type, ['campaign_npc', 'npc_template'], TRUE)) {
        throw new \RuntimeException(sprintf(
          'Storyline contact "%s" must use entity_type campaign_npc or npc_template before runtime seeding.',
          $entity_id
        ));
      }
      $entity_type = 'campaign_npc';

      $runtime_entity_id = trim((string) ($contact['runtime_entity_id'] ?? ''));
      if ($runtime_entity_id === '') {
        $runtime_entity_id = $this->normalizeNpcInstanceId($entity_id);
      }
      if ($runtime_entity_id === '') {
        throw new \RuntimeException(sprintf(
          'Storyline contact "%s" is missing a runtime_entity_id for runtime seeding.',
          $entity_id
        ));
      }

      $contact_state = is_array($contact['relationship_state'] ?? NULL) ? $contact['relationship_state'] : [];
      $contact_state += [
        'storyline_id' => $storyline_id,
        'storyline_template_id' => $template_id,
        'contact_role' => $role,
        'contact_display_name' => (string) ($contact['display_name'] ?? ''),
        'notes' => (string) ($contact['notes'] ?? ''),
        'source_entity_id' => $entity_id,
        'runtime_entity_id' => $runtime_entity_id,
        'source_scope' => 'storyline_contact',
      ];

      $this->upsertCampaignRelationship($campaign_id, [
        'source_type' => 'storyline',
        'source_id' => $storyline_id,
        'target_type' => $entity_type,
        'target_id' => $runtime_entity_id,
        'relationship_type' => $role !== '' ? $role : 'contact',
        'attitude' => (string) ($contact['attitude'] ?? 'indifferent'),
        'status' => (string) ($contact['availability'] ?? 'available'),
        'relationship_state' => $contact_state,
      ], TRUE);

      if ($role === 'broker') {
        $this->upsertCampaignRelationship($campaign_id, [
          'source_type' => $entity_type,
          'source_id' => $runtime_entity_id,
          'target_type' => 'storyline',
          'target_id' => $storyline_id,
          'relationship_type' => 'broker',
          'attitude' => (string) ($contact['attitude'] ?? 'friendly'),
          'status' => (string) ($contact['availability'] ?? 'available'),
          'relationship_state' => $contact_state + [
            'campaign_character_id' => (int) ($context['default_broker_campaign_character_id'] ?? 0),
          ],
        ], TRUE);
      }

      foreach (array_values(is_array($contact['introduces_to'] ?? NULL) ? $contact['introduces_to'] : []) as $introduction) {
        if (!is_array($introduction)) {
          continue;
        }

        $target_type = $this->normalizeIdentifier((string) ($introduction['entity_type'] ?? ''));
        $target_id = trim((string) ($introduction['entity_id'] ?? ''));
        if ($target_type === '' || $target_id === '') {
          continue;
        }
        if (!in_array($target_type, ['campaign_npc', 'npc_template'], TRUE)) {
          throw new \RuntimeException(sprintf(
            'Storyline introduction "%s" must use entity_type campaign_npc or npc_template before runtime seeding.',
            $target_id
          ));
        }
        $target_type = 'campaign_npc';

        $runtime_target_id = trim((string) ($introduction['runtime_entity_id'] ?? ''));
        if ($runtime_target_id === '') {
          $runtime_target_id = $this->normalizeNpcInstanceId($target_id);
        }
        if ($runtime_target_id === '') {
          throw new \RuntimeException(sprintf(
            'Storyline introduction "%s" is missing a runtime_entity_id for runtime seeding.',
            $target_id
          ));
        }

        $intro_state = is_array($introduction['relationship_state'] ?? NULL) ? $introduction['relationship_state'] : [];
        $intro_state += [
          'storyline_id' => $storyline_id,
          'storyline_template_id' => $template_id,
          'source_scope' => 'storyline_introduction',
          'introduction_display_name' => (string) ($introduction['display_name'] ?? ''),
          'contact_display_name' => (string) ($contact['display_name'] ?? ''),
          'notes' => (string) ($introduction['notes'] ?? $contact['notes'] ?? ''),
          'source_entity_id' => $entity_id,
          'runtime_entity_id' => $runtime_target_id,
        ];

        $additions = NULL;
        if (($intro_state['authored_in'] ?? '') === 'storyline_actor_relationships') {
          if ($attaching) {
            $additions = array_filter([
              'bond' => $intro_state['bond'] ?? NULL,
              'notes' => $introduction['notes'] ?? NULL,
            ], static fn(mixed $value): bool => $value !== NULL && $value !== '');
          }
          foreach (['bond', 'notes'] as $field) {
            if (($intro_state[$field] ?? NULL) === NULL || $intro_state[$field] === '') {
              unset($intro_state[$field]);
            }
          }
        }
        $this->upsertCampaignRelationship($campaign_id, [
          'source_type' => $entity_type,
          'source_id' => $runtime_entity_id,
          'target_type' => $target_type,
          'target_id' => $runtime_target_id,
          'relationship_type' => (string) ($introduction['relationship_type'] ?? 'knows'),
          'attitude' => (string) ($introduction['attitude'] ?? $contact['attitude'] ?? 'indifferent'),
          'status' => (string) ($contact['availability'] ?? 'available'),
          'relationship_state' => $intro_state,
        ], TRUE, $additions);
      }

      $seeded[] = $contact;
    }

    return $seeded;
  }

  /**
   * Returns and persists tavern-brokered storyline contacts for a campaign.
   */
  public function refreshCampaignStorylineContacts(int $campaign_id, string $broker_entity_id = 'npc_tavern_keeper'): array {
    $this->ensureCampaignStorylineContactGraph($campaign_id);
    return $this->buildCampaignStorylineContacts(
      $campaign_id,
      $broker_entity_id
    );
  }

  /**
   * Returns tavern-brokered storyline contacts.
   */
  public function getCampaignStorylineContacts(int $campaign_id, string $broker_entity_id = 'npc_tavern_keeper'): array {
    if (!$this->isRelationshipStorageReady()) {
      return [];
    }

    return $this->refreshCampaignStorylineContacts($campaign_id, $broker_entity_id);
  }

  /**
   * Public wrapper for runtime relationship upserts.
   */
  public function upsertRuntimeRelationship(int $campaign_id, array $relationship): int {
    return $this->upsertCampaignRelationship($campaign_id, $relationship);
  }

  /**
   * Removes one explicitly identified runtime relationship.
   */
  public function removeRuntimeRelationship(
    int $campaign_id,
    string $relationship_id
  ): int {
    $relationship_id = trim($relationship_id);
    if ($campaign_id <= 0 || $relationship_id === '') {
      throw new \InvalidArgumentException(
        'Runtime relationship deletion requires campaign and relationship ids.'
      );
    }
    if (!$this->isRelationshipStorageReady()) {
      throw new \RuntimeException(
        'Runtime relationship storage is not installed.'
      );
    }
    return (int) $this->database->delete('dc_campaign_relationships')
      ->condition('campaign_id', $campaign_id)
      ->condition('relationship_id', $relationship_id)
      ->execute();
  }

  /**
   * Normalize a storyline NPC entity id into its campaign runtime instance id.
   */
  protected function normalizeNpcInstanceId(string $entity_id): string {
    $entity_id = trim($entity_id);
    if ($entity_id === '') {
      return '';
    }
    return str_starts_with($entity_id, 'npc_') ? $entity_id : 'npc_' . $entity_id;
  }

  /**
   * Ensures bundled storylines and their broker/contact graph exist for a campaign.
   */
  protected function ensureCampaignStorylineContactGraph(int $campaign_id): void {
    if ($campaign_id <= 0 || !$this->storylineManager) {
      return;
    }

    $storylines = $this->database->select('dc_campaign_storylines', 's')
      ->fields('s', ['storyline_id'])
      ->condition('campaign_id', $campaign_id)
      ->range(0, 50)
      ->execute()
      ->fetchAllAssoc('storyline_id');
    if ($storylines === []) {
      try {
        $instantiated = $this->storylineManager->ensureBundledCampaignStorylines($campaign_id, [
          'status' => 'available',
          'priority_base' => 100,
        ]);
        $this->logger->info('Campaign storyline graph bootstrap: campaign={campaign_id} instantiated_count={instantiated_count} instantiated_storylines={instantiated_storylines}', [
          'campaign_id' => $campaign_id,
          'instantiated_count' => count($instantiated),
          'instantiated_storylines' => implode(', ', array_values(array_filter(array_map(static function (array $storyline): string {
            return (string) ($storyline['storyline_id'] ?? $storyline['template_id'] ?? '');
          }, $instantiated)))),
        ]);
      }
      catch (\Throwable $e) {
        throw new \RuntimeException(sprintf(
          'Campaign storyline graph bootstrap contract violation for campaign %d: %s',
          $campaign_id,
          $e->getMessage()
        ), 0, $e);
      }

      $storylines = $this->database->select('dc_campaign_storylines', 's')
        ->fields('s', ['storyline_id'])
        ->condition('campaign_id', $campaign_id)
        ->range(0, 50)
        ->execute()
        ->fetchAllAssoc('storyline_id');
      if ($storylines === []) {
        throw new \RuntimeException(sprintf(
          'Campaign storyline graph bootstrap contract violation: campaign %d has no storylines after bundled bootstrap.',
          $campaign_id
        ));
      }
    }

    $this->seedLibraryRelationships($campaign_id);
    foreach (array_keys($storylines) as $storyline_id) {
      $storyline = $this->storylineManager->getCampaignStoryline($campaign_id, (string) $storyline_id, TRUE);
      if (is_array($storyline) && $storyline !== []) {
        $this->seedStorylineContacts($campaign_id, $storyline);
      }
    }
  }

  /**
   * Lists outgoing runtime relationships for one entity.
   */
  public function listEntityRelationships(int $campaign_id, string $source_type, string $source_id): array {
    if (!$this->isRelationshipStorageReady()) {
      return [];
    }

    $rows = $this->database->select('dungeoncrawler_content_relationships', 'r')
      ->fields('r')
      ->condition('source_type', $source_type)
      ->condition('source_id', $source_id)
      ->orderBy('relationship_type', 'ASC')
      ->orderBy('target_type', 'ASC')
      ->orderBy('target_id', 'ASC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    return $this->overlayCampaignRelationships(
      $campaign_id,
      array_map(
        fn(array $row): array => $this->canonicalRelationshipRow(
          $row,
          $campaign_id
        ),
        $rows
      ),
      'source_type',
      $source_type,
      'source_id',
      $source_id
    );
  }

  /**
   * Lists incoming runtime relationships for one entity.
   */
  public function listIncomingEntityRelationships(int $campaign_id, string $target_type, string $target_id): array {
    if (!$this->isRelationshipStorageReady()) {
      return [];
    }

    $rows = $this->database->select('dungeoncrawler_content_relationships', 'r')
      ->fields('r')
      ->condition('target_type', $target_type)
      ->condition('target_id', $target_id)
      ->orderBy('relationship_type', 'ASC')
      ->orderBy('source_type', 'ASC')
      ->orderBy('source_id', 'ASC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    return $this->overlayCampaignRelationships(
      $campaign_id,
      array_map(
        fn(array $row): array => $this->canonicalRelationshipRow(
          $row,
          $campaign_id
        ),
        $rows
      ),
      'target_type',
      $target_type,
      'target_id',
      $target_id
    );
  }

  /**
   * Creates or updates one campaign relationship edge.
   */
  protected function upsertCampaignRelationship(int $campaign_id, array $relationship, bool $insert_only = FALSE, ?array $additions = NULL): int {
    if ($insert_only) {
      return 0;
    }
    $source_type = $this->normalizeIdentifier((string) (
      $relationship['source_type'] ?? ''
    ));
    $source_id = trim((string) ($relationship['source_id'] ?? ''));
    $target_type = $this->normalizeIdentifier((string) (
      $relationship['target_type'] ?? ''
    ));
    $target_id = trim((string) ($relationship['target_id'] ?? ''));
    $relationship_type = $this->normalizeIdentifier((string) (
      $relationship['relationship_type'] ?? 'knows'
    ));
    if ($campaign_id <= 0
      || $source_type === ''
      || $source_id === ''
      || $target_type === ''
      || $target_id === '') {
      return 0;
    }
    $relationship_id = trim((string) (
      $relationship['relationship_id'] ?? ''
    ));
    if ($relationship_id === '') {
      $relationship_id = $this->composeRelationshipId(
        $source_type,
        $source_id,
        $relationship_type,
        $target_type,
        $target_id
      );
    }
    $canonical = $this->database
      ->select('dungeoncrawler_content_relationships', 'r')
      ->fields('r')
      ->condition('relationship_id', $relationship_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    $existing = $this->database
      ->select('dc_campaign_relationships', 'r')
      ->fields('r')
      ->condition('campaign_id', $campaign_id)
      ->condition('relationship_id', $relationship_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    $base = is_array($canonical)
      ? $this->canonicalRelationshipRow($canonical, $campaign_id)
      : [];
    $baseline = $base;
    if (is_array($existing)) {
      $existing_state = $this->decodeJsonColumn(
        $existing['relationship_state'] ?? NULL
      );
      $baseline = array_replace($baseline, $existing, [
        'relationship_state' => $existing_state,
      ]);
    }
    $state = is_array($relationship['relationship_state'] ?? NULL)
      ? $relationship['relationship_state']
      : [];
    $desired = array_replace($baseline, [
      'campaign_id' => $campaign_id,
      'relationship_id' => $relationship_id,
      'default_relationship_id' => is_array($canonical)
        ? $relationship_id
        : NULL,
      'source_type' => $source_type,
      'source_id' => $source_id,
      'target_type' => $target_type,
      'target_id' => $target_id,
      'relationship_type' => $relationship_type,
      'attitude' => $this->normalizeAttitude((string) (
        $relationship['attitude']
        ?? $baseline['attitude']
        ?? 'indifferent'
      )),
      'status' => trim((string) (
        $relationship['status']
        ?? $baseline['status']
        ?? 'known'
      )) ?: 'known',
      'relationship_state' => $state !== []
        ? array_replace(
          is_array($baseline['relationship_state'] ?? NULL)
            ? $baseline['relationship_state']
            : [],
          $state
        )
        : (is_array($baseline['relationship_state'] ?? NULL)
          ? $baseline['relationship_state']
          : []),
      'updated_at' => time(),
    ]);
    if (is_array($canonical) && $this->matchesCanonicalRelationship(
      $desired,
      $base
    )) {
      if (is_array($existing)) {
        $this->database->delete('dc_campaign_relationships')
          ->condition('id', (int) $existing['id'])
          ->execute();
      }
      return 0;
    }

    $fields = [
      'campaign_id' => $campaign_id,
      'relationship_id' => $relationship_id,
      'default_relationship_id' => $desired[
        'default_relationship_id'
      ],
      'source_type' => $source_type,
      'source_id' => $source_id,
      'target_type' => $target_type,
      'target_id' => $target_id,
      'relationship_type' => $relationship_type,
      'attitude' => $desired['attitude'],
      'status' => $desired['status'],
      'relationship_state' => json_encode(
        $desired['relationship_state'],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
      ),
      'updated_at' => (int) $desired['updated_at'],
    ];
    if (is_array($existing)) {
      $this->database->update('dc_campaign_relationships')
        ->fields($fields)
        ->condition('id', (int) $existing['id'])
        ->execute();
      return 0;
    }
    $fields['created_at'] = time();
    $this->database->insert('dc_campaign_relationships')
      ->fields($fields)
      ->execute();
    return 1;
  }

  private function canonicalRelationshipRow(
    array $row,
    int $campaign_id
  ): array {
    $row['campaign_id'] = $campaign_id;
    $row['default_relationship_id'] = (string) (
      $row['relationship_id'] ?? ''
    );
    $row['relationship_state'] = $this->decodeJsonColumn(
      $row['relationship_data'] ?? NULL
    );
    $row['created_at'] = (int) ($row['created'] ?? 0);
    $row['updated_at'] = (int) ($row['updated'] ?? 0);
    unset($row['relationship_data'], $row['created'], $row['updated']);
    return $row;
  }

  /**
   * Overlay campaign-specific changes on canonical relationship rows.
   *
   * @param array<int,array<string,mixed>> $canonical_rows
   *
   * @return array<int,array<string,mixed>>
   */
  private function overlayCampaignRelationships(
    int $campaign_id,
    array $canonical_rows,
    string $entity_type_field,
    string $entity_type,
    string $entity_id_field,
    string $entity_id
  ): array {
    $merged = [];
    foreach ($canonical_rows as $row) {
      $merged[(string) $row['relationship_id']] = $row;
    }
    if (!$this->database->schema()->tableExists(
      'dc_campaign_relationships'
    )) {
      return array_values($merged);
    }
    $overrides = $this->database
      ->select('dc_campaign_relationships', 'r')
      ->fields('r')
      ->condition('campaign_id', $campaign_id)
      ->condition($entity_type_field, $entity_type)
      ->condition($entity_id_field, $entity_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($overrides as $override) {
      $override['relationship_state'] = $this->decodeJsonColumn(
        $override['relationship_state'] ?? NULL
      );
      $canonical_id = trim((string) (
        $override['default_relationship_id']
        ?? $override['relationship_id']
        ?? ''
      ));
      $merged[$canonical_id] = $override;
    }
    usort($merged, static function (array $left, array $right): int {
      return [
        (string) ($left['relationship_type'] ?? ''),
        (string) ($left['target_type'] ?? ''),
        (string) ($left['target_id'] ?? ''),
      ] <=> [
        (string) ($right['relationship_type'] ?? ''),
        (string) ($right['target_type'] ?? ''),
        (string) ($right['target_id'] ?? ''),
      ];
    });
    return array_values($merged);
  }

  private function matchesCanonicalRelationship(
    array $campaign,
    array $canonical
  ): bool {
    foreach ([
      'source_type',
      'source_id',
      'target_type',
      'target_id',
      'relationship_type',
      'attitude',
      'status',
      'relationship_state',
    ] as $field) {
      if (($campaign[$field] ?? NULL) !== ($canonical[$field] ?? NULL)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Builds the current tavern-facing storyline contact summary.
   */
  protected function buildCampaignStorylineContacts(int $campaign_id, string $broker_entity_id): array {
    if (!$this->isRelationshipStorageReady()) {
      return [];
    }

    $broker_rows = array_values(array_filter(
      $this->listEntityRelationships(
        $campaign_id,
        'campaign_npc',
        $broker_entity_id
      ),
      static fn(array $row): bool =>
        (string) ($row['relationship_type'] ?? '') === 'broker'
        && (string) ($row['target_type'] ?? '') === 'storyline'
    ));

    $knowledge_rows = $this->listEntityRelationships($campaign_id, 'campaign_npc', $broker_entity_id);
    $knowledge_map = [];
    foreach ($knowledge_rows as $row) {
      $key = implode(':', [
        (string) ($row['relationship_type'] ?? ''),
        (string) ($row['target_type'] ?? ''),
        (string) ($row['target_id'] ?? ''),
      ]);
      $knowledge_map[$key] = $row;
    }

    $items = [];
    foreach ($broker_rows as $row) {
      $storyline_id = (string) ($row['target_id'] ?? '');
      if ($storyline_id === '') {
        continue;
      }

      $storyline = $this->database->select('dc_campaign_storylines', 's')
        ->fields('s', ['storyline_id', 'template_id', 'name', 'status', 'priority', 'storyline_data'])
        ->condition('campaign_id', $campaign_id)
        ->condition('storyline_id', $storyline_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();

      if (!$storyline) {
        continue;
      }

      $storyline_data = $this->decodeJsonColumn($storyline['storyline_data'] ?? NULL);
      $contacts = array_values(is_array($storyline_data['contacts'] ?? NULL) ? $storyline_data['contacts'] : []);
      $broker_contact = $this->findContactByRole($contacts, 'broker');
      $quest_giver = $this->findContactByRole($contacts, 'quest_giver');
      $quest_giver_relationship = NULL;
      $lead_location = $this->buildStorylineLeadLocation($storyline_data, $quest_giver);

      if ($quest_giver) {
        $key = implode(':', ['knows', (string) ($quest_giver['entity_type'] ?? ''), (string) ($quest_giver['entity_id'] ?? '')]);
        $quest_giver_relationship = $knowledge_map[$key] ?? NULL;
      }

      $row_state = $this->decodeJsonColumn($row['relationship_state'] ?? NULL);
      $items[] = [
        'storyline_id' => $storyline_id,
        'template_id' => (string) ($storyline['template_id'] ?? ''),
        'name' => (string) ($storyline['name'] ?? ''),
        'synopsis' => (string) ($storyline_data['metadata']['synopsis'] ?? $storyline_data['synopsis'] ?? ''),
        'status' => (string) ($storyline['status'] ?? 'available'),
        'priority' => (int) ($storyline['priority'] ?? 0),
        'lead_location' => $lead_location,
        'broker' => [
          'entity_type' => (string) ($broker_contact['entity_type'] ?? 'campaign_npc'),
          'entity_id' => (string) ($broker_contact['entity_id'] ?? $broker_entity_id),
          'display_name' => (string) ($broker_contact['display_name'] ?? 'Eldric'),
          'attitude' => (string) ($row['attitude'] ?? $broker_contact['attitude'] ?? 'friendly'),
          'notes' => (string) ($broker_contact['notes'] ?? ''),
          'relationship_state' => $row_state,
        ],
        'quest_giver' => $quest_giver ? [
          'entity_type' => (string) ($quest_giver['entity_type'] ?? ''),
          'entity_id' => (string) ($quest_giver['entity_id'] ?? ''),
          'display_name' => (string) ($quest_giver['display_name'] ?? ''),
          'attitude' => (string) ($quest_giver_relationship['attitude'] ?? $quest_giver['attitude'] ?? 'indifferent'),
          'notes' => (string) ($quest_giver['notes'] ?? ''),
          'relationship_state' => is_array($quest_giver_relationship['relationship_state'] ?? NULL) ? $quest_giver_relationship['relationship_state'] : [],
        ] : NULL,
        'contacts' => $contacts,
      ];
    }

    usort($items, static function (array $a, array $b): int {
      return ((int) ($b['priority'] ?? 0)) <=> ((int) ($a['priority'] ?? 0));
    });

    return $items;
  }

  /**
   * Builds tavern-brokered storyline contacts from the canonical library.
   */
  protected function buildCanonicalStorylineContacts(string $broker_entity_id): array {
    if (!$this->storylineManager) {
      return [];
    }

    $templates = $this->storylineManager->listTemplates();
    if ($templates === []) {
      return [];
    }

    $items = [];
    $priority_base = 100;
    foreach (array_values($templates) as $index => $template) {
      $template_id = (string) ($template['template_id'] ?? '');
      $storyline_data = is_array($template['template_data'] ?? NULL) ? $template['template_data'] : [];
      if ($template_id === '' || $storyline_data === []) {
        continue;
      }

      $contacts = array_values(is_array($storyline_data['contacts'] ?? NULL) ? $storyline_data['contacts'] : []);
      $broker_contact = $this->findContactByRole($contacts, 'broker');
      if (!$broker_contact || (string) ($broker_contact['entity_id'] ?? '') !== $broker_entity_id) {
        continue;
      }

      $quest_giver = $this->findContactByRole($contacts, 'quest_giver');
      $items[] = [
        'storyline_id' => $template_id,
        'template_id' => $template_id,
        'name' => (string) ($template['name'] ?? $storyline_data['name'] ?? $template_id),
        'synopsis' => (string) ($template['synopsis'] ?? $storyline_data['metadata']['synopsis'] ?? $storyline_data['synopsis'] ?? ''),
        'status' => 'available',
        'priority' => $priority_base - $index,
        'lead_location' => $this->buildStorylineLeadLocation($storyline_data, $quest_giver),
        'broker' => [
          'entity_type' => (string) ($broker_contact['entity_type'] ?? 'campaign_npc'),
          'entity_id' => (string) ($broker_contact['entity_id'] ?? $broker_entity_id),
          'display_name' => (string) ($broker_contact['display_name'] ?? 'Eldric'),
          'attitude' => (string) ($broker_contact['attitude'] ?? 'friendly'),
          'notes' => (string) ($broker_contact['notes'] ?? ''),
          'relationship_state' => is_array($broker_contact['relationship_state'] ?? NULL) ? $broker_contact['relationship_state'] : [],
        ],
        'quest_giver' => $quest_giver ? [
          'entity_type' => (string) ($quest_giver['entity_type'] ?? ''),
          'entity_id' => (string) ($quest_giver['entity_id'] ?? ''),
          'display_name' => (string) ($quest_giver['display_name'] ?? ''),
          'attitude' => (string) ($quest_giver['attitude'] ?? 'friendly'),
          'notes' => (string) ($quest_giver['notes'] ?? ''),
          'relationship_state' => is_array($quest_giver['relationship_state'] ?? NULL) ? $quest_giver['relationship_state'] : [],
        ] : NULL,
        'contacts' => $contacts,
      ];
    }

    usort($items, static function (array $a, array $b): int {
      return ((int) ($b['priority'] ?? 0)) <=> ((int) ($a['priority'] ?? 0));
    });

    return $items;
  }

  /**
   * Builds the authored starting-location summary for a storyline.
   */
  protected function buildStorylineLeadLocation(array $storyline_data, ?array $quest_giver): array {
    $attachment = is_array($storyline_data['metadata']['campaign_attachment'] ?? NULL)
      ? $storyline_data['metadata']['campaign_attachment']
      : [];
    $hook_room_id = trim((string) ($attachment['storyline_hook_room_id'] ?? ''));
    if ($hook_room_id !== '') {
      return [
        'location_id' => $hook_room_id,
        'chapter_id' => '',
        'chapter_name' => '',
        'scene_id' => '',
        'scene_name' => '',
        'label' => $this->humanizeIdentifier($hook_room_id),
        'notes' => 'Authored storyline hook location.',
      ];
    }

    $chapter_map = [];
    foreach (array_values(is_array($storyline_data['chapters'] ?? NULL) ? $storyline_data['chapters'] : []) as $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      $chapter_id = (string) ($chapter['chapter_id'] ?? '');
      if ($chapter_id === '') {
        continue;
      }
      $chapter_map[$chapter_id] = $chapter;
    }

    $asset_references = array_values(is_array($storyline_data['asset_references'] ?? NULL) ? $storyline_data['asset_references'] : []);
    $lead_asset = NULL;
    $quest_giver_id = (string) ($quest_giver['entity_id'] ?? '');
    foreach ($asset_references as $asset) {
      if (!is_array($asset)) {
        continue;
      }
      if ($quest_giver_id !== '' && (string) ($asset['asset_id'] ?? '') === $quest_giver_id) {
        $lead_asset = $asset;
        break;
      }
      if ($lead_asset === NULL && (string) ($asset['asset_role'] ?? '') === 'quest-giver') {
        $lead_asset = $asset;
      }
    }

    $chapter_id = (string) ($lead_asset['chapter_id'] ?? '');
    $scene_id = (string) ($lead_asset['scene_id'] ?? '');
    $chapter = $chapter_id !== '' ? ($chapter_map[$chapter_id] ?? NULL) : NULL;
    $scene = NULL;
    if (is_array($chapter)) {
      foreach (array_values(is_array($chapter['scenes'] ?? NULL) ? $chapter['scenes'] : []) as $candidate) {
        if (is_array($candidate) && (string) ($candidate['scene_id'] ?? '') === $scene_id) {
          $scene = $candidate;
          break;
        }
      }
    }

    $chapter_name = trim((string) ($chapter['name'] ?? ''));
    $scene_name = trim((string) ($scene['name'] ?? ''));
    $location_label = $chapter_name !== '' ? $chapter_name : $scene_name;
    if ($location_label === '' && $lead_asset !== NULL) {
      $location_label = $this->humanizeIdentifier((string) ($lead_asset['asset_id'] ?? ''));
    }

    return [
      'location_id' => '',
      'chapter_id' => $chapter_id,
      'chapter_name' => $chapter_name,
      'scene_id' => $scene_id,
      'scene_name' => $scene_name,
      'label' => $location_label,
      'notes' => trim((string) ($lead_asset['notes'] ?? $scene['summary'] ?? $chapter['summary'] ?? '')),
    ];
  }

  /**
   * Finds the first contact matching a role.
   */
  protected function findContactByRole(array $contacts, string $role): ?array {
    foreach ($contacts as $contact) {
      if (is_array($contact) && (string) ($contact['role'] ?? '') === $role) {
        return $contact;
      }
    }

    return NULL;
  }

  /**
   * Decodes JSON relationship metadata.
   */
  protected function decodeJsonColumn(mixed $value): array {
    if (!is_string($value) || trim($value) === '') {
      return [];
    }

    $decoded = json_decode($value, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * Builds a deterministic relationship id.
   */
  protected function composeRelationshipId(string $source_type, string $source_id, string $relationship_type, string $target_type, string $target_id): string {
    return implode('--', [
      $this->normalizeIdentifier($source_type),
      $this->normalizeIdentifier($source_id),
      $this->normalizeIdentifier($relationship_type),
      $this->normalizeIdentifier($target_type),
      $this->normalizeIdentifier($target_id),
    ]);
  }

  /**
   * Normalizes identifier fragments.
   */
  protected function normalizeIdentifier(string $value): string {
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9_-]+/', '-', $value) ?? '';
    return trim($value, '-_');
  }

  /**
   * Normalizes runtime attitude values.
   */
  protected function normalizeAttitude(string $attitude): string {
    $attitude = strtolower(trim($attitude));
    $valid = ['helpful', 'friendly', 'indifferent', 'unfriendly', 'hostile'];
    return in_array($attitude, $valid, TRUE) ? $attitude : 'indifferent';
  }

  /**
   * Converts stable identifiers into readable labels.
   */
  protected function humanizeIdentifier(string $value): string {
    $value = trim($value);
    if ($value === '') {
      return '';
    }

    $value = str_replace(['_', '-'], ' ', $value);
    $value = preg_replace('/\s+/', ' ', $value) ?? $value;
    return ucwords(trim($value));
  }

}
