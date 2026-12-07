<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Shares character creation wizard hardening flows across save surfaces.
 */
class CharacterWizardHardeningService {

  public function __construct(
    private CharacterManager $characterManager,
    private Connection $database,
    private CampaignCharacterRuntimeResolverService $runtimeResolver,
    private TimeInterface $time,
    private UuidInterface $uuid,
    private AccountProxyInterface $currentUser,
  ) {}

  /**
   * Preserve unlocked steps; reaching the review page is not final submission.
   */
  public function advanceProgress(array $character_data, int $submitted_step, bool $has_pending_selections): array {
    if ($submitted_step < 1 || $submitted_step > 8) {
      throw new \InvalidArgumentException('Character wizard submission step must be between 1 and 8.');
    }
    $was_complete = !empty($character_data['wizard_complete']);
    $character_data['step'] = min(8, max((int) ($character_data['step'] ?? 1), $submitted_step + 1));
    $character_data['wizard_complete'] = ($submitted_step === 8 || $was_complete) && !$has_pending_selections;
    return $character_data;
  }

  /**
   * Keep row readiness aligned with explicit wizard completion.
   *
   * @return array{status: int, lifecycle_state: string}
   *   Persistence fields shared by the wizard save surfaces.
   */
  public function getCompletionFields(array $character_data, int $campaign_id): array {
    if ($campaign_id === 0 && isset($character_data['actor_id'], $character_data['canonical_actor_version'], $character_data['canonical_definition'])) {
      return ['status' => 1, 'lifecycle_state' => 'canonical_template'];
    }
    $complete = !empty($character_data['wizard_complete']);
    return [
      'status' => $complete ? 1 : 0,
      'lifecycle_state' => $campaign_id > 0
        ? 'campaign_runtime'
        : ($complete ? 'ready_library' : 'draft_library'),
    ];
  }

  /**
   * Keep the nested wizard draft aligned with the latest top-level character data.
   */
  public function syncWizardDraftFromCharacterData(array $character_data): array {
    if (is_array($character_data['basicInfo'] ?? NULL)) {
      foreach (['name', 'concept', 'ancestry', 'heritage', 'background', 'class', 'alignment', 'deity', 'age', 'appearance', 'personality', 'backstory'] as $field) {
        if (array_key_exists($field, $character_data)) {
          $character_data['basicInfo'][$field] = $character_data[$field];
        }
      }
    }
    $wizard = [];
    foreach ($character_data as $key => $value) {
      if ($key === 'wizard') {
        continue;
      }
      $wizard[$key] = $value;
    }
    $character_data['wizard'] = $wizard;
    return $character_data;
  }

  /**
   * Initialize the campaign-owned character without publishing it.
   */
  public function initializeCampaignCharacter(int $character_id, int $campaign_id): void {
    $this->runtimeResolver->initializeCampaignCharacter($campaign_id, $character_id, $this->currentUser);
  }

}
