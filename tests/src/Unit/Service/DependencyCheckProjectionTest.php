<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EditorGm\DependencyCheckProjection;
use Drupal\Tests\UnitTestCase;

/**
 * Covers the canonical DEP projection.
 *
 * @group dungeoncrawler_content
 */
class DependencyCheckProjectionTest extends UnitTestCase {

  private function graph(array $edges, array $findings = []): array {
    return ['draft_id' => 'draft-1', 'graph' => ['edges' => $edges, 'findings' => $findings]];
  }

  private function edge(string $from_type, string $from_id, string $relation, string $to_type, string $to_id, bool $resolved = TRUE): array {
    return [
      'from_type' => $from_type,
      'from_id' => $from_id,
      'relation' => $relation,
      'to_type' => $to_type,
      'to_id' => $to_id,
      'path' => 'objects.' . $from_type . 's.' . $from_id . '.' . $relation,
      'resolved' => $resolved,
    ];
  }

  public function testResolvedReferencesPass(): void {
    $result = DependencyCheckProjection::evaluate('actor', 'actor-1', [
      $this->graph([$this->edge('actor', 'actor-1', 'affiliation', 'institution', 'inst-1')]),
    ]);
    $this->assertSame('pass', $result['state']);
    $this->assertSame(1, $result['counts']['references_checked']);
    $this->assertSame('dependency:actor:actor-1', $result['check']['check_id']);
    $this->assertSame('automated', $result['check']['resolution']);
    $this->assertFalse($result['check']['blocks_publish']);
  }

  public function testDanglingReferenceFails(): void {
    $result = DependencyCheckProjection::evaluate('actor', 'actor-1', [
      $this->graph(
        [$this->edge('actor', 'actor-1', 'affiliation', 'institution', 'missing', FALSE)],
        [[
          'code' => 'graph_dangling_reference',
          'object_type' => 'actor',
          'object_id' => 'actor-1',
          'relation' => 'affiliation',
          'path' => 'objects.actors.actor-1.affiliation',
          'target_id' => 'missing',
        ]],
      ),
    ]);
    $this->assertSame('fail', $result['state']);
    $this->assertTrue($result['check']['blocks_publish']);
    $this->assertSame('graph_dangling_reference', $result['check']['finding_code']);
    $this->assertSame(1, $result['counts']['unresolved']);
  }

  public function testNoReferencesIsNotApplicable(): void {
    $result = DependencyCheckProjection::evaluate('institution', 'inst-1', [$this->graph([], [])], [], [
      'na_detail' => 'No institutional dependencies.',
    ]);
    $this->assertSame('na', $result['state']);
    $this->assertFalse($result['check']['blocks_publish']);
    $this->assertStringContainsString('No institutional', $result['check']['detail']);
  }

  public function testContextOwnerFindingFailsAndWarningsIgnored(): void {
    $context = [
      [
        'severity' => 'warning',
        'code' => 'institution_placeholder',
        'institution_id' => 'inst-1',
        'message' => 'warn',
      ],
      [
        'severity' => 'error',
        'code' => 'institution_leader_unknown',
        'institution_id' => 'inst-1',
        'message' => 'bad leader',
      ],
    ];
    $result = DependencyCheckProjection::evaluate('institution', 'inst-1', [$this->graph([], [])], $context);
    $this->assertSame('fail', $result['state']);
    $this->assertSame('institution_leader_unknown', $result['check']['finding_code']);
  }

  public function testDuplicateReferencesAreCountedOnce(): void {
    $edge = $this->edge('room', 'room-1', 'dungeon', 'district', 'dist-1');
    $second = $this->graph([$edge]);
    $second['draft_id'] = 'draft-2';
    $result = DependencyCheckProjection::evaluate('room', 'room-1', [
      $this->graph([$edge]),
      $second,
    ]);
    $this->assertSame(1, $result['counts']['references_checked']);
    $this->assertSame(2, $result['evidence']['drafts']);
  }

  public function testEmptySubjectIsRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    DependencyCheckProjection::evaluate('actor', '', []);
  }

}
