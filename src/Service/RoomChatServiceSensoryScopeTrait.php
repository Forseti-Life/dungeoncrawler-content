<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Applies the sensory audience contract to room-chat persistence and prompts.
 */
trait RoomChatServiceSensoryScopeTrait {

  public function filterNormalizedChatMessagesForCharacter(
    array $messages,
    int $character_id,
    int $campaign_id = 0
  ): array {
    if ($character_id <= 0) {
      throw new \InvalidArgumentException(
        'Sensory chat filtering requires a character id.'
      );
    }
    return array_values(array_filter(
      $messages,
      function (mixed $message) use ($character_id, $campaign_id): bool {
        if (!is_array($message)) {
          return FALSE;
        }
        $metadata = is_array($message['metadata'] ?? NULL)
          ? $message['metadata']
          : [];
        $scope = $message['sensory_scope']
          ?? ($metadata['sensory_scope'] ?? NULL);
        $normalized = $message;
        $normalized['sensory_scope'] = $scope;
        return $this->roomChatMessageReachesActor(
          $normalized,
          (array) ($message['dungeon_data'] ?? []),
          '',
          $campaign_id,
          $character_id
        );
      }
    ));
  }

  public function getCurrentCharacterChatHistory(
    int $campaign_id,
    int $character_id,
    string $channel,
    int $limit = 100
  ): array {
    $messages = $this->getChatHistory(
      $campaign_id,
      $this->resolveCurrentCharacterRoomId($campaign_id, $character_id),
      $channel,
      $character_id
    );
    return array_slice($messages, -1 * max(1, $limit));
  }

  public function postCurrentCharacterChatMessage(
    int $campaign_id,
    int $character_id,
    string $speaker,
    string $message,
    string $channel,
    array $response_options = []
  ): array {
    $suppress_gm = !empty($response_options['suppress_gm']);
    return $this->postMessage(
      $campaign_id,
      $this->resolveCurrentCharacterRoomId($campaign_id, $character_id),
      $speaker,
      $message,
      'player',
      $character_id,
      $channel,
      FALSE,
      $suppress_gm,
      NULL,
      [],
      array_diff_key($response_options, ['suppress_gm' => TRUE])
    );
  }

