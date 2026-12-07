<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ActorNarrativeContextService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

class ActorNarrativeInformationTest extends UnitTestCase {

  public function testReportsAreActorPrivateDurableAndIdempotent(): void {
    [$service, $database] = $this->createService();
    $storyline = $this->storyline();

    $this->assertSame(2, $service->deliverStorylineInformation(4, $storyline, ['datetime' => '2050-02-01T10:00:00Z']));
    $this->assertSame(0, $service->deliverStorylineInformation(4, $storyline, ['datetime' => '2050-02-01T10:00:00Z']));
    $guide = $service->reports(4, 1);
    $scout = $service->reports(4, 2);
    $this->assertSame(['A bridge may be unsafe.'], array_column($guide, 'content'));
    $this->assertSame(['The key might be hidden.'], array_column($scout, 'content'));
    $this->assertSame([], $service->reports(5, 1));
    $this->assertSame('unattributed_report', $guide[0]['delivery_type']);
    $this->assertSame('template-1', $guide[0]['template_id']);
    $this->assertSame('1.2.0', $guide[0]['template_version']);
    $this->assertSame(['datetime' => '2050-02-01T10:00:00Z'], json_decode($guide[0]['world_time'], TRUE));
    $prompt = $service->prompt($guide);
    $this->assertStringContainsString('claims, not verified facts or personal memories', $prompt);
    $this->assertStringContainsString('A bridge may be unsafe.', $prompt);
    $this->assertStringNotContainsString('The key might be hidden.', $prompt);
    $this->assertSame(2, (int) $database->select('dc_actor_received_information', 'i')->countQuery()->execute()->fetchField());

    $storyline['storyline_data']['contacts'][0]['relationship_state']['authored_details']['knowledge'] = 'Contradictory replacement';
    $this->assertSame(0, $service->deliverStorylineInformation(4, $storyline, []));
    $this->assertSame(['A bridge may be unsafe.'], array_column($service->reports(4, 1), 'content'));
  }

  /**
   * Story-specific attributes are scoped to the resolved actor instance.
   */
  public function testStorylineActorAttributesStaySeparateAndScoped(): void {
    [$service, $database] = $this->createService();
    $database->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, template_id TEXT, name TEXT, status TEXT, storyline_data TEXT, priority INTEGER, created_at INTEGER)');
    $contacts = [
      [
        'entity_id' => 'guide',
        'runtime_entity_id' => 'npc_guide',
        'display_name' => 'Guide',
        'relationship_state' => ['storyline_attributes' => ['knows_secret' => TRUE, 'clues' => ['bell', 'tower']]],
      ],
      [
        'entity_id' => 'other',
        'runtime_entity_id' => 'npc_scout',
        'display_name' => 'Guide',
        'relationship_state' => ['storyline_attributes' => ['private_fact' => 'not for guide']],
      ],
      [
        'entity_id' => 'unrealized',
        'display_name' => 'Guide',
      ],
    ];
    $database->insert('dc_campaign_storylines')->fields([
      'campaign_id' => 4,
      'storyline_id' => 'story-1',
      'template_id' => 'template-1',
      'name' => 'Story',
      'status' => 'active',
      'storyline_data' => json_encode(['contacts' => $contacts], JSON_THROW_ON_ERROR),
      'priority' => 0,
      'created_at' => 1,
    ])->execute();
    $before = $database->query('SELECT * FROM {dc_campaign_characters} WHERE id = 1')->fetchAssoc();
    $links = $service->links(4, 'npc_guide', 'Guide', 'npc_guide');
    $this->assertSame(['knows_secret' => TRUE, 'clues' => ['bell', 'tower']], $links[0]['additional_attributes']);
    $this->assertCount(1, $links);
    $prompt = $service->storylinePrompt($links);
    $this->assertStringContainsString('"knows_secret":true', $prompt);
    $this->assertStringContainsString('"clues":["bell","tower"]', $prompt);
    $this->assertStringNotContainsString('private_fact', $prompt);
    $context = $service->buildContextEnvelope(4, 'npc_guide');
    $this->assertSame(['knows_secret' => TRUE, 'clues' => ['bell', 'tower']], $context['storyline_links'][0]['additional_attributes']);
    $this->assertStringContainsString('"knows_secret":true', $context['prompt_context']);
    $this->assertStringNotContainsString('private_fact', $context['prompt_context']);
    $this->assertSame($before, $database->query('SELECT * FROM {dc_campaign_characters} WHERE id = 1')->fetchAssoc());

