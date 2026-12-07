<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Central lifecycle authority for storyline-owned campaign quest transitions.
 */
class StorylineQuestLifecycleService {

  protected LoggerInterface $logger;

  public function __construct(
    protected Connection $database,
    protected LockBackendInterface $lock,
    protected QuestTrackerService $questTracker,
    LoggerChannelFactoryInterface $logger_factory,
  ) {
    $this->logger = $logger_factory->get('dungeoncrawler_content');
  }

  /**
   * Ensure exactly one open offered/active row exists for a template.
   *
   * @param callable():array<string,mixed> $quest_data_factory
   *   Factory that builds an insert payload for dc_campaign_quests.
   *
   * @return bool
   *   TRUE when a new quest row was inserted; FALSE when one already existed.
   */
  public function ensureOfferedQuestFromTemplate(
    int $campaign_id,
    string $template_id,
    callable $quest_data_factory,
    ?int $character_id = NULL,
    ?int $party_id = NULL,
    ?string $template_version = NULL,
    ?string $storyline_id = NULL,
  ): bool {
    $normalized_template_id = trim($template_id);
    if ($campaign_id <= 0 || $normalized_template_id === '') {
      throw new \RuntimeException('Quest lifecycle ensureOfferedQuestFromTemplate requires campaign_id and template_id.');
    }

    return $this->withTemplateLock($campaign_id, $normalized_template_id, function () use ($campaign_id, $normalized_template_id, $quest_data_factory, $character_id, $party_id, $template_version, $storyline_id): bool {
      if ($this->hasCompletedQuestForTemplate($campaign_id, $normalized_template_id, $template_version, $storyline_id)) {
        $this->logger->info('Quest template {template_id} already completed in campaign {campaign_id}; suppressing re-offer.', [
          'template_id' => $normalized_template_id,
          'campaign_id' => $campaign_id,
        ]);
        return FALSE;
      }

      if ($this->promoteLeadRowsAndDetectTemplatePresence($campaign_id, $normalized_template_id, $template_version, $storyline_id)) {
        $existing = $this->loadQuestByTemplate($campaign_id, $normalized_template_id, $template_version, $storyline_id);
        if (($character_id !== NULL && $character_id > 0) || ($party_id !== NULL && $party_id > 0)) {
          $existing_quest_id = trim((string) ($existing['quest_id'] ?? ''));
          if ($existing_quest_id !== '') {
            if (!$this->startOfferedQuest($campaign_id, $existing_quest_id, $character_id, $party_id)) {
              throw new \RuntimeException(sprintf(
                'Quest lifecycle failed to reconcile active progress for existing quest %s in campaign %d template %s.',
                $existing_quest_id,
                $campaign_id,
                $normalized_template_id
              ));
            }
          }
        }
        return FALSE;
      }

      $quest_data = $quest_data_factory();
      if (!is_array($quest_data) || $quest_data === []) {
        throw new \RuntimeException(sprintf(
          'Quest lifecycle insert payload missing for campaign %d template %s.',
          $campaign_id,
          $normalized_template_id
        ));
      }

      if ($storyline_id !== NULL) {
        $quest_data['storyline_id'] = $storyline_id;
      }
      if (trim((string) ($quest_data['source_template_id'] ?? '')) === '') {
        $quest_data['source_template_id'] = $normalized_template_id;
      }
      if (trim((string) ($quest_data['status'] ?? '')) === '') {
        $quest_data['status'] = 'offered';
      }
      if ($this->hasQuestLogEntryForTemplate($campaign_id, (string) $quest_data['source_template_id'], $template_version, $storyline_id)) {
        $this->logger->info('Quest template {template_id} already exists in campaign {campaign_id} quest log; suppressing duplicate insert.', [
          'template_id' => (string) $quest_data['source_template_id'],
          'campaign_id' => $campaign_id,
        ]);
        return FALSE;
      }

      (new CampaignQuestStorage($this->database))->insertQuest($quest_data);

      $quest_id = trim((string) ($quest_data['quest_id'] ?? ''));
      if ($quest_id === '') {
        throw new \RuntimeException(sprintf(
          'Quest lifecycle insert payload missing quest_id for campaign %d template %s.',
          $campaign_id,
          $normalized_template_id
        ));
      }

      // Auto-start only when an explicit quest scope is provided.
      // Brokered leads surfaced from dialogue without a character/party must stay
      // in offered state so they appear in the journal as leads with next steps.
      if (($character_id !== NULL && $character_id > 0) || ($party_id !== NULL && $party_id > 0)) {
        if (!$this->startOfferedQuest($campaign_id, $quest_id, $character_id, $party_id)) {
          throw new \RuntimeException(sprintf(
            'Quest lifecycle failed to auto-start offered quest %s for campaign %d template %s.',
            $quest_id,
            $campaign_id,
            $normalized_template_id
          ));
        }
      }
      return TRUE;
    });
  }

