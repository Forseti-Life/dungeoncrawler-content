<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\GmSpellAdjudicationService;
use Drupal\dungeoncrawler_content\Service\RoomChatService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group gm_spell_adjudication
 */
class GmSpellAdjudicationServiceTest extends UnitTestCase {

  public function testApproximateSendsRoomHexAndCampaignContextToGmChat(): void {
    $chat = $this->createMock(RoomChatService::class);
    $captured = NULL;
    $chat->expects($this->once())
      ->method('postMessage')
      ->willReturnCallback(function (
        int $campaign_id,
        string $room_id,
        string $speaker,
        string $message,
        string $type,
        ?int $character_id,
        string $channel,
        bool $defer_npc,
        bool $suppress_gm,
        $progress,
        array $hints,
        array $response_options
      ) use (&$captured): array {
        $captured = [
          'campaign_id' => $campaign_id,
          'room_id' => $room_id,
          'speaker' => $speaker,
          'message' => $message,
          'character_id' => $character_id,
          'hints' => $hints,
          'context' => $response_options['gm_context'],
        ];
        return [
          'message' => ['message' => $message],
          'gm_response' => [
            'message' => 'About 200 coins are clearly visible there.',
          ],
        ];
      });
    $service = new GmSpellAdjudicationService($chat);

    $result = $service->adjudicate(
      [
        'scope' => 'participant',
        'id' => 'actor-1',
      ],
      [
        'kind' => 'gm_adjudication',
        'value_payload' => [
          'adjudication_type' => 'approximate_visible_objects',
          'runtime_inputs' => [[
            'key' => 'object_kind',
          ]],
          'gm_prompt' => 'Estimate the visible quantity.',
          'chat_message_template' =>
            '{actor} checks {hex} for {object_kind}.',
        ],
      ],
      [
        'campaign_id' => 7,
        'room_id' => 'room-1',
        'cast_rank' => 1,
        'spell_id' => 'approximate',
        'spell_name' => 'Approximate',
        'source' => ['id' => 'actor-1'],
        'runtime_context' => [
          'actor_id' => 'actor-1',
          'actor_name' => 'Mira',
          'character_id' => 44,
          'object_kind' => 'dented copper coins',
          'target_hex' => ['q' => 2, 'r' => 3],
          'dungeon_data' => [
            'game_state' => [
              'phase' => 'encounter',
              'round' => 2,
              'encounter_id' => 9,
            ],
            'rooms' => [[
              'room_id' => 'room-1',
              'name' => 'Vault',
              'description' => 'Low stone shelves line the chamber.',
              'contents' => [
                'objects' => [[
                  'name' => 'Coin spill',
                ]],
              ],
            ]],
          ],
        ],
      ]
    );

    $this->assertSame('Mira checks 2:3 for dented copper coins.', $captured['message']);
    $this->assertSame(7, $captured['context']['campaign']['campaign_id']);
    $this->assertSame(
      'Low stone shelves line the chamber.',
      $captured['context']['room']['description']
    );
    $this->assertSame(
      'dented copper coins',
      $captured['context']['runtime_inputs']['object_kind']
    );
    $this->assertFalse(
      $captured['context']['mutation_policy']['automatic_object_creation']
    );
    $this->assertTrue(
      $captured['context']['mutation_policy']
        ['create_item_only_after_explicit_player_followup']
    );
    $this->assertSame(
      'About 200 coins are clearly visible there.',
      $result['narration']
    );
  }

