<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\FocusSpellRuntimeService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group focus_spells
 */
class FocusSpellRuntimeServiceTest extends UnitTestCase {

  public function testGrantSpendRefocusAndRestoreShareOnePool(): void {
    $runtime = new FocusSpellRuntimeService();
    $state = $runtime->ensurePool([], 1, 'class:base');
    $state = $runtime->grant(
      $state,
      ['ki-strike'],
      'monk',
      'monk:ki-strike',
      TRUE
    );

    $this->assertSame(2, $state['resources']['focusPoints']['max']);
    $this->assertContains('ki-strike', $state['focus_state']['known_spells']);

    $spent = $runtime->spend($state, 'ki-strike');
    $this->assertSame(
      1,
      $spent['state']['resources']['focusPoints']['current']
    );
    $this->assertSame(
      1,
      $spent['state']['focus_state']['spent_since_refocus']
    );

    $refocused = $runtime->refocus($spent['state']);
    $this->assertSame(
      2,
      $refocused['resources']['focusPoints']['current']
    );
    $this->assertSame(
      0,
      $refocused['focus_state']['spent_since_refocus']
    );

    $restored = $runtime->restore(
      $runtime->spend($refocused, 'ki-strike')['state']
    );
    $this->assertSame(
      $restored['resources']['focusPoints']['max'],
      $restored['resources']['focusPoints']['current']
    );
  }

  public function testPoolCapAndEffectiveRankAreCanonical(): void {
    $runtime = new FocusSpellRuntimeService();
    $state = $runtime->ensurePool([], 3, 'class:base');
    $state = $runtime->grant(
      $state,
      ['fourth-source'],
      'oracle',
      'oracle:fourth-source',
      TRUE
    );

    $this->assertSame(3, $state['resources']['focusPoints']['max']);
    $this->assertSame(3, $runtime->poolSize($state));
    $this->assertSame(1, $runtime->effectiveRank(1));
    $this->assertSame(5, $runtime->effectiveRank(10));
    $this->assertSame(10, $runtime->effectiveRank(20));
  }

  public function testProjectionStateIsKeptInSync(): void {
    $runtime = new FocusSpellRuntimeService();
    $state = [
      'state' => [
        'resources' => [
          'focusPoints' => ['current' => 2, 'max' => 2],
        ],
      ],
      'focus_state' => [
        'known_spells' => ['counter-performance'],
      ],
    ];

    $spent = $runtime->spend($state, 'counter-performance');

    $this->assertSame(
      1,
      $spent['state']['resources']['focusPoints']['current']
    );
    $this->assertSame(
      1,
      $spent['state']['state']['resources']['focusPoints']['current']
    );
    $this->assertSame(1, $spent['state']['focus_points']);
  }

}