  /**
   * Check whether a template has already been completed in this campaign.
   */
  public function hasCompletedQuestForTemplate(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
    $normalized_template_id = trim($template_id);
    if ($campaign_id <= 0 || $normalized_template_id === '') {
      return FALSE;
    }

    $query = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('campaign_id', $campaign_id)
      ->condition('source_template_id', $normalized_template_id);
    $completed = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $found = FALSE;
    foreach ($completed as $row) {
      $found = $found || (
        trim((string) ($row['quest_id'] ?? '')) !== ''
        && in_array(strtolower(trim((string) ($row['status'] ?? ''))), StorylineManagerService::SETTLED_QUEST_STATUSES, TRUE)
      );
    }

    return $found;
  }

  /**
   * Promote lead rows for a template and report whether any row exists.
   */
  public function promoteLeadRowsAndDetectTemplatePresence(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
    $normalized_template_id = trim($template_id);
    if ($campaign_id <= 0 || $normalized_template_id === '') {
      return FALSE;
    }

    return $this->withUnboundTemplateRows(
      $campaign_id,
      $normalized_template_id,
      fn(array $rows): bool => $this->promoteUnboundTemplateRows($campaign_id, $normalized_template_id, $rows),
      $template_version,
      $storyline_id,
    );
  }

  /**
   * Promotes an existing campaign instance without replacing it.
   */
  private function promoteUnboundTemplateRows(int $campaign_id, string $normalized_template_id, array $existing_rows): bool {
    if ($existing_rows === []) {
      return FALSE;
    }
    if (count($existing_rows) > 1) {
      throw new \UnexpectedValueException('campaign_quest_source_instance_ambiguous:' . $normalized_template_id);
    }

    $quest_id = trim((string) ($existing_rows[0]['quest_id'] ?? ''));
    if ($quest_id === '') {
      throw new \UnexpectedValueException('campaign_quest_identity_missing:' . $normalized_template_id);
    }
    if (in_array(strtolower(trim((string) ($existing_rows[0]['status'] ?? ''))), ['lead', 'locked'], TRUE)) {
      (new CampaignQuestStorage($this->database))->updateQuest($campaign_id, $quest_id, ['status' => 'offered']);
    }
    return TRUE;
  }

  /**
   * Promote one quest row from lead to offered.
   */
  public function promoteLeadToOfferedByQuestId(int $campaign_id, string $quest_id): bool {
    $normalized_quest_id = trim($quest_id);
    if ($campaign_id <= 0 || $normalized_quest_id === '') {
      return FALSE;
    }

    return $this->withUnboundQuestRow($campaign_id, $normalized_quest_id, function () use ($campaign_id, $normalized_quest_id): bool {
      return (new CampaignQuestStorage($this->database))->updateQuest($campaign_id, $normalized_quest_id, ['status' => 'offered'], [
        ['status', 'lead'],
      ]);
    });
  }

  /**
   * Set quest status with optional expected-current-state guard.
   *
   * @param array<int, string> $expected_current_statuses
   *   Optional allowed current statuses for the transition.
   */
  public function setQuestStatusByQuestId(
    int $campaign_id,
    string $quest_id,
    string $new_status,
    array $expected_current_statuses = [],
  ): bool {
    $normalized_quest_id = trim($quest_id);
    $normalized_new_status = strtolower(trim($new_status));
    if ($campaign_id <= 0 || $normalized_quest_id === '' || $normalized_new_status === '') {
      return FALSE;
    }

    return $this->withUnboundQuestRow($campaign_id, $normalized_quest_id, function () use ($campaign_id, $normalized_quest_id, $normalized_new_status, $expected_current_statuses): bool {
      $expected = array_values(array_filter(array_map(static fn(string $status): string => strtolower(trim($status)), $expected_current_statuses)));
      $conditions = $expected === [] ? [] : [['status', $expected, 'IN']];
      return (new CampaignQuestStorage($this->database))->updateQuest($campaign_id, $normalized_quest_id, ['status' => $normalized_new_status], $conditions);
    });
  }

