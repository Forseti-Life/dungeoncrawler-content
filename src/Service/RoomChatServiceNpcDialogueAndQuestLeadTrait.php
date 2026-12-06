<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Exception\QuestTemplateReferenceIntegrityException;
use Drupal\dungeoncrawler_content\Service\RoomChat\RoomNpcProfileGatherer;

trait RoomChatServiceNpcDialogueAndQuestLeadTrait {

  protected function buildQueuedRoomContinuationPayload(array $payload): array {
    $result = [
      'schema_version' => self::QUEUED_ROOM_CONTINUATION_SCHEMA_VERSION,
      'continued' => !empty($payload['continued']),
      'queued_player_count' => (int) ($payload['queued_player_count'] ?? 0),
      'queued_player_summary' => (string) ($payload['queued_player_summary'] ?? ''),
      'channel' => (string) ($payload['channel'] ?? 'room'),
    ];

    foreach ([
      'gm_response',
      'state_diff',
      'canonical_actions',
      'aggression_summary',
      'combat_entry_summary',
      'process_flow_summary',
      'navigation',
      'turn_harness',
      'timing',
      'debug_trace',
    ] as $optional_object_key) {
      if (array_key_exists($optional_object_key, $payload)) {
        $result[$optional_object_key] = $payload[$optional_object_key];
      }
    }

    foreach (['turn_logs', 'npc_interjections', 'turn_sequence', 'quest_updates'] as $optional_array_key) {
      if (array_key_exists($optional_array_key, $payload)) {
        $result[$optional_array_key] = array_values(is_array($payload[$optional_array_key]) ? $payload[$optional_array_key] : []);
      }
    }

    if (array_key_exists('npc_interjections_deferred', $payload)) {
      $result['npc_interjections_deferred'] = (bool) $payload['npc_interjections_deferred'];
    }

    if (array_key_exists('turn_log_key', $payload)) {
      $result['turn_log_key'] = $payload['turn_log_key'] !== NULL ? (string) $payload['turn_log_key'] : NULL;
    }

    if (array_key_exists('client_request_id', $payload)) {
      $result['client_request_id'] = $payload['client_request_id'] !== NULL ? (string) $payload['client_request_id'] : NULL;
    }

    if (!$this->stateValidationService) {
      return $result;
    }

    $validation = $this->stateValidationService->validateQueuedRoomContinuation($result);
    if (!empty($validation['valid'])) {
      return $result;
    }

    throw new \RuntimeException('Queued room continuation contract violation: ' . implode('; ', $validation['errors'] ?? []));
  }

  /**
   * Truncate a contract-bound string while preserving a required fallback.
   */

  protected function truncateContractString(string $value, int $max_length, string $fallback = ''): string {
    $normalized = trim($value);
    if ($normalized === '') {
      $normalized = $fallback;
    }
    if ($normalized === '') {
      return '';
    }
    if (strlen($normalized) <= $max_length) {
      return $normalized;
    }
    return rtrim(substr($normalized, 0, $max_length));
  }

  /**
   * Build deterministic NPC dialogue for common low-variance turns.
   */

  protected function buildDeterministicNpcDialogue(
    int $campaign_id,
    string $entity_ref,
    string $display_name,
    string $player_message,
    string $room_id = '',
    array $dungeon_data = [],
    ?int $character_id = NULL
  ): ?string {
    $normalized = $this->normalizeNpcNameForMatch($player_message);
    if ($normalized === '') {
      return NULL;
    }

    $profile = $this->psychologyService->loadProfile($campaign_id, $entity_ref) ?? [];
    $attitude = $this->resolveActorDispositionAttitude($campaign_id, $entity_ref, $profile, []);
    $role = strtolower((string) ($profile['role'] ?? ''));
    $descriptor = strtolower(trim(implode(' ', array_filter([
      $display_name,
      $entity_ref,
      $role,
      (string) ($profile['motivations'] ?? ''),
      (string) ($profile['occupation'] ?? ''),
      (string) ($profile['backstory'] ?? ''),
    ]))));

    if ($this->looksLikeQuestTurnInHandoff($normalized)) {
      if ($character_id !== NULL && $character_id > 0 && $this->questTouchpointService !== NULL) {
        $touchpoint_result = $this->applyConversationQuestTouchpoint(
          $campaign_id,
          (int) $character_id,
          $room_id,
          $entity_ref,
          $display_name,
          [],
          $player_message
        );
        if (($touchpoint_result['decision'] ?? '') !== 'APPLY_PROGRESS') {
          $available_quest_offer = $this->buildAvailableQuestgiverQuestDialogue($campaign_id, $entity_ref, $display_name, $room_id, $dungeon_data, $character_id, FALSE);
          if ($available_quest_offer !== NULL) {
            return '"You do not have what is needed to complete this handoff yet. ' . trim($available_quest_offer, " \t\n\r\0\x0B\"") . '"';
          }
          return '"You do not have what is needed to complete this handoff yet."';
        }
      }
      return match ($attitude) {
        'friendly', 'helpful' => '"Got it. I\'ll take those now and verify this handoff against the current objective."',
        'unfriendly', 'hostile' => '"Fine. Leave them here. I\'ll verify the handoff against your current objective."',
        default => '"Understood. Hand them over and I\'ll verify this handoff against your current objective."',
      };
    }

    $asks_for_leads = $this->textContainsAny($normalized, [
      'quest', 'job', 'task', 'mission', 'work', 'reward', 'objective',
      'lead', 'where', 'start', 'contact', 'looking for work',
      'story', 'stories', 'storyline', 'storylines', 'module', 'modules',
    ]) || $this->looksLikeImplicitLeadRequest($normalized);
    if ($asks_for_leads) {
      $available_quest_offer = $this->buildAvailableQuestgiverQuestDialogue($campaign_id, $entity_ref, $display_name, $room_id, $dungeon_data, $character_id);
      if ($available_quest_offer !== NULL) {
        $this->applyDirectQuestgiverDialogueQuestState($campaign_id, $character_id, $entity_ref, $display_name, $room_id, $dungeon_data);
        if ($this->isBrokeredStorylineNpcRef($entity_ref)) {
          $brokered_leads = $this->buildBrokeredStorylineLeadDialogue($campaign_id, $entity_ref, $display_name, $player_message, $room_id, $dungeon_data, $character_id);
          if ($brokered_leads !== NULL) {
            $unquoted_quest = trim($available_quest_offer, " \t\n\r\0\x0B\"");
            $unquoted_broker = trim($brokered_leads, " \t\n\r\0\x0B\"");
            if ($unquoted_quest !== '' && $unquoted_broker !== '' && !str_contains($unquoted_quest, $unquoted_broker)) {
              return '"' . $unquoted_quest . "\n\n" . $unquoted_broker . '"';
            }
          }
        }
        return $available_quest_offer;
      }

      if (!$this->isBrokeredStorylineNpcRef($entity_ref) && $this->actorNarrativeContextService instanceof ActorNarrativeContextService) {
        $context = $this->actorNarrativeContextService->buildContextEnvelope($campaign_id, $entity_ref, $room_id);
        if (!empty($context['knowledge_directives']['knows_linked_objectives'])) {
          return NULL;
        }
      }

      $direct_entry_lead = $this->buildDirectEntryStorylineLeadDialogue($campaign_id, $entity_ref, $display_name, $player_message, $room_id, $dungeon_data, $character_id);
      if ($direct_entry_lead !== NULL) {
        return $direct_entry_lead;
      }

      $brokered_leads = $this->buildBrokeredStorylineLeadDialogue($campaign_id, $entity_ref, $display_name, $player_message, $room_id, $dungeon_data, $character_id);
      if ($brokered_leads !== NULL) {
        return $brokered_leads;
      }

      $generated_bootstrap = $this->buildGeneratedStorylineLeadDialogue($campaign_id, $entity_ref, $display_name, $player_message, $normalized, $room_id, $character_id);
      if ($generated_bootstrap !== NULL) {
        return $generated_bootstrap;
      }

      $alternate_lead_redirect = $this->buildAlternateQuestLeadRedirectDialogue($campaign_id, $entity_ref, $display_name, $player_message, $room_id, $dungeon_data);
      if ($alternate_lead_redirect !== NULL) {
        return $alternate_lead_redirect;
      }

      if ($this->textContainsAny($descriptor, ['informant', 'gossip', 'rumor', 'rumour', 'broker', 'lead', 'quest', 'mission', 'work', 'job'])) {
        return '"Depends what kind of work you are after. Tell me the kind of trouble you want, and I will point you if I can."';
      }

      return '"If you are after work, say what kind. I might know a lead, or I might know who does."';
    }

    if ($this->looksLikeQuestOrLeadRequest($normalized) && ($this->npcSupportsQuestOrLeadRole($role) || $this->isBrokeredStorylineNpcRef($entity_ref))) {
      return "\"If you're asking about work, be specific — I can point you toward leads, objectives, or anything ready to turn in.\"";
    }

    if ($this->looksLikeMerchantTransactionText($normalized) && $this->npcSupportsMerchantDescriptor($descriptor)) {
      $merchant_reply = $this->merchantBotService->buildMerchantReply($player_message);
      if ($merchant_reply !== NULL) {
        return '"' . $merchant_reply . '"';
      }
      if ($this->textContainsAny($normalized, ['change', 'pay', 'paid', 'coin', 'gold', 'silver', 'copper'])) {
        return "\"State the item, quantity, and what coin you're paying with, and I'll settle the amount cleanly.\"";
      }
      return "\"Name what you want and how much of it, and I'll give you the price plainly.\"";
    }

    if (preg_match('/\b(?:hello|hi|hey|greetings)\b/u', $normalized)) {
      return match ($attitude) {
        'friendly', 'helpful' => "\"Hello. What can I do for you?\"",
        'unfriendly', 'hostile' => "\"Make it quick.\"",
        default => "\"What do you need?\"",
      };
    }

    if (preg_match('/\b(?:thanks|thank you)\b/u', $normalized)) {
      return match ($attitude) {
        'friendly', 'helpful' => "\"You're welcome.\"",
        'unfriendly', 'hostile' => "\"Mm.\"",
        default => "\"Right.\"",
      };
    }

    $answers = [];
    if ($room_id !== '') {
      $asks_if_alone = $this->textContainsAny($normalized, ['are you alone', 'you alone', 'by yourself', 'just you']);
      $asks_colony_size = $this->textContainsAny($normalized, ['how big is this colony', 'how big is this kobold colony', 'how big is the colony', 'how large is this colony', 'how large is this kobold colony', 'how large is the colony', 'how big is this burrow', 'how big is the burrow', 'how many kobolds', 'how many are in this colony']);

      if ($asks_if_alone) {
        $room_meta = $this->roomLocator->findRoomByRoomId($dungeon_data['rooms'] ?? [], $room_id);
        $other_names = [];
        foreach (($room_meta['entities'] ?? []) as $entity) {
          $entity_type = strtolower((string) ($entity['entity_type'] ?? $entity['type'] ?? ''));
          if ($entity_type !== 'npc') {
            continue;
          }
          $entity_ref_value = (string) ($entity['entity_ref']['content_id'] ?? $entity['entity_ref'] ?? '');
          if ($entity_ref_value === $entity_ref) {
            continue;
          }
          $name = trim((string) ($entity['state']['metadata']['display_name'] ?? $entity['name'] ?? ''));
          if ($name !== '') {
            $other_names[] = $name;
          }
        }
        if ($other_names !== []) {
          $answers[] = $other_names !== []
            ? '"No. You can see ' . implode(', ', array_slice($other_names, 0, 2)) . ' here too."'
            : '"No."';
        }
        else {
          $answers[] = $this->textContainsAny($normalized, ['colony', 'burrow', 'kobold'])
            ? '"In this chamber, yes. In the burrow, no."'
            : '"In this chamber, yes."';
        }
      }

      if ($asks_colony_size) {
        $room_meta = $this->roomLocator->findRoomByRoomId($dungeon_data['rooms'] ?? [], $room_id);
        $room_grounding = strtolower(trim((string) (($room_meta['name'] ?? '') . ' ' . ($room_meta['description'] ?? ''))));
        $answers[] = str_contains($room_grounding, 'network') || str_contains($room_grounding, 'burrow') || str_contains($room_grounding, 'tunnel')
          ? '"This chamber is only one piece of it. The burrow runs deeper through the tunnels beyond what you can see from here."'
          : '"You are only seeing one part of the colony from here."';
      }
    }

    if ($answers !== []) {
      return implode(' ', $answers);
    }

    return NULL;
  }

