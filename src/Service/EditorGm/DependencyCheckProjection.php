<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

/**
 * Projects dependency graph evidence into one canonical DEP validation check.
 *
 * Findings remain owned by their rule owner; this only reports whether every
 * authored reference on the object resolves and whether the graph is acyclic.
 */
final class DependencyCheckProjection {

  /**
   * Evaluates dependency references for one object across storyline graphs.
   *
   * @param string $object_type
   *   Canonical object type: actor, institution, room, district.
   * @param string $object_id
   *   Object identifier.
   * @param array<int, mixed> $graphs
   *   Dependency graphs, optionally wrapped as ['draft_id' => ..., 'graph' => ...].
   * @param array<int, array<string, mixed>> $context_findings
   *   Structural findings from existing rule owners, canonical object_type/id.
   * @param array<string, mixed> $options
   *   Optional keys: na_detail, route, non_blocking.
   *
   * @return array<string, mixed>
   *   Keys: state, check, counts, evidence.
   */
  public static function evaluate(
    string $object_type,
    string $object_id,
    array $graphs,
    array $context_findings = [],
    array $options = [],
  ): array {
    if ($object_type === '' || $object_id === '') {
      throw new \InvalidArgumentException('dependency_check_subject_invalid');
    }
    $references = [];
    $findings = [];
    $seen_edges = [];
    $seen_findings = [];
    $drafts = [];
    $add_finding = static function (array $finding) use (&$findings, &$seen_findings): void {
      $key = implode('|', [
        (string) ($finding['code'] ?? ''),
        (string) ($finding['path'] ?? ''),
        (string) ($finding['relation'] ?? ''),
        (string) ($finding['target_id'] ?? ''),
      ]);
      if (isset($seen_findings[$key])) {
        return;
      }
      $seen_findings[$key] = TRUE;
      $findings[] = [
        'code' => (string) ($finding['code'] ?? ''),
        'path' => (string) ($finding['path'] ?? ''),
        'relation' => (string) ($finding['relation'] ?? ''),
        'target_id' => (string) ($finding['target_id'] ?? ''),
      ];
    };
    foreach ($graphs as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $wrapper = isset($entry['graph']) && is_array($entry['graph']);
      $graph = $wrapper ? $entry['graph'] : $entry;
      if (!isset($graph['edges']) && !isset($graph['findings'])) {
        continue;
      }
      if ($wrapper && isset($entry['draft_id'])) {
        $drafts[(string) $entry['draft_id']] = TRUE;
      }
      foreach ((array) ($graph['edges'] ?? []) as $edge) {
        if (!is_array($edge)) {
          continue;
        }
        $touches = ($edge['from_type'] ?? NULL) === $object_type && ($edge['from_id'] ?? NULL) === $object_id;
        $touches = $touches || (($edge['to_type'] ?? NULL) === $object_type && ($edge['to_id'] ?? NULL) === $object_id);
        if (!$touches) {
          continue;
        }
        $key = implode('|', [
          (string) ($edge['from_type'] ?? ''),
          (string) ($edge['from_id'] ?? ''),
          (string) ($edge['relation'] ?? ''),
          (string) ($edge['to_type'] ?? ''),
          (string) ($edge['to_id'] ?? ''),
          (string) ($edge['path'] ?? ''),
        ]);
        if (isset($seen_edges[$key])) {
          continue;
        }
        $seen_edges[$key] = TRUE;
        $references[] = $edge;
      }
      foreach ((array) ($graph['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
          continue;
        }
        if (($finding['object_type'] ?? NULL) === $object_type && ($finding['object_id'] ?? NULL) === $object_id) {
          $add_finding($finding);
        }
      }
    }
    foreach ($context_findings as $finding) {
      if (!is_array($finding)) {
        continue;
      }
      $type = (string) ($finding['object_type'] ?? self::typeFromFinding($finding));
      $id = (string) ($finding['object_id'] ?? self::idFromFinding($finding));
      if ($type !== $object_type || $id !== $object_id) {
        continue;
      }
      if (($finding['severity'] ?? 'error') !== 'error') {
        continue;
      }
      $add_finding($finding);
    }
    $unresolved_edges = count(array_filter(
      $references,
      static fn(array $edge): bool => ($edge['resolved'] ?? TRUE) !== TRUE,
    ));
    $non_blocking = (bool) ($options['non_blocking'] ?? FALSE);
    $state = 'pass';
    if ($findings !== [] || $unresolved_edges > 0) {
      $state = $non_blocking ? 'warn' : 'fail';
    }
    elseif ($references === []) {
      $state = 'na';
    }
    $ref_count = count($references);
    $detail = match ($state) {
      'fail', 'warn' => sprintf(
        '%d issue(s) across %d reference(s)%s.',
        max(count($findings), $unresolved_edges),
        $ref_count,
        $findings === [] ? '' : ': ' . $findings[0]['code'],
      ),
      'pass' => sprintf('%d reference(s) resolve.', $ref_count),
      default => (string) ($options['na_detail'] ?? 'No dependency references authored.'),
    };
    $evidence = [
      'references_checked' => $ref_count,
      'unresolved' => $unresolved_edges,
      'drafts' => count($drafts),
      'findings' => $findings,
    ];
    $check_options = [
      'object_type' => $object_type,
      'object_id' => $object_id,
      'detail' => $detail,
      'blocks_publish' => $state === 'fail',
      'source' => 'dependency_graph',
      'evidence' => $evidence,
      'finding_code' => $findings === [] ? NULL : $findings[0]['code'],
      'route' => $options['route'] ?? NULL,
      'resolution' => 'automated',
    ];
    if ($state === 'warn') {
      $check_options['counts_toward_completion'] = FALSE;
    }
    $check = EditorDraftStatusProjection::check(
      'dependency:' . $object_type . ':' . $object_id,
      'dependency',
      'Dependency links resolve',
      $state,
      $check_options,
    );
    return [
      'state' => $state,
      'check' => $check,
      'counts' => [
        'references_checked' => $ref_count,
        'unresolved' => $unresolved_edges,
        'findings' => count($findings),
      ],
      'evidence' => $evidence,
    ];
  }

  private static function typeFromFinding(array $finding): string {
    return match (TRUE) {
      isset($finding['actor_id']) => 'actor',
      isset($finding['institution_id']) => 'institution',
      isset($finding['room_id']) => 'room',
      isset($finding['dungeon_id']) => 'district',
      default => '',
    };
  }

  private static function idFromFinding(array $finding): string {
    return match (TRUE) {
      isset($finding['actor_id']) => (string) $finding['actor_id'],
      isset($finding['institution_id']) => (string) $finding['institution_id'],
      isset($finding['room_id']) => (string) $finding['room_id'],
      isset($finding['dungeon_id']) => (string) $finding['dungeon_id'],
      default => '',
    };
  }

}
