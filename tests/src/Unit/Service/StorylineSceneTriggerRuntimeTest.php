<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use PHPUnit\Framework\TestCase;

/**
 * Scene trigger exposure, runtime evaluation, and progression graph checks.
 *
 * @group dungeoncrawler_content
 */
class StorylineSceneTriggerRuntimeTest extends TestCase {

  private function service(): StorylineManagerService {
    return new class extends StorylineManagerService {
      public function __construct() {}
      public function validateRuntimeStorylineContract(array $storyline_data): array {
        return ['valid' => TRUE, 'errors' => []];
      }
    };
  }

  private function invoke(string $method_name, array $args): mixed {
    $method = new \ReflectionMethod(StorylineManagerService::class, $method_name);
    $method->setAccessible(TRUE);
    return $method->invokeArgs($this->service(), $args);
  }

  private function invokeFindings(string $method_name, array $args, array &$findings): array {
    $method = new \ReflectionMethod(StorylineManagerService::class, $method_name);
    $method->setAccessible(TRUE);
    $args[] = &$findings;
    return $method->invokeArgs($this->service(), $args);
  }

  private static function scene(string $id, array $quest_ids = [], ?array $gate = NULL): array {
    $scene = ['scene_id' => $id, 'name' => $id, 'quest_ids' => $quest_ids];
    if ($gate !== NULL) {
      $scene['gates'] = [$gate];
    }
    return $scene;
  }

  private static function node(string $id, string $scene_id, array $after = [], array $to = [], array $choices = []): array {
    return [
      'quest_id' => $id,
      'chapter_id' => 'chapter-1',
      'scene_id' => $scene_id,
      'unlocks_after' => $after,
      'unlocks_to' => $to,
      'choices' => $choices,
    ];
  }

  private static function choice(string $decision, string $choice, array $extra = []): array {
    return [
      'decision_id' => $decision,
      'choice_id' => $choice,
      'label' => 'Continue',
      'trigger' => ['type' => 'player_choice', 'condition' => 'Pick.', 'source_id' => $decision],
      'effects' => ['summary' => 'Continue.', 'actors' => [], 'environment' => [], 'storyline' => []],
    ] + $extra;
  }

  private static function storyline(array $scenes, array $nodes, array $choices = []): array {
    return [
      'questline' => [
        'primary_quest_id' => (string) ($nodes[0]['quest_id'] ?? ''),
        'ordered_quest_ids' => array_map(static fn(array $node): string => (string) $node['quest_id'], $nodes),
        'quest_nodes' => $nodes,
        'storyline_choices' => $choices,
      ],
      'chapters' => [[
        'chapter_id' => 'chapter-1',
        'name' => 'Chapter One',
        'scenes' => $scenes,
      ]],
      'metadata' => [
        'generated_outline' => [
          'entry_point' => [
            'primary_scene_id' => (string) ($scenes[0]['scene_id'] ?? ''),
            'primary_chapter_id' => 'chapter-1',
          ],
        ],
      ],
    ];
  }

  private static function linearStoryline(): array {
    return [
      'status' => 'active',
      'chapters' => [[
        'chapter_id' => 'chapter-1',
        'name' => 'Chapter One',
        'scenes' => [
          self::scene('scene-1', ['quest-a'], ['trigger_type' => 'storyline_entry']),
          self::scene('scene-2', ['quest-b'], ['trigger_type' => 'previous_scene_complete']),
          self::scene('scene-3', ['quest-c'], ['trigger_type' => 'previous_scene_complete']),
        ],
      ]],
      'questline' => [
        'primary_quest_id' => 'quest-a',
        'ordered_quest_ids' => ['quest-a', 'quest-b', 'quest-c'],
        'quest_nodes' => [
          self::node('quest-a', 'scene-1', [], ['quest-b']),
          self::node('quest-b', 'scene-2', ['quest-a'], ['quest-c']),
          self::node('quest-c', 'scene-3', ['quest-b'], []),
        ],
        'storyline_choices' => [],
      ],
      'linked_quests' => [
        'quest-a' => ['quest_id' => 'quest-a', 'chapter_id' => 'chapter-1', 'scene_id' => 'scene-1', 'status' => 'active'],
        'quest-b' => ['quest_id' => 'quest-b', 'chapter_id' => 'chapter-1', 'scene_id' => 'scene-2', 'status' => 'available'],
        'quest-c' => ['quest_id' => 'quest-c', 'chapter_id' => 'chapter-1', 'scene_id' => 'scene-3', 'status' => 'available'],
      ],
      'unlocked_chapter_ids' => ['chapter-1'],
      'unlocked_scene_ids' => ['scene-1'],
      'variables' => [],
    ];
  }

