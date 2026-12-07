<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\ParticipantEffectTargetAdapter;
use Drupal\dungeoncrawler_content\Service\UnifiedDamageEngine;
use Drupal\dungeoncrawler_content\Service\UnifiedStateEffectEngine;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group sustained_spell
 */
class MagicVesselExecutionTest extends UnitTestCase {

  public function testSlotSpellCastAutomaticallySustainsAndScalesResistance(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->with(9)->willReturn([
      'participants' => [
        ['id' => 1, 'entity_id' => 'cleric'],
        ['id' => 2, 'entity_id' => 'ally'],
      ],
    ]);
    $captured = [];
    $executor = new class($captured) extends EncounterActionExecutor {
      private array $captured;

      public function __construct(array &$captured) {
        $this->captured =& $captured;
      }

      public function applyParticipantMutationBatch(
        int $encounter_id,
        string $source_entity_ref,
        array $targets,
        string $action_id
      ): array {
        $this->captured = [
          'encounter_id' => $encounter_id,
          'source_entity_ref' => $source_entity_ref,
          'targets' => $targets,
          'action_id' => $action_id,
        ];
        return ['target_results' => [['degree' => 'automatic']]];
      }
    };
    (new \ReflectionProperty(
      EncounterActionExecutor::class,
      'encounterStore'
    ))->setValue($executor, $store);
    $game_state = [
      'round' => 4,
      'spells' => [
        'sustained' => [
          'cleric' => [
            'magics-vessel' => [
              'target_set' => [
                ['scope' => 'participant', 'id' => 'ally'],
              ],
              'last_sustained_round' => NULL,
              'sustain_trigger' => [
                'event' => 'slot_spell_cast',
                'automatic_sustain' => TRUE,
                'mutation' => [
                  'kind' => 'modifier_effect',
                  'value_payload' => [
                    'kind' => 'modifier_effect',
                    'stats' => ['resistance:spell'],
                    'value' => 1,
                    'value_from_cast_rank' => TRUE,
                  ],
                ],
              ],
            ],
          ],
        ],
      ],
    ];
    $method = new \ReflectionMethod(
      EncounterActionExecutor::class,
      'applySustainedSlotCastTriggers'
    );
    $arguments = [9, 'cleric', 3, &$game_state];
    $results = $method->invokeArgs($executor, $arguments);

    $mutation = $captured['targets'][0]['mutations'][0] ?? [];
    $this->assertSame('ally', $captured['targets'][0]['target']);
    $this->assertSame(
      ['resistance:spell'],
      $mutation['value_payload']['stats']
    );
    $this->assertSame(3, $mutation['value_payload']['value']);
    $this->assertSame('magics-vessel', $results[0]['spell_id']);
    $this->assertSame(
      4,
      $game_state['spells']['sustained']['cleric']['magics-vessel']['last_sustained_round']
    );
  }

  public function testSpellDamageCarriesCanonicalSpellCategory(): void {
    $damage = $this->createMock(UnifiedDamageEngine::class);
    $damage->expects($this->once())
      ->method('applyDamageMutation')
      ->with(
        2,
        12,
        'fire',
        $this->callback(
          static fn(array $source): bool =>
            in_array('spell', $source['damage_categories'], TRUE)
        ),
        9,
        FALSE,
        FALSE
      )
      ->willReturn(['final_damage' => 12]);
    $adapter = new ParticipantEffectTargetAdapter(
      $this->createMock(CombatEncounterStore::class),
      $damage,
      $this->createMock(UnifiedStateEffectEngine::class)
    );

    $result = $adapter->applyMutation(
      [
        'scope' => 'participant',
        'id' => 'ally',
        'participant_id' => 2,
      ],
      [
        'kind' => 'damage',
        'components' => [
          ['amount' => 12, 'damage_type' => 'fire'],
        ],
      ],
      [
        'encounter_id' => 9,
        'action_id' => 'spell:fireball',
        'source' => [
          'id' => 'caster',
          'participant_id' => 1,
        ],
      ]
    );

    $this->assertSame('damage', $result['kind']);
  }

  public function testSustainedRegistryRetainsSlotCastTrigger(): void {
    $executor = (new \ReflectionClass(
      EncounterActionExecutor::class
    ))->newInstanceWithoutConstructor();
    $game_state = ['round' => 2];
    $method = new \ReflectionMethod(
      EncounterActionExecutor::class,
      'registerSustainedSpell'
    );
    $arguments = [
      &$game_state,
      'cleric',
      [
        'id' => 'magics_vessel',
        'duration' => 'sustained up to 1 minute',
        'sustain_trigger' => [
          'event' => 'slot_spell_cast',
          'automatic_sustain' => TRUE,
        ],
      ],
      1,
      [
        [
          'scope' => 'participant',
          'id' => 'ally',
          'entity_ref' => 'ally',
        ],
      ],
      [],
    ];
    $method->invokeArgs($executor, $arguments);

    $sustained = $game_state['spells']['sustained']['cleric']['magics_vessel'];
    $this->assertTrue($sustained['sustain_trigger']['automatic_sustain']);
    $this->assertSame('slot_spell_cast', $sustained['sustain_trigger']['event']);
  }

  public function testCanonicalContractContainsSaveAndResistanceClauses(): void {
    $document = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4)
        . '/content/intermediary/core_rulebook_spells_intermediary.json'
      ),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $contract = NULL;
    foreach ((array) ($document['records'] ?? []) as $record) {
      if (($record['content_id'] ?? '') === 'magics_vessel') {
        $contract = $record['schema_data'] ?? NULL;
        break;
      }
    }

    $this->assertIsArray($contract);
    $this->assertSame(
      ['saving_throw'],
      $contract['mutations'][0]['value_payload']['stats']
    );
    $this->assertSame(
      ['resistance:spell'],
      $contract['sustain_trigger']['mutation']['value_payload']['stats']
    );
    $this->assertTrue(
      $contract['sustain_trigger']['mutation']['value_payload']['value_from_cast_rank']
    );
  }

}