  /**
   * Provide a deterministic line when NPC dialogue generation fails.
   */

  protected function buildFallbackNpcRoomDialogue(
    int $campaign_id,
    string $entity_ref,
    string $display_name,
    string $player_message
  ): string {
    $attitude = $this->resolveActorDispositionAttitude($campaign_id, $entity_ref);
    $player_message = trim($player_message);

    return match ($attitude) {
      'helpful', 'friendly' => sprintf('%s nods. "I hear you. What do you need?"', $display_name),
      'hostile' => sprintf('%s glares. "Choose your next words carefully."', $display_name),
      'unfriendly' => sprintf('%s looks up with obvious reluctance. "I am listening. Speak quickly."', $display_name),
      default => sprintf('%s looks up. "You have my attention. What is it?"', $display_name),
    };
  }

  /**
   * Acknowledge an addressed information report backed by a current objective.
   */
  protected function buildQuestReportAcknowledgement(int $campaign_id, ?int $character_id, string $room_id, string $npc_ref, string $npc_name, string $player_message): ?string {
    if (!$character_id || !$this->questTouchpointService) {
      return NULL;
    }

    $normalized = $this->normalizeNpcNameForMatch($this->encounterTranscriptPrefixService->stripPrefix($player_message));
    if (!preg_match('/\b(?:(?:i|we)\s+(?:found|traced|verified|confirmed|identified|followed|discovered)|(?:here|came)\s+to\s+report)\b.*\b(?:route|trail|lead|clue|rumor|rumour|evidence|information)\b/u', $normalized)
      || $this->looksLikeMerchantTransactionText($normalized)
      || !$this->questTouchpointService->hasActiveDialogueObjective($campaign_id, $character_id, $room_id, $npc_ref, $npc_name)) {
      return NULL;
    }

    return '"I hear you. Thank you for bringing me that report."';
  }

  /**
   * Check whether the player is clearly trying to buy or sell something.
   */

  protected function looksLikeMerchantTransactionText(string $normalized): bool {
    return (bool) preg_match('/\b(?:buy|purchase|sell|price|cost|quote|rent|tab|wares)\b/u', $normalized)
      || (bool) preg_match('/\b(?:trade\s+in|how much\s+(?:for|is))\b/u', $normalized)
      || (bool) preg_match('/\blooking\s+for\s+\w/u', $normalized)
      || (bool) preg_match('/\b(?:pay|paid|change)\b.+\b(?:for|with)\b/u', $normalized)
      || (bool) preg_match('/\b(?:coin|gold|silver|copper)\b.+\b(?:for|price|cost|buy|sell)\b/u', $normalized)
      || (bool) preg_match('/\b(?:\d+|one|two|three|four|five|six|seven|eight|nine|ten|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundred)\s+(?:gold|silver|copper|coin|coins|silvers|coppers|golds)\b/u', $normalized)
      || (bool) preg_match('/\b(?:\d+|one|two|three|four|five|six|seven|eight|nine|ten|a|an)\s+(?:ale|beer|wine|mead|drink|drinks|round|rooms?|bed|meal|stew|ration|rations)\b/u', $normalized)
      || (bool) preg_match('/\b(?:deal|done|agreed|ill take it|i ll take it|take it|no more|too much|fair price|knock a copper off)\b/u', $normalized);
  }

  /**
   * Check whether the player is explicitly handing over quest items.
   */

  protected function looksLikeQuestTurnInHandoff(string $normalized): bool {
    if ((bool) preg_match('/\b(?:here\s+you\s+go|here\s+it\s+is|here\s+they\s+are|got\s+what\s+you\s+need(?:ed)?|have\s+what\s+you\s+need(?:ed)?)\b/u', $normalized)) {
      return TRUE;
    }
    return (bool) preg_match('/\b(?:here(?:\'?s| is| are)|i(?:\'?m| am)?\s*(?:bringing|brought)|did\s+i\s+get|i\s+got|i\s+found|turn(?:ing)?\s*in|hand(?:ing)?\s*(?:over|in)|deliver(?:ed|ing)?|for you)\b/u', $normalized)
      && (bool) preg_match('/\b(?:item|items|component|components|material|materials|bottle|bottles|torch|wine|package|parcel|supplies|goods|book|books|spellbook|spellbooks|sample|samples|resonance|resonance_sample|codex|tome|journal|stuff)\b/u', $normalized);
  }

  /**
   * Determine whether an NPC is merchant-capable.
   */

  protected function npcSupportsMerchantDialogue(array $npc): bool {
    $profile = $npc['profile'] ?? [];
    $descriptor = strtolower(trim((string) (
      ($profile['display_name'] ?? '') . ' '
      . ($profile['role'] ?? '') . ' '
      . ($profile['motivations'] ?? '')
    )));
    return $this->npcSupportsMerchantDescriptor($descriptor);
  }

  /**
   * Determine whether descriptor text implies merchant behavior.
   */

  protected function npcSupportsMerchantDescriptor(string $descriptor): bool {
    return $this->textContainsAny($descriptor, ['keeper', 'merchant', 'vendor', 'shop', 'tavern', 'inn', 'bar', 'sell']);
  }

  /**
   * Return the first obvious merchant in the room, if any.
   */

  protected function findMerchantNpc(array $room_npcs): ?array {
    foreach ($room_npcs as $npc) {
      if ($this->npcSupportsMerchantDialogue($npc)) {
        return $npc;
      }
    }
    return NULL;
  }

  /**
   * Build and execute a deterministic merchant response when possible.
   */

  protected function buildDeterministicMerchantResponse(
    int $campaign_id,
    string $room_id,
    ?array $merchant_npc,
    string $player_message,
    ?int $character_id = NULL
  ): ?array {
    $merchant_name = trim((string) ($merchant_npc['profile']['display_name'] ?? 'The merchant'));
    $merchant_ref = (string) (
      $merchant_npc['instance_id']
      ?? $merchant_npc['entity_instance_id']
      ?? $merchant_npc['profile']['instance_id']
      ?? $merchant_npc['entity_ref']
      ?? ''
    );

    if ($this->merchantTransactionService !== NULL && $merchant_ref !== '') {
      $result = $this->merchantTransactionService->executeChatTransaction(
        $campaign_id,
        $room_id,
        $merchant_ref,
        $player_message,
        $character_id
      );
      if ($result !== NULL) {
        $status = (string) ($result['status'] ?? '');
        $message = rtrim((string) ($result['message'] ?? ''), '. ');

        if ($status === 'needs_item') {
          return [
            'narrative' => $merchant_name . ' waits for you to name the item and quantity clearly.',
            'actions' => [],
            'dice_rolls' => [],
            'validation_errors' => [],
            'suppress_npc_interjections' => TRUE,
          ];
        }

        if ($status === 'quoted') {
          return [
            'narrative' => $merchant_name . ' quotes the trade plainly: ' . $message . '.',
            'actions' => [],
            'dice_rolls' => [],
            'validation_errors' => [],
            'suppress_npc_interjections' => TRUE,
          ];
        }

        if ($status === 'completed_purchase') {
          return [
            'narrative' => $merchant_name . ' completes the sale: ' . $message,
            'actions' => [],
            'dice_rolls' => [],
            'validation_errors' => [],
            'suppress_npc_interjections' => TRUE,
          ];
        }

        if ($status === 'completed_sale') {
          return [
            'narrative' => $merchant_name . ' closes the purchase: ' . $message,
            'actions' => [],
            'dice_rolls' => [],
            'validation_errors' => [],
            'suppress_npc_interjections' => TRUE,
          ];
        }

        if ($status === 'blocked') {
          return [
            'narrative' => $merchant_name . ' cannot close the deal: ' . $message . '.',
            'actions' => [],
            'dice_rolls' => [],
            'validation_errors' => [],
            'suppress_npc_interjections' => TRUE,
          ];
        }
      }
    }

    $plan = $this->merchantBotService->planMerchantTransaction($character_id, $player_message, $campaign_id);
    if ($plan === NULL) {
      return NULL;
    }

    if (($plan['status'] ?? '') === 'needs_item') {
      return [
        'narrative' => $merchant_name . ' waits for you to name the item and quantity clearly.',
        'actions' => [],
        'dice_rolls' => [],
        'validation_errors' => [],
        'suppress_npc_interjections' => TRUE,
      ];
    }

    if (($plan['status'] ?? '') === 'quoted') {
      return [
        'narrative' => $merchant_name . ' quotes the trade plainly: ' . rtrim((string) ($plan['message'] ?? ''), '. ') . '.',
        'actions' => [],
        'dice_rolls' => [],
        'validation_errors' => [],
        'suppress_npc_interjections' => TRUE,
      ];
    }

    if (($plan['status'] ?? '') === 'blocked') {
      return [
        'narrative' => $merchant_name . ' cannot close the deal: ' . rtrim((string) ($plan['message'] ?? 'The trade cannot be completed right now.'), '. ') . '.',
        'actions' => [],
        'dice_rolls' => [],
        'validation_errors' => [],
        'suppress_npc_interjections' => TRUE,
      ];
    }

    if ($character_id === NULL) {
      return [
        'narrative' => $merchant_name . ' is ready to trade, but no acting character is grounded for the transaction.',
        'actions' => [],
        'dice_rolls' => [],
        'validation_errors' => [],
        'suppress_npc_interjections' => TRUE,
      ];
    }

    if (($plan['status'] ?? '') === 'ready_purchase') {
      if ($this->inventoryManagementService === NULL) {
        return [
          'narrative' => $merchant_name . ' is ready to complete the sale, but the inventory service is unavailable in this context.',
          'actions' => [],
          'dice_rolls' => [],
          'validation_errors' => [],
          'suppress_npc_interjections' => TRUE,
        ];
      }
      $item = is_array($plan['item'] ?? NULL) ? $plan['item'] : NULL;
      if ($item === NULL) {
        return NULL;
      }

      $result = $this->inventoryManagementService->purchaseItem(
        (string) $character_id,
        $item,
        'downtime',
        max(1, (int) ($plan['quantity'] ?? 1)),
        $campaign_id
      );

      if (empty($result['success'])) {
        return [
          'narrative' => $merchant_name . ' cannot finish the sale: ' . rtrim((string) ($result['message'] ?? 'The transaction failed.'), '. ') . '.',
          'actions' => [],
          'dice_rolls' => [],
          'validation_errors' => [],
          'suppress_npc_interjections' => TRUE,
        ];
      }

      return [
        'narrative' => $merchant_name . ' completes the sale, handing over '
          . $this->formatMerchantQuantityLabel(max(1, (int) ($plan['quantity'] ?? 1)), (string) ($item['name'] ?? 'the item'))
          . ' for ' . $this->formatMerchantCpAmount((int) ($plan['price_cp'] ?? 0)) . '.',
        'actions' => [],
        'dice_rolls' => [],
        'validation_errors' => [],
        'suppress_npc_interjections' => TRUE,
      ];
    }

    if (($plan['status'] ?? '') === 'ready_sale') {
      if ($this->inventoryManagementService === NULL) {
        return [
          'narrative' => $merchant_name . ' is ready to buy the item, but the inventory service is unavailable in this context.',
          'actions' => [],
          'dice_rolls' => [],
          'validation_errors' => [],
          'suppress_npc_interjections' => TRUE,
        ];
      }
      $transaction = $this->database->startTransaction();
      try {
        foreach (($plan['sale_units'] ?? []) as $sale_unit) {
          $item_instance_id = (string) ($sale_unit['item_instance_id'] ?? '');
          $quantity = max(1, (int) ($sale_unit['quantity'] ?? 1));
          for ($i = 0; $i < $quantity; $i++) {
            $result = $this->inventoryManagementService->sellItem(
              (string) $character_id,
              'character',
              $item_instance_id,
              FALSE,
              $campaign_id,
              'downtime'
            );
            if (empty($result['success'])) {
              throw new \RuntimeException((string) ($result['message'] ?? 'The sale failed.'));
            }
          }
        }
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        return [
          'narrative' => $merchant_name . ' cannot finish the purchase: ' . rtrim($e->getMessage(), '. ') . '.',
          'actions' => [],
          'dice_rolls' => [],
          'validation_errors' => [],
          'suppress_npc_interjections' => TRUE,
        ];
      }

      return [
        'narrative' => $merchant_name . ' buys '
          . $this->formatMerchantQuantityLabel(max(1, (int) ($plan['quantity'] ?? 1)), (string) ($plan['item_name'] ?? 'the goods'))
          . ' from you for ' . $this->formatMerchantCpAmount((int) ($plan['offer_cp'] ?? 0)) . '.',
        'actions' => [],
        'dice_rolls' => [],
        'validation_errors' => [],
        'suppress_npc_interjections' => TRUE,
      ];
    }

    return NULL;
  }