  public function testStorylineEntryAndPreviousSceneCompleteTriggersGateScenes(): void {
    $storyline = self::linearStoryline();

    $inactive = $this->invoke('evaluateSceneTriggerEligibility', [$storyline, 'available', []]);
    $this->assertFalse($inactive['scene-1'], 'storyline_entry must wait until the storyline is active.');
    $this->assertFalse($inactive['scene-2']);

    $active = $this->invoke('evaluateSceneTriggerEligibility', [$storyline, 'active', ['quest-a' => 'available']]);
    $this->assertTrue($active['scene-1']);
    $this->assertFalse($active['scene-2'], 'previous_scene_complete must wait for the prior scene.');

    $after = $this->invoke('evaluateSceneTriggerEligibility', [$storyline, 'active', ['quest-a' => 'completed', 'quest-b' => 'available']]);
    $this->assertTrue($after['scene-2']);
    $this->assertFalse($after['scene-3']);
  }

  public function testSynchronizeAdvancesOnlyAfterSceneTriggerAndIsReplaySafe(): void {
    $storyline = self::linearStoryline();

    // Prior scene failed: the previous_scene_complete gate blocks scene-2.
    $blocked = $this->invoke('synchronizeStorylineDataWithQuestStates', [$storyline, 'chapter-1', 'scene-1', [
      'quest-a' => 'failed',
      'quest-b' => 'available',
    ]]);
    $this->assertSame('scene-1', $blocked['current_scene_id']);
    $this->assertSame([], $blocked['events']);
    $this->assertSame('active', $blocked['status']);

    // Prior scene complete: scene-2 activates exactly once.
    $state = ['quest-a' => 'completed', 'quest-b' => 'available'];
    $advanced = $this->invoke('synchronizeStorylineDataWithQuestStates', [$storyline, 'chapter-1', 'scene-1', $state]);
    $this->assertSame('scene-2', $advanced['current_scene_id']);
    $this->assertContains('scene-2', $advanced['storyline_data']['unlocked_scene_ids']);
    $this->assertCount(1, $advanced['events']);
    $this->assertSame('storyline_progressed', $advanced['events'][0]['event_type']);

    // Replaying the same persisted state produces no duplicate event or drift.
    $replay = $this->invoke('synchronizeStorylineDataWithQuestStates', [
      $advanced['storyline_data'], $advanced['current_chapter_id'], $advanced['current_scene_id'], $state,
    ]);
    $this->assertSame('scene-2', $replay['current_scene_id']);
    $this->assertSame([], $replay['events']);
    $this->assertSame($advanced['storyline_data']['unlocked_scene_ids'], $replay['storyline_data']['unlocked_scene_ids']);

    // Completing the final scene quest completes the storyline once.
    $complete_state = ['quest-a' => 'completed', 'quest-b' => 'completed', 'quest-c' => 'available'];
    $moved = $this->invoke('synchronizeStorylineDataWithQuestStates', [
      $replay['storyline_data'], $replay['current_chapter_id'], $replay['current_scene_id'], $complete_state,
    ]);
    $this->assertSame('scene-3', $moved['current_scene_id']);
    $this->assertCount(1, $moved['events']);
    $this->assertSame('storyline_progressed', $moved['events'][0]['event_type']);

    $done_state = ['quest-a' => 'completed', 'quest-b' => 'completed', 'quest-c' => 'completed'];
    $done = $this->invoke('synchronizeStorylineDataWithQuestStates', [
      $moved['storyline_data'], $moved['current_chapter_id'], $moved['current_scene_id'], $done_state,
    ]);
    $this->assertSame('completed', $done['status']);
    $this->assertCount(1, $done['events']);
    $this->assertSame('storyline_completed', $done['events'][0]['event_type']);

    $done_replay = $this->invoke('synchronizeStorylineDataWithQuestStates', [
      $done['storyline_data'], $done['current_chapter_id'], $done['current_scene_id'], $done_state,
    ]);
    $this->assertSame([], $done_replay['events']);
    $this->assertSame('completed', $done_replay['status']);
  }

  public function testUnreachableSecondStorylineEntrySceneIsReported(): void {
    $storyline = self::storyline([
      self::scene('scene-1', ['a'], ['trigger_type' => 'storyline_entry']),
      self::scene('scene-2', ['b'], ['trigger_type' => 'storyline_entry']),
    ], [
      self::node('a', 'scene-1', [], ['b']),
      self::node('b', 'scene-2', ['a'], []),
    ]);

    $findings = [];
    $errors = $this->invokeFindings('validateSceneTriggerProgressionGraph', [$storyline], $findings);
    $this->assertContains("Scene 'scene-2' is not reachable from the storyline entry.", $errors);
    $codes = array_column($findings, 'code');
    $this->assertContains('scene_unreachable', $codes);
  }