    $later_links = array_fill(0, 3, ['name' => 'Other storyline']);
    $later_links[] = ['name' => 'Fourth storyline', 'additional_attributes' => ['later_fact' => 'visible']];
    $this->assertStringContainsString('"later_fact":"visible"', $service->storylinePrompt($later_links));
  }

  public function testNarrativeContextPrefersExactCampaignActorIdentity(): void {
    [$service, $database] = $this->createService();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 3,
      'campaign_id' => 4,
      'instance_id' => 'guide',
      'type' => 'npc',
      'name' => 'Other Guide',
      'updated' => 2,
    ])->execute();
    $context = $service->buildContextEnvelope(4, 'npc_guide');
    $this->assertSame(1, $context['campaign_character_id']);
    $this->assertSame('Guide', $context['display_name']);
    $this->expectExceptionMessage('campaign_actor_context_identity_ambiguous:npc-guide');
    $service->buildContextEnvelope(4, 'npc-guide');
  }

  public function testBranchContextReceivesOnlyResolvedCampaignIdentity(): void {
    [, $database] = $this->createService();
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->expects($this->once())
      ->method('getCampaignStorylineBranchContext')
      ->with(4, '', ['npc_guide'])
      ->willReturn([]);
    $service = new ActorNarrativeContextService($database, NULL, $manager);

    $service->buildContextEnvelope(4, 'guide');
    $this->assertSame([], $service->buildContextEnvelope(4, 'unknown')['storyline_branch_context']);
  }

  public function testQuestContactsUseResolvedActorIdentityRatherThanNames(): void {
    [$service, $database] = $this->createService();
    $database->query('CREATE TABLE {dc_campaign_storylines} (campaign_id INTEGER, storyline_id TEXT, template_id TEXT, name TEXT, status TEXT, storyline_data TEXT, priority INTEGER, created_at INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_quests} (id INTEGER, campaign_id INTEGER, quest_id TEXT, quest_name TEXT, status TEXT, location_id TEXT, storyline_id TEXT, storyline_chapter_id TEXT, storyline_scene_id TEXT, generated_objectives TEXT)');
    $database->query('CREATE TABLE {dc_campaign_quest_progress} (id INTEGER, campaign_id INTEGER, quest_id TEXT, current_phase INTEGER, objective_states TEXT, last_updated INTEGER)');
    foreach (['story-a' => 'npc_guide', 'story-b' => 'npc_scout'] as $storyline_id => $runtime_id) {
      $database->insert('dc_campaign_storylines')->fields([
        'campaign_id' => 4,
        'storyline_id' => $storyline_id,
        'template_id' => $storyline_id,
        'name' => $storyline_id,
        'status' => 'active',
        'storyline_data' => json_encode(['contacts' => [['entity_id' => 'guide', 'runtime_entity_id' => $runtime_id]]], JSON_THROW_ON_ERROR),
        'priority' => 0,
        'created_at' => 1,
      ])->execute();
    }
    $quests = [
      ['story-a', 'guide-a', ['target' => 'guide']],
      ['story-b', 'guide-b', ['target' => 'guide']],
      ['story-a', 'other-id', ['npc_id' => 2, 'target_label' => 'Guide']],
      ['story-a', 'escort-ref', ['npc_ref' => 'guide', 'target' => 'Some Name']],
      ['story-a', 'entity-ref', ['entity_ref' => 'guide', 'npc_ref' => 'Old display name']],
      ['story-b', 'entity-other', ['entity_ref' => 'guide', 'npc_ref' => 'Old display name']],
      ['story-a', 'alias-only', ['target' => 'different', 'target_aliases' => ['Guide']]],
      ['story-a', 'progress', ['target' => 'other']],
    ];
    foreach ($quests as $index => [$storyline_id, $quest_id, $objective]) {
      $database->insert('dc_campaign_quests')->fields([
        'id' => $index + 1,
        'campaign_id' => 4,
        'quest_id' => $quest_id,
        'quest_name' => $quest_id,
        'status' => 'active',
        'location_id' => '',
        'storyline_id' => $storyline_id,
        'storyline_chapter_id' => '',
        'storyline_scene_id' => '',
        'generated_objectives' => json_encode([$objective], JSON_THROW_ON_ERROR),
      ])->execute();
    }
    $database->insert('dc_campaign_quest_progress')->fields([
      'id' => 1,
      'campaign_id' => 4,
      'quest_id' => 'progress',
      'current_phase' => 1,
      'objective_states' => json_encode([['target' => 'guide']], JSON_THROW_ON_ERROR),
      'last_updated' => 1,
    ])->execute();

    $guide = $service->buildContextEnvelope(4, 'npc_guide')['quest_links']['as_contact'];
    $this->assertSame(['progress', 'entity-ref', 'escort-ref', 'guide-a'], array_column($guide, 'quest_id'));
    $scout = $service->buildContextEnvelope(4, 'npc_scout')['quest_links']['as_contact'];
    $this->assertSame(['entity-other', 'other-id', 'guide-b'], array_column($scout, 'quest_id'));
  }

  private function createService(): array {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $database->schema()->createTable('dc_actor_received_information', _dungeoncrawler_content_actor_received_information_schema());
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, type TEXT, name TEXT, updated INTEGER)');
    $database->query("INSERT INTO {dc_campaign_characters} VALUES (1, 4, 'npc_guide', 'npc', 'Guide', 1), (2, 4, 'npc_scout', 'npc', 'Scout', 1)");
    $service = new class($database) extends ActorNarrativeContextService {
      public function reports(int $campaign_id, int $actor_id): array {
        return $this->loadReceivedInformation($campaign_id, $actor_id);
      }
      public function prompt(array $reports): string {
        return $this->buildScopedPromptContext('Guide', [], [], [], [], $reports);
      }
      public function links(int $campaign_id, string $ref, string $name, string $instance_id): array {
        return $this->loadStorylineLinks($campaign_id, $ref, $name, $instance_id);
      }
      public function storylinePrompt(array $links): string {
        return $this->buildScopedPromptContext('Guide', [], [], $links, [], []);
      }
    };
    return [$service, $database];
  }

  private function storyline(): array {
    $contact = static fn(string $id, string $report): array => [
      'contact_id' => $id,
      'entity_id' => $id,
      'runtime_entity_id' => 'npc_' . $id,
      'relationship_state' => ['authored_details' => ['knowledge' => $report]],
    ];
    return [
      'storyline_id' => 'story-1',
      'template_id' => 'template-1',
      'template_version' => '1.2.0',
      'storyline_data' => [
        'metadata' => ['campaign_attachment' => ['template_contract_hash' => str_repeat('a', 64)]],
        'contacts' => [
          $contact('guide', 'A bridge may be unsafe.'),
          $contact('scout', 'The key might be hidden.'),
        ],
      ],
    ];
  }

}