  public function resolveCurrentCharacterRoomId(
    int $campaign_id,
    int $character_id
  ): string {
    $row = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['position_h3', 'position_world_id', 'position_level_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('id', $character_id)
      ->condition('is_active', 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      throw new \OutOfBoundsException(
        sprintf(
          'room_chat_character_not_active:%d:%d',
          $campaign_id,
          $character_id
        )
      );
    }
    $h3 = strtolower(trim((string) ($row['position_h3'] ?? '')));
    $native = $h3 !== '' ? (new NativeRoomPositionResolver($this->database))->findTuple(
      $campaign_id,
      (string) ($row['position_world_id'] ?? ''),
      (int) ($row['position_level_id'] ?? 0),
      $h3,
    ) : NULL;
    $room_id = is_array($native) ? (string) $native['room_id'] : '';
    if ($room_id === '') {
      throw new \OutOfBoundsException(sprintf(
        'room_chat_character_not_positioned:%d:%d',
        $campaign_id,
        $character_id
      ));
    }
    return $room_id;
  }

  protected function resolveRoomChatActor(
    array $dungeon_data,
    ?int $character_id = NULL,
    ?string $actor_ref = NULL
  ): array {
    foreach ($this->roomChatRuntimeEntities($dungeon_data) as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      $ref = trim((string) (
        $entity['entity_instance_id']
        ?? $entity['instance_id']
        ?? $entity['entity_id']
        ?? ''
      ));
      $candidate_character_id = $entity['character_id']
        ?? $entity['metadata']['character_id']
        ?? $entity['state']['metadata']['character_id']
        ?? NULL;
      if (($actor_ref !== NULL && $actor_ref !== '' && $ref === $actor_ref)
        || ($character_id !== NULL && is_numeric($candidate_character_id)
          && (int) $candidate_character_id === $character_id)) {
        return $entity;
      }
    }
    throw new \OutOfBoundsException(sprintf(
      'room_chat_actor_not_positioned:character=%s:actor=%s',
      $character_id !== NULL ? (string) $character_id : 'none',
      $actor_ref !== NULL && $actor_ref !== '' ? $actor_ref : 'none'
    ));
  }

  protected function captureMessageSensoryScope(
    array $dungeon_data,
    string $room_id,
    string $type,
    string $channel,
    ?int $character_id,
    ?string $actor_ref = NULL,
    array $parameters = []
  ): array {
    $room = $this->findRoomChatRoom($dungeon_data, $room_id);
    $parsed_channel = $this->channelManager->parseChannelKey($channel);
    $channel_type = (string) ($parsed_channel['type'] ?? '');
    $delivery = 'physical';
    $direct_actor_refs = [];
    $direct_character_ids = [];
    $requires_direct_sensory = FALSE;
    $speech_volume = strtolower(trim((string) (
      $parameters['speech_volume'] ?? 'relaxed'
    )));

    if (in_array($type, ['system', 'narrator'], TRUE)
      || $actor_ref === 'Game Master') {
      $delivery = 'broadcast';
    }
    elseif (in_array($channel_type, ['spell', 'gm_private'], TRUE)) {
      $delivery = 'direct';
      $target = trim((string) ($parsed_channel['target'] ?? ''));
      if ($channel_type === 'gm_private' && is_numeric($target)) {
        $direct_character_ids[] = (int) $target;
      }
      elseif ($target !== '') {
        $direct_actor_refs[] = $target;
      }
      if ($character_id !== NULL) {
        $direct_character_ids[] = $character_id;
      }
    }
    elseif ($channel_type === 'whisper') {
      $delivery = 'direct';
      $requires_direct_sensory = TRUE;
      $speech_volume = 'whisper';
      $target = trim((string) ($parsed_channel['target'] ?? ''));
      if ($target !== '') {
        $direct_actor_refs[] = $target;
      }
    }
    elseif ($channel_type === 'party') {
      $speech_volume = 'relaxed';
    }
    elseif ($channel_type !== 'room') {
      throw new \InvalidArgumentException(sprintf(
        'Unsupported room chat sensory channel %s.',
        $channel
      ));
    }

    $speaker = $this->resolveRoomChatActor(
      $dungeon_data,
      $character_id,
      $actor_ref
    );
    $resolved_ref = trim((string) (
      $speaker['entity_instance_id']
      ?? $speaker['instance_id']
      ?? $speaker['entity_id']
      ?? $actor_ref
      ?? ''
    ));
    $scope = $this->sensoryPerception->captureRoomChatScope(
      $resolved_ref,
      $speaker,
      $room,
      $this->roomChatRuntimeEntities($dungeon_data),
      [
        'delivery' => $delivery,
        'speech_volume' => $speech_volume,
        'utterance' => (string) ($parameters['utterance'] ?? ''),
        'direct_actor_refs' => array_values(array_unique($direct_actor_refs)),
        'direct_character_ids' => array_values(array_unique($direct_character_ids)),
        'requires_direct_sensory' => $requires_direct_sensory,
        'light_level' => $parameters['light_level'] ?? 'bright',
      ]
    );
    $scope['channel'] = $channel;
    return $scope;
  }

  protected function decorateMessageWithSensoryScope(
    array $message,
    array $dungeon_data,
    string $room_id,
    ?string $actor_ref = NULL,
    int $campaign_id = 0
  ): array {
    if (in_array(
      strtolower((string) ($message['type'] ?? '')),
      ['system', 'narrator'],
      TRUE
    )) {
      return $this->decorateBroadcastMessageWithSensoryScope(
        $message,
        $dungeon_data,
        $room_id,
        $campaign_id
      );
    }
    $message['sensory_scope'] = $this->captureMessageSensoryScope(
      $dungeon_data,
      $room_id,
      (string) ($message['type'] ?? 'npc'),
      (string) ($message['channel'] ?? 'room'),
      isset($message['character_id']) && is_numeric($message['character_id'])
        ? (int) $message['character_id']
        : NULL,
      $actor_ref ?? (is_string($message['entity_ref'] ?? NULL)
        ? (string) $message['entity_ref']
        : NULL),
      [
        'utterance' => (string) ($message['message'] ?? ''),
      ]
    );
    return $this->decoratePerceptionRoomAudience($message, $campaign_id);
  }

  protected function decorateBroadcastMessageWithSensoryScope(
    array $message,
    array $dungeon_data,
    string $room_id,
    int $campaign_id = 0
  ): array {
    $room = $this->findRoomChatRoom($dungeon_data, $room_id);
    $character_ids = [];
    $actor_ids = [];
    foreach ($this->roomChatRuntimeEntities($dungeon_data) as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      $ref = trim((string) (
        $entity['entity_instance_id']
        ?? $entity['instance_id']
        ?? $entity['entity_id']
        ?? ''
      ));
      if ($ref !== '') {
        $actor_ids[] = $ref;
      }
      $character_id = $entity['character_id']
        ?? $entity['metadata']['character_id']
        ?? $entity['state']['metadata']['character_id']
        ?? NULL;
      if (is_numeric($character_id)) {
        $character_ids[] = (int) $character_id;
      }
    }
    $message['sensory_scope'] = [
      'schema_version' => 'room-chat-sensory-scope-v1',
      'delivery' => 'broadcast',
      'speaker_ref' => 'system',
      'speaker_character_id' => NULL,
      'speech_volume' => 'system',
      'speech_range_ft' => 0,
      'origin_hex' => NULL,
      'location_scope_id' => $room_id,
      'channel' => (string) ($message['channel'] ?? 'room'),
      'audience_actor_ids' => array_values(array_unique($actor_ids)),
      'audience_character_ids' => array_values(array_unique($character_ids)),
      'visible_actor_ids' => array_values(array_unique($actor_ids)),
      'visible_entity_ids' => [],
    ];
    return $this->decoratePerceptionRoomAudience($message, $campaign_id);
  }

  /**
   * Bind message audience to actors whose perception room receives it.
   */
  protected function decoratePerceptionRoomAudience(
    array $message,
    int $campaign_id
  ): array {
    $repository = $this->roomChatPerceptionRepository();
    $scope = $message['sensory_scope'] ?? NULL;
    if ($campaign_id <= 0
      || $repository === NULL
      || !is_array($scope)
      || ($scope['schema_version'] ?? '') !== 'room-chat-sensory-scope-v1'
      || ($scope['delivery'] ?? '') === 'broadcast') {
      return $message;
    }
    $delivery = strtolower(trim((string) ($scope['delivery'] ?? 'physical')));
    $actor_ids = [];
    $character_ids = [];
    foreach ($repository->listCampaignActors($campaign_id) as $actor) {
      $identity = $repository->actorIdentity($actor);
      $actor_ref = trim((string) ($identity['actor_ref'] ?? ''));
      if ($actor_ref === '') {
        continue;
      }
      $character_id = isset($identity['campaign_character_id'])
        && is_numeric($identity['campaign_character_id'])
        ? (int) $identity['campaign_character_id']
        : NULL;
      if ((string) ($identity['actor_type'] ?? '') === 'gm') {
        $actor_ids[] = $actor_ref;
        if ($character_id !== NULL) {
          $character_ids[] = $character_id;
        }
        continue;
      }
      try {
        $reaches = $this->roomChatMessageReachesActor(
          $message,
          [],
          $actor_ref,
          $campaign_id,
          $character_id
        );
      }
      catch (\Throwable $exception) {
        return $message;
      }
      if ($reaches) {
        $actor_ids[] = $actor_ref;
        if ($character_id !== NULL) {
          $character_ids[] = $character_id;
        }
      }
    }
    if ($actor_ids === []) {
      return $message;
    }
    $message['sensory_scope']['audience_actor_ids'] = array_values(array_unique($actor_ids));
    $message['sensory_scope']['audience_character_ids'] = array_values(array_unique($character_ids));
    if ($delivery !== 'direct') {
      $message['sensory_scope']['visible_actor_ids'] = array_values(array_unique($actor_ids));
    }
    return $message;
  }

  protected function filterRoomChatForObserver(
    array $chat,
    array $dungeon_data,
    int $character_id,
    int $campaign_id = 0
  ): array {
    $actor_ref = '';
    try {
      $actor = $this->resolveRoomChatActor($dungeon_data, $character_id);
      $actor_ref = trim((string) (
        $actor['entity_instance_id']
        ?? $actor['instance_id']
        ?? $actor['entity_id']
        ?? ''
      ));
    }
    catch (\OutOfBoundsException $e) {
      if ($campaign_id <= 0 || !$this->roomChatPerceptionRepository()) {
        throw $e;
      }
      $row = $this->roomChatPerceptionRepository()->resolveActor(
        $campaign_id,
        (string) $character_id
      );
      if ($row === NULL) {
        throw $e;
      }
      $actor_ref = (string) $row['actor_ref'];
    }
    return array_values(array_filter(
      $chat,
      fn(mixed $message): bool => is_array($message)
        && empty($message['internal_log'])
        && empty($message['turn_prompt'])
        && $this->roomChatMessageReachesActor(
          $message,
          $dungeon_data,
          $actor_ref,
          $campaign_id,
          $character_id
        )
    ));
  }

  protected function filterRoomChatForActor(
    array $chat,
    string $actor_ref,
    int $campaign_id = 0
  ): array {
    $actor_ref = trim($actor_ref);
    if ($actor_ref === '') {
      throw new \InvalidArgumentException(
        'Room chat actor scope requires an actor identity.'
      );
    }
    return array_values(array_filter(
      $chat,
      fn(mixed $message): bool => is_array($message)
        && empty($message['internal_log'])
        && empty($message['turn_prompt'])
        && $this->roomChatMessageReachesActor(
          $message,
          [],
          $actor_ref,
          $campaign_id
        )
    ));
  }

  protected function roomChatPerceptionRepository(): ?ActorPerceptionRepository {
    $repository = $this->actorPerception ?? NULL;
    return $repository instanceof ActorPerceptionRepository ? $repository : NULL;
  }

  /**
   * Determine whether one actor's perception area admits a chat message.
   */
  protected function roomChatMessageReachesActor(
    array $message,
    array $dungeon_data,
    string $actor_ref,
    int $campaign_id = 0,
    ?int $character_id = NULL
  ): bool {
    $scope = $message['sensory_scope'] ?? NULL;
    if (!is_array($scope)
      || ($scope['schema_version'] ?? '') !== 'room-chat-sensory-scope-v1') {
      throw new \UnexpectedValueException('room_chat_sensory_scope_missing');
    }
    $repository = $this->roomChatPerceptionRepository();
    $actor_ref = trim($actor_ref);
    $delivery = strtolower(trim((string) ($scope['delivery'] ?? 'physical')));
    $can_read = fn(): bool => $this->sensoryPerception->canReadRoomChat(
      ['sensory_scope' => $scope],
      $actor_ref,
      $character_id
    );
    if ($campaign_id <= 0 || $repository === NULL) {
      return $can_read();
    }
    $recipient = NULL;
    if ($character_id !== NULL && $character_id > 0) {
      $recipient = $repository->resolveActor($campaign_id, (string) $character_id);
    }
    if ($recipient === NULL && $actor_ref !== '') {
      $recipient = $repository->resolveActor($campaign_id, $actor_ref);
    }
    if ($recipient === NULL) {
      return $can_read();
    }
    $recipient_identity = $repository->actorIdentity($recipient);
    $speaker_ref = trim((string) ($scope['speaker_ref'] ?? ''));
    if ($speaker_ref !== ''
      && ($speaker_ref === $recipient_identity['actor_ref']
        || $speaker_ref === $actor_ref)) {
      return TRUE;
    }
    if ($delivery === 'broadcast') {
      if (($recipient_identity['actor_type'] ?? '') === 'gm') {
        return TRUE;
      }
      $room_id = trim((string) ($scope['location_scope_id'] ?? ''));
      $district = $room_id !== ''
        ? $repository->getDistrict($campaign_id, $room_id)
        : NULL;
      if ($district === NULL) {
        return $can_read();
      }
      $layout = is_array($district['layout'] ?? NULL)
        ? $district['layout']
        : [];
      $metadata = is_array($layout['metadata'] ?? NULL)
        ? $layout['metadata']
        : [];
      $room_world = trim((string) ($layout['world_id'] ?? $metadata['world_id'] ?? ''));
      $room_level_raw = $layout['level_id'] ?? $metadata['level_id'] ?? NULL;
      if ($room_world === '' && !is_numeric($room_level_raw)) {
        return $can_read();
      }
      $area = $repository->getPerceptionArea($campaign_id, $recipient);
      if (empty($area['positioned'])) {
        return FALSE;
      }
      if ($room_world !== ''
        && strcasecmp((string) ($area['world_id'] ?? ''), $room_world) !== 0) {
        return FALSE;
      }
      if (is_numeric($room_level_raw)
        && (int) ($area['level_id'] ?? 0) !== (int) $room_level_raw) {
        return FALSE;
      }
      $room_district = (string) ($district['room_id'] ?? $room_id);
      $area_district = (string) ($area['district_id'] ?? '');
      return $room_district === ''
        || $area_district === ''
        || $area_district === $room_district;
    }
    $emitter = $speaker_ref !== ''
      ? $repository->resolveActor($campaign_id, $speaker_ref)
      : NULL;
    $emitter_identity = $emitter !== NULL
      ? $repository->actorIdentity($emitter)
      : [
        'campaign_id' => $campaign_id,
        'actor_ref' => $speaker_ref,
        'actor_type' => 'npc',
        'role' => 'npc',
        'campaign_character_id' => isset($scope['speaker_character_id'])
          && is_numeric($scope['speaker_character_id'])
          ? (int) $scope['speaker_character_id']
          : NULL,
      ];
    $origin = NULL;
    $emitter_tuple = $emitter !== NULL
      ? $repository->resolveOriginTuple($campaign_id, $emitter)
      : NULL;
    if (is_array($emitter_tuple)) {
      $origin = [
        'world_id' => (string) ($emitter_tuple['world_id'] ?? ''),
        'level_id' => (int) ($emitter_tuple['level_id'] ?? 0),
        'h3_index' => (string) ($emitter_tuple['h3'] ?? ''),
        'district_id' => (string) ($emitter_tuple['district_id'] ?? ''),
        'q' => $emitter_tuple['q'] ?? NULL,
        'r' => $emitter_tuple['r'] ?? NULL,
      ];
    }
    $origin_hex = is_array($scope['origin_hex'] ?? NULL)
      ? $scope['origin_hex']
      : NULL;
    $scope_world = trim((string) ($scope['origin_world_id'] ?? ''));
    $scope_level = $scope['origin_level_id'] ?? NULL;
    $scope_district = trim((string) ($scope['origin_district_id'] ?? ''));
    if ($origin === NULL) {
      $scope_q = $scope['origin_q'] ?? ($origin_hex['q'] ?? NULL);
      $scope_r = $scope['origin_r'] ?? ($origin_hex['r'] ?? NULL);
      if (is_numeric($scope_q) && is_numeric($scope_r)) {
        $origin = [
          'world_id' => $scope_world,
          'level_id' => is_numeric($scope_level) ? (int) $scope_level : NULL,
          'district_id' => $scope_district,
          'q' => (int) $scope_q,
          'r' => (int) $scope_r,
        ];
      }
    }
    if ($origin !== NULL) {
      $scope_q = $scope['origin_q'] ?? ($origin_hex['q'] ?? NULL);
      $scope_r = $scope['origin_r'] ?? ($origin_hex['r'] ?? NULL);
      if (is_numeric($scope_q) && is_numeric($scope_r)) {
        $origin['q'] = (int) $scope_q;
        $origin['r'] = (int) $scope_r;
      }
      if (trim((string) ($origin['world_id'] ?? '')) === '' && $scope_world !== '') {
        $origin['world_id'] = $scope_world;
      }
      if (($origin['level_id'] ?? NULL) === NULL && is_numeric($scope_level)) {
        $origin['level_id'] = (int) $scope_level;
      }
      if (trim((string) ($origin['district_id'] ?? '')) === '' && $scope_district !== '') {
        $origin['district_id'] = $scope_district;
      }
    }
    if ($origin === NULL || !is_numeric($origin['q'] ?? NULL) || !is_numeric($origin['r'] ?? NULL)) {
      return $can_read();
    }
    if (!is_numeric($origin['level_id'] ?? NULL)
      || trim((string) ($origin['world_id'] ?? '')) === ''
      || trim((string) ($origin['district_id'] ?? '')) === '') {
      $room_id = trim((string) ($scope['location_scope_id'] ?? ''));
      $district = $room_id !== ''
        ? $repository->getDistrict($campaign_id, $room_id)
        : NULL;
      if ($district === NULL) {
        return $can_read();
      }
      $layout = is_array($district['layout'] ?? NULL) ? $district['layout'] : [];
      $metadata = is_array($layout['metadata'] ?? NULL) ? $layout['metadata'] : [];
      if (trim((string) ($origin['world_id'] ?? '')) === '') {
        $origin['world_id'] = trim((string) ($layout['world_id'] ?? $metadata['world_id'] ?? ''));
      }
      if (!is_numeric($origin['level_id'] ?? NULL)) {
        $level = $layout['level_id'] ?? $metadata['level_id'] ?? NULL;
        $origin['level_id'] = is_numeric($level) ? (int) $level : NULL;
      }
      if (trim((string) ($origin['district_id'] ?? '')) === '') {
        $origin['district_id'] = (string) ($district['room_id'] ?? $room_id);
      }
      if (trim((string) ($origin['world_id'] ?? '')) === ''
        || !is_numeric($origin['level_id'] ?? NULL)) {
        return $can_read();
      }
    }
    $area = $repository->getPerceptionArea($campaign_id, $recipient);
    $scope_kind = $delivery === 'direct' ? 'direct' : 'physical';
    $targets = [];
    if ($scope_kind === 'direct') {
      $targets = array_values(array_unique(array_merge(
        array_map('strval', (array) ($scope['audience_actor_ids'] ?? [])),
        array_map('strval', (array) ($scope['audience_character_ids'] ?? []))
      )));
    }
    $result = $this->sensoryPerception->perceptionDeliveryGate(
      $recipient_identity,
      is_array($area) ? $area : NULL,
      $emitter_identity,
      $origin,
      [
        'scope' => $scope_kind,
        'type' => 'chat',
        'radius' => (int) ($scope['speech_range_ft'] ?? 0),
        'targets' => $targets,
      ]
    );
    return !empty($result['deliver']);
  }

  protected function scopeRoomDungeonForObserver(
    array $dungeon_data,
    string $room_id,
    int $character_id,
    int $campaign_id = 0
  ): array {
    $observer = $this->resolveRoomChatActor($dungeon_data, $character_id);
    $room = $this->findRoomChatRoom($dungeon_data, $room_id);
    $observer_ref = trim((string) (
      $observer['entity_instance_id']
      ?? $observer['instance_id']
      ?? $observer['entity_id']
      ?? ''
    ));
    $scope = $this->sensoryPerception->captureRoomChatScope(
      $observer_ref,
      $observer,
      $room,
      $this->roomChatRuntimeEntities($dungeon_data),
      [
        'delivery' => 'broadcast',
        'speech_volume' => 'relaxed',
      ]
    );
    $visible = array_fill_keys($scope['visible_entity_ids'], TRUE);
    $visible[$observer_ref] = TRUE;
    $scoped = $dungeon_data;
    $scoped['entities'] = array_values(array_filter(
      $this->roomChatRuntimeEntities($dungeon_data),
      fn(mixed $entity): bool => is_array($entity)
        && isset($visible[$this->roomChatEntityRef($entity)])
    ));
    foreach ($scoped['rooms'] ?? [] as $index => $candidate) {
      if (!is_array($candidate)
        || (string) ($candidate['room_id'] ?? $candidate['id'] ?? '') !== $room_id) {
        continue;
      }
      foreach (['entities', 'npcs', 'items', 'objects', 'hazards', 'loot'] as $key) {
        if (!is_array($candidate[$key] ?? NULL)) {
          continue;
        }
        $scoped['rooms'][$index][$key] = array_values(array_filter(
          $candidate[$key],
          fn(mixed $entity): bool => is_array($entity)
            && isset($visible[$this->roomChatEntityRef($entity)])
        ));
      }
      $scoped['rooms'][$index]['chat'] = $this->filterRoomChatForObserver(
        is_array($candidate['chat'] ?? NULL) ? $candidate['chat'] : [],
        $dungeon_data,
        $character_id,
        $campaign_id
      );
    }
    return $scoped;
  }

  protected function scopeRoomNpcsByMessage(
    array $room_npcs,
    array $message,
    int $campaign_id = 0
  ): array {
    $scope = $message['sensory_scope'] ?? NULL;
    if (!is_array($scope)
      || ($scope['schema_version'] ?? '') !== 'room-chat-sensory-scope-v1') {
      throw new \UnexpectedValueException('room_chat_sensory_scope_missing');
    }
    $audience = array_fill_keys(
      array_map('strval', (array) ($scope['audience_actor_ids'] ?? [])),
      TRUE
    );
    $repository = $this->roomChatPerceptionRepository();
    if (($scope['delivery'] ?? '') === 'broadcast'
      && ($campaign_id <= 0 || $repository === NULL)) {
      return $room_npcs;
    }
    return array_values(array_filter(
      $room_npcs,
      function (mixed $npc) use ($audience, $scope, $message, $campaign_id, $repository): bool {
        if (!is_array($npc) || !$this->roomNpcCanSpeak($npc)) {
          return FALSE;
        }
        $ref = (string) ($npc['entity_ref'] ?? '');
        if (($scope['delivery'] ?? '') === 'broadcast') {
          try {
            return $this->roomChatMessageReachesActor(
              $message,
              [],
              $ref,
              $campaign_id
            );
          }
          catch (\Throwable $exception) {
            return TRUE;
          }
        }
        return isset($audience[$ref]);
      }
    ));
  }

  private function roomNpcCanSpeak(array $npc): bool {
    $entity = is_array($npc['entity'] ?? NULL) ? $npc['entity'] : [];
    $state = is_array($entity['state'] ?? NULL) ? $entity['state'] : [];
    if (!empty($state['hidden']) || !empty($state['metadata']['hidden'])) {
      return !empty($state['detected'])
        || !empty($state['metadata']['detected']);
    }
    $conditions = is_array($state['conditions'] ?? NULL)
      ? $state['conditions']
      : (is_array($state['character_data']['conditions'] ?? NULL)
        ? $state['character_data']['conditions']
        : []);
    foreach ($conditions as $condition) {
      $name = strtolower(trim((string) (
        is_array($condition)
          ? ($condition['condition_type'] ?? $condition['name'] ?? '')
          : ''
      )));
      if (in_array($name, ['hidden', 'invisible'], TRUE)) {
        return !empty($state['detected'])
          || !empty($state['metadata']['detected']);
      }
    }
    return TRUE;
  }

  protected function latestPlayerRoomChatMessage(array $room_meta): ?array {
    $chat = is_array($room_meta['chat'] ?? NULL) ? $room_meta['chat'] : [];
    for ($index = count($chat) - 1; $index >= 0; $index--) {
      $message = $chat[$index] ?? NULL;
      if (is_array($message)
        && strtolower((string) ($message['type'] ?? '')) === 'player') {
        return $message;
      }
    }
    return NULL;
  }

  protected function findRoomChatRoom(array $dungeon_data, string $room_id): array {
    $district = is_array($dungeon_data['district'] ?? NULL)
      ? $dungeon_data['district']
      : [];
    $district_id = trim((string) (
      $district['district_id'] ?? $dungeon_data['district_id'] ?? ''
    ));
    if ($district_id !== '' && $district_id === $room_id) {
      $district['location_scope_id'] = $district_id;
      if (trim((string) ($district['room_id'] ?? '')) === '') {
        $district['room_id'] = $district_id;
      }
      $source_room_id = trim((string) ($district['source_room_id'] ?? $district['source_dungeon_id'] ?? ''));
      if ($source_room_id !== '') {
        $district['source_room_id'] = $source_room_id;
      }
      return $district;
    }
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      if ((string) ($room['room_id'] ?? $room['id'] ?? '') === $room_id) {
        return $room;
      }
    }
    throw new \OutOfBoundsException('room_chat_room_not_found:' . $room_id);
  }

