<?php

namespace Drupal\dungeoncrawler_content\Service\GmSubsystem;

use Drupal\dungeoncrawler_content\Service\RoomRuntimeStateStore;

/**
 * Persists GM transcript entries in the canonical room runtime lane.
 */
class GmTranscriptPersistencePipeline {

  /**
   * Constructor.
   */
  public function __construct(
    protected readonly RoomRuntimeStateStore $roomStateStore,
  ) {}

  /**
   * Persist one visible GM narrative in the canonical room transcript.
   *
   * @return array{
   *   gm_message: array,
   *   dungeon_data: array
   * }
   */
  public function persistVisibleReply(
    int $campaign_id,
    string $room_id,
    int|string $room_index,
    array $dungeon_data,
    array $chat,
    string $visible_gm_narrative,
    array $actions,
    array $dice_rolls,
    array $checked_response,
    bool $suppress_npc_interjections,
    int $max_messages_per_room,
    callable $build_gm_room_response_payload,
  ): array {
    $gm_payload = $build_gm_room_response_payload($visible_gm_narrative, $actions, $dice_rolls, $suppress_npc_interjections);
    $gm_message = [
      'speaker' => 'Game Master',
      'message' => $visible_gm_narrative,
      'type' => 'npc',
      'channel' => 'room',
      'timestamp' => date('c'),
      'character_id' => NULL,
      'user_id' => 0,
      'gm_payload' => $gm_payload,
    ];
    $latest_player_message = NULL;
    for ($index = count($chat) - 1; $index >= 0; $index--) {
      if (is_array($chat[$index] ?? NULL)
        && strtolower((string) ($chat[$index]['type'] ?? '')) === 'player') {
        $latest_player_message = $chat[$index];
        break;
      }
    }
    if (!is_array($latest_player_message)
      || !is_array($latest_player_message['sensory_scope'] ?? NULL)) {
      throw new \UnexpectedValueException(
        'room_chat_sensory_scope_missing_for_gm_reply'
      );
    }
    $gm_message['sensory_scope'] = $latest_player_message['sensory_scope'];
    $gm_message['sensory_scope']['speaker_ref'] = 'Game Master';
    $gm_message['sensory_scope']['speaker_character_id'] = NULL;
    if (!empty($checked_response['speaker_name'])) {
      $gm_message['speaker_name'] = (string) $checked_response['speaker_name'];
    }
    if (!empty($checked_response['entity_ref'])) {
      $gm_message['entity_ref'] = (string) $checked_response['entity_ref'];
    }

    if ($actions !== []) {
      $gm_message['mechanical_actions'] = array_map(static function ($action): array {
        return [
          'type' => $action['type'] ?? 'unknown',
          'name' => $action['name'] ?? 'Unknown',
        ];
      }, $actions);
      if ($dice_rolls !== []) {
        $gm_message['dice_rolls'] = $dice_rolls;
      }
    }

    $dungeon_data['rooms'][$room_index]['chat'][] = $gm_message;
    $gm_message['sequence_index'] = count($dungeon_data['rooms'][$room_index]['chat']);
    $dungeon_data['rooms'][$room_index]['chat'][array_key_last($dungeon_data['rooms'][$room_index]['chat'])] = $gm_message;

    $chat_count = count($dungeon_data['rooms'][$room_index]['chat']);
    if ($chat_count > $max_messages_per_room) {
      $dungeon_data['rooms'][$room_index]['chat'] = array_slice(
        $dungeon_data['rooms'][$room_index]['chat'],
        $chat_count - $max_messages_per_room
      );
    }

    json_encode($dungeon_data, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $this->roomStateStore->syncFromRooms($campaign_id, (array) ($dungeon_data['rooms'] ?? []));

    return [
      'gm_message' => $gm_message,
      'dungeon_data' => $dungeon_data,
    ];
  }

}