  public function testMissingGmRuntimeInputHardFails(): void {
    $service = new GmSpellAdjudicationService(
      $this->createMock(RoomChatService::class)
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage(
      "requires runtime input 'object_kind'"
    );
    $service->adjudicate(
      ['id' => 'actor-1'],
      [
        'value_payload' => [
          'adjudication_type' => 'approximate_visible_objects',
          'runtime_inputs' => [['key' => 'object_kind']],
          'gm_prompt' => 'Estimate.',
        ],
      ],
      [
        'campaign_id' => 7,
        'room_id' => 'room-1',
        'source' => ['id' => 'actor-1'],
        'runtime_context' => [
          'actor_id' => 'actor-1',
          'actor_name' => 'Mira',
          'character_id' => 44,
          'target_hex' => ['q' => 0, 'r' => 0],
        ],
      ]
    );
  }

  public function testKnowTheWayOnlyRequiresDestinationAtRankSeven(): void {
    $chat = $this->createMock(RoomChatService::class);
    $chat->expects($this->exactly(2))
      ->method('postMessage')
      ->willReturn([
        'message' => ['message' => 'Mira casts Know the Way.'],
        'gm_response' => [
          'message' => 'North is toward the top of the current map.',
        ],
      ]);
    $service = new GmSpellAdjudicationService($chat);
    $mutation = [
      'value_payload' => [
        'adjudication_type' => 'know_the_way',
        'runtime_inputs' => [[
          'key' => 'destination',
          'required' => TRUE,
          'minimum_rank' => 7,
        ]],
        'gm_prompt' => 'Resolve north.',
      ],
    ];
    $base_context = [
      'campaign_id' => 7,
      'room_id' => 'room-1',
      'spell_id' => 'know_direction',
      'spell_name' => 'Know the Way',
      'source' => ['id' => 'actor-1'],
      'runtime_context' => [
        'actor_id' => 'actor-1',
        'actor_name' => 'Mira',
        'character_id' => 44,
        'dungeon_data' => ['rooms' => []],
      ],
    ];

    $base = $service->adjudicate(
      ['id' => 'actor-1'],
      $mutation,
      $base_context + ['cast_rank' => 1]
    );
    $this->assertSame(
      'North is toward the top of the current map.',
      $base['narration']
    );

    $ranked = array_replace($base_context, [
      'cast_rank' => 7,
      'runtime_context' => $base_context['runtime_context']
        + ['destination' => 'Old Hearth Tavern'],
    ]);
    $service->adjudicate(
      ['id' => 'actor-1'],
      $mutation,
      $ranked
    );
  }

  public function testPrestidigitationModeCatalogueRejectsUnknownMode(): void {
    $service = new GmSpellAdjudicationService(
      $this->createMock(RoomChatService::class)
    );
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('must be one of: cook, lift, make, tidy');
    $service->adjudicate(
      ['id' => 'actor-1'],
      [
        'value_payload' => [
          'adjudication_type' => 'prestidigitation',
          'runtime_inputs' => [[
            'key' => 'prestidigitation_mode',
            'options' => ['cook', 'lift', 'make', 'tidy'],
          ], [
            'key' => 'effect_detail',
          ]],
          'gm_prompt' => 'Adjudicate one simple mode.',
        ],
      ],
      [
        'campaign_id' => 7,
        'room_id' => 'room-1',
        'source' => ['id' => 'actor-1'],
        'runtime_context' => [
          'actor_id' => 'actor-1',
          'actor_name' => 'Mira',
          'character_id' => 44,
          'prestidigitation_mode' => 'damage',
          'effect_detail' => 'burn the target',
        ],
      ]
    );
  }

  public function testBullhornCastQueuesPlainLanguageUsageExplanation(): void {
    $chat = $this->createMock(RoomChatService::class);
    $chat->expects($this->once())
      ->method('postMessage')
      ->willReturnCallback(function (...$arguments): array {
        $response_options = $arguments[11];
        $context = $response_options['gm_context'];
        $this->assertSame(
          'bullhorn_usage_explanation',
          $context['spell']['adjudication_type']
        );
        $this->assertStringContainsString(
          'explicitly',
          $context['spell']['prompt']
        );
        return [
          'message' => ['message' => 'Mira casts Bullhorn.'],
          'gm_response' => [
            'message' =>
              'Bullhorn is active for 10 minutes. Say you are using it when you want 50-foot projected speech.',
          ],
        ];
      });
    $service = new GmSpellAdjudicationService($chat);

    $result = $service->adjudicate(
      ['id' => 'caster'],
      [
        'value_payload' => [
          'adjudication_type' => 'bullhorn_usage_explanation',
          'gm_prompt' =>
            'Explain the duration and explicitly declared 50-foot use.',
          'chat_message_template' => '{actor} casts Bullhorn.',
        ],
      ],
      [
        'campaign_id' => 7,
        'room_id' => 'room-1',
        'spell_id' => 'bullhorn',
        'spell_name' => 'Bullhorn',
        'cast_rank' => 1,
        'source' => ['id' => 'caster'],
        'runtime_context' => [
          'actor_id' => 'caster',
          'actor_name' => 'Mira',
          'character_id' => 44,
          'dungeon_data' => ['rooms' => []],
        ],
      ]
    );

    $this->assertStringContainsString(
      '50-foot projected speech',
      $result['narration']
    );
  }

  public function testDetectMagicPassesRankedCanonicalCandidatesToGm(): void {
    $effects = $this->createMock(EffectLifecycleService::class);
    $effects->method('activeTargetEffects')
      ->willReturnCallback(
        static function (string $scope, string $id): array {
          if ($scope === 'participant' && $id === 'ally') {
            return [[
              'definition_id' => 'spell:mage-armor',
              'source_type' => 'spell',
              'metadata' => [
                'cast_rank' => 2,
                'school' => 'abjuration',
              ],
              'value_payload' => ['kind' => 'modifier_effect'],
            ]];
          }
          return [];
        }
      );
    $chat = $this->createMock(RoomChatService::class);
    $captured = NULL;
    $chat->expects($this->once())
      ->method('postMessage')
      ->willReturnCallback(function (...$arguments) use (&$captured): array {
        $captured = $arguments[11]['gm_context']['magic_detection'];
        return [
          'message' => ['message' => 'Mira casts Detect Magic.'],
          'gm_response' => [
            'message' =>
              'Magic registers nearby; its strongest school is abjuration, centered on your ally.',
          ],
        ];
      });
    $service = new GmSpellAdjudicationService($chat, $effects);

    $service->adjudicate(
      ['id' => 'caster'],
      [
        'value_payload' => [
          'adjudication_type' => 'detect_magic',
          'runtime_inputs' => [[
            'key' => 'ignore_known_magic',
            'required' => FALSE,
          ]],
          'gm_prompt' => 'Adjudicate the magic pulse.',
        ],
      ],
      [
        'campaign_id' => 7,
        'room_id' => 'room-1',
        'spell_id' => 'detect_magic',
        'spell_name' => 'Detect Magic',
        'cast_rank' => 4,
        'source' => ['id' => 'caster'],
        'runtime_context' => [
          'actor_id' => 'caster',
          'actor_name' => 'Mira',
          'character_id' => 44,
          'ignore_known_magic' => TRUE,
          'dungeon_data' => [
            'entities' => [[
              'entity_instance_id' => 'caster',
              'team' => 'player',
              'position_q' => 0,
              'position_r' => 0,
            ], [
              'entity_instance_id' => 'ally',
              'team' => 'player',
              'position_q' => 2,
              'position_r' => 0,
            ], [
              'entity_instance_id' => 'enemy',
              'team' => 'enemy',
              'position_q' => 3,
              'position_r' => 0,
              'inventory' => [
                'carried' => [[
                  'item_instance_id' => 'enemy-wand',
                  'name' => 'Curious Wand',
                  'traits' => ['magical', 'evocation'],
                  'item_level' => 4,
                ]],
              ],
            ]],
            'rooms' => [[
              'room_id' => 'room-1',
              'contents' => [
                'items' => [[
                  'item_instance_id' => 'room-stone',
                  'name' => 'Ward Stone',
                  'traits' => ['magical', 'abjuration'],
                  'item_level' => 3,
                  'position_q' => 1,
                  'position_r' => 0,
                ]],
              ],
            ]],
          ],
        ],
      ]
    );

    $this->assertSame(0, $captured['base_sense_range_ft']);
    $this->assertSame(30, $captured['pulse_sense_range_ft']);
    $this->assertTrue($captured['reveal_school']);
    $this->assertTrue($captured['pinpoint_source']);
    $this->assertSame(
      'enemy-wand',
      $captured['highest_rank_candidate']['source_id']
    );
    $this->assertNotContains(
      'ally',
      array_column($captured['eligible_candidates'], 'source_id')
    );
  }

}
