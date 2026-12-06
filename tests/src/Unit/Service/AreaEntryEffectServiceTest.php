<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\AreaEntryEffectService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group area_effect
 */
class AreaEntryEffectServiceTest extends UnitTestCase {

  private function service(array $instances): AreaEntryEffectService {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffectsByPayloadKind')
      ->with('area_entry_effect')
      ->willReturn($instances);
    return new AreaEntryEffectService(
      $lifecycle,
      new HexUtilityService()
    );
  }

  private function alarmInstance(): array {
    return [
      'id' => 44,
      'effect_instance_id' => 'alarm-44',
      'definition_id' => 'spell-alarm-ward',
      'source_id' => 'caster',
      'value_payload' => [
        'kind' => 'area_entry_effect',
        'anchor_hex' => ['q' => 0, 'r' => 0],
        'radius_ft' => 20,
        'room_id' => 'room-1',
        'minimum_size' => 'small',
        'requires_corporeal' => TRUE,
        'password' => 'moonrise',
        'notification' => 'mental',
        'message' => 'Unauthorized entry.',
      ],
    ];
  }

  public function testAlarmTriggersForUnauthorizedSmallCreature(): void {
    $results = $this->service([$this->alarmInstance()])->resolveEntry(
      'intruder',
      'room-1',
      ['q' => 1, 'r' => 0],
      [
        'entities' => [
          'intruder' => [
            'size' => 'medium',
            'traits' => [],
          ],
        ],
      ]
    );

    $this->assertCount(1, $results);
    $this->assertSame('caster', $results[0]['source_actor_id']);
    $this->assertSame('intruder', $results[0]['entered_actor_id']);
    $this->assertSame('mental', $results[0]['notification']);
  }

  public function testAlarmIgnoresPasswordOutsideAreaAndTinyOrIncorporeal(): void {
    $service = $this->service([$this->alarmInstance()]);
    $this->assertSame([], $service->resolveEntry(
      'intruder',
      'room-1',
      ['q' => 1, 'r' => 0],
      [
        'area_entry_passwords' => [
          'intruder' => 'moonrise',
        ],
        'entities' => [
          'intruder' => ['size' => 'medium'],
        ],
      ]
    ));
    $this->assertSame([], $service->resolveEntry(
      'intruder',
      'room-1',
      ['q' => 10, 'r' => 0],
      ['entities' => ['intruder' => ['size' => 'medium']]]
    ));
    $this->assertSame([], $service->resolveEntry(
      'tiny',
      'room-1',
      ['q' => 1, 'r' => 0],
      ['entities' => ['tiny' => ['size' => 'tiny']]]
    ));
    $this->assertSame([], $service->resolveEntry(
      'ghost',
      'room-1',
      ['q' => 1, 'r' => 0],
      ['entities' => [
        'ghost' => ['size' => 'medium', 'traits' => ['incorporeal']],
      ]]
    ));
  }

}