  protected function formatMerchantCpAmount(int $cp): string {
    if ($cp <= 0) {
      return '0 cp';
    }

    $parts = [];
    $pp = intdiv($cp, 1000);
    $cp -= $pp * 1000;
    $gp = intdiv($cp, 100);
    $cp -= $gp * 100;
    $sp = intdiv($cp, 10);
    $cp -= $sp * 10;

    if ($pp > 0) {
      $parts[] = $pp . ' pp';
    }
    if ($gp > 0) {
      $parts[] = $gp . ' gp';
    }
    if ($sp > 0) {
      $parts[] = $sp . ' sp';
    }
    if ($cp > 0) {
      $parts[] = $cp . ' cp';
    }

    return implode(' ', $parts);
  }


  protected function formatMerchantQuantityLabel(int $quantity, string $item_name): string {
    return $quantity > 1 ? $quantity . ' x ' . $item_name : $item_name;
  }

  /**
   * Builds additional prompt context for brokers like Eldric.
   */

  protected function buildBrokeredStorylinePromptContext(int $campaign_id, string $entity_ref): string {
    $contacts = $this->loadBrokeredStorylineContacts($campaign_id, $entity_ref);
    if ($contacts === []) {
      return '';
    }

    $lines = ["=== AVAILABLE STORYLINE LEADS ==="];
    foreach (array_slice($contacts, 0, 5) as $contact) {
      $storyline_name = trim((string) ($contact['name'] ?? ''));
      $quest_giver_name = trim((string) ($contact['quest_giver']['display_name'] ?? ''));
      $lead_location = trim((string) ($contact['lead_location']['label'] ?? ''));
      $line = '- ';
      if ($storyline_name !== '') {
        $line .= $storyline_name;
      }
      if ($quest_giver_name !== '') {
        $line .= $storyline_name !== '' ? ': ' : '';
        $line .= 'contact ' . $quest_giver_name;
      }
      if ($lead_location !== '') {
        $line .= ' at ' . $lead_location;
      }
      $raw_notes = trim((string) ($contact['lead_location']['notes'] ?? $contact['quest_giver']['relationship_state']['notes'] ?? $contact['synopsis'] ?? ''));
      $notes = $this->sanitizeStorylineLeadNotesForDialogue($raw_notes);
      if ($notes !== '') {
        $line .= '. ' . $notes;
      }
      $lines[] = rtrim($line, '. ') . '.';
    }

    return implode("\n", $lines);
  }

  /**
   * Builds Eldric's deterministic lead handoff.
   */

  protected function buildBrokeredStorylineLeadDialogue(
    int $campaign_id,
    string $entity_ref,
    string $display_name,
    string $player_message = '',
    string $room_id = '',
    array $dungeon_data = [],
    ?int $character_id = NULL
  ): ?string {
    $contacts = $this->loadBrokeredStorylineContacts($campaign_id, $entity_ref);
    if ($contacts === []) {
      return NULL;
    }

    $selected_contact = $contacts[0] ?? NULL;
    if ($player_message !== '') {
      $mentioned = $this->selectMentionedBrokeredStorylineContacts($contacts, $player_message, 1, 1);
      if ($mentioned !== []) {
        $selected_contact = $mentioned[0];
      }
    }

    if (!is_array($selected_contact)) {
      return NULL;
    }
    $this->materializeBrokeredStorylineOffer(
      $campaign_id,
      $entity_ref,
      $display_name,
      $room_id,
      $dungeon_data,
      $selected_contact,
      $character_id
    );

    $storyline_name = trim((string) ($selected_contact['name'] ?? ''));
    $quest_giver_name = trim((string) ($selected_contact['quest_giver']['display_name'] ?? ''));
    $lead_location = trim((string) ($selected_contact['lead_location']['label'] ?? ''));
    $raw_notes = trim((string) (
      $selected_contact['quest_giver']['notes']
      ?? $selected_contact['quest_giver']['relationship_state']['notes']
      ?? $selected_contact['lead_location']['notes']
      ?? ''
    ));
    $lead_notes = $this->sanitizeStorylineLeadNotesForDialogue($raw_notes, $display_name);
    if ($quest_giver_name === '' && $storyline_name === '') {
      return NULL;
    }

    $line = '';
    if ($storyline_name !== '') {
      $line .= 'for ' . $storyline_name . ', ';
    }
    $line .= 'look for ' . ($quest_giver_name !== '' ? $quest_giver_name : 'my contact');
    if ($lead_location !== '') {
      $line .= ' at ' . $lead_location;
    }
    if ($lead_notes !== '') {
      $line .= ' — ' . $this->trimNpcDialogueClause($lead_notes);
    }
    else {
      $line = ucfirst($line);
    }

    $prefix = $display_name !== '' ? 'If you want work outside the tavern, ' : '';
    return '"' . $prefix . ($prefix === '' ? ucfirst($line) : $line) . '."';
  }

  /**
   * Strip internal authoring metadata (Trigger:, Gate:, snake/kebab IDs) from spoken lead notes.
   */
  protected function sanitizeStorylineLeadNotesForDialogue(string $notes, string $speaker_name = ''): string {
    $notes = trim($notes);
    if ($notes === '') {
      return '';
    }
    // Strip trailing authoring metadata clauses starting with Trigger: or Gate:.
    $notes = preg_replace('/\s*\b(?:Trigger|Gate)\s*:.*$/is', '', $notes) ?? $notes;
    // Replace third-person authoring phrasing ("wants the party to") with natural second-person dialogue ("needs someone to").
    $notes = preg_replace('/\bwants\s+the\s+party\s+to\b/i', 'needs someone to', $notes) ?? $notes;
    $notes = preg_replace('/\bthe\s+party\b/i', 'you', $notes) ?? $notes;
    if ($speaker_name !== '') {
      $notes = $this->sanitizeQuestgiverObjectiveHintForSpeaker($notes, $speaker_name);
    }
    // Strip raw kebab-case or snake_case quest/entity IDs if any remain.
    $notes = preg_replace('/\b(?:quest|actor|room|scene)\s+[a-z0-9]+(?:[-_][a-z0-9]+)+\b/i', 'that task', $notes) ?? $notes;
    return trim($notes);
  }

  /**
   * Build direct-entry storyline lead dialogue for primary quest givers.
   */
  protected function buildDirectEntryStorylineLeadDialogue(
    int $campaign_id,
    string $entity_ref,
    string $display_name,
    string $player_message = '',
    string $room_id = '',
    array $dungeon_data = [],
    ?int $character_id = NULL
  ): ?string {
    $contacts = $this->loadDirectEntryStorylineContacts($campaign_id, $entity_ref);
    if ($contacts === []) {
      return NULL;
    }

    $selected_contact = $contacts[0] ?? NULL;
    if ($player_message !== '') {
      $mentioned = $this->selectMentionedBrokeredStorylineContacts($contacts, $player_message, 1, 1);
      if ($mentioned !== []) {
        $selected_contact = $mentioned[0];
      }
    }
    if (!is_array($selected_contact)) {
      return NULL;
    }

    $this->materializeBrokeredStorylineOffer(
      $campaign_id,
      $entity_ref,
      $display_name,
      $room_id,
      $dungeon_data,
      $selected_contact,
      $character_id
    );

    $storyline_name = trim((string) ($selected_contact['name'] ?? ''));
    $raw_summary = trim((string) (
      $selected_contact['entry_point']['trigger_text']
      ?? $selected_contact['entry_point']['detail_summary']
      ?? ''
    ));
    $summary = $this->sanitizeStorylineLeadNotesForDialogue($raw_summary, $display_name);
    if ($storyline_name === '' && $summary === '') {
      return NULL;
    }

    $clauses = [];
    if ($storyline_name !== '') {
      $clauses[] = 'I do. For ' . $storyline_name;
    }
    else {
      $clauses[] = 'I do';
    }
    if ($summary !== '') {
      $clauses[] = $this->trimNpcDialogueClause($summary);
    }

    return '"' . implode('. ', $clauses) . '."';
  }

  /**
   * Materialize a canonical offered quest when a broker surfaces a storyline lead.
   */
  protected function materializeBrokeredStorylineOffer(
    int $campaign_id,
    string $entity_ref,
    string $display_name,
    string $room_id,
    array $dungeon_data,
    array $selected_contact,
    ?int $character_id = NULL
  ): void {
    $storyline_template_id = trim((string) ($selected_contact['template_id'] ?? $selected_contact['storyline_id'] ?? ''));
    if (
      $campaign_id <= 0
      || $storyline_template_id === ''
      || !\Drupal::hasService('dungeoncrawler_content.quest_generator')
    ) {
      return;
    }
    $activation_character_id = $character_id !== NULL
      ? $this->resolveQuestActivationCharacterId($campaign_id, (int) $character_id)
      : NULL;

    $storyline_data = $this->loadBrokeredContactStorylineData($campaign_id, $selected_contact);
    $quest_template_id = $this->resolveBrokeredStorylinePrimaryQuestTemplateId($storyline_template_id, $selected_contact, $storyline_data);
    if ($quest_template_id === '') {
      return;
    }
    $version = $storyline_data === NULL ? NULL : StorylineManagerService::capturedQuestVersion($storyline_data, $quest_template_id);
    $quest_storyline_id = $version !== NULL ? trim((string) ($selected_contact['storyline_id'] ?? '')) : NULL;
    if ($quest_storyline_id === '') {
      $quest_storyline_id = NULL;
    }
    if ($version === NULL) {
      $this->assertCanonicalQuestTemplateReferenceExists(
        $campaign_id,
        $quest_template_id,
        $room_id,
        'brokered_storyline_lead'
      );
    }

    $this->requireStorylineQuestLifecycleService()
      ->ensureOfferedQuestFromTemplate($campaign_id, $quest_template_id, function () use (
      $campaign_id,
      $quest_template_id,
      $entity_ref,
      $display_name,
      $room_id,
      $dungeon_data,
      $selected_contact,
      $version,
      $quest_storyline_id
    ): array {

      /** @var \Drupal\dungeoncrawler_content\Service\QuestGeneratorService $quest_generator */
      $quest_generator = \Drupal::service('dungeoncrawler_content.quest_generator');
      $canonical_room_id = trim((string) (
        $selected_contact['lead_location']['location_id']
        ?? $selected_contact['lead_location']['scene_id']
        ?? $selected_contact['quest_giver']['relationship_state']['scene_id']
        ?? $selected_contact['lead_location']['chapter_id']
        ?? $this->resolveRoomSlugForQuery($campaign_id, $room_id, $dungeon_data)
        ?? $room_id
      ));
      if ($canonical_room_id === '') {
        $canonical_room_id = 'tavern_entrance';
      }
      $giver_npc_id = $this->resolveCampaignQuestgiverNpcId($campaign_id, $entity_ref, $display_name, $room_id, $dungeon_data);
      $generation_context = [
        'location' => $canonical_room_id,
        'initial_status' => 'offered',
        'dungeon_data' => $dungeon_data,
      ];
      if ($version !== NULL) {
        $generation_context['quest_template_version'] = $version;
        if ($quest_storyline_id !== NULL) {
          $generation_context['storyline_id'] = $quest_storyline_id;
        }
      }
      if ($giver_npc_id !== NULL) {
        $generation_context['giver_npc_id'] = $giver_npc_id;
      }

      return $quest_generator->generateQuestFromTemplate($quest_template_id, $campaign_id, $generation_context);
    }, $activation_character_id, NULL, $version, $quest_storyline_id);
  }

