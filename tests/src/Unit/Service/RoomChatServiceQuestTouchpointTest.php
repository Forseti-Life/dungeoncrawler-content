<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\QuestTouchpointService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\RoomChatService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Covers room-chat quest touchpoint hint handoff.
 *
 * @group dungeoncrawler_content
 * @group quest
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\RoomChatService
 */
class RoomChatServiceQuestTouchpointTest extends UnitTestCase {

  public function testActivationResolvesLinkedCampaignQuestToSourceIdentity(): void {
    $service = new class extends RoomChatService {
      public function __construct() {}
      public function ids(array $storyline): array {
        return $this->getStorylineQuestTemplateIdsForActivation($storyline);
      }
    };
    $link = ['instance' => ['source_template_id' => 'source']];
    $this->assertSame(['source'], $service->ids(['linked_quests' => $link]));
    $this->assertSame(['source'], $service->ids([
      'linked_quests' => $link,
      'chapters' => [['chapter_id' => 'chapter', 'scenes' => [['scene_id' => 'scene', 'quest_ids' => ['instance']]]]],
    ]));
  }

  public function testBrokerOfferUsesExistingCampaignQuest(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, storyline_data TEXT)');
    $db->insert('dc_campaign_storylines')->fields([
      'campaign_id' => 1,
      'storyline_id' => 'instance',
      'storyline_data' => json_encode(['metadata' => [
        'quest_capture_contract' => 'published-v1',
        'quest_source_captures' => [['quest_id' => 'quest', 'version' => '1.0.2']],
      ], 'questline' => ['primary_quest_id' => 'quest'], 'linked_quests' => [
        'scene-quest' => ['scene_id' => 'scene'],
      ]], JSON_THROW_ON_ERROR),
    ])->execute();
    $generator = $this->createMock(QuestGeneratorService::class);
    $generator->expects($this->never())->method('generateQuestFromTemplate');
    $lifecycle = $this->createMock(StorylineQuestLifecycleService::class);
    $lifecycle->expects($this->once())->method('ensureOfferedQuestFromTemplate')
      ->with(1, 'quest', $this->isType('callable'), NULL)
      ->willReturn(FALSE);
    $service = new class extends RoomChatService {
      public function __construct() {}
      public function offer(): void {
        $this->materializeBrokeredStorylineOffer(1, 'npc', 'Guide', 'start', [], [
          'storyline_id' => 'instance', 'template_id' => 'story', 'lead_location' => ['location_id' => 'start'],
        ]);
      }
      public function select(array $data, array $contact): string {
        return $this->resolveBrokeredStorylinePrimaryQuestTemplateId('story', $contact, $data);
      }
      protected function assertCanonicalQuestTemplateReferenceExists(int $campaign_id, string $quest_template_id, string $room_id, string $source_context): void {
        throw new \LogicException('A published version must not depend on the mutable quest row.');
      }
      protected function resolveCampaignQuestgiverNpcId(int $campaign_id, string $entity_ref, string $display_name, string $room_id, array $dungeon_data = []): ?int {
        return NULL;
      }
    };
    $this->setProtectedProperty($service, 'database', $db);
    $this->setProtectedProperty($service, 'storylineQuestLifecycleService', $lifecycle);
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.quest_generator', $generator);
    \Drupal::setContainer($container);
    try {
      $this->assertSame('scene-quest', $service->select([
        'metadata' => ['quest_capture_contract' => 'published-v1'],
        'questline' => ['primary_quest_id' => 'quest'],
        'linked_quests' => ['scene-quest' => ['scene_id' => 'scene']],
      ], ['quest_giver' => ['relationship_state' => ['scene_id' => 'scene']]]));
      $service->offer();
    }
    finally {
      if ($previous !== NULL) {
        \Drupal::setContainer($previous);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

  public function testBrokeredQuestUsesCampaignInstanceAndFailsWhenMissing(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, template_id TEXT, storyline_data TEXT)');
    $db->insert('dc_campaign_storylines')->fields([
      'campaign_id' => 1,
      'storyline_id' => 'other-instance',
      'template_id' => 'story',
      'storyline_data' => json_encode(['metadata' => [
        'quest_capture_contract' => 'draft-v1',
        'quest_source_captures' => [['quest_id' => 'quest', 'version' => 'd:other:1']],
      ]], JSON_THROW_ON_ERROR),
    ])->execute();
    $db->insert('dc_campaign_storylines')->fields([
      'campaign_id' => 1,
      'storyline_id' => 'instance',
      'template_id' => 'story',
      'storyline_data' => json_encode(['metadata' => [
        'quest_capture_contract' => 'published-v1',
        'quest_source_captures' => [['quest_id' => 'quest', 'version' => '1.0.2']],
      ]], JSON_THROW_ON_ERROR),
    ])->execute();
    $generator = $this->createMock(QuestGeneratorService::class);
    $generator->expects($this->never())->method('generateQuestFromTemplate');
    $lifecycle = $this->createMock(StorylineQuestLifecycleService::class);
    $lifecycle->expects($this->exactly(2))->method('loadQuestByTemplate')
      ->with(1, 'quest')->willReturnOnConsecutiveCalls(['quest_id' => 'quest-instance'], NULL);
    $lifecycle->expects($this->never())->method('ensureOfferedQuestFromTemplateAndLoad');
    $service = new class extends RoomChatService {
      public function __construct() {}
      public function broker(): array {
        return $this->ensureBrokeredStorylineQuestRows(1, 'start', 7, ['storyline_id' => 'instance', 'template_id' => 'story']);
      }
      protected function getStorylineQuestTemplateIdsForActivation(array $storyline_data): array {
        return ['quest'];
      }
      protected function loadCharacterQuestLevel(int $campaign_id, int $character_id): int {
        return 1;
      }
      protected function resolveCampaignNpcIdForBrokeredContact(int $campaign_id, array $contact): ?int {
        return NULL;
      }
      protected function attachStorylineReferenceToQuestRow(int $campaign_id, string $quest_id, string $storyline_id, array $quest_link): void {}
    };
    $this->setProtectedProperty($service, 'database', $db);
    $this->setProtectedProperty($service, 'logger', $this->createMock(LoggerInterface::class));
    $this->setProtectedProperty($service, 'questGenerator', $generator);
    $this->setProtectedProperty($service, 'storylineQuestLifecycleService', $lifecycle);
    $this->assertSame([['quest_id' => 'quest-instance']], $service->broker());
    $this->expectExceptionMessage('Campaign quest quest is missing from campaign 1.');
    $service->broker();
  }

  public function testInitiativeMatchesCampaignActorBeforeSameNamedNpc(): void {
    $service = new class extends RoomChatService {
      public function __construct() {}

      public function matchParticipant(array $npcs, array $participant): ?array {
        return $this->matchRoomNpcFromInitiativeParticipant($npcs, $participant, 'district');
      }

      public function matchTurn(array $npcs, string $actor_id): ?array {
        return $this->findRoomNpcMatchingActorTurn($npcs, $actor_id);
      }
    };
    $npcs = [
      ['entity_ref' => 'actor-1', 'profile' => ['display_name' => 'Guard']],
      ['entity_ref' => 'actor-2', 'profile' => ['display_name' => 'Guard']],
    ];

    $this->assertSame($npcs[1], $service->matchParticipant($npcs, [
      'entity_id' => 'actor-2',
      'entity_ref' => ['content_id' => 'shared-guard'],
      'name' => 'Guard',
    ]));
    $this->assertNull($service->matchParticipant($npcs, ['entity_id' => 'actor-3', 'name' => 'Guard']));
    $this->assertNull($service->matchParticipant($npcs, ['name' => 'Guard']));
    $this->assertSame($npcs[0], $service->matchParticipant([$npcs[0]], ['name' => 'Guard']));
    $this->assertSame($npcs[1], $service->matchTurn($npcs, 'actor-2'));
    $this->assertNull($service->matchTurn($npcs, 'npc-actor-2'));
  }

  /**
   * Objective hints are forwarded into conversation touchpoint ingestion.
   *
   * @covers ::applyConversationQuestTouchpoint
   */
  public function testApplyConversationQuestTouchpointUsesObjectiveHint(): void {
    $quest_touchpoint = $this->createMock(QuestTouchpointService::class);
    $quest_touchpoint->expects($this->once())
      ->method('ingestEvent')
      ->with(85, [
        'character_id' => 99,
        'touchpoint' => [
          'objective_type' => 'interact',
          'objective_id' => 'escort_to_safety_runtime_1',
          'npc_ref' => 'Guard Captain',
          'entity_ref' => 'npc-guard',
          'room_id' => 'crossroads',
          'confidence' => 'high',
          'quantity' => 1,
          'matching_mode' => 'direct_npc_dialogue',
        ],
      ])
      ->willReturn([
        'success' => TRUE,
        'decision' => 'APPLY_PROGRESS',
        'quest_id' => 'rescue_merchant',
        'objective_id' => 'escort_to_safety_runtime_1',
      ]);

    $service = new class extends RoomChatService {
      public function __construct() {}

      public function exposedApplyConversationQuestTouchpoint(int $campaign_id, ?int $character_id, string $room_id, string $npc_ref, string $target_name = '', array $quest_touchpoint_hint = []): void {
        $this->applyConversationQuestTouchpoint($campaign_id, $character_id, $room_id, $npc_ref, $target_name, $quest_touchpoint_hint);
      }
    };

    $this->setProtectedProperty($service, 'questTouchpointService', $quest_touchpoint);
    $this->setProtectedProperty($service, 'logger', $this->createMock(LoggerInterface::class));

    $service->exposedApplyConversationQuestTouchpoint(
      85,
      99,
      'crossroads',
      'npc-guard',
      'Guard Captain',
      [
        'objective_type' => 'interact',
        'objective_id' => 'escort_to_safety_runtime_1',
        'entity_ref' => 'npc-someone-else',
        'matching_mode' => 'typed_receipt',
      ]
    );
  }

  /**
   * Missing quest hints still use the default touchpoint contract.
   *
   * @covers ::activateMentionedAvailableQuests
   */
  public function testActivateMentionedAvailableQuestsDefaultsQuestHintToArray(): void {
    $quest_tracker = $this->createMock(\Drupal\dungeoncrawler_content\Service\QuestTrackerService::class);
    $quest_tracker->expects($this->once())
      ->method('findMentionedAvailableQuests')
      ->with(93, 'tavern_entrance', 361, 'Eldric, any jobs?', 2, 5)
      ->willReturn([]);

    $quest_touchpoint = $this->createMock(QuestTouchpointService::class);
    $quest_touchpoint->expects($this->once())
      ->method('ingestEvent')
      ->with(93, [
        'character_id' => 361,
        'touchpoint' => [
          'objective_type' => 'interact',
          'objective_id' => '',
          'npc_ref' => 'Eldric',
          'entity_ref' => 'npc_tavern_keeper',
          'room_id' => 'tavern_entrance',
          'confidence' => 'high',
          'quantity' => 1,
          'matching_mode' => 'direct_npc_dialogue',
        ],
      ])
      ->willReturn([
        'success' => TRUE,
        'decision' => 'APPLY_PROGRESS',
      ]);

    $service = new class extends RoomChatService {
      public function __construct() {}

      public function exposedActivateMentionedAvailableQuests(
        int $campaign_id,
        string $room_id,
        ?int $character_id,
        array $dungeon_data,
        ?array $gm_response,
        array $npc_interjections,
        array $quest_touchpoint_hint = [],
        string $player_message = ''
      ): array {
        return $this->activateMentionedAvailableQuests(
          $campaign_id,
          $room_id,
          $character_id,
          $dungeon_data,
          $gm_response,
          $npc_interjections,
          $quest_touchpoint_hint,
          $player_message
        );
      }

      protected function resolveRoomSlugForQuery(int $campaign_id, string $room_id, array $dungeon_data): ?string {
        return $room_id;
      }

      protected function activateMentionedBrokeredStorylineQuests(
        int $campaign_id,
        string $room_id,
        string $location_id,
        int $character_id,
        string $combined_text,
        array $message_entries = []
      ): array {
        return [];
      }

      protected function looksLikeQuestOrLeadRequest(string $text): bool {
        return FALSE;
      }
    };

    $this->setProtectedProperty($service, 'questTracker', $quest_tracker);
    $this->setProtectedProperty($service, 'questTouchpointService', $quest_touchpoint);
    $this->setProtectedProperty($service, 'logger', $this->createMock(LoggerInterface::class));

    $result = $service->exposedActivateMentionedAvailableQuests(
      93,
      'tavern_entrance',
      361,
      ['rooms' => [['room_id' => 'tavern_entrance', 'name' => 'Tavern Entrance']]],
      NULL,
      [],
      [],
      'Eldric, any jobs?'
    );

    $this->assertSame([], $result);
  }

  /**
   * Player quest wording is included in dialogue matching even when NPC reply is generic.
   *
   * @covers ::activateMentionedAvailableQuests
   */
  public function testActivateMentionedAvailableQuestsIncludesPlayerMessageInQuestMatching(): void {
    $quest_tracker = $this->createMock(\Drupal\dungeoncrawler_content\Service\QuestTrackerService::class);
    $quest_tracker->expects($this->once())
      ->method('findMentionedAvailableQuests')
      ->with(200, 'tavern_entrance', 735, 'I have a quest that says there are four spellbooks in this tavern.', 2, 5)
      ->willReturn([]);

    $service = new class extends RoomChatService {
      public function __construct() {}

      public function exposedActivateMentionedAvailableQuests(
        int $campaign_id,
        string $room_id,
        ?int $character_id,
        array $dungeon_data,
        ?array $gm_response,
        array $npc_interjections,
        array $quest_touchpoint_hint = [],
        string $player_message = ''
      ): array {
        return $this->activateMentionedAvailableQuests(
          $campaign_id,
          $room_id,
          $character_id,
          $dungeon_data,
          $gm_response,
          $npc_interjections,
          $quest_touchpoint_hint,
          $player_message
        );
      }

      protected function resolveRoomSlugForQuery(int $campaign_id, string $room_id, array $dungeon_data): ?string {
        return $room_id;
      }

      protected function activateMentionedBrokeredStorylineQuests(
        int $campaign_id,
        string $room_id,
        string $location_id,
        int $character_id,
        string $combined_text,
        array $message_entries = []
      ): array {
        return [];
      }

      protected function looksLikeQuestOrLeadRequest(string $text): bool {
        return FALSE;
      }
    };

    $this->setProtectedProperty($service, 'questTracker', $quest_tracker);
    $this->setProtectedProperty($service, 'logger', $this->createMock(LoggerInterface::class));

    $result = $service->exposedActivateMentionedAvailableQuests(
      200,
      'tavern_entrance',
      735,
      ['rooms' => [['room_id' => 'tavern_entrance', 'name' => 'The Gilded Tankard']]],
      NULL,
      [],
      [],
      'I have a quest that says there are four spellbooks in this tavern.'
    );

    $this->assertSame([], $result);
  }

  /**
   * Explicit player "how do I complete this quest" requests promote leads to offers.
   *
   * @covers ::resolveSurfacedQuestStatus
   */
  public function testResolveSurfacedQuestStatusPromotesLeadOnActivationRequest(): void {
    $service = new class extends RoomChatService {
      public function __construct() {}

      public function exposedResolveSurfacedQuestStatus(string $current_status, string $dialogue_text, bool $promote = FALSE): string {
        return $this->resolveSurfacedQuestStatus($current_status, $dialogue_text, $promote);
      }
    };

    $promoted = $service->exposedResolveSurfacedQuestStatus(
      'lead',
      'I have a quest that says there are four spellbooks here. How do I search for them and complete it?',
      TRUE
    );
    $this->assertSame('offered', $promoted);

    $unchanged = $service->exposedResolveSurfacedQuestStatus(
      'lead',
      'The tavern is noisy tonight.'
    );
    $this->assertSame('lead', $unchanged);
  }

  /**
   * Offered quests stay offered unless explicitly activated elsewhere.
   *
   * @covers ::resolveSurfacedQuestStatus
   */
  public function testResolveSurfacedQuestStatusPreservesOfferedState(): void {
    $service = new class extends RoomChatService {
      public function __construct() {}

      public function exposedResolveSurfacedQuestStatus(string $current_status, string $dialogue_text, bool $promote = FALSE): string {
        return $this->resolveSurfacedQuestStatus($current_status, $dialogue_text, $promote);
      }
    };

    $status = $service->exposedResolveSurfacedQuestStatus(
      'offered',
      'I heard a rumor but I am not accepting anything yet.'
    );
    $this->assertSame('offered', $status);
  }

  /**
   * Current-room lead quests are included in GM questbook context.
   *
   * @covers ::buildRoomQuestbookPromptContext
   */
  public function testRoomQuestbookContextIncludesRoomLeadObjectives(): void {
    $quest_tracker = $this->createMock(\Drupal\dungeoncrawler_content\Service\QuestTrackerService::class);
    $quest_tracker->expects($this->once())
      ->method('getCampaignQuestTracking')
      ->with(107)
      ->willReturn([
        [
          'quest_id' => 'collect_spellbooks_107',
          'quest_name' => 'Collect Lost Spellbooks',
          'status' => 'lead',
          'location_id' => 'tavern_entrance',
          'generated_objectives' => json_encode([
            [
              'phase' => 1,
              'objectives' => [[
                'objective_id' => 'collect_books',
                'type' => 'collect',
                'description' => 'Find and collect Spellbooks in The Gilded Tankard',
                'item' => 'Spellbooks',
                'current' => 0,
                'target_count' => 4,
                'next_step' => 'Search The Gilded Tankard and pick up each Spellbook quest item.',
                'completion_criteria' => [
                  'description' => 'Collect 4 Spellbooks in The Gilded Tankard.',
                ],
              ]],
            ],
          ]),
          'objective_states' => '',
          'current_phase' => 1,
        ],
        [
          'quest_id' => 'other_room_quest',
          'quest_name' => 'Other Room Quest',
          'status' => 'lead',
          'location_id' => 'upstairs',
          'generated_objectives' => '[]',
          'objective_states' => '',
        ],
      ]);

    $service = new class extends RoomChatService {
      public function __construct() {}

      public function exposedBuildRoomQuestbookPromptContext(int $campaign_id, string $room_id, ?int $character_id): string {
        return $this->buildRoomQuestbookPromptContext($campaign_id, $room_id, $character_id);
      }
    };

    $this->setProtectedProperty($service, 'questTracker', $quest_tracker);

    $context = $service->exposedBuildRoomQuestbookPromptContext(107, 'tavern_entrance', 417);

    $this->assertStringContainsString('=== ROOM QUESTBOOK CONTEXT ===', $context);
    $this->assertStringContainsString('Collect Lost Spellbooks', $context);
    $this->assertStringContainsString('Find and collect Spellbooks in The Gilded Tankard (0/4)', $context);
    $this->assertStringContainsString('Search The Gilded Tankard', $context);
    $this->assertStringContainsString('Collect 4 Spellbooks in The Gilded Tankard.', $context);
    $this->assertStringNotContainsString('Other Room Quest', $context);
  }

  /**
   * Set a protected property on the test double.
   */
  private function setProtectedProperty(object $object, string $property_name, mixed $value): void {
    $reflection = new \ReflectionProperty(RoomChatService::class, $property_name);
    $reflection->setAccessible(TRUE);
    $reflection->setValue($object, $value);
  }

}