  protected function roomChatRuntimeEntities(array $dungeon_data): array {
    $entities = array_values(array_filter(
      (array) ($dungeon_data['entities'] ?? []),
      'is_array'
    ));
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      $room_id = (string) ($room['room_id'] ?? $room['id'] ?? '');
      foreach (['entities', 'npcs', 'items', 'objects', 'hazards', 'loot'] as $key) {
        foreach ((array) ($room[$key] ?? []) as $entity) {
          if (!is_array($entity)) {
            continue;
          }
          $position = is_array($entity['position'] ?? NULL)
            ? $entity['position']
            : (is_array($entity['anchor_hex'] ?? NULL)
              ? $entity['anchor_hex']
              : []);
          $state = is_array($entity['state'] ?? NULL)
            ? $entity['state']
            : [];
          if (empty($state)) {
            $state_defaults = is_array(
              $entity['state_defaults'] ?? NULL
            ) ? $entity['state_defaults'] : [];
            $overrides = is_array($entity['overrides'] ?? NULL)
              ? $entity['overrides']
              : [];
            $state = array_replace($state_defaults, $overrides);
          }
          if (!isset($state['metadata']['hidden'])
            && array_key_exists('hidden', $state)) {
            $state['metadata']['hidden'] = !empty($state['hidden']);
          }
          $entity['state'] = $state;
          if (!isset($entity['placement']['room_id']) && $room_id !== '') {
            $entity['placement']['room_id'] = $room_id;
          }
          if (!isset($entity['placement']['hex']) && $position !== []) {
            $entity['placement']['hex'] = $position;
          }
          if (!isset($entity['entity_type'])
            && $key !== 'entities') {
            $entity['entity_type'] = match ($key) {
              'npcs' => 'npc',
              'items' => 'item',
              'hazards' => 'hazard',
              'loot' => 'loot',
              default => 'object',
            };
          }
          $entities[] = $entity;
        }
      }
    }
    $campaign_id = isset($dungeon_data['campaign_id'])
      ? (int) $dungeon_data['campaign_id']
      : 0;
    $runtime_entity_refs = [];
    foreach ($entities as $existing_entity) {
      $existing_ref = trim((string) (
        $existing_entity['entity_instance_id']
        ?? $existing_entity['instance_id']
        ?? $existing_entity['entity_id']
        ?? ''
      ));
      if ($existing_ref !== '') {
        $runtime_entity_refs[$existing_ref] = TRUE;
      }
    }
    if ($campaign_id > 0) {
      $campaign_rows = $this->database->select(
        'dc_campaign_characters',
        'c'
      )
        ->fields('c', [
          'id',
          'name',
          'type',
          'role',
          'instance_id',
          'position_h3',
          'position_world_id',
          'position_level_id',
          'state_data',
        ])
        ->condition('campaign_id', $campaign_id)
        ->condition('is_active', 1)
        ->condition('type', ['pc', 'npc'], 'IN')
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($campaign_rows as $row) {
        $ref = trim((string) ($row['instance_id'] ?? ''));
        if ($ref === '') {
          throw new \UnexpectedValueException(
            'room_chat_campaign_actor_missing_identity'
          );
        }
        if (isset($runtime_entity_refs[$ref])) {
          continue;
        }
        $state = json_decode(
          (string) ($row['state_data'] ?? '{}'),
          TRUE
        );
        if (!is_array($state)) {
          throw new \UnexpectedValueException(sprintf(
            'room_chat_campaign_actor_state_invalid:%s',
            $ref
          ));
        }
        $h3 = strtolower(trim((string) (
          $row['position_h3']
          ?? $state['placement']['h3_index_res14']
          ?? ''
        )));
        $native = $h3 !== '' ? (new NativeRoomPositionResolver($this->database))->findTuple(
          $campaign_id,
          (string) ($row['position_world_id'] ?? ''),
          (int) ($row['position_level_id'] ?? 0),
          $h3,
        ) : NULL;
        if (!is_array($native)) {
          continue;
        }
        $room_id = (string) $native['room_id'];
        $position = [
          'q' => (int) $native['q'],
          'r' => (int) $native['r'],
        ];
        $conditions = (array) ($state['conditions'] ?? []);
        $condition_lookup = array_fill_keys(
          $this->roomChatConditionNames($conditions),
          TRUE
        );
        $senses = $this->roomChatSenseNames(
          (array) ($state['senses'] ?? [])
        );
        $entities[] = [
          'entity_instance_id' => $ref,
          'entity_id' => $ref,
          'entity_type' => (string) ($row['type'] ?? 'npc'),
          'character_id' => (int) ($row['id'] ?? 0),
          'name' => (string) ($row['name'] ?? $ref),
          'placement' => [
            'room_id' => $room_id,
            'hex' => $position,
            'h3_index_res14' => $h3,
            'world_id' => (string) ($row['position_world_id'] ?? ''),
            'level_id' => (int) ($row['position_level_id'] ?? 0),
          ],
          'sensory' => is_array($state['sensory'] ?? NULL)
            ? $state['sensory']
            : [],
          'conditions' => is_array($state['conditions'] ?? NULL)
            ? $state['conditions']
            : [],
          'deafened' => isset($condition_lookup['deafened']),
          'silenced' => isset($condition_lookup['silenced']),
          'low_light_vision' => in_array('low-light vision', $senses, TRUE)
            || in_array('low_light_vision', $senses, TRUE),
          'darkvision' => in_array('darkvision', $senses, TRUE),
          'greater_darkvision' => in_array(
            'greater darkvision',
            $senses,
            TRUE
          ),
          'state' => [
            'hidden' => !empty($state['hidden']),
            'metadata' => [
              'character_id' => (int) ($row['id'] ?? 0),
              'display_name' => (string) ($row['name'] ?? $ref),
              'role' => (string) ($row['role'] ?? ''),
              'sensory' => is_array($state['sensory'] ?? NULL)
                ? $state['sensory']
                : [],
              'stats' => [
                'perception' => $state['perception']
                  ?? $state['skills']['perception']
                  ?? 0,
              ],
            ],
          ],
        ];
      }
    }
    $deduped = [];
    foreach ($entities as $entity) {
      $ref = $this->roomChatEntityRef($entity);
      if ($ref === '') {
        continue;
      }
      if (!isset($deduped[$ref])) {
        $deduped[$ref] = $entity;
        continue;
      }
      $existing_hex = $deduped[$ref]['placement']['hex'] ?? NULL;
      $merged = array_replace_recursive($deduped[$ref], $entity);
      if (!is_array($entity['placement']['hex'] ?? NULL)
        || ($entity['placement']['hex'] ?? []) === []) {
        $merged['placement']['hex'] = $existing_hex;
      }
      $deduped[$ref] = $merged;
    }
    return array_values($deduped);
  }

  private function roomChatConditionNames(array $conditions): array {
    $names = [];
    foreach ($conditions as $key => $condition) {
      if (is_string($condition)) {
        $name = trim($condition);
        if ($name !== '') {
          $names[] = strtolower($name);
        }
        continue;
      }
      if (is_array($condition)) {
        $name = trim((string) (
          $condition['name']
          ?? $condition['condition']
          ?? $condition['type']
          ?? $condition['id']
          ?? ''
        ));
        if ($name !== ''
          && (!array_key_exists('active', $condition)
            || !empty($condition['active']))) {
          $names[] = strtolower($name);
        }
        continue;
      }
      if (!empty($condition) && is_string($key)) {
        $names[] = strtolower($key);
      }
    }
    return array_values(array_unique($names));
  }

  private function roomChatSenseNames(array $senses): array {
    $names = [];
    foreach ($senses as $sense) {
      if (is_string($sense)) {
        $name = trim($sense);
      }
      elseif (is_array($sense)) {
        $name = trim((string) (
          $sense['name'] ?? $sense['type'] ?? $sense['id'] ?? ''
        ));
      }
      else {
        $name = '';
      }
      if ($name !== '') {
        $names[] = trim((string) preg_replace(
          '/[^a-z0-9]+/',
          '_',
          strtolower($name)
        ), '_');
      }
    }
    return array_values(array_unique($names));
  }

  private function roomChatEntityRef(array $entity): string {
    return trim((string) (
      $entity['entity_instance_id']
      ?? $entity['instance_id']
      ?? $entity['entity_id']
      ?? $entity['content_id']
      ?? $entity['object_id']
      ?? $entity['id']
      ?? ''
    ));
  }

}