  public function testEntrySceneCannotUsePreviousSceneCompleteTrigger(): void {
    $storyline = self::storyline([
      self::scene('scene-1', ['a'], ['trigger_type' => 'previous_scene_complete']),
    ], [
      self::node('a', 'scene-1', [], []),
    ]);

    $findings = [];
    $errors = $this->invokeFindings('validateSceneTriggerProgressionGraph', [$storyline], $findings);
    $this->assertSame(['scene_entry_trigger_invalid'], array_column($findings, 'code'));
    $this->assertSame(
      "Entry scene 'scene-1' cannot use trigger 'previous_scene_complete' because no previous scene exists.",
      $errors[0],
    );
  }

  public function testUnknownBranchSceneTargetNamesTheSourceQuest(): void {
    $storyline = self::storyline([
      self::scene('scene-1', ['quest-a'], ['trigger_type' => 'storyline_entry']),
    ], [
      self::node('quest-a', 'scene-1', [], [], [
        self::choice('dec-a', 'to-ghost', ['target_scene_id' => 'scene-ghost', 'terminal' => FALSE]),
      ]),
    ]);

    $findings = [];
    $errors = $this->invokeFindings('validateSceneTriggerProgressionGraph', [$storyline], $findings);
    $unknown = array_values(array_filter(
      $findings,
      static fn(array $finding): bool => ($finding['code'] ?? '') === 'scene_branch_target_unknown',
    ));
    $this->assertCount(1, $unknown);
    $this->assertStringContainsString("on quest 'quest-a'", $unknown[0]['message']);
    $this->assertSame('quest-a', $unknown[0]['task_id']);
    $this->assertContains($unknown[0]['message'], $errors);
  }

  public function testSceneWithNoPathToCompletionIsReportedAsDeadEnd(): void {
    // scene-2 only has a choice edge back to scene-1, so nothing reaches a sink.
    $storyline = self::storyline([
      self::scene('scene-1', ['a'], ['trigger_type' => 'storyline_entry']),
      self::scene('scene-2', ['b'], ['trigger_type' => 'previous_scene_complete']),
    ], [
      self::node('a', 'scene-1', [], ['b'], [
        self::choice('a-dec', 'to-b', ['target_quest_id' => 'b', 'target_scene_id' => 'scene-2', 'terminal' => FALSE]),
      ]),
      self::node('b', 'scene-2', ['a'], [], [
        self::choice('b-dec', 'to-a', ['target_scene_id' => 'scene-1', 'terminal' => FALSE]),
      ]),
    ]);

    $findings = [];
    $errors = $this->invokeFindings('validateSceneTriggerProgressionGraph', [$storyline], $findings);
    $dead = array_values(array_filter(
      $findings,
      static fn(array $finding): bool => ($finding['code'] ?? '') === 'scene_dead_end',
    ));
    $this->assertNotEmpty($dead);
    $this->assertStringContainsString('no progression path to storyline completion', $dead[0]['message']);
    $this->assertNotEmpty($errors);
  }

  public function testCompletionBranchChoiceToTerminalSceneHasNoSceneErrors(): void {
    // scene-2 is reachable through a choice edge and ends the storyline.
    $storyline = self::storyline([
      self::scene('scene-1', ['a'], ['trigger_type' => 'storyline_entry']),
      self::scene('scene-2', ['b'], ['trigger_type' => 'previous_scene_complete']),
    ], [
      self::node('a', 'scene-1', [], ['b'], [
        self::choice('a-dec', 'to-b', ['target_quest_id' => 'b', 'target_scene_id' => 'scene-2', 'terminal' => FALSE]),
        self::choice('a-dec', 'finish', ['terminal' => TRUE]),
      ]),
      self::node('b', 'scene-2', ['a'], []),
    ]);

    $findings = [];
    $errors = $this->invokeFindings('validateSceneTriggerProgressionGraph', [$storyline], $findings);
    $this->assertSame([], $errors);
    $this->assertSame([], $findings);
  }

