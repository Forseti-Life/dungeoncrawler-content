<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\ExplorationPhaseHandler;
use Drupal\dungeoncrawler_content\Service\SpellCatalogService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group gm_spell_adjudication
 */
class SpellGmFallbackExecutionTest extends UnitTestCase {

  public function testDescriptionOnlySpellDefaultsToGmAdjudication(): void {
    $this->assertTrue((new SpellCatalogService())->requiresGmAdjudication([
      'id' => 'new-utility-spell',
      'description' => 'Create a symbolic effect.',
      'conditions_caused' => ['none'],
      'damage' => [['formula' => 'none']],
    ]));
    $this->assertTrue((new SpellCatalogService())->requiresGmAdjudication([
      'id' => 'self-conditional-state',
      'conditions_caused' => ['concealed'],
      'save_type' => 'none',
    ]));
  }

  public function testCanonicalMechanicDoesNotDefaultToGmAdjudication(): void {
    $catalog = new SpellCatalogService();
    $this->assertFalse($catalog->requiresGmAdjudication([
      'id' => 'modifier-spell',
      'mutations' => [[
        'kind' => 'modifier_effect',
        'value_payload' => ['stats' => ['attack'], 'value' => 1],
      ]],
    ]));
    $this->assertFalse($catalog->requiresGmAdjudication([
      'id' => 'mage_armor',
    ]));
  }

  public function testOnlyPreExecutionFallbackSpendsAnotherResource(): void {
    $executor = (new \ReflectionClass(
      EncounterActionExecutor::class
    ))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      EncounterActionExecutor::class,
      'gmFallbackRequiresResourceSpend'
    );

    $this->assertTrue($method->invoke(
      $executor,
      "Spell 'x' is not present in the canonical spell registry."
    ));
    $this->assertFalse($method->invoke(
      $executor,
      'Canonical resolver failed after resource consumption.'
    ));
  }

  public function testCanonicalFailureReturnsGmFallbackResult(): void {
    $executor = $this->executor([
      'cast' => FALSE,
      'fallback_to_gm' => TRUE,
      'error' => 'No execution consumer.',
      'mutations' => [],
    ]);
    [$game_state, $dungeon_data] = $this->state();

    $result = $this->cast($executor, $game_state, $dungeon_data);

    $this->assertTrue($result['cast']);
    $this->assertTrue($result['gm_fallback']);
    $this->assertSame('No execution consumer.', $result['fallback_reason']);
  }

  public function testRuntimeFailureReturnsGmFallbackResult(): void {
    $executor = $this->executor(
      new \RuntimeException('Resolver failed.')
    );
    [$game_state, $dungeon_data] = $this->state();

    $result = $this->cast($executor, $game_state, $dungeon_data);

    $this->assertTrue($result['cast']);
    $this->assertTrue($result['gm_fallback']);
    $this->assertSame('Resolver failed.', $result['fallback_reason']);
  }

  public function testExplorationRuntimeFailureUsesSameGmFallback(): void {
    $handler = new class() extends ExplorationPhaseHandler {
      public function __construct() {}

      protected function processCanonicalExplorationCastSpell(
        string $actor_id,
        array $params,
        array &$game_state,
        array &$dungeon_data,
        int $campaign_id
      ): array {
        throw new \RuntimeException('Exploration resolver failed.');
      }

      protected function adjudicateExplorationSpellFallback(
        string $actor_id,
        array $params,
        array $dungeon_data,
        int $campaign_id,
        string $reason,
        ?\Throwable $previous
      ): array {
        return [
          'cast' => TRUE,
          'gm_fallback' => TRUE,
          'fallback_reason' => $reason,
        ];
      }
    };
    $method = new \ReflectionMethod(
      ExplorationPhaseHandler::class,
      'processCastSpell'
    );
    $game_state = [];
    $dungeon_data = [];
    $arguments = [
      'actor-1',
      ['spell_id' => 'unknown'],
      &$game_state,
      &$dungeon_data,
      1,
    ];
    $result = $method->invokeArgs($handler, $arguments);

    $this->assertTrue($result['cast']);
    $this->assertTrue($result['gm_fallback']);
    $this->assertSame(
      'Exploration resolver failed.',
      $result['fallback_reason']
    );
  }

  private function executor(
    array|\Throwable $canonical_result
  ): EncounterActionExecutor {
    return new class($canonical_result) extends EncounterActionExecutor {
      private array|\Throwable $canonicalResult;

      public function __construct(array|\Throwable $canonical_result) {
        $this->canonicalResult = $canonical_result;
      }

      protected function processCanonicalCastSpell(
        int $encounter_id,
        string $actor_id,
        ?string $target_id,
        array $params,
        array &$game_state,
        array &$dungeon_data,
        int $campaign_id,
        callable $prepared_spell_list_contains_spell,
        callable $apply_canonical_state_after_spell_consume,
        callable $sync_canonical_spellcasting_projection,
        callable $normalize_spell_resource_error_message
      ): array {
        if ($this->canonicalResult instanceof \Throwable) {
          throw $this->canonicalResult;
        }
        return $this->canonicalResult;
      }

      protected function adjudicateSpellFallback(
        int $encounter_id,
        string $actor_id,
        ?string $target_id,
        array $params,
        array &$game_state,
        array $dungeon_data,
        int $campaign_id,
        string $reason,
        ?\Throwable $previous
      ): array {
        return [
          'cast' => TRUE,
          'gm_fallback' => TRUE,
          'fallback_reason' => $reason,
          'mutations' => [],
        ];
      }
    };
  }

  /**
   * @return array{0:array,1:array}
   */
  private function state(): array {
    return [[], []];
  }

  private function cast(
    EncounterActionExecutor $executor,
    array &$game_state,
    array &$dungeon_data
  ): array {
    return $executor->processCastSpell(
      1,
      'actor-1',
      NULL,
      ['spell_id' => 'unknown-spell', 'spell_name' => 'Unknown Spell'],
      $game_state,
      $dungeon_data,
      1,
      static fn(): bool => TRUE,
      static function (): void {},
      static function (): void {},
      static fn(string $message): string => $message
    );
  }

}
