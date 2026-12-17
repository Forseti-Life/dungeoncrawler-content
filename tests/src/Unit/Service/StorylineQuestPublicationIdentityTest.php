<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Covers storyline-scoped quest identity projection across draft payloads.
 */
class StorylineQuestPublicationIdentityTest extends TestCase {

  public function testSameTaskIdInTwoStorylinesGetsDistinctIdentity(): void {
    $first = StorylineQuestRecordBuilder::scopedQuestId('story-one', 'find-rock');
    $second = StorylineQuestRecordBuilder::scopedQuestId('story-two', 'find-rock');
    $repeat = StorylineQuestRecordBuilder::scopedQuestId('story-one', 'find-rock');

    $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9_-]{0,99}$/', $first);
    $this->assertSame($first, $repeat);
    $this->assertNotSame($first, $second);
    $this->assertStringStartsWith('story-one-find-rock-', $first);
    $this->assertStringStartsWith('story-two-find-rock-', $second);
  }

  public function testDefinitionProjectionScopesAllQuestReferences(): void {
    $definition = $this->buildDefinition([
      'storyline_id' => 'story',
      'title' => 'Story',
      'process_flow' => [
        'chapters' => [
          ['chapter_id' => 'chapter-a', 'title' => 'Chapter A', 'order' => 1],
        ],
        'scenes' => [
          ['chapter_id' => 'chapter-a', 'scene_id' => 'scene-a', 'title' => 'Scene A', 'order' => 1],
        ],
        'tasks' => [
          [
            'task_id' => 'find-rock',
            'chapter_id' => 'chapter-a',
            'scene_id' => 'scene-a',
            'goal_text' => 'Find the rock',
            'unlocks_to' => ['return-rock'],
          ],
          [
            'task_id' => 'return-rock',
            'chapter_id' => 'chapter-a',
            'scene_id' => 'scene-a',
            'goal_text' => 'Return the rock',
          ],
        ],
        'branch_choices' => [
          [
            'decision_id' => 'decision-1',
            'source_task_id' => 'find-rock',
            'choice_id' => 'keep-rock',
            'label' => 'Keep the rock',
            'target_task_id' => 'return-rock',
            'terminal' => FALSE,
          ],
        ],
        'objectives' => [
          ['task_id' => 'return-rock', 'objective_id' => 'objective-return'],
        ],
      ],
      'objects' => [
        'items' => [
          'generation_specs' => [
            [
              'item_id' => 'collectible-rock',
              'scene_id' => 'scene-a',
              'quest_id' => 'find-rock',
            ],
          ],
        ],
      ],
    ]);

    $map = $definition['metadata']['quest_id_map'];
    $find = $map['find-rock'];
    $return = $map['return-rock'];
    $this->assertSame([$find, $return], $definition['metadata']['draft_owned_quest_ids']);
    $this->assertSame($find, StorylineQuestRecordBuilder::scopedQuestId('story', 'find-rock'));

    $scene = $definition['chapters'][0]['scenes'][0];
    $this->assertSame([$find, $return], $scene['quest_ids']);
    $this->assertSame([$find, $return], $definition['chapters'][0]['quest_ids']);

    $nodes = $definition['questline']['quest_nodes'];
    $this->assertSame($find, $nodes[0]['quest_id']);
    $this->assertSame([$return], $nodes[0]['unlocks_to']);
    $this->assertSame($return, $nodes[0]['choices'][0]['target_quest_id']);
    $this->assertSame($return, $nodes[1]['quest_id']);

    $this->assertArrayHasKey($find, $definition['linked_quests']);
    $this->assertArrayHasKey($return, $definition['linked_quests']);
    $this->assertArrayNotHasKey('find-rock', $definition['linked_quests']);

    $item_reference = array_values(array_filter(
      $definition['asset_references'],
      static fn(array $reference): bool => ($reference['asset_type'] ?? '') === 'item',
    ));
    $this->assertCount(1, $item_reference);
    $this->assertSame($find, $item_reference[0]['link_data']['quest_id']);
  }

  public function testEdgeProjectionMapsScopedNodeReferencesToRawTaskInput(): void {
    $find = StorylineQuestRecordBuilder::scopedQuestId('story', 'find-rock');
    $return = StorylineQuestRecordBuilder::scopedQuestId('story', 'return-rock');
    $service = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'validateAuthoredQuestlineEdgeProjection');
    $warnings = $method->invoke($service, [
      'process_flow' => [
        'tasks' => [
          ['task_id' => 'find-rock', 'unlocks_after' => []],
          ['task_id' => 'return-rock', 'unlocks_after' => ['find-rock']],
        ],
      ],
    ], [
      'metadata' => [
        'quest_id_map' => [
          'find-rock' => $find,
          'return-rock' => $return,
        ],
      ],
      'questline' => [
        'quest_nodes' => [
          ['quest_id' => $find, 'unlocks_after' => []],
          ['quest_id' => $return, 'unlocks_after' => [$find]],
        ],
      ],
    ]);
    $this->assertSame([], $warnings);

    $warnings = $method->invoke($service, [
      'process_flow' => [
        'tasks' => [
          ['task_id' => 'return-rock', 'unlocks_after' => ['find-rock']],
        ],
      ],
    ], [
      'metadata' => [
        'quest_id_map' => [
          'find-rock' => $find,
          'return-rock' => $return,
        ],
      ],
      'questline' => [
        'quest_nodes' => [
          ['quest_id' => $return, 'unlocks_after' => []],
        ],
      ],
    ]);
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString("Task 'return-rock' unlocks_after is not used", $warnings[0]);
  }

  public function testBranchingSummaryReportsRawTaskIds(): void {
    $find = StorylineQuestRecordBuilder::scopedQuestId('story', 'find-rock');
    $return = StorylineQuestRecordBuilder::scopedQuestId('story', 'return-rock');
    $definition = [
      'metadata' => [
        'quest_id_map' => [
          'find-rock' => $find,
          'return-rock' => $return,
        ],
      ],
      'questline' => [
        'quest_nodes' => [
          [
            'quest_id' => $find,
            'choices' => [
              [
                'decision_id' => 'decision-1',
                'choice_id' => 'keep-rock',
                'target_quest_id' => $return,
                'terminal' => FALSE,
              ],
            ],
          ],
        ],
        'storyline_choices' => [
          [
            'decision_id' => 'decision-2',
            'choice_id' => 'anywhere',
            'target_quest_id' => $find,
            'terminal' => FALSE,
          ],
        ],
      ],
    ];
    $service = $this->getMockBuilder(StorylineAuthoringDraftService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['previewTemplateDefinition'])
      ->getMock();
    $service->method('previewTemplateDefinition')
      ->with('draft-1')
      ->willReturn($definition);

    $summary = $service->summarizeDraftBranching('draft-1');

    $this->assertSame(2, $summary['decision_count']);
    $this->assertSame('find-rock', $summary['decisions'][0]['source_task_id']);
    $this->assertSame('return-rock', $summary['decisions'][0]['choices'][0]['target_quest_id']);
    $this->assertSame('find-rock', $summary['decisions'][1]['choices'][0]['target_quest_id']);
  }

  private function buildDefinition(array $payload): array {
    $service = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'buildTemplateDefinitionFromDraftPayload');
    return $method->invoke($service, $payload);
  }

}