  public function testHiddenApproachRevealChainMustBeReachable(): void {
    $hidden = static fn(string $decision, string $id, array $objective_ids, array $reveal): array => self::choice($decision, $id, [
      'approach' => [
        'approach_id' => $id,
        'label' => $id,
        'outcome_label' => $id,
        'visibility' => 'discoverable',
        'objective_ids' => $objective_ids,
        'reveal_when' => $reveal,
      ],
    ]);

    // Self-locked reveal: the hidden route reveals itself.
    $self_locked = self::storyline([self::scene('scene-1')], [
      self::node('a', 'scene-1', [], [], [
        $hidden('a-dec', 'hidden-a', ['obj-a'], ['objective_id' => 'obj-a']),
      ]),
    ]);
    $findings = [];
    $errors = $this->invokeFindings('validateHiddenApproachReachability', [$self_locked], $findings);
    $this->assertNotEmpty($errors);
    $this->assertSame('hidden_route_unreachable', $findings[0]['code']);
    $this->assertSame('hidden-a', $findings[0]['entity_id']);

    // Mutual reveal cycle: hidden-a needs obj-b owned by hidden-b, which needs obj-a.
    $cycle = self::storyline([self::scene('scene-1')], [
      self::node('a', 'scene-1', [], [], [
        $hidden('a-dec', 'hidden-a', ['obj-a'], ['objective_id' => 'obj-b']),
      ]),
      self::node('b', 'scene-1', [], [], [
        $hidden('b-dec', 'hidden-b', ['obj-b'], ['objective_id' => 'obj-a']),
      ]),
    ]);
    $findings = [];
    $errors = $this->invokeFindings('validateHiddenApproachReachability', [$cycle], $findings);
    $this->assertCount(2, $errors);
    $this->assertSame(['hidden_route_unreachable', 'hidden_route_unreachable'], array_column($findings, 'code'));

    // Reachable: hidden route revealed by a known approach objective.
    $reachable = self::storyline([self::scene('scene-1')], [
      self::node('a', 'scene-1', [], [], [
        self::choice('known-dec', 'known-a', [
          'approach' => [
            'approach_id' => 'known-a',
            'label' => 'known',
            'outcome_label' => 'known',
            'visibility' => 'known',
            'objective_ids' => ['obj-known'],
          ],
        ]),
        $hidden('a-dec', 'hidden-a', ['obj-a'], ['objective_id' => 'obj-known']),
      ]),
    ]);
    $findings = [];
    $errors = $this->invokeFindings('validateHiddenApproachReachability', [$reachable], $findings);
    $this->assertSame([], $errors);
    $this->assertSame([], $findings);
  }

  public function testProgressionFlowMergesSceneAndHiddenRouteFindings(): void {
    $storyline = self::storyline([
      self::scene('scene-1', ['a'], ['trigger_type' => 'storyline_entry']),
      self::scene('scene-2', ['b'], ['trigger_type' => 'storyline_entry']),
    ], [
      self::node('a', 'scene-1', [], ['b']),
      self::node('b', 'scene-2', ['a'], []),
    ]);

    $errors = $this->invoke('validateQuestlineProgressionFlow', [$storyline, 'definition']);
    $this->assertContains("Scene 'scene-2' is not reachable from the storyline entry.", $errors);
  }

  public function testDraftMetadataProjectsOnlyQualifiedSceneTriggers(): void {
    $reflection = new \ReflectionClass(StorylineAuthoringDraftService::class);
    $draft_service = $reflection->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'sceneTriggerAnalysisFields');
    $method->setAccessible(TRUE);

    $entry = $method->invoke($draft_service, [
      'gates' => [['trigger_type' => 'storyline_entry', 'trigger_ref' => 'chapter-1']],
    ]);
    $this->assertSame([
      'trigger_type' => 'storyline_entry',
      'progression_gate' => 'Begin the storyline',
      'trigger_ref' => 'chapter-1',
    ], $entry);

    $previous = $method->invoke($draft_service, [
      'gates' => [[
        'trigger_type' => 'previous_scene_complete',
        'progression_gate' => 'Finish the cellar before descending.',
        'trigger_condition' => 'prior_scene_complete',
      ]],
    ]);
    $this->assertSame([
      'trigger_type' => 'previous_scene_complete',
      'progression_gate' => 'Finish the cellar before descending.',
      'trigger_condition' => 'prior_scene_complete',
    ], $previous);

    $legacy = $method->invoke($draft_service, [
      'trigger' => ['type' => 'previous_scene_complete', 'ref_id' => 'scene-1', 'condition' => 'prior_scene_complete'],
    ]);
    $this->assertSame([
      'trigger_type' => 'previous_scene_complete',
      'progression_gate' => 'Complete the previous scene',
      'trigger_ref' => 'scene-1',
      'trigger_condition' => 'prior_scene_complete',
    ], $legacy);

    $this->assertSame([], $method->invoke($draft_service, ['gates' => [['trigger_type' => 'quest_complete']]]));
    $this->assertSame([], $method->invoke($draft_service, ['trigger' => ['type' => 'quest_complete']]));
    $this->assertSame([], $method->invoke($draft_service, []));
  }

}