  /**
   * Loads the campaign storyline snapshot associated with a contact.
   */
  protected function loadBrokeredContactStorylineData(int $campaign_id, array $contact): ?array {
    $storyline_id = trim((string) ($contact['storyline_id'] ?? ''));
    if ($storyline_id === '') {
      return NULL;
    }
    $storyline_json = $this->database->select('dc_campaign_storylines', 's')
      ->fields('s', ['storyline_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('storyline_id', $storyline_id)
      ->execute()->fetchField();
    if ($storyline_json === FALSE) {
      return NULL;
    }
    $storyline_data = json_decode((string) $storyline_json, TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($storyline_data)) {
      throw new \UnexpectedValueException('storyline_runtime_data_invalid:' . $storyline_id);
    }
    return $storyline_data;
  }

  /**
   * Resolve the quest template to materialize for one brokered storyline lead.
   */
  protected function resolveBrokeredStorylinePrimaryQuestTemplateId(string $storyline_template_id, array $selected_contact, ?array $storyline_data = NULL): string {
    $storyline_template_id = trim($storyline_template_id);
    if ($storyline_template_id === '') {
      return '';
    }

    $preferred_scene_id = trim((string) (
      $selected_contact['quest_giver']['relationship_state']['scene_id']
      ?? $selected_contact['broker']['relationship_state']['scene_id']
      ?? ''
    ));
    if (in_array($storyline_data['metadata']['quest_capture_contract'] ?? NULL, ['published-v1', 'draft-v1'], TRUE)) {
      if ($preferred_scene_id !== '') {
        foreach ((array) ($storyline_data['linked_quests'] ?? []) as $quest_id => $link) {
          if (is_array($link) && ($link['scene_id'] ?? NULL) === $preferred_scene_id) {
            return (string) $quest_id;
          }
        }
      }
      return trim((string) ($storyline_data['questline']['primary_quest_id']
        ?? $storyline_data['questline']['ordered_quest_ids'][0]
        ?? ''));
    }

    $schema = $this->database->schema();
    if (
      !$schema->tableExists('dc_canonical_storylines')
      || !$schema->tableExists('dc_canonical_storyline_quests')
    ) {
      throw new \RuntimeException(
        'Canonical storyline tables are required for brokered quest-template resolution.'
      );
    }

    $template_row = $this->database->select('dc_canonical_storylines', 's')
      ->fields('s', ['primary_quest_id'])
      ->condition('template_id', $storyline_template_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($template_row)) {
      return '';
    }

    if ($preferred_scene_id !== '') {
      $scene_quest = $this->database->select('dc_canonical_storyline_quests', 'sq')
        ->fields('sq', ['quest_template_id'])
        ->condition('storyline_template_id', $storyline_template_id)
        ->condition('scene_id', $preferred_scene_id)
        ->orderBy('id', 'ASC')
        ->range(0, 1)
        ->execute()
        ->fetchField();
      $scene_quest = trim((string) $scene_quest);
      if ($scene_quest !== '') {
        return $scene_quest;
      }
    }

    $primary_quest_id = trim((string) ($template_row['primary_quest_id'] ?? ''));
    if ($primary_quest_id !== '') {
      return $primary_quest_id;
    }

    $first_quest = $this->database->select('dc_canonical_storyline_quests', 'sq')
      ->fields('sq', ['quest_template_id'])
      ->condition('storyline_template_id', $storyline_template_id)
      ->orderBy('id', 'ASC')
      ->range(0, 1)
      ->execute()
      ->fetchField();
    $first_quest = trim((string) $first_quest);
    if ($first_quest !== '') {
      return $first_quest;
    }

    return '';
  }

  /**
   * Bootstrap a new storyline lead directly from the active questgiver.
   */

  protected function buildGeneratedStorylineLeadDialogue(
    int $campaign_id,
    string $entity_ref,
    string $display_name,
    string $player_message,
    string $normalized_message,
    string $room_id = '',
    ?int $character_id = NULL
  ): ?string {
    if (!$this->looksLikeStorylineBootstrapRequest($normalized_message)) {
      return NULL;
    }

    $existing = $this->loadExistingQuestgiverStoryline($campaign_id, $entity_ref);
    if ($existing !== NULL) {
      return '"' . ($display_name !== '' ? $display_name . ' nods. ' : '')
        . 'I already gave you the first thread. Start with ' . ((string) ($existing['name'] ?? 'that lead')) . '."';
    }

    if ($this->storylineGenerationService === NULL) {
      $this->logger->notice(
        'Storyline generation bootstrap skipped for {campaign_id}/{entity_ref}; storyline service unavailable.',
        [
          'campaign_id' => $campaign_id,
          'entity_ref' => $entity_ref,
        ]
      );
      return NULL;
    }

    $result = $this->storylineGenerationService->bootstrapCampaignStoryline($campaign_id, [
      'prompt' => $player_message,
      'speaker_npc_id' => $entity_ref,
      'speaker_name' => $display_name,
      'lead_location_id' => $room_id,
      'character_id' => $character_id,
      'source' => 'npc-storyline-bootstrap',
      'status' => 'bootstrapping',
    ]);
    $storyline = is_array($result['storyline'] ?? NULL) ? $result['storyline'] : [];
    $initial_quest = is_array($result['initial_quest'] ?? NULL) ? $result['initial_quest'] : [];
    $storyline_data = is_array($storyline['storyline_data'] ?? NULL) ? $storyline['storyline_data'] : [];
    $outline = is_array($storyline_data['metadata']['generated_outline'] ?? NULL) ? $storyline_data['metadata']['generated_outline'] : [];
    $entry = is_array($outline['entry_dungeon'] ?? NULL) ? $outline['entry_dungeon'] : [];
    $lead_name = trim((string) ($entry['name'] ?? $storyline['name'] ?? 'the first lead'));
    $lead_hint = trim((string) ($entry['lead_location_hint'] ?? 'Follow the first dungeon entrance.'));
    $quest_name = trim((string) ($initial_quest['quest_name'] ?? ''));
    $objective_lines = $initial_quest !== [] ? $this->extractQuestObjectiveDescriptions($initial_quest) : [];
    $objective_hint = trim((string) ($objective_lines[0] ?? ''));

    $clauses = [];
    if ($quest_name !== '') {
      $clauses[] = 'I have an assignment for you: ' . $quest_name;
    }
    if ($objective_hint !== '') {
      $clauses[] = $this->trimNpcDialogueClause($objective_hint);
    }
    $clauses[] = 'Start with ' . $lead_name;
    if ($lead_hint !== '') {
      $clauses[] = $this->trimNpcDialogueClause($lead_hint);
    }

    return '"'
      . implode('. ', array_filter($clauses, static fn(string $clause): bool => trim($clause) !== '')) . '."';
  }

  /**
   * Offer an existing campaign quest from the active questgiver before bootstrap.
   */

  protected function buildAvailableQuestgiverQuestDialogue(
    int $campaign_id,
    string $entity_ref,
    string $display_name,
    string $room_id,
    array $dungeon_data = [],
    ?int $character_id = NULL,
    bool $materialize = TRUE
  ): ?string {
    $giver_npc_id = $this->resolveCampaignQuestgiverNpcId($campaign_id, $entity_ref, $display_name, $room_id, $dungeon_data);
    if ($giver_npc_id === NULL) {
      return NULL;
    }

    if ($materialize) {
      $this->ensureQuestgiverRoomQuestsMaterialized($campaign_id, $giver_npc_id, $room_id, $dungeon_data, $character_id);
    }

    $location_candidates = array_values(array_unique(array_filter([
      $this->resolveRoomSlugForQuery($campaign_id, $room_id, $dungeon_data),
      $room_id,
    ], static fn($value): bool => is_string($value) && $value !== '')));

    $query = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q', ['campaign_id', 'quest_id', 'source_template_id', 'quest_name', 'quest_description', 'generated_objectives', 'status', 'location_id', 'created_at'])
      ->condition('campaign_id', $campaign_id)
      ->condition('giver_npc_id', $giver_npc_id)
      ->condition('status', $this->getDialogueOpenQuestStatuses(), 'IN')
      ->range(0, 8);

    if ($location_candidates !== []) {
      $query->condition('location_id', $location_candidates, 'IN');
    }

    $rows = $query->execute()->fetchAll();
    if (!$rows) {
      return NULL;
    }

    $deduped_rows = [];
    foreach ($rows as $row) {
      if (!is_object($row)) {
        continue;
      }
      $template_key = trim((string) ($row->source_template_id ?? ''));
      if ($template_key === '') {
        $template_key = trim((string) ($row->quest_id ?? ''));
      }
      if ($template_key === '') {
        continue;
      }
      $status = strtolower((string) ($row->status ?? ''));
      $rank = $this->getDialogueOpenStatusRank($status);
      $created_at = (int) ($row->created_at ?? 0);
      if (!isset($deduped_rows[$template_key])) {
        $deduped_rows[$template_key] = ['rank' => $rank, 'created_at' => $created_at, 'row' => $row];
        continue;
      }
      $existing = $deduped_rows[$template_key];
      if (
        $rank < (int) ($existing['rank'] ?? PHP_INT_MAX)
        || ($rank === (int) ($existing['rank'] ?? PHP_INT_MAX) && $created_at >= (int) ($existing['created_at'] ?? 0))
      ) {
        $deduped_rows[$template_key] = ['rank' => $rank, 'created_at' => $created_at, 'row' => $row];
      }
    }

    $rows = array_values(array_map(static fn(array $entry): object => $entry['row'], $deduped_rows));

    usort($rows, function (object $a, object $b): int {
      $status_a = strtolower((string) ($a->status ?? ''));
      $status_b = strtolower((string) ($b->status ?? ''));
      if ($status_a !== $status_b) {
        return $this->getDialogueOpenStatusRank($status_a) <=> $this->getDialogueOpenStatusRank($status_b);
      }
      return strcmp((string) ($a->quest_name ?? ''), (string) ($b->quest_name ?? ''));
    });

    if ($rows !== [] && count($rows) > 1) {
      $non_meta_rows = array_values(array_filter(
        $rows,
        static fn(object $row): bool => strtolower(trim((string) ($row->source_template_id ?? ''))) !== 'tavern_storyline_leads'
      ));
      if ($non_meta_rows !== []) {
        $rows = $non_meta_rows;
      }
    }

    $lines = [];
    foreach ($rows as $row) {
      $line = $this->buildQuestgiverQuestDialogueLine($row, $display_name);
      if ($line === NULL) {
        continue;
      }
      $lines[] = $line;
      if (count($lines) >= 8) {
        break;
      }
    }

    if ($lines === []) {
      return NULL;
    }

    $lines = array_map(function (string $line): string {
      $line = trim($line);
      if ($line === '') {
        return '';
      }
      $line = $this->trimNpcDialogueClause($line);
      return $line !== '' ? $line . '.' : '';
    }, $lines);
    $lines = array_values(array_filter($lines, static fn(string $line): bool => $line !== ''));

    return '"' . implode("\n\n", $lines) . '"';
  }

  /**
   * Build the NPC-facing line for an offered or already-active quest.
   */

  protected function buildQuestgiverQuestDialogueLine(object $row, string $display_name = ''): ?string {
    $dialogue_variables = $this->buildQuestgiverDialogueTemplateVariables($row);
    $quest_name = $this->resolveQuestgiverDialogueTemplateTokens(
      trim((string) ($row->quest_name ?? '')),
      $dialogue_variables
    );
    if ($quest_name === '') {
      return NULL;
    }

    $objective_hint = $this->resolveQuestgiverDialogueTemplateTokens(
      $this->extractQuestgiverObjectiveHint((string) ($row->generated_objectives ?? '')),
      $dialogue_variables
    );
    $objective_hint = $this->sanitizeQuestgiverObjectiveHintForSpeaker($objective_hint, $display_name);
    $description_hint = $this->resolveQuestgiverDialogueTemplateTokens(
      trim((string) ($row->quest_description ?? '')),
      $dialogue_variables
    );
    $status = strtolower(trim((string) ($row->status ?? 'offered')));
    $normalized_quest_name = strtolower(preg_replace('/[^a-z0-9\s]+/i', '', $quest_name) ?? $quest_name);
    $normalized_objective = strtolower(preg_replace('/[^a-z0-9\s]+/i', '', $objective_hint) ?? $objective_hint);
    $objective_repeats_title = $normalized_quest_name !== ''
      && $normalized_objective !== ''
      && (
        str_starts_with($normalized_objective, $normalized_quest_name)
        || str_starts_with($normalized_quest_name, $normalized_objective)
        || similar_text($normalized_quest_name, $normalized_objective) / max(strlen($normalized_quest_name), 1) >= 0.72
      );

    // TODO: Replace generic questgiver phrasing with an actor-specific dialogue tree subsystem.
    if ($status === 'active') {
      $line = "You're currently working on " . $quest_name . '.';
      if ($objective_hint !== '' && !$objective_repeats_title) {
        $line .= ' ' . $this->trimNpcDialogueClause($objective_hint);
      }
      elseif ($description_hint !== '' && !$objective_repeats_title) {
        $line .= ' ' . $this->trimNpcDialogueClause($description_hint);
      }
      return $line;
    }

    if ($objective_repeats_title && $objective_hint !== '') {
      return 'I have an assignment for you: ' . $this->trimNpcDialogueClause($objective_hint);
    }

    $line = 'I have an assignment for you: ' . $quest_name . '.';
    if ($objective_hint !== '') {
      $line .= ' ' . $this->trimNpcDialogueClause($objective_hint);
    }
    elseif ($description_hint !== '') {
      $line .= ' ' . $this->trimNpcDialogueClause($description_hint);
    }

    return $line;
  }

  /**
   * Remove self-referential "speak to {current speaker}" objective prefixes.
   */

  protected function sanitizeQuestgiverObjectiveHintForSpeaker(string $objective_hint, string $display_name): string {
    $objective_hint = $this->trimNpcDialogueClause($objective_hint);
    if ($objective_hint === '') {
      return '';
    }

    $display_name = trim($display_name);
    if ($display_name === '') {
      return $objective_hint;
    }

    $display_name = preg_replace('/\s+/', ' ', $display_name) ?? $display_name;
    $objective_hint = preg_replace('/\s+/', ' ', $objective_hint) ?? $objective_hint;

    $name_candidates = [$display_name];
    foreach (explode(' ', $display_name) as $token) {
      $token = trim($token, " \t\n\r\0\x0B,.;:!?\"'()");
      if (strlen($token) >= 4 && !in_array(strtolower($token), ['the', 'and', 'for', 'with', 'from'], TRUE)) {
        $name_candidates[] = $token;
      }
    }
    $name_candidates = array_values(array_unique($name_candidates));
    $escaped_names = array_map(static fn(string $name): string => preg_quote($name, '/'), $name_candidates);
    $name_pattern = '(?:' . implode('|', $escaped_names) . ')';

    $self_reference_prefix = '/^(?:speak|talk)\s+(?:to|with)\s+' . $name_pattern . '(?:\b|[,:;\.\!\?\-])\s*(?:and\s+)?/i';
    $rewritten = preg_replace($self_reference_prefix, '', $objective_hint, 1, $replacement_count);
    if (is_string($rewritten) && $replacement_count > 0) {
      $rewritten = $this->trimNpcDialogueClause($rewritten);
      if ($rewritten === '') {
        return '';
      }

      // Avoid pronoun-only remnants after removing "Speak to {current NPC}".
      $rewritten = preg_replace('/\b(his|her|their)\b/i', 'a', $rewritten, 1) ?? $rewritten;
      $rewritten = preg_replace('/\s{2,}/', ' ', $rewritten) ?? $rewritten;

      return ucfirst($rewritten);
    }

    // Rewrite self-referential "Question/Ask/Consult {NPC} about X" into first-person.
    $ask_about_prefix = '/^(?:question|ask|consult|check\s+with|confront)\s+' . $name_pattern . '(?:\'s)?\s+(about|regarding|for|on)\s+/i';
    $rewritten_ask = preg_replace($ask_about_prefix, 'Ask me $1 ', $objective_hint, 1, $ask_count);
    if (is_string($rewritten_ask) && $ask_count > 0) {
      $rewritten_ask = $this->trimNpcDialogueClause($rewritten_ask);
      $rewritten_ask = preg_replace('/\s{2,}/', ' ', $rewritten_ask) ?? $rewritten_ask;
      return ucfirst($rewritten_ask);
    }

    // Rewrite trailing third-person references like "Return the wine to {NPC}" -> "Return the wine to me".
    $trailing_ref = '/\b(to|with|for|from)\s+' . $name_pattern . '\b/i';
    $rewritten_trailing = preg_replace($trailing_ref, '$1 me', $objective_hint, 1, $trailing_count);
    if (is_string($rewritten_trailing) && $trailing_count > 0) {
      $rewritten_trailing = $this->trimNpcDialogueClause($rewritten_trailing);
      $rewritten_trailing = preg_replace('/\s{2,}/', ' ', $rewritten_trailing) ?? $rewritten_trailing;
      return ucfirst($rewritten_trailing);
    }

    return $objective_hint;
  }

  /**
   * Resolve concrete values for template placeholders used in questgiver dialogue.
   *
   * @return array<string,string>
   *   Token map such as ['item_name' => 'Wine Bottles', 'target_count' => '5'].
   */
  protected function buildQuestgiverDialogueTemplateVariables(object $row): array {
    $campaign_id = (int) ($row->campaign_id ?? 0);
    $location_id = trim((string) ($row->location_id ?? ''));
    $template_id = trim((string) ($row->source_template_id ?? ''));
    if ($campaign_id <= 0 || $location_id === '' || $template_id === '') {
      return [];
    }

    $hints = $this->loadQuestgiverDialogueAssociationHintsFromCampaignRoom($campaign_id, $location_id, $template_id);
    $canonical_hints = $this->loadQuestgiverDialogueAssociationHintsFromCanonicalRoom($location_id, $template_id);
    if ($hints === []) {
      $hints = $canonical_hints;
    }
    elseif ($canonical_hints !== []) {
      foreach ($canonical_hints as $key => $value) {
        if (!isset($hints[$key]) || trim((string) $hints[$key]) === '') {
          $hints[$key] = $value;
        }
      }
    }

    return $hints;
  }

  /**
   * Read quest-association item/title hints from a campaign room instance.
   *
   * @return array<string,string>
   */
  protected function loadQuestgiverDialogueAssociationHintsFromCampaignRoom(int $campaign_id, string $location_id, string $template_id): array {
    if (
      $campaign_id <= 0
      || $location_id === ''
      || $template_id === ''
      || !$this->database->schema()->tableExists('dc_campaign_rooms')
    ) {
      return [];
    }

    $row = $this->database->select('dc_campaign_rooms', 'r')
      ->fields('r', ['name', 'contents_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $location_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      return [];
    }

    return $this->extractQuestgiverDialogueAssociationHints(
      (string) ($row['name'] ?? ''),
      json_decode((string) ($row['contents_data'] ?? '{}'), TRUE),
      $template_id
    );
  }

  /**
   * Read quest-association item/title hints from canonical room content.
   *
   * @return array<string,string>
   */
  protected function loadQuestgiverDialogueAssociationHintsFromCanonicalRoom(string $location_id, string $template_id): array {
    if ($location_id === '' || $template_id === '') {
      return [];
    }

    $query = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['name', 'contents_data']);
    $query->condition(
      $query->orConditionGroup()
        ->condition('room_id', $location_id)
        ->condition('source_room_id', $location_id)
    );
    $row = $query->range(0, 1)->execute()->fetchAssoc();
    if (!is_array($row)) {
      return [];
    }

    return $this->extractQuestgiverDialogueAssociationHints(
      (string) ($row['name'] ?? ''),
      json_decode((string) ($row['contents_data'] ?? '{}'), TRUE),
      $template_id
    );
  }

  /**
   * Build dialogue placeholder hints from room contents.
   *
   * @param mixed $decoded_contents
   *   Decoded room contents payload.
   *
   * @return array<string,string>
   */
  protected function extractQuestgiverDialogueAssociationHints(string $room_name, $decoded_contents, string $template_id): array {
    $contents = is_array($decoded_contents) ? $decoded_contents : [];
    if ($contents === []) {
      return [];
    }

    $hints = [];
    $room_name = trim($room_name);
    if ($room_name !== '') {
      $hints['room_name'] = $room_name;
    }

    foreach ((array) ($contents['npcs'] ?? []) as $npc) {
      if (!is_array($npc)) {
        continue;
      }
      foreach ((array) ($npc['quests'] ?? []) as $quest) {
        if (!is_array($quest) || trim((string) ($quest['quest_id'] ?? '')) !== $template_id) {
          continue;
        }
        $item_name = $this->deriveQuestgiverDialogueItemNameFromQuestLabel((string) ($quest['title'] ?? ''));
        if ($item_name !== '') {
          $hints['item_name'] = $item_name;
        }
      }
    }

    $associated_item_names = [];
    foreach ((array) ($contents['items'] ?? []) as $item) {
      if (!is_array($item)) {
        continue;
      }
      $quest_association = trim((string) ($item['quest_association'] ?? ''));
      $name = trim((string) ($item['name'] ?? ''));
      $item_id = trim((string) ($item['content_id'] ?? $item['id'] ?? ''));
      if (($quest_association === '' || $name === '' || $name === 'Unknown') && $item_id !== '') {
        $reg_row = $this->database->select('dungeoncrawler_content_registry', 'r')
          ->fields('r', ['name', 'schema_data'])
          ->condition('content_type', 'item')
          ->condition('content_id', $item_id)
          ->range(0, 1)
          ->execute()
          ->fetchAssoc();
        if (is_array($reg_row)) {
          $reg_schema = json_decode((string) ($reg_row['schema_data'] ?? '{}'), TRUE);
          if ($quest_association === '' && is_array($reg_schema)) {
            $quest_association = trim((string) ($reg_schema['quest_association'] ?? ''));
          }
          if ($name === '' || $name === 'Unknown') {
            $name = trim((string) ($reg_row['name'] ?? ($reg_schema['name'] ?? '')));
          }
        }
      }
      if ($quest_association !== $template_id) {
        continue;
      }
      if ($name !== '') {
        $associated_item_names[$name] = ($associated_item_names[$name] ?? 0) + 1;
      }
    }
    if ($associated_item_names !== []) {
      arsort($associated_item_names);
      $hints['item_name'] = $hints['item_name'] ?? (string) array_key_first($associated_item_names);
      $hints['target_count'] = (string) array_sum($associated_item_names);
    }

    return $hints;
  }

  /**
   * Derive a concrete item name from a questgiver-facing quest title.
   */
  protected function deriveQuestgiverDialogueItemNameFromQuestLabel(string $label): string {
    $label = trim($label);
    if ($label === '') {
      return '';
    }
    if (preg_match('/^(?:collect|gather|recover|find|bring)\s+(.+)$/i', $label, $matches) !== 1) {
      return $label;
    }
    return trim((string) ($matches[1] ?? ''));
  }

  /**
   * Resolve supported template tokens in dialogue text.
   */
  protected function resolveQuestgiverDialogueTemplateTokens(string $value, array $variables): string {
    if ($value === '' || $variables === []) {
      return $value;
    }
    foreach ($variables as $key => $resolved_value) {
      if (!is_string($resolved_value) || $resolved_value === '') {
        continue;
      }
      $value = str_replace('{' . $key . '}', $resolved_value, $value);
    }
    return $value;
  }

  /**
   * Apply deterministic quest state changes when a questgiver directly surfaces room quests.
   */

  protected function applyDirectQuestgiverDialogueQuestState(
    int $campaign_id,
    ?int $character_id,
    string $entity_ref,
    string $display_name,
    string $room_id,
    array $dungeon_data = []
  ): void {
    if ($campaign_id <= 0 || !$this->questTracker || !$character_id || $character_id <= 0) {
      return;
    }

    $giver_npc_id = $this->resolveCampaignQuestgiverNpcId($campaign_id, $entity_ref, $display_name, $room_id, $dungeon_data);
    if ($giver_npc_id === NULL) {
      return;
    }

    $location_candidates = array_values(array_unique(array_filter([
      $this->resolveRoomSlugForQuery($campaign_id, $room_id, $dungeon_data),
      $room_id,
    ], static fn($value): bool => is_string($value) && $value !== '')));

    $query = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('campaign_id', $campaign_id)
      ->condition('giver_npc_id', $giver_npc_id)
      ->condition('status', $this->getDialogueOpenQuestStatuses(), 'IN');

    if ($location_candidates !== []) {
      $query->condition('location_id', $location_candidates, 'IN');
    }

    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as $quest) {
      if (is_array($quest)) {
        $this->applyQuestgiverLeadTouchpoint($campaign_id, (int) $character_id, $room_id, $quest);
      }
    }
  }

  /**
   * Redirect a specific lead request toward the in-room questgiver who matches it.
   */

  protected function buildAlternateQuestLeadRedirectDialogue(
    int $campaign_id,
    string $entity_ref,
    string $display_name,
    string $player_message,
    string $room_id,
    array $dungeon_data = []
  ): ?string {
    $current_giver_npc_id = $this->resolveCampaignQuestgiverNpcId($campaign_id, $entity_ref, $display_name, $room_id, $dungeon_data);
    $candidates = $this->loadRoomQuestLeadCandidates($campaign_id, $room_id, $dungeon_data);
    $best_match = $this->selectBestMatchingQuestLeadCandidate($player_message, $candidates, $current_giver_npc_id ? [$current_giver_npc_id] : []);
    if ($best_match === NULL) {
      return NULL;
    }

    $giver_name = $this->resolveQuestgiverDisplayNameByNpcId(
      $campaign_id,
      (int) ($best_match['giver_npc_id'] ?? 0),
      trim((string) ($best_match['giver_name'] ?? ''))
    );
    if ($giver_name === '') {
      return NULL;
    }

    return '"That sounds like ' . $giver_name . '\'s work. Talk to ' . $giver_name . ' directly."';
  }

  /**
   * Materialize canonical quest rows for quests authored directly on a room questgiver.
   */

  protected function ensureQuestgiverRoomQuestsMaterialized(int $campaign_id, int $giver_npc_id, string $room_id, array $dungeon_data = [], ?int $character_id = NULL): void {
    if ($campaign_id <= 0 || $giver_npc_id <= 0 || $room_id === '') {
      return;
    }

    $giver_row = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'instance_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('id', $giver_npc_id)
      ->condition('type', 'npc')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($giver_row)) {
      return;
    }

    $giver_content_id = preg_replace('/^npc_/', '', trim((string) ($giver_row['instance_id'] ?? '')));
    if (!is_string($giver_content_id) || $giver_content_id === '') {
      return;
    }

    $canonical_room_id = $this->resolveRoomSlugForQuery($campaign_id, $room_id, $dungeon_data) ?? $room_id;
    $room_query = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['environment_tags', 'contents_data']);
    $room_or = $room_query->orConditionGroup()
      ->condition('room_id', $canonical_room_id)
      ->condition('source_room_id', $canonical_room_id);
    $room_row = $room_query
      ->condition($room_or)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($room_row)) {
      return;
    }

    $contents = json_decode((string) ($room_row['contents_data'] ?? '{}'), TRUE);
    if (!is_array($contents)) {
      return;
    }

    $template_ids = [];
    foreach ((array) ($contents['npcs'] ?? []) as $npc) {
      if (!is_array($npc) || trim((string) ($npc['content_id'] ?? '')) !== $giver_content_id) {
        continue;
      }
      foreach ((array) ($npc['quests'] ?? []) as $quest) {
        $template_id = trim((string) ($quest['quest_id'] ?? ''));
        if ($template_id !== '') {
          $template_ids[] = $template_id;
        }
      }
      break;
    }
    if ($template_ids === []) {
      $template_ids = match ($giver_content_id) {
        'tavern_keeper' => ['gather_wine', 'gather_torch_components', 'tavern_storyline_leads'],
        'scholar_npc' => ['collect_spellbooks', 'stabilize_arcane_resonance'],
        'gribbles_rindsworth' => ['follow_the_whispers', 'recover_blackmail_ledger'],
        default => [],
      };
    }

    $template_ids = array_values(array_unique($template_ids));
    if ($template_ids === [] || !\Drupal::hasService('dungeoncrawler_content.quest_generator')) {
      return;
    }
    foreach ($template_ids as $template_id) {
      $this->assertCanonicalQuestTemplateReferenceExists(
        $campaign_id,
        $template_id,
        $canonical_room_id,
        'room_npc_quest_reference'
      );
    }

    $open_statuses = $this->getDialogueOpenQuestStatuses();
    $existing_open_templates = [];
    $existing_rows = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q', ['source_template_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('source_template_id', $template_ids, 'IN')
      ->condition('status', $open_statuses, 'IN')
      ->execute()
      ->fetchCol();
    foreach ($existing_rows as $existing_template_id) {
      $normalized_existing_template_id = trim((string) $existing_template_id);
      if ($normalized_existing_template_id !== '') {
        $existing_open_templates[$normalized_existing_template_id] = TRUE;
      }
    }

    /** @var \Drupal\dungeoncrawler_content\Service\QuestGeneratorService $quest_generator */
    $quest_generator = \Drupal::service('dungeoncrawler_content.quest_generator');
    $environment_tags = json_decode((string) ($room_row['environment_tags'] ?? '[]'), TRUE);
    $environment_tags = is_array($environment_tags) ? $environment_tags : [];
    $activation_character_id = $character_id !== NULL
      ? $this->resolveQuestActivationCharacterId($campaign_id, (int) $character_id)
      : NULL;

    foreach ($template_ids as $template_id) {
      if (!empty($existing_open_templates[$template_id])) {
        continue;
      }
      if ($this->requireStorylineQuestLifecycleService()->hasCompletedQuestForTemplate($campaign_id, $template_id)) {
        $this->logger->info('Quest template {template_id} already completed in campaign {campaign_id}; skipping room materialization.', [
          'template_id' => $template_id,
          'campaign_id' => $campaign_id,
        ]);
        continue;
      }
      $this->requireStorylineQuestLifecycleService()
        ->ensureOfferedQuestFromTemplate($campaign_id, $template_id, function () use (
        $campaign_id,
        $template_id,
        $quest_generator,
        $canonical_room_id,
        $environment_tags,
        $giver_npc_id,
        $dungeon_data
      ): array {
        return $quest_generator->generateQuestFromTemplate($template_id, $campaign_id, [
          'party_level' => 1,
          'difficulty' => 'moderate',
          'location' => $canonical_room_id,
          'location_tags' => $environment_tags,
          'giver_npc_id' => $giver_npc_id,
          'initial_status' => 'offered',
          'dungeon_data' => $dungeon_data,
        ]);
      }, $activation_character_id);

    }
  }

  /**
   * Resolve quest lifecycle service from RoomChat service context.
   */
  protected function requireStorylineQuestLifecycleService(): StorylineQuestLifecycleService {
    if ($this->storylineQuestLifecycleService === NULL) {
      throw new \RuntimeException('StorylineQuestLifecycleService is required for quest lifecycle mutations.');
    }
    return $this->storylineQuestLifecycleService;
  }

  /**
   * Guard room-authored quest references against canonical template drift.
   */
  protected function assertCanonicalQuestTemplateReferenceExists(
    int $campaign_id,
    string $quest_template_id,
    string $room_id,
    string $source_context
  ): void {
    $normalized_template_id = trim($quest_template_id);
    if ($normalized_template_id === '') {
      throw new QuestTemplateReferenceIntegrityException(sprintf(
        'Quest template reference integrity violation: empty quest_template_id for campaign %d room %s source %s.',
        $campaign_id,
        $room_id !== '' ? $room_id : '(unknown)',
        $source_context
      ));
    }

    $schema = $this->database->schema();
    if (
      !$schema->tableExists('dc_canonical_quests')
      || !$schema->fieldExists('dc_canonical_quests', 'template_id')
    ) {
      throw new QuestTemplateReferenceIntegrityException(sprintf(
        'Quest template reference integrity violation: canonical quest table contract unavailable while resolving template %s (campaign %d room %s source %s).',
        $normalized_template_id,
        $campaign_id,
        $room_id !== '' ? $room_id : '(unknown)',
        $source_context
      ));
    }

    $exists = $this->database->select('dc_canonical_quests', 'q')
      ->fields('q', ['template_id'])
      ->condition('template_id', $normalized_template_id)
      ->range(0, 1)
      ->execute()
      ->fetchField();

    if (!is_string($exists) || trim($exists) === '') {
      throw new QuestTemplateReferenceIntegrityException(sprintf(
        'Quest template reference integrity violation: campaign %d room %s source %s references missing canonical quest template %s.',
        $campaign_id,
        $room_id !== '' ? $room_id : '(unknown)',
        $source_context,
        $normalized_template_id
      ));
    }
  }

  /**
   * Load candidate room quest leads that can satisfy a specific ask.
   */

  protected function loadRoomQuestLeadCandidates(int $campaign_id, string $room_id, array $dungeon_data = []): array {
    $location_candidates = array_values(array_unique(array_filter([
      $this->resolveRoomSlugForQuery($campaign_id, $room_id, $dungeon_data),
      $room_id,
    ], static fn($value): bool => is_string($value) && $value !== '')));

    $query = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q', ['quest_name', 'quest_description', 'generated_objectives', 'giver_npc_id', 'status'])
      ->condition('q.campaign_id', $campaign_id)
      ->condition('q.status', $this->getDialogueOpenQuestStatuses(), 'IN')
      ->range(0, 24);
    $query->leftJoin('dc_campaign_characters', 'c', 'c.id = q.giver_npc_id');
    $query->addField('c', 'name', 'giver_name');

    if ($location_candidates !== []) {
      $query->condition('q.location_id', $location_candidates, 'IN');
    }

    $rows = $query->execute()->fetchAll();
    return array_map(static fn(object $row): array => (array) $row, $rows ?: []);
  }

  /**
   * Return open quest statuses used by room dialogue pathways.
   *
   * @return array<int, string>
   *   Open status ids.
   */
  protected function getDialogueOpenQuestStatuses(): array {
    return ['active', 'ready_for_turn_in', 'offered', 'lead', 'available'];
  }

  /**
   * Rank open quest statuses for deterministic dialogue ordering.
   */
  protected function getDialogueOpenStatusRank(string $status): int {
    return match (strtolower(trim($status))) {
      'active' => 0,
      'ready_for_turn_in' => 1,
      'offered' => 2,
      'lead' => 3,
      'available' => 4,
      default => 99,
    };
  }

  /**
   * Pick the best alternate quest lead for a specific player request.
   */

  protected function selectBestMatchingQuestLeadCandidate(string $player_message, array $candidates, array $exclude_giver_npc_ids = []): ?array {
    $normalized_message = $this->normalizeQuestLeadMatchText($player_message);
    $specific_tokens = $this->extractSpecificQuestLeadTokens($normalized_message);
    if ($normalized_message === '' || $specific_tokens === [] || $candidates === []) {
      return NULL;
    }

    $best_match = NULL;
    $best_score = 0;
    foreach ($candidates as $candidate) {
      $giver_npc_id = (int) ($candidate['giver_npc_id'] ?? 0);
      if ($giver_npc_id > 0 && in_array($giver_npc_id, $exclude_giver_npc_ids, TRUE)) {
        continue;
      }

      $quest_name = $this->normalizeQuestLeadMatchText((string) ($candidate['quest_name'] ?? ''));
      $quest_description = $this->normalizeQuestLeadMatchText((string) ($candidate['quest_description'] ?? ''));
      $objective_hint = $this->normalizeQuestLeadMatchText($this->extractQuestgiverObjectiveHint((string) ($candidate['generated_objectives'] ?? '')));
      $haystacks = array_filter([$quest_name, $quest_description, $objective_hint]);
      if ($haystacks === []) {
        continue;
      }

      $score = 0;
      foreach ($specific_tokens as $token) {
        foreach ($haystacks as $haystack) {
          if (str_contains($haystack, $token)) {
            $score += ($haystack === $quest_name) ? 3 : 1;
            break;
          }
        }
      }

      if ($quest_name !== '' && str_contains($normalized_message, $quest_name)) {
        $score += 4;
      }

      if ($score <= $best_score) {
        continue;
      }

      $best_score = $score;
      $best_match = $candidate;
    }

    return $best_score > 0 ? $best_match : NULL;
  }

  /**
   * Extract topic tokens that indicate the player is already being specific.
   */

  protected function extractSpecificQuestLeadTokens(string $normalized_message): array {
    if ($normalized_message === '') {
      return [];
    }

    $generic_terms = array_flip([
      'quest', 'job', 'task', 'mission', 'reward', 'objective', 'work',
      'lead', 'contact', 'start', 'story', 'stories', 'storyline',
      'storylines', 'module', 'modules', 'looking', 'look', 'want',
      'need', 'after', 'where', 'find', 'talk', 'directly', 'got',
      'have', 'kind', 'does', 'know', 'work',
    ]);

    $tokens = array_values(array_filter(
      explode(' ', $normalized_message),
      static function (string $token) use ($generic_terms): bool {
        return strlen($token) >= 5 && !isset($generic_terms[$token]);
      }
    ));

    return array_values(array_unique($tokens));
  }

  /**
   * Loads brokered storyline contacts for an NPC that introduces module starts.
   */

  protected function loadBrokeredStorylineContacts(int $campaign_id, string $entity_ref): array {
    $canonical_entity_ref = $this->canonicalBrokeredStorylineEntityRef($entity_ref);
    if (!$this->relationshipManager || $canonical_entity_ref === NULL) {
      $this->logger->info('Brokered storyline contact load skipped: campaign={campaign_id} entity_ref={entity_ref} canonical_entity_ref={canonical_entity_ref} relationship_manager={relationship_manager}', [
        'campaign_id' => $campaign_id,
        'entity_ref' => $entity_ref,
        'canonical_entity_ref' => $canonical_entity_ref ?? '',
        'relationship_manager' => $this->relationshipManager ? 'yes' : 'no',
      ]);
      return [];
    }

    $contacts = $this->relationshipManager->getCampaignStorylineContacts($campaign_id, $canonical_entity_ref);
    $contacts = $this->filterOfferableBrokeredStorylineContacts($campaign_id, $contacts);
    $this->logger->info('Brokered storyline contacts loaded: campaign={campaign_id} entity_ref={entity_ref} canonical_entity_ref={canonical_entity_ref} contact_count={contact_count} contact_templates={contact_templates}', [
      'campaign_id' => $campaign_id,
      'entity_ref' => $entity_ref,
      'canonical_entity_ref' => $canonical_entity_ref,
      'contact_count' => count($contacts),
      'contact_templates' => implode(', ', array_values(array_filter(array_map(static function (array $contact): string {
        return (string) ($contact['template_id'] ?? $contact['storyline_id'] ?? '');
      }, $contacts)))),
    ]);
    return $contacts;
  }

  /**
   * Load offerable storyline contacts where this NPC is the primary entry contact.
   */
  protected function loadDirectEntryStorylineContacts(int $campaign_id, string $entity_ref): array {
    if ($campaign_id <= 0 || trim($entity_ref) === '') {
      return [];
    }

    $normalized_entity_ref = $this->normalizeQuestgiverIdentityToken($entity_ref);
    if ($normalized_entity_ref === '') {
      return [];
    }

    $rows = $this->database->select('dc_campaign_storylines', 's')
      ->fields('s', ['template_id', 'storyline_id', 'name', 'status', 'storyline_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('status', ['bootstrapping', 'available', 'active'], 'IN')
      ->orderBy('priority', 'DESC')
      ->orderBy('created_at', 'ASC')
      ->range(0, 25)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    $contacts = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $storyline_data = json_decode((string) ($row['storyline_data'] ?? '{}'), TRUE);
      if (!is_array($storyline_data)) {
        continue;
      }

      $entry_point = is_array($storyline_data['metadata']['generated_outline']['entry_point'] ?? NULL)
        ? $storyline_data['metadata']['generated_outline']['entry_point']
        : [];
      $primary_ref = trim((string) ($entry_point['primary_quest_giver_id'] ?? ''));
      if (
        $primary_ref === ''
        || $this->normalizeQuestgiverIdentityToken($primary_ref) !== $normalized_entity_ref
      ) {
        continue;
      }

      $template_id = trim((string) ($row['template_id'] ?? $row['storyline_id'] ?? ''));
      if ($template_id === '') {
        continue;
      }

      $storyline_name = trim((string) ($row['name'] ?? $storyline_data['name'] ?? $template_id));
      $primary_name = trim((string) (
        $entry_point['primary_quest_giver_name']
        ?? $this->resolveEntryPointQuestgiverNameFromStorylineContacts($storyline_data, $primary_ref)
      ));
      $primary_location_id = trim((string) ($entry_point['primary_location_id'] ?? ''));
      $primary_scene_id = trim((string) ($entry_point['primary_scene_id'] ?? ''));

      $contacts[] = [
        'template_id' => $template_id,
        'storyline_id' => trim((string) ($row['storyline_id'] ?? $template_id)),
        'name' => $storyline_name,
        'entry_point' => $entry_point,
        'quest_giver' => [
          'display_name' => $primary_name,
          'relationship_state' => [
            'scene_id' => $primary_location_id !== '' ? $primary_location_id : $primary_scene_id,
            'notes' => trim((string) ($entry_point['detail_summary'] ?? '')),
          ],
        ],
        'lead_location' => [
          'label' => $primary_location_id !== '' ? $primary_location_id : $primary_scene_id,
          'scene_id' => $primary_location_id !== '' ? $primary_location_id : $primary_scene_id,
          'chapter_id' => trim((string) ($entry_point['primary_chapter_id'] ?? '')),
          'notes' => trim((string) ($entry_point['trigger_text'] ?? $entry_point['detail_summary'] ?? '')),
        ],
      ];
    }

    return $this->filterOfferableBrokeredStorylineContacts($campaign_id, $contacts);
  }

  /**
   * Resolve questgiver display name from storyline contact declarations.
   */
  protected function resolveEntryPointQuestgiverNameFromStorylineContacts(array $storyline_data, string $primary_ref): string {
    $normalized_primary_ref = $this->normalizeQuestgiverIdentityToken($primary_ref);
    if ($normalized_primary_ref === '') {
      return '';
    }

    foreach ((array) ($storyline_data['contacts'] ?? []) as $contact) {
      if (!is_array($contact)) {
        continue;
      }
      $role = strtolower(trim((string) ($contact['role'] ?? '')));
      if ($role !== 'quest_giver') {
        continue;
      }
      $runtime_ref = trim((string) ($contact['runtime_entity_id'] ?? $contact['entity_id'] ?? ''));
      if (
        $runtime_ref !== ''
        && $this->normalizeQuestgiverIdentityToken($runtime_ref) === $normalized_primary_ref
      ) {
        return trim((string) ($contact['display_name'] ?? $contact['name'] ?? ''));
      }
    }

    return '';
  }

  /**
   * Filter brokered storyline contacts to templates that are still offerable.
   *
   * @param array<int, array<string, mixed>> $contacts
   *   Brokered contacts from relationship state.
   *
   * @return array<int, array<string, mixed>>
   *   Contacts whose primary quest template is not already completed.
   */
  protected function filterOfferableBrokeredStorylineContacts(int $campaign_id, array $contacts): array {
    if ($campaign_id <= 0 || $contacts === []) {
      return [];
    }

    $filtered = [];
    foreach ($contacts as $contact) {
      if (!is_array($contact)) {
        continue;
      }
      $storyline_template_id = trim((string) ($contact['template_id'] ?? $contact['storyline_id'] ?? ''));
      if ($storyline_template_id === '') {
        continue;
      }
      $storyline_data = $this->loadBrokeredContactStorylineData($campaign_id, $contact);
      $quest_template_id = $this->resolveBrokeredStorylinePrimaryQuestTemplateId($storyline_template_id, $contact, $storyline_data);
      if ($quest_template_id === '') {
        continue;
      }
      $version = $storyline_data === NULL ? NULL : StorylineManagerService::capturedQuestVersion($storyline_data, $quest_template_id);
      $quest_storyline_id = $version !== NULL ? trim((string) ($contact['storyline_id'] ?? '')) : '';
      if ($this->requireStorylineQuestLifecycleService()->hasCompletedQuestForTemplate($campaign_id, $quest_template_id, $version, $quest_storyline_id !== '' ? $quest_storyline_id : NULL)) {
        continue;
      }
      $filtered[] = $contact;
    }

    return array_values($filtered);
  }

  /**
   * Determine whether text is asking for quest, mission, or storyline leads.
   */

  protected function looksLikeQuestOrLeadRequest(string $normalized_message): bool {
    return $this->textContainsAny($normalized_message, [
      'quest', 'job', 'task', 'mission', 'reward', 'objective', 'work',
      'lead', 'contact', 'start', 'story', 'stories', 'storyline',
      'storylines', 'module', 'modules',
    ]);
  }

  /**
   * Detect short implied "any work?" follow-ups that omit explicit quest nouns.
   */

  protected function looksLikeImplicitLeadRequest(string $normalized_message): bool {
    if (str_contains($normalized_message, 'what about you')) {
      return TRUE;
    }

    return $this->textContainsAny($normalized_message, [
      'you have any',
      'got any',
      'any work',
      'any leads',
      'anything for me',
      'anything i can do',
      'anything available',
    ]);
  }

  /**
   * Determine whether the player is asking for a fresh storyline arc, not just any job.
   */

  protected function looksLikeStorylineBootstrapRequest(string $normalized_message): bool {
    if ($normalized_message === '') {
      return FALSE;
    }

    if ($this->textContainsAny($normalized_message, [
      'storyline',
      'story line',
      'campaign arc',
      'quest arc',
      'adventure arc',
      'main quest',
      'bigger quest',
      'bigger job',
      'long term job',
      'longer quest',
      'something bigger',
      'something major',
    ])) {
      return TRUE;
    }

    if ($this->looksLikeSpecificLeadLookup($normalized_message)) {
      return FALSE;
    }

    return $this->looksLikeGoalShapedStorylineAsk($normalized_message);
  }

  /**
   * Detect explicit requests for a new long-form goal, not a current lead lookup.
   */

  protected function looksLikeGoalShapedStorylineAsk(string $normalized_message): bool {
    $asks_for_new_work = $this->textContainsAny($normalized_message, [
      'looking for',
      'look for',
      'want',
      'need',
      'seeking',
      'after',
      'got any work',
      'any work',
      'any jobs',
      'something to do',
      'something dangerous',
    ]);
    if (!$asks_for_new_work) {
      return FALSE;
    }

    return (bool) preg_match('/\b(?:hunt|track|stop|find|recover|investigate|break|destroy|slay|deal with|help with)\b.{0,64}\b(?:cult|curse|relic|artifact|killer|necromancer|beast|bandit|ruin|mystery|plot|threat|conspiracy|warlord|dragon|missing)\b/u', $normalized_message);
  }

  /**
   * Detect asks that are about following an existing lead rather than starting a new arc.
   */

  protected function looksLikeSpecificLeadLookup(string $normalized_message): bool {
    return $this->textContainsAny($normalized_message, [
      'where is',
      'where can i find',
      'who should i talk to',
      'who do i talk to',
      'what room',
      'which room',
      'where do i go',
      'next step',
      'that quest',
      'this quest',
      'that lead',
      'follow up',
    ]);
  }

  /**
   * Find an existing generated storyline already attached to this questgiver.
   */

  protected function loadExistingQuestgiverStoryline(int $campaign_id, string $entity_ref): ?array {
    $rows = $this->database->select('dc_campaign_storylines', 's')
      ->fields('s')
      ->condition('campaign_id', $campaign_id)
      ->condition('status', ['bootstrapping', 'available', 'active'], 'IN')
      ->orderBy('created_at', 'DESC')
      ->range(0, 10)
      ->execute()
      ->fetchAllAssoc('storyline_id');

    foreach ($rows as $row) {
      $storyline_row = is_array($row) ? $row : (array) $row;
      $storyline_data = json_decode((string) ($storyline_row['storyline_data'] ?? '{}'), TRUE);
      if (!is_array($storyline_data)) {
        continue;
      }

      foreach ((array) ($storyline_data['contacts'] ?? []) as $contact) {
        if (
          is_array($contact)
          && (string) ($contact['role'] ?? '') === 'quest_giver'
          && strtolower(trim((string) ($contact['runtime_entity_id'] ?? ''))) === strtolower(trim($entity_ref))
        ) {
          $storyline_row['storyline_data'] = $storyline_data;
          return $storyline_row;
        }
      }
    }

    return NULL;
  }

  /**
   * Resolve the active campaign NPC row id for a canonical questgiver ref.
   */

  protected function resolveCampaignQuestgiverNpcId(
    int $campaign_id,
    string $entity_ref,
    string $display_name,
    string $room_id,
    array $dungeon_data = []
  ): ?int {
    $normalized_entity_ref = $this->normalizeQuestgiverIdentityToken($entity_ref);
    $normalized_display_name = $this->normalizeQuestgiverIdentityToken($display_name);
    $room_slug = $this->resolveRoomSlugForQuery($campaign_id, $room_id, $dungeon_data);
    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'name', 'role', 'instance_id', 'last_room_id', 'location_ref'])
      ->condition('campaign_id', $campaign_id)
      ->condition('type', 'npc');

    if ($room_id !== '' || $room_slug) {
      $room_match = $query->orConditionGroup();
      if ($room_id !== '') {
        $room_match->condition('last_room_id', $room_id);
      }
      if ($room_slug) {
        $room_match->condition('location_ref', $room_slug);
      }
      $query->condition($room_match);
    }

    $rows = $query->range(0, 16)->execute()->fetchAll();
    foreach ($rows as $row) {
      $resolved = $this->resolveCampaignCharacterNpcProfile($campaign_id, $row);
      $resolved_ref = strtolower(trim((string) ($resolved['entity_ref'] ?? '')));
      $resolved_display_name = trim((string) (($resolved['profile']['display_name'] ?? '')));
      if ($resolved_ref !== '' && $resolved_ref === strtolower(trim($entity_ref))) {
        return (int) ($row->id ?? 0) ?: NULL;
      }
      if (
        $normalized_entity_ref !== ''
        && $this->normalizeQuestgiverIdentityToken($resolved_ref) === $normalized_entity_ref
      ) {
        return (int) ($row->id ?? 0) ?: NULL;
      }
      if (
        $normalized_display_name !== ''
        && $this->normalizeQuestgiverIdentityToken($resolved_display_name) === $normalized_display_name
      ) {
        return (int) ($row->id ?? 0) ?: NULL;
      }
      if ($display_name !== '' && $resolved_display_name !== '' && $this->questgiverNamesLikelyAlias($display_name, $resolved_display_name)) {
        return (int) ($row->id ?? 0) ?: NULL;
      }

      $row_name = strtolower(trim((string) ($row->name ?? '')));
      if ($display_name !== '' && $row_name !== '' && $row_name === strtolower(trim($display_name))) {
        return (int) ($row->id ?? 0) ?: NULL;
      }
      if (
        $normalized_display_name !== ''
        && $this->normalizeQuestgiverIdentityToken((string) ($row->name ?? '')) === $normalized_display_name
      ) {
        return (int) ($row->id ?? 0) ?: NULL;
      }
      if ($display_name !== '' && $row_name !== '' && $this->questgiverNamesLikelyAlias($display_name, (string) ($row->name ?? ''))) {
        return (int) ($row->id ?? 0) ?: NULL;
      }
    }

    return NULL;
  }

  /**
   * Resolve a human-facing questgiver display name for redirect dialogue.
   */
  protected function resolveQuestgiverDisplayNameByNpcId(int $campaign_id, int $giver_npc_id, string $fallback_name = ''): string {
    if ($campaign_id <= 0 || $giver_npc_id <= 0) {
      return trim($fallback_name);
    }

    $row = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'name', 'role', 'instance_id', 'last_room_id', 'location_ref'])
      ->condition('campaign_id', $campaign_id)
      ->condition('id', $giver_npc_id)
      ->condition('type', 'npc')
      ->range(0, 1)
      ->execute()
      ->fetchObject();
    if (!is_object($row)) {
      return trim($fallback_name);
    }

    $resolved = $this->resolveCampaignCharacterNpcProfile($campaign_id, $row);
    $profile_name = trim((string) (($resolved['profile']['display_name'] ?? '')));
    if ($profile_name !== '') {
      return $profile_name;
    }

    $row_name = trim((string) ($row->name ?? ''));
    if ($row_name !== '') {
      return $row_name;
    }

    return trim($fallback_name);
  }

  /**
   * Normalize NPC identity strings for alias matching.
   */
  protected function normalizeQuestgiverIdentityToken(string $value): string {
    $value = strtolower(trim($value));
    if ($value === '') {
      return '';
    }
    $value = preg_replace('/^npc[_-]?/', '', $value) ?? $value;
    $value = preg_replace('/[_\\-]+/', ' ', $value) ?? $value;
    $value = preg_replace('/[^a-z0-9 ]+/', '', $value) ?? $value;
    $value = preg_replace('/\\b(the|npc)\\b/', ' ', $value) ?? $value;
    $value = preg_replace('/\\s+/', ' ', $value) ?? $value;
    return trim($value);
  }

  /**
   * Determine if two display names likely refer to the same questgiver alias.
   */
  protected function questgiverNamesLikelyAlias(string $left, string $right): bool {
    $tokenize = function (string $value): array {
      $value = $this->normalizeQuestgiverIdentityToken($value);
      if ($value === '') {
        return [];
      }
      $tokens = array_values(array_filter(explode(' ', $value), static fn(string $token): bool => strlen($token) >= 4));
      return array_values(array_unique($tokens));
    };

    $left_tokens = $tokenize($left);
    $right_tokens = $tokenize($right);
    if ($left_tokens === [] || $right_tokens === []) {
      return FALSE;
    }

    $overlap = array_values(array_intersect($left_tokens, $right_tokens));
    if ($overlap === []) {
      $is_grandmother_alias = static function (array $tokens): bool {
        $token_map = array_fill_keys($tokens, TRUE);
        if (isset($token_map['grandmother']) || isset($token_map['grandma'])) {
          return TRUE;
        }
        return isset($token_map['old']) && isset($token_map['lady']);
      };
      if ($is_grandmother_alias($left_tokens) && $is_grandmother_alias($right_tokens)) {
        return TRUE;
      }
      return FALSE;
    }

    foreach ($overlap as $token) {
      if (strlen($token) >= 6) {
        return TRUE;
      }
    }

    return count($overlap) >= 2;
  }

  /**
   * Extract a concise first objective hint from generated quest objectives.
   */

  protected function extractQuestgiverObjectiveHint(string $generated_objectives_json): string {
    $generated_objectives = json_decode($generated_objectives_json, TRUE);
    if (!is_array($generated_objectives)) {
      return '';
    }

    foreach ($generated_objectives as $phase) {
      if (!is_array($phase)) {
        continue;
      }
      $description = $this->findFirstObjectiveDescription((array) ($phase['objectives'] ?? []));
      if ($description !== '') {
        return $description;
      }
    }

    return '';
  }

  /**
   * Find the first non-empty description in a nested objective tree.
   */

  protected function findFirstObjectiveDescription(array $objectives, bool $require_incomplete = TRUE): string {
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      if ($require_incomplete && !empty($objective['completed'])) {
        $child_description = $this->findFirstObjectiveDescription((array) ($objective['children'] ?? []), TRUE);
        if ($child_description !== '') {
          return $child_description;
        }
        continue;
      }

      $description = trim((string) ($objective['description'] ?? $objective['objective_id'] ?? ''));
      if ($description !== '') {
        return $description;
      }

      $child_description = $this->findFirstObjectiveDescription((array) ($objective['children'] ?? []), $require_incomplete);
      if ($child_description !== '') {
        return $child_description;
      }
    }

    if ($require_incomplete) {
      return $this->findFirstObjectiveDescription($objectives, FALSE);
    }

    return '';
  }

  /**
   * Determine whether a room NPC should be treated as a quest/lead contact.
   */

  protected function npcSupportsQuestOrLeadDialogue(array $npc): bool {
    $role = strtolower((string) (($npc['profile']['role'] ?? $npc['entity']['role'] ?? '')));
    if ($this->npcSupportsQuestOrLeadRole($role)) {
      return TRUE;
    }

    $entity_ref = (string) ($npc['entity_ref'] ?? '');
    if ($this->isBrokeredStorylineNpcRef($entity_ref)) {
      return TRUE;
    }

    $motivations = strtolower((string) ($npc['profile']['motivations'] ?? ''));
    return $this->textContainsAny($motivations, [
      'work', 'guide', 'lead', 'quest', 'mission', 'objective', 'broker',
    ]);
  }

  /**
   * Determine whether a role label implies quest or guidance authority.
   */

  protected function npcSupportsQuestOrLeadRole(string $role): bool {
    return in_array(strtolower($role), ['quest_giver', 'guide'], TRUE);
  }

  /**
   * Normalize broker NPC aliases to the canonical storyline-contact key.
   */

  protected function canonicalBrokeredStorylineEntityRef(string $entity_ref): ?string {
    return $this->isBrokeredStorylineNpcRef($entity_ref)
      ? 'npc_tavern_keeper'
      : NULL;
  }

  /**
   * Determine whether an entity ref maps to the tavern broker NPC.
   */

  protected function isBrokeredStorylineNpcRef(string $entity_ref): bool {
    return in_array(strtolower(trim($entity_ref)), ['npc_tavern_keeper', 'tavern_keeper'], TRUE);
  }

  /**
   * Normalizes authored notes for short NPC dialogue clauses.
   */

  protected function trimNpcDialogueClause(string $value): string {
    $value = trim($value);
    $value = preg_replace('/\s+/', ' ', $value) ?? $value;
    return rtrim($value, ". \t\n\r\0\x0B");
  }

  /**
   * Gather all NPCs in the current room that have psychology profiles.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $room_id
   *   Room UUID.
   * @param array $dungeon_data
   *   Full dungeon data.
   *
   * @return array
   *   Array of ['entity_ref' => string, 'entity' => array, 'profile' => array].
   */

  protected function gatherRoomNpcsWithProfiles(int $campaign_id, string $room_id, array $dungeon_data): array {
    return RoomNpcProfileGatherer::gather(
      $campaign_id,
      $room_id,
      $dungeon_data,
      fn(string $ref): ?array => $this->psychologyService->loadProfile($campaign_id, $ref),
      fn(array &$result, array &$seen_refs, array &$seen_names, string $ref, array $entity, array $profile) => $this->registerGatheredRoomNpc(
        $result,
        $seen_refs,
        $seen_names,
        $ref,
        $entity,
        $this->enrichGatheredNpcProfileWithDisposition($campaign_id, $ref, $entity, $profile)
      ),
      fn(): array => $this->loadRoomCampaignNpcRows($campaign_id, $room_id, $dungeon_data),
      fn(object $row, array $seen_refs): array => $this->resolveCampaignCharacterNpcProfile($campaign_id, $row, $seen_refs),
      fn(string $message, array $context = []) => $this->logger->info($message, $context)
    );
  }

  /**
   * Load room-local NPC rows from dc_campaign_characters.
   *
   * @return array
   *   Character rows keyed with name/role/instance_id.
   */

  protected function loadRoomCampaignNpcRows(int $campaign_id, string $room_id, array $dungeon_data): array {
    $room_slug = $this->resolveRoomSlugForQuery($campaign_id, $room_id, $dungeon_data);
    $location_candidates = array_values(array_unique(array_filter([
      $room_slug,
      $room_id,
    ], static fn($value): bool => is_string($value) && $value !== '')));
    if ($location_candidates === []) {
      return [];
    }

    $query = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['name', 'role', 'instance_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('type', 'npc');
    // An NPC is where its location says it is; the room it was last seen in
    // does not make it present.
    return $query
      ->condition('location_ref', $location_candidates, 'IN')
      ->execute()
      ->fetchAll();
  }

  /**
   * Load authoritative action availability for the active character.
   */

  protected function loadCharacterActionAvailabilityContext(int $campaign_id, ?int $character_id): array {
    if ($campaign_id <= 0 || ($character_id ?? 0) <= 0 || !\Drupal::hasService('dungeoncrawler_content.game_coordinator')) {
      return [];
    }

    /** @var \Drupal\dungeoncrawler_content\Service\GameCoordinatorService $coordinator */
    $coordinator = \Drupal::service('dungeoncrawler_content.game_coordinator');
    $actor_id = $coordinator->resolveActorIdForCharacterId($campaign_id, (int) $character_id);
    if ($actor_id === NULL || trim($actor_id) === '') {
      return [];
    }

    $availability = $coordinator->getActionAvailabilityForActor($campaign_id, $actor_id);
    if (!is_array($availability)) {
      return [];
    }

    return [
      'available_actions' => is_array($availability['available_actions'] ?? NULL)
        ? $availability['available_actions']
        : [],
      'action_contract' => is_array($availability['action_contract'] ?? NULL)
        ? $availability['action_contract']
        : NULL,
    ];
  }

  /**
   * Build canonical grounding notes for named campaign actors in the active room.
   */

}