  /** A quest still open to the party. */
  public const OPEN_STATUSES = ['active', 'ready_for_turn_in', 'offered', 'lead', 'available'];

  /**
   * Closes an open quest the story has moved past.
   *
   * Neither a success nor a failure: nothing is paid and no standing
   * changes. The quest and each open progress record are marked superseded.
   *
   * @return bool
   *   Whether the quest was open and is now closed.
   */
  public function supersedeOpenQuest(int $campaign_id, string $quest_id): bool {
    if (!$this->setQuestStatusByQuestId($campaign_id, $quest_id, 'superseded', self::OPEN_STATUSES)) {
      return FALSE;
    }
    (new CampaignQuestStorage($this->database))->updateProgress($campaign_id, trim($quest_id), [
      'completed_at' => time(),
      'outcome' => 'superseded',
    ], [['completed_at', NULL, 'IS NULL']]);
    return TRUE;
  }

  /**
   * Start an offered quest through the canonical tracker service.
   */
  public function startOfferedQuest(
    int $campaign_id,
    string $quest_id,
    ?int $character_id = NULL,
    ?int $party_id = NULL,
  ): bool {
    $normalized_quest_id = trim($quest_id);
    if ($campaign_id <= 0 || $normalized_quest_id === '') {
      throw new \RuntimeException('Quest lifecycle startOfferedQuest requires campaign_id and quest_id.');
    }
    return $this->questTracker->startQuest($campaign_id, $normalized_quest_id, $character_id, $party_id);
  }

  /**
   * Load one campaign quest by source template id.
   */
  public function loadQuestByTemplate(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): ?array {
    $normalized_template_id = trim($template_id);
    if ($campaign_id <= 0 || $normalized_template_id === '') {
      return NULL;
    }

    $query = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('campaign_id', $campaign_id)
      ->condition('source_template_id', $normalized_template_id);
    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);

    if (!is_array($rows) || $rows === []) {
      return NULL;
    }
    if (count($rows) > 1) {
      throw new \UnexpectedValueException('campaign_quest_source_instance_ambiguous:' . $normalized_template_id);
    }

    $rank = [
      'active' => 0,
      'ready_for_turn_in' => 1,
      'offered' => 2,
      'lead' => 3,
      'available' => 4,
      'completed' => 5,
      'superseded' => 6,
    ];
    $normalized_rows = array_values(array_filter($rows, static fn($row): bool => is_array($row) && !empty($row['quest_id'])));
    usort($normalized_rows, static function (array $a, array $b) use ($rank): int {
      $status_cmp = ($rank[strtolower(trim((string) ($a['status'] ?? '')))] ?? 99) <=> ($rank[strtolower(trim((string) ($b['status'] ?? '')))] ?? 99);
      if ($status_cmp !== 0) {
        return $status_cmp;
      }
      $created_cmp = ((int) ($b['created_at'] ?? 0)) <=> ((int) ($a['created_at'] ?? 0));
      if ($created_cmp !== 0) {
        return $created_cmp;
      }
      return ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
    });
    $row = $normalized_rows[0] ?? NULL;

    return is_array($row) ? $row : NULL;
  }

  /**
   * Determine whether a template already has any quest-log row in this campaign.
   */
  protected function hasQuestLogEntryForTemplate(int $campaign_id, string $template_id, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
    $normalized_template_id = trim($template_id);
    if ($campaign_id <= 0 || $normalized_template_id === '') {
      return FALSE;
    }

    $existing = $this->loadQuestByTemplate($campaign_id, $normalized_template_id, $template_version, $storyline_id);
    return is_array($existing) && trim((string) ($existing['quest_id'] ?? '')) !== '';
  }

  /**
   * Load one campaign quest by quest id.
   */
  public function loadQuestById(int $campaign_id, string $quest_id): ?array {
    $normalized_quest_id = trim($quest_id);
    if ($campaign_id <= 0 || $normalized_quest_id === '') {
      return NULL;
    }

    $rows = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('campaign_id', $campaign_id)
      ->condition('quest_id', $normalized_quest_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $row = $rows[0] ?? NULL;
    return is_array($row) ? $row : NULL;
  }

  /**
   * Ensure offered quest exists and return the canonical row.
   *
   * @param callable():array<string,mixed> $quest_data_factory
   *   Factory that builds an insert payload for dc_campaign_quests.
   */
  public function ensureOfferedQuestFromTemplateAndLoad(
    int $campaign_id,
    string $template_id,
    callable $quest_data_factory,
    ?string $template_version = NULL,
    ?string $storyline_id = NULL,
  ): ?array {
    $this->ensureOfferedQuestFromTemplate($campaign_id, $template_id, $quest_data_factory, NULL, NULL, $template_version, $storyline_id);
    return $this->loadQuestByTemplate($campaign_id, $template_id, $template_version, $storyline_id);
  }

  /**
   * Attach storyline linkage fields to one quest row.
   */
  public function attachStorylineReferenceToQuestRow(
    int $campaign_id,
    string $quest_id,
    string $storyline_id,
    ?string $storyline_chapter_id = NULL,
    ?string $storyline_scene_id = NULL,
    bool $preserve_existing = FALSE,
  ): void {
    $normalized_quest_id = trim($quest_id);
    $normalized_storyline_id = trim($storyline_id);
    if ($campaign_id <= 0 || $normalized_quest_id === '' || $normalized_storyline_id === '') {
      return;
    }

    $this->withUnboundQuestRow($campaign_id, $normalized_quest_id, function (array $row) use ($campaign_id, $normalized_quest_id, $normalized_storyline_id, $storyline_chapter_id, $storyline_scene_id, $preserve_existing): bool {
      if (($row['storyline_id'] ?? '') !== '' && $row['storyline_id'] !== $normalized_storyline_id) {
        return FALSE;
      }
      return (new CampaignQuestStorage($this->database))->updateQuest($campaign_id, $normalized_quest_id, [
        'storyline_id' => $normalized_storyline_id,
        'storyline_chapter_id' => $storyline_chapter_id !== NULL && trim($storyline_chapter_id) !== '' ? trim($storyline_chapter_id) : NULL,
        'storyline_scene_id' => $storyline_scene_id !== NULL && trim($storyline_scene_id) !== '' ? trim($storyline_scene_id) : NULL,
      ]);
    });
  }

  /**
   * Locks an existing row while guarding a legacy lifecycle mutation.
   */
  private function withUnboundQuestRow(int $campaign_id, string $quest_id, callable $operation): bool {
    $transaction = $this->database->startTransaction();
    try {
      $rows = $this->database->select('dc_campaign_quests', 'q')
        ->fields('q')
        ->condition('campaign_id', $campaign_id)
        ->condition('quest_id', $quest_id)
        ->forUpdate()
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      $result = $rows !== [] && $operation($rows[0]);
      unset($transaction);
      return $result;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Locks and guards all template rows before duplicate cleanup or promotion.
   */
  private function withUnboundTemplateRows(int $campaign_id, string $template_id, callable $operation, ?string $template_version = NULL, ?string $storyline_id = NULL): bool {
    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->select('dc_campaign_quests', 'q')
        ->fields('q')
        ->condition('campaign_id', $campaign_id)
        ->condition('source_template_id', $template_id)
        ->orderBy('created_at', 'DESC')
        ->orderBy('id', 'DESC')
        ->forUpdate();
      $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
      $result = $operation($rows);
      unset($transaction);
      return $result;
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Execute operation while holding template-scoped lifecycle lock.
   *
   * @template T
   * @param callable():T $operation
   *
   * @return T
   */
  protected function withTemplateLock(int $campaign_id, string $template_id, callable $operation) {
    $lock_name = sprintf('dungeoncrawler_content:quest_template:%d:%s', $campaign_id, $template_id);
    if (!$this->lock->acquire($lock_name, 10.0)) {
      throw new \RuntimeException(sprintf(
        'Quest lifecycle lock acquisition failed for campaign %d template %s.',
        $campaign_id,
        $template_id
      ));
    }

    try {
      return $operation();
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

}
