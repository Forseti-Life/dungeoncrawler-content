<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\Actor\CanonicalActorVersionStorage;
use Drupal\dungeoncrawler_content\Service\CanonicalItemVersionStorage;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\InstitutionNormalizationService;
use Drupal\dungeoncrawler_content\Service\StorylinePublicationStorage;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;

/**
 * Projects published-integrity (PUB) evidence from the verified snapshot.
 *
 * The publication snapshot is the sole source for published version identity:
 * not published is N/A, published and intact is pass, and published and broken
 * is a publish-blocking fail.
 */
final class StorylinePublicationCheckProjection {

  private const SOURCE = 'publication_snapshot';

  private const QUARANTINE_TABLE = 'dungeoncrawler_content_definition_quarantine';

  private const LIFECYCLE_TABLE = 'dungeoncrawler_content_definition_lifecycle';

  /**
   * Loads the latest verified publication snapshot for a published template.
   *
   * @return array<string, mixed>
   *   Keys: status (unpublished|loaded|error), snapshot, template_id,
   *   publication_id, version, error.
   */
  public static function loadSnapshot(Connection $database, string $published_template_id): array {
    $template_id = trim($published_template_id);
    $result = [
      'status' => 'unpublished',
      'snapshot' => NULL,
      'template_id' => $template_id,
      'publication_id' => NULL,
      'version' => NULL,
      'error' => NULL,
    ];
    if ($template_id === '') {
      return $result;
    }
    if (!self::hasTable($database, 'dc_canonical_storyline_versions')) {
      return $result;
    }
    try {
      $verified = (new StorylinePublicationStorage($database))->loadLatestVerified($template_id);
    }
    catch (\OutOfBoundsException $exception) {
      $result['error'] = $exception->getMessage();
      return $result;
    }
    catch (\Throwable $exception) {
      $result['status'] = 'error';
      $result['error'] = $exception->getMessage();
      return $result;
    }
    $snapshot = $verified['template_data'] ?? NULL;
    if (!is_array($snapshot)) {
      $result['status'] = 'error';
      $result['error'] = 'storyline_publication_snapshot_invalid';
      return $result;
    }
    $result['status'] = 'loaded';
    $result['snapshot'] = $snapshot;
    $result['publication_id'] = isset($verified['publication_id']) ? (string) $verified['publication_id'] : NULL;
    $result['version'] = isset($verified['version']) ? (string) $verified['version'] : NULL;
    return $result;
  }

  /**
   * Evaluates one published-integrity check by canonical object type.
   *
   * @param string $type
   *   One of item, actor, institution, task, objective.
   * @param string $object_id
   *   Object identity.
   * @param array<string, mixed> $publication
   *   Output of loadSnapshot() (or a raw snapshot array).
   * @param array<string, mixed> $context
   *   Optional keys: database, task, objective, process_flow.
   *
   * @return array<string, mixed>
   *   Keys: state, check, counts, evidence, violations.
   */
  public static function evaluate(string $type, string $object_id, array $publication, array $context = []): array {
    $type = strtolower(trim($type));
    $object_id = trim($object_id);
    if ($object_id === '' || !in_array($type, ['item', 'actor', 'institution', 'task', 'objective'], TRUE)) {
      throw new \InvalidArgumentException('publication_check_subject_invalid');
    }
    return match ($type) {
      'item' => self::item($publication, $object_id, $context),
      'actor' => self::actor($publication, $object_id, $context),
      'institution' => self::institution($publication, $object_id, $context),
      'task' => self::task($publication, $object_id, $context),
      'objective' => self::objective($publication, $object_id, $context),
    };
  }

  /**
   * Evaluates published item integrity.
   */
  public static function item(array $publication, string $item_id, array $context = []): array {
    $item_id = trim($item_id);
    if ($item_id === '') {
      throw new \InvalidArgumentException('publication_check_subject_invalid');
    }
    $early = self::earlyResult('item', $item_id, $publication, 'Published item intact');
    if ($early !== NULL) {
      return $early;
    }
    $snapshot = self::snapshotOf($publication);
    $database = self::databaseOf($context);
    $index = self::snapshotIndexes($snapshot);
    $violations = [];
    $add = self::collector($violations);

    if (!isset($index['items'][$item_id])) {
      $add('pub_item_missing_definition', sprintf('Published snapshot does not contain item %s.', $item_id), ['item_id' => $item_id]);
    }
    if ($database !== NULL) {
      self::appendCanonicalStateViolations($database, 'item', $item_id, 'pub_item', $add);
      $has_registry = self::hasTable($database, 'dungeoncrawler_content_registry');
      $registry_row = NULL;
      if ($has_registry) {
        $registry_row = self::registryItemRow($database, $item_id);
        if ($registry_row === NULL) {
          $add('pub_item_missing_definition', sprintf('Canonical item definition %s is missing.', $item_id), ['item_id' => $item_id]);
        }
        elseif (!is_string($registry_row['version'] ?? NULL) || trim((string) $registry_row['version']) === '') {
          $add('pub_item_missing_definition', sprintf('Canonical item definition %s has no publishable version.', $item_id), ['item_id' => $item_id]);
        }
      }
      $captures = self::captures($snapshot, 'item');
      $has_publications = self::hasTable($database, 'dc_canonical_item_publications');
      if ($captures !== NULL) {
        $capture = self::findCapture($captures, 'item_id', $item_id);
        if ($capture === NULL) {
          $add('pub_item_pin_missing', sprintf('Published snapshot has no pinned version for item %s.', $item_id), ['item_id' => $item_id]);
        }
        else {
          $version = trim((string) ($capture['version'] ?? ''));
          if ($version === '') {
            $add('pub_item_pin_invalid', sprintf('Published item pin for %s has no version.', $item_id), ['item_id' => $item_id]);
          }
          elseif ($has_publications) {
            try {
              $loaded = (new CanonicalItemVersionStorage($database))->load($item_id, $version);
              if (!is_array($loaded) || $loaded === []) {
                $add('pub_item_pin_invalid', sprintf('Pinned item source %s@%s is empty.', $item_id, $version), ['item_id' => $item_id, 'version' => $version]);
              }
              elseif ($registry_row !== NULL && trim((string) ($registry_row['version'] ?? '')) === $version) {
                $mismatch = self::itemSourceMismatch($loaded, $registry_row);
                if ($mismatch !== NULL) {
                  $add('pub_item_source_mismatch', sprintf('Pinned item source %s@%s mismatches canonical field %s.', $item_id, $version, $mismatch), ['item_id' => $item_id, 'version' => $version, 'field' => $mismatch]);
                }
              }
            }
            catch (\Throwable $exception) {
              $add('pub_item_pin_invalid', sprintf('Pinned item definition %s@%s cannot be resolved: %s', $item_id, $version, $exception->getMessage()), ['item_id' => $item_id, 'version' => $version]);
            }
          }
          elseif (!$has_registry) {
            $add('pub_item_pin_invalid', sprintf('Pinned item definition %s@%s cannot be resolved.', $item_id, $version), ['item_id' => $item_id, 'version' => $version]);
          }
        }
      }
      elseif (!$has_registry) {
        if ($has_publications) {
          $versions = self::publishedItemVersions($database, $item_id);
          if ($versions === []) {
            $add('pub_item_missing_definition', sprintf('Published snapshot item %s has no resolvable canonical definition.', $item_id), ['item_id' => $item_id]);
          }
        }
        else {
          $add('pub_item_missing_definition', sprintf('Published snapshot item %s has no canonical definition storage.', $item_id), ['item_id' => $item_id]);
        }
      }
    }

    foreach ($index['item_references'][$item_id] ?? [] as $reference) {
      $link = is_array($reference['link_data'] ?? NULL) ? $reference['link_data'] : [];
      $quest_id = trim((string) ($link['quest_id'] ?? ''));
      if ($quest_id !== '' && $index['quests'] !== [] && !isset($index['quests'][$quest_id])) {
        $add('pub_item_reference_missing', sprintf('Item %s realization references missing quest %s.', $item_id, $quest_id), ['item_id' => $item_id, 'quest_id' => $quest_id]);
      }
      $actor_id = trim((string) ($link['actor_id'] ?? ''));
      if ($actor_id !== '' && $index['actors'] !== [] && !isset($index['actors'][$actor_id])) {
        $add('pub_item_reference_missing', sprintf('Item %s realization references missing actor %s.', $item_id, $actor_id), ['item_id' => $item_id, 'actor_id' => $actor_id]);
      }
      $prerequisites = $link['prerequisite_ids'] ?? [];
      if (is_array($prerequisites)) {
        foreach ($prerequisites as $prerequisite) {
          $prerequisite = trim((string) $prerequisite);
          if ($prerequisite !== '' && $index['items'] !== [] && !isset($index['items'][$prerequisite])) {
            $add('pub_item_reference_missing', sprintf('Item %s realization references missing prerequisite %s.', $item_id, $prerequisite), ['item_id' => $item_id, 'target_id' => $prerequisite]);
          }
        }
      }
    }

    return self::finish('item', $item_id, $publication, 'Published item intact', 'Published item is intact in the verified snapshot.', $violations, ['item_id' => $item_id]);
  }

  /**
   * Evaluates published actor integrity.
   */
  public static function actor(array $publication, string $actor_id, array $context = []): array {
    $actor_id = trim($actor_id);
    if ($actor_id === '') {
      throw new \InvalidArgumentException('publication_check_subject_invalid');
    }
    $early = self::earlyResult('actor', $actor_id, $publication, 'Published actor intact');
    if ($early !== NULL) {
      return $early;
    }
    $snapshot = self::snapshotOf($publication);
    $database = self::databaseOf($context);
    $index = self::snapshotIndexes($snapshot);
    $violations = [];
    $add = self::collector($violations);

    if (!isset($index['actors'][$actor_id])) {
      $add('pub_actor_missing_definition', sprintf('Published snapshot does not contain actor %s.', $actor_id), ['actor_id' => $actor_id]);
    }
    $library_version = NULL;
    $has_library = FALSE;
    if ($database !== NULL) {
      self::appendCanonicalStateViolations($database, 'actor', $actor_id, 'pub_actor', $add);
      $has_library = self::hasTable($database, 'dc_campaign_characters');
      if ($has_library) {
        try {
          $row = $database->select('dc_campaign_characters', 'c')
            ->fields('c')
            ->condition('campaign_id', 0)
            ->condition('instance_id', $actor_id)
            ->execute()
            ->fetchAssoc();
        }
        catch (\Throwable) {
          $row = FALSE;
          $has_library = FALSE;
        }
        if ($has_library) {
          if (!$row) {
            $add('pub_actor_missing_definition', sprintf('Canonical actor definition %s is missing from the library.', $actor_id), ['actor_id' => $actor_id]);
          }
          else {
            $lifecycle_state = trim((string) ($row['lifecycle_state'] ?? ''));
            $type = trim((string) ($row['type'] ?? ''));
            if ($lifecycle_state !== '' && $lifecycle_state !== 'canonical_template') {
              $add('pub_actor_missing_definition', sprintf('Actor library row %s is not a canonical template.', $actor_id), ['actor_id' => $actor_id, 'lifecycle_state' => $lifecycle_state]);
            }
            if ($type !== '' && $type !== 'npc') {
              $add('pub_actor_missing_definition', sprintf('Actor library row %s is not an npc definition.', $actor_id), ['actor_id' => $actor_id, 'type' => $type]);
            }
            if (isset($row['status']) && (int) $row['status'] === 2) {
              $add('pub_actor_missing_definition', sprintf('Actor library row %s is deleted.', $actor_id), ['actor_id' => $actor_id]);
            }
            $character = self::decodeCharacterData($row['character_data'] ?? NULL);
            if ($character === NULL) {
              $add('pub_actor_sheet_provenance_invalid', sprintf('Actor library row %s has invalid character sheet provenance.', $actor_id), ['actor_id' => $actor_id]);
            }
            else {
              $version = $character['canonical_actor_version'] ?? NULL;
              if (!is_string($version) || trim($version) === '') {
                $add('pub_actor_sheet_provenance_invalid', sprintf('Actor library row %s has no canonical actor version.', $actor_id), ['actor_id' => $actor_id]);
              }
              else {
                $library_version = trim($version);
              }
              if (array_key_exists('canonical_definition', $character) && !is_array($character['canonical_definition'])) {
                $add('pub_actor_sheet_provenance_invalid', sprintf('Actor library row %s has an invalid canonical definition envelope.', $actor_id), ['actor_id' => $actor_id]);
              }
            }
          }
        }
      }

      $captures = self::captures($snapshot, 'actor');
      $has_publications = self::hasTable($database, 'dc_canonical_actor_publications');
      if ($captures !== NULL) {
        $capture = self::findCapture($captures, 'actor_id', $actor_id);
        if ($capture === NULL) {
          $add('pub_actor_pin_missing', sprintf('Published snapshot has no pinned version for actor %s.', $actor_id), ['actor_id' => $actor_id]);
        }
        else {
          $version = trim((string) ($capture['version'] ?? ''));
          if ($version === '') {
            $add('pub_actor_pin_invalid', sprintf('Published actor pin for %s has no version.', $actor_id), ['actor_id' => $actor_id]);
          }
          elseif ($has_publications) {
            try {
              $loaded = (new CanonicalActorVersionStorage($database))->load($actor_id, $version);
              if (!is_array($loaded) || $loaded === []) {
                $add('pub_actor_pin_invalid', sprintf('Pinned actor source %s@%s is empty.', $actor_id, $version), ['actor_id' => $actor_id, 'version' => $version]);
              }
              else {
                $character = self::decodeCharacterData($loaded['character_data'] ?? NULL);
                if ($character === NULL) {
                  $add('pub_actor_sheet_provenance_invalid', sprintf('Pinned actor source %s@%s has broken sheet provenance.', $actor_id, $version), ['actor_id' => $actor_id, 'version' => $version]);
                }
                else {
                  $pinned_version = $character['canonical_actor_version'] ?? NULL;
                  if (!is_string($pinned_version) || trim($pinned_version) === '') {
                    $add('pub_actor_sheet_provenance_invalid', sprintf('Pinned actor source %s@%s has no canonical actor version.', $actor_id, $version), ['actor_id' => $actor_id, 'version' => $version]);
                  }
                  elseif (trim($pinned_version) !== $version) {
                    $add('pub_actor_sheet_provenance_invalid', sprintf('Pinned actor source %s@%s carries mismatched sheet version %s.', $actor_id, $version, trim($pinned_version)), ['actor_id' => $actor_id, 'version' => $version, 'sheet_version' => trim($pinned_version)]);
                  }
                  if (array_key_exists('canonical_definition', $character) && !is_array($character['canonical_definition'])) {
                    $add('pub_actor_sheet_provenance_invalid', sprintf('Pinned actor source %s@%s has an invalid canonical definition envelope.', $actor_id, $version), ['actor_id' => $actor_id, 'version' => $version]);
                  }
                  if ($library_version !== NULL && $library_version !== $version) {
                    $add('pub_actor_sheet_provenance_invalid', sprintf('Pinned actor source %s@%s mismatches the attached sheet.', $actor_id, $version), ['actor_id' => $actor_id, 'version' => $version]);
                  }
                }
              }
            }
            catch (\Throwable $exception) {
              $add('pub_actor_pin_invalid', sprintf('Pinned actor definition %s@%s cannot be resolved: %s', $actor_id, $version, $exception->getMessage()), ['actor_id' => $actor_id, 'version' => $version]);
            }
          }
          elseif (!$has_library) {
            $add('pub_actor_pin_invalid', sprintf('Pinned actor definition %s@%s cannot be resolved.', $actor_id, $version), ['actor_id' => $actor_id, 'version' => $version]);
          }
        }
      }
      elseif (!$has_library) {
        if ($has_publications) {
          $exists = FALSE;
          try {
            $encoded = $database->select('dc_canonical_actor_publications', 'p')
              ->fields('p', ['version'])
              ->condition('actor_id', $actor_id)
              ->execute()
              ->fetchField();
            $exists = $encoded !== FALSE && trim((string) $encoded) !== '';
          }
          catch (\Throwable) {
            $exists = FALSE;
          }
          if (!$exists) {
            $add('pub_actor_missing_definition', sprintf('Published snapshot actor %s has no resolvable canonical definition.', $actor_id), ['actor_id' => $actor_id]);
          }
        }
        else {
          $add('pub_actor_missing_definition', sprintf('Published snapshot actor %s has no canonical definition storage.', $actor_id), ['actor_id' => $actor_id]);
        }
      }
    }

    $known_chapters = $index['real_chapters'];
    $known_scenes = $index['real_scenes'];
    $known_locations = $index['locations'];
    foreach ($index['contacts_by_actor'][$actor_id] ?? [] as $contact) {
      $state = is_array($contact['relationship_state'] ?? NULL) ? $contact['relationship_state'] : [];
      $chapter_id = trim((string) ($state['chapter_id'] ?? ''));
      if ($chapter_id !== '' && $known_chapters !== [] && !isset($known_chapters[$chapter_id])) {
        $add('pub_actor_placement_missing', sprintf('Actor %s placement references missing chapter %s.', $actor_id, $chapter_id), ['actor_id' => $actor_id, 'chapter_id' => $chapter_id]);
      }
      $scene_id = trim((string) ($state['scene_id'] ?? ''));
      if ($scene_id !== '' && $known_scenes !== [] && !isset($known_scenes[$scene_id])) {
        $add('pub_actor_placement_missing', sprintf('Actor %s placement references missing scene %s.', $actor_id, $scene_id), ['actor_id' => $actor_id, 'scene_id' => $scene_id]);
      }
      $location_id = trim((string) ($state['location_id'] ?? ''));
      if ($location_id !== '' && $known_locations !== [] && !isset($known_locations[$location_id])) {
        $add('pub_actor_placement_missing', sprintf('Actor %s placement references missing location %s.', $actor_id, $location_id), ['actor_id' => $actor_id, 'location_id' => $location_id]);
      }
      $runtime = is_array($state['runtime_materialization'] ?? NULL) ? $state['runtime_materialization'] : [];
      $canonical_actor_id = trim((string) ($runtime['canonical_actor_id'] ?? ''));
      if ($canonical_actor_id !== '' && $canonical_actor_id !== $actor_id) {
        $add('pub_actor_placement_missing', sprintf('Actor %s runtime materialization points at actor %s.', $actor_id, $canonical_actor_id), ['actor_id' => $actor_id, 'canonical_actor_id' => $canonical_actor_id]);
      }
      $canonical_location_id = trim((string) ($runtime['canonical_location_id'] ?? ''));
      if ($canonical_location_id !== '' && $known_locations !== [] && !isset($known_locations[$canonical_location_id])) {
        $add('pub_actor_placement_missing', sprintf('Actor %s runtime materialization references missing location %s.', $actor_id, $canonical_location_id), ['actor_id' => $actor_id, 'canonical_location_id' => $canonical_location_id]);
      }
    }
    foreach ($index['actor_references'][$actor_id] ?? [] as $reference) {
      $chapter_id = trim((string) ($reference['chapter_id'] ?? ''));
      if ($chapter_id !== '' && $known_chapters !== [] && !isset($known_chapters[$chapter_id])) {
        $add('pub_actor_placement_missing', sprintf('Actor %s reference uses missing chapter %s.', $actor_id, $chapter_id), ['actor_id' => $actor_id, 'chapter_id' => $chapter_id]);
      }
      $scene_id = trim((string) ($reference['scene_id'] ?? ''));
      if ($scene_id !== '' && $known_scenes !== [] && !isset($known_scenes[$scene_id])) {
        $add('pub_actor_placement_missing', sprintf('Actor %s reference uses missing scene %s.', $actor_id, $scene_id), ['actor_id' => $actor_id, 'scene_id' => $scene_id]);
      }
      $link = is_array($reference['link_data'] ?? NULL) ? $reference['link_data'] : [];
      $location_id = trim((string) ($link['location_id'] ?? ''));
      if ($location_id !== '' && $known_locations !== [] && !isset($known_locations[$location_id])) {
        $add('pub_actor_placement_missing', sprintf('Actor %s reference uses missing location %s.', $actor_id, $location_id), ['actor_id' => $actor_id, 'location_id' => $location_id]);
      }
    }

    return self::finish('actor', $actor_id, $publication, 'Published actor intact', 'Published actor is intact in the verified snapshot.', $violations, ['actor_id' => $actor_id]);
  }

  /**
   * Evaluates published institution integrity.
   */
  public static function institution(array $publication, string $institution_id, array $context = []): array {
    $institution_id = trim($institution_id);
    if ($institution_id === '') {
      throw new \InvalidArgumentException('publication_check_subject_invalid');
    }
    $early = self::earlyResult('institution', $institution_id, $publication, 'Published institution intact', TRUE);
    if ($early !== NULL) {
      return $early;
    }
    $snapshot = self::snapshotOf($publication);
    $database = self::databaseOf($context);
    $index = self::snapshotIndexes($snapshot);
    $violations = [];
    $add = self::collector($violations);

    [$rows, $rows_present] = self::snapshotInstitutions($snapshot);
    $row = NULL;
    $subject_rows = [];
    foreach ($rows as $candidate) {
      $subject_id = self::institutionSubjectId($candidate);
      if ($subject_id !== NULL) {
        $subject_rows[$subject_id] = ($subject_rows[$subject_id] ?? 0) + 1;
      }
      $candidate_id = trim((string) ($candidate['institution_id'] ?? ''));
      if ($candidate_id === $institution_id || $subject_id === $institution_id) {
        if ($row === NULL) {
          $row = $candidate;
        }
      }
    }
    if ($row === NULL) {
      $add('pub_institution_missing', sprintf('Published snapshot does not contain institution %s.', $institution_id), ['institution_id' => $institution_id]);
      return self::finish('institution', $institution_id, $publication, 'Published institution intact', '', $violations, ['institution_id' => $institution_id], TRUE);
    }
    $row_id = trim((string) ($row['institution_id'] ?? ''));
    if ($row_id === '') {
      $add('pub_institution_identity_invalid', sprintf('Published institution %s has no deterministic identity.', $institution_id), ['institution_id' => $institution_id]);
    }
    $domain = trim((string) ($row['domain'] ?? ''));
    $name = trim((string) ($row['name'] ?? ($row['display_name'] ?? '')));
    $subject_id = self::institutionSubjectId($row);
    if ($subject_id === NULL) {
      $add('pub_institution_identity_invalid', sprintf('Institution %s has non-deterministic domain/name identity.', $institution_id), ['institution_id' => $institution_id, 'domain' => $domain, 'name' => $name]);
    }
    else {
      if ($row_id !== '' && $row_id !== $subject_id) {
        $add('pub_institution_identity_invalid', sprintf('Institution %s identity does not match deterministic subject %s.', $row_id, $subject_id), ['institution_id' => $row_id, 'expected_institution_id' => $subject_id]);
      }
      if (($subject_rows[$subject_id] ?? 0) > 1) {
        $add('pub_institution_identity_invalid', sprintf('Institution %s identity is duplicated in the snapshot.', $institution_id), ['institution_id' => $institution_id, 'expected_institution_id' => $subject_id]);
      }
    }
    $known_institutions = [];
    foreach ($rows as $candidate) {
      $candidate_id = trim((string) ($candidate['institution_id'] ?? ''));
      if ($candidate_id !== '') {
        $known_institutions[$candidate_id] = TRUE;
      }
      $candidate_subject = self::institutionSubjectId($candidate);
      if ($candidate_subject !== NULL) {
        $known_institutions[$candidate_subject] = TRUE;
      }
    }

    $normalized = NULL;
    if ($subject_id !== NULL) {
      try {
        $normalized = (new InstitutionNormalizationService())->normalizeInstitutionInput([
          'domain' => $domain,
          'display_name' => $name,
        ]);
      }
      catch (\Throwable) {
        $normalized = NULL;
      }
    }
    $label = is_array($normalized) ? (string) ($normalized['normalized_label'] ?? '') : '';
    $normalized_domain = is_array($normalized) ? (string) ($normalized['domain'] ?? '') : '';
    $subject = is_array($normalized) ? (string) ($normalized['subject_id'] ?? '') : ($subject_id ?? '');

    $members = [];
    foreach ($row['member_actor_ids'] ?? [] as $member) {
      $member = trim((string) $member);
      if ($member !== '') {
        $members[$member] = TRUE;
      }
    }
    foreach ($row['members'] ?? [] as $member) {
      if (is_array($member)) {
        $member = trim((string) ($member['actor_id'] ?? ($member['entity_id'] ?? ($member['id'] ?? ''))));
      }
      $member = trim((string) $member);
      if ($member !== '') {
        $members[$member] = TRUE;
      }
    }
    foreach ($index['contacts'] as $contact) {
      $state = is_array($contact['relationship_state'] ?? NULL) ? $contact['relationship_state'] : [];
      $affiliations = $state['affiliations'] ?? [];
      if (!is_array($affiliations)) {
        continue;
      }
      foreach ($affiliations as $affiliation) {
        if (!is_array($affiliation)) {
          continue;
        }
        $source_id = trim((string) ($affiliation['source_asset_id'] ?? ''));
        $affiliation_domain = strtolower(trim((string) ($affiliation['domain'] ?? '')));
        $affiliation_label = self::normalizeToken((string) ($affiliation['display_name'] ?? ''));
        $matches = $source_id !== '' && ($source_id === $label || $source_id === $subject || $source_id === $institution_id || $source_id === $row_id);
        if (!$matches && $affiliation_label !== '' && $affiliation_label === $label) {
          $matches = $affiliation_domain === '' || $affiliation_domain === $normalized_domain || $affiliation_domain === $domain;
        }
        if ($matches) {
          $actor_id = trim((string) ($contact['entity_id'] ?? ''));
          if ($actor_id !== '') {
            $members[$actor_id] = TRUE;
          }
        }
      }
    }

    $leader_id = trim((string) ($row['leader_actor_id'] ?? ''));
    if ($leader_id === '') {
      $add('pub_institution_leader_missing', sprintf('Institution %s has no leader reference.', $institution_id), ['institution_id' => $institution_id]);
    }
    elseif (!isset($index['actors'][$leader_id])) {
      $add('pub_institution_leader_missing', sprintf('Institution %s leader %s does not resolve in the snapshot.', $institution_id, $leader_id), ['institution_id' => $institution_id, 'leader_actor_id' => $leader_id]);
    }
    elseif (!isset($members[$leader_id])) {
      $add('pub_institution_member_missing', sprintf('Institution %s leader %s is not a member.', $institution_id, $leader_id), ['institution_id' => $institution_id, 'leader_actor_id' => $leader_id]);
    }
    if ($members === [] && $leader_id === '') {
      $add('pub_institution_member_missing', sprintf('Institution %s has no resolvable members.', $institution_id), ['institution_id' => $institution_id]);
    }

    $seat_id = trim((string) ($row['seat_id'] ?? ''));
    if ($seat_id === '') {
      $add('pub_institution_seat_missing', sprintf('Institution %s has no seat reference.', $institution_id), ['institution_id' => $institution_id]);
    }
    elseif ($index['seats'] === [] || !isset($index['seats'][$seat_id])) {
      $add('pub_institution_seat_missing', sprintf('Institution %s seat %s does not resolve in the snapshot.', $institution_id, $seat_id), ['institution_id' => $institution_id, 'seat_id' => $seat_id]);
    }

    $parent_id = trim((string) ($row['parent_institution_id'] ?? ''));
    if ($parent_id !== '' && !isset($known_institutions[$parent_id])) {
      $add('pub_institution_reference_missing', sprintf('Institution %s parent %s does not resolve in the snapshot.', $institution_id, $parent_id), ['institution_id' => $institution_id, 'parent_institution_id' => $parent_id]);
    }
    $stances = $row['stances'] ?? [];
    if ($stances !== [] && !is_array($stances)) {
      $add('pub_institution_stance_missing', sprintf('Institution %s stances are malformed.', $institution_id), ['institution_id' => $institution_id]);
    }
    elseif (is_array($stances)) {
      foreach ($stances as $stance) {
        if (!is_array($stance)) {
          $add('pub_institution_stance_missing', sprintf('Institution %s has a malformed stance reference.', $institution_id), ['institution_id' => $institution_id]);
          continue;
        }
        $target = trim((string) ($stance['toward_institution_id'] ?? ($stance['target_institution_id'] ?? ($stance['institution_id'] ?? ($stance['target'] ?? '')))));
        if ($target === '' || !isset($known_institutions[$target])) {
          $add('pub_institution_stance_missing', sprintf('Institution %s stance target %s does not resolve in the snapshot.', $institution_id, $target), ['institution_id' => $institution_id, 'toward_institution_id' => $target]);
        }
      }
    }

    return self::finish('institution', $institution_id, $publication, 'Published institution intact', 'Published institution is intact in the verified snapshot.', $violations, ['institution_id' => $institution_id], TRUE);
  }

  /**
   * Evaluates published task integrity.
   */
  public static function task(array $publication, string $task_id, array $context = []): array {
    $task_id = trim($task_id);
    if ($task_id === '') {
      throw new \InvalidArgumentException('publication_check_subject_invalid');
    }
    $early = self::earlyResult('task', $task_id, $publication, 'Published task intact');
    if ($early !== NULL) {
      return $early;
    }
    $snapshot = self::snapshotOf($publication);
    $database = self::databaseOf($context);
    $index = self::snapshotIndexes($snapshot);
    $violations = [];
    $add = self::collector($violations);

    $entry = self::resolveTask($snapshot, $index, $task_id);
    if ($entry === NULL) {
      $add('pub_task_missing', sprintf('Published snapshot does not contain task %s.', $task_id), ['task_id' => $task_id]);
    }
    else {
      $chapter_id = trim((string) ($entry['chapter_id'] ?? ''));
      $scene_id = trim((string) ($entry['scene_id'] ?? ''));
      $known_chapters = $index['real_chapters'];
      $known_scenes = $index['real_scenes'];
      if ($chapter_id !== '' && !isset($known_chapters[$chapter_id])) {
        $add('pub_task_binding_missing', sprintf('Task %s references missing chapter %s.', $task_id, $chapter_id), ['task_id' => $task_id, 'chapter_id' => $chapter_id]);
      }
      elseif ($chapter_id === '' && ($known_chapters !== [] || $index['chapters_present'])) {
        $add('pub_task_binding_missing', sprintf('Task %s chapter binding was removed.', $task_id), ['task_id' => $task_id]);
      }
      if ($scene_id !== '' && !isset($known_scenes[$scene_id])) {
        $add('pub_task_binding_missing', sprintf('Task %s references missing scene %s.', $task_id, $scene_id), ['task_id' => $task_id, 'scene_id' => $scene_id]);
      }
      elseif ($scene_id === '' && ($known_scenes !== [] || $index['scenes_present'])) {
        $add('pub_task_binding_missing', sprintf('Task %s scene binding was removed.', $task_id), ['task_id' => $task_id]);
      }

      if ($database !== NULL) {
        $candidate_ids = self::taskCandidateIds($snapshot, $task_id);
        $quest_id = trim((string) ($entry['quest_id'] ?? ''));
        if ($quest_id !== '') {
          $candidate_ids[] = $quest_id;
        }
        $candidate_ids = array_values(array_unique(array_filter($candidate_ids, static fn($value) => is_string($value) && $value !== '')));
        $captures = self::captures($snapshot, 'quest');
        if ($captures !== NULL) {
          $capture = self::findCapture($captures, 'quest_id', $candidate_ids);
          if ($capture === NULL) {
            $add('pub_task_pin_missing', sprintf('Published snapshot has no pinned version for task %s.', $task_id), ['task_id' => $task_id, 'quest_ids' => $candidate_ids]);
          }
          else {
            $capture_quest_id = trim((string) ($capture['quest_id'] ?? ''));
            $version = trim((string) ($capture['version'] ?? ''));
            if ($capture_quest_id === '' || $version === '') {
              $add('pub_task_pin_invalid', sprintf('Published task pin for %s has no quest identity/version.', $task_id), ['task_id' => $task_id, 'quest_id' => $capture_quest_id]);
            }
            else {
              self::appendQuestPinViolations($database, $capture_quest_id, $version, 'pub_task', $add);
            }
          }
        }
      }

      $quest_id = trim((string) ($entry['quest_id'] ?? ''));
      foreach (['unlocks_to', 'unlocks_after'] as $field) {
        $targets = $entry[$field] ?? [];
        if (!is_array($targets)) {
          continue;
        }
        foreach ($targets as $target) {
          if (is_array($target)) {
            $target = $target['quest_id'] ?? ($target['id'] ?? '');
          }
          $target = trim((string) $target);
          if ($target !== '' && !isset($index['quests'][$target])) {
            $add('pub_task_target_missing', sprintf('Task %s %s references missing quest %s.', $task_id, $field, $target), ['task_id' => $task_id, 'quest_id' => $target, 'field' => $field]);
          }
        }
      }
      $choices = $entry['choices'] ?? [];
      if (is_array($choices)) {
        foreach ($choices as $choice) {
          if (!is_array($choice)) {
            continue;
          }
          $target_quest = trim((string) ($choice['target_quest_id'] ?? ''));
          if ($target_quest !== '' && !isset($index['quests'][$target_quest])) {
            $add('pub_task_target_missing', sprintf('Task %s choice references missing quest %s.', $task_id, $target_quest), ['task_id' => $task_id, 'target_quest_id' => $target_quest]);
          }
          $target_scene = trim((string) ($choice['target_scene_id'] ?? ''));
          if ($target_scene !== '' && !isset($index['real_scenes'][$target_scene])) {
            $add('pub_task_target_missing', sprintf('Task %s choice references missing scene %s.', $task_id, $target_scene), ['task_id' => $task_id, 'target_scene_id' => $target_scene]);
          }
          $trigger = is_array($choice['trigger'] ?? NULL) ? $choice['trigger'] : [];
          if (($trigger['type'] ?? '') === 'objective_result') {
            $source_id = trim((string) ($trigger['source_id'] ?? ''));
            if ($source_id !== '' && !isset($index['objectives'][$source_id])) {
              $add('pub_task_target_missing', sprintf('Task %s choice references missing objective %s.', $task_id, $source_id), ['task_id' => $task_id, 'source_id' => $source_id]);
            }
          }
        }
      }
    }

    if ($database !== NULL) {
      $raw_task = is_array($context['task'] ?? NULL) ? $context['task'] : NULL;
      $process_flow = is_array($context['process_flow'] ?? NULL) ? $context['process_flow'] : [];
      foreach (self::taskCanonicalTargets($raw_task, $process_flow) as $target) {
        self::appendPinnedTargetViolations($database, $snapshot, $index, $target['family'], $target['id'], 'pub_task', $add, $context);
      }
      $objective_ids = [];
      if ($raw_task !== NULL) {
        foreach (['objective_ids', 'objectives'] as $field) {
          if (!is_array($raw_task[$field] ?? NULL)) {
            continue;
          }
          foreach ($raw_task[$field] as $objective_id) {
            if (is_array($objective_id)) {
              $objective_id = $objective_id['objective_id'] ?? ($objective_id['id'] ?? '');
            }
            $objective_id = trim((string) $objective_id);
            if ($objective_id !== '') {
              $objective_ids[$objective_id] = TRUE;
            }
          }
        }
      }
      $objectives_present = $index['objectives_present'];
      if ($objectives_present && $index['objectives'] !== []) {
        foreach (array_keys($objective_ids) as $objective_id) {
          if (!isset($index['objectives'][$objective_id])) {
            $add('pub_task_target_missing', sprintf('Task %s references missing objective %s.', $task_id, $objective_id), ['task_id' => $task_id, 'objective_id' => $objective_id]);
          }
        }
      }
    }

    return self::finish('task', $task_id, $publication, 'Published task intact', 'Published task is intact in the verified snapshot.', $violations, ['task_id' => $task_id]);
  }

  /**
   * Evaluates published objective integrity.
   */
  public static function objective(array $publication, string $objective_id, array $context = []): array {
    $objective_id = trim($objective_id);
    if ($objective_id === '') {
      throw new \InvalidArgumentException('publication_check_subject_invalid');
    }
    $early = self::earlyResult('objective', $objective_id, $publication, 'Published objective intact');
    if ($early !== NULL) {
      return $early;
    }
    $snapshot = self::snapshotOf($publication);
    $database = self::databaseOf($context);
    $index = self::snapshotIndexes($snapshot);
    $violations = [];
    $add = self::collector($violations);

    $row = $index['objectives'][$objective_id] ?? NULL;
    if (!is_array($row)) {
      if ($index['objectives_present'] && isset($index['objective_triggers'][$objective_id]) && is_array($context['objective'] ?? NULL)) {
        $row = $context['objective'];
      }
      else {
        $add('pub_objective_missing', sprintf('Published snapshot does not contain objective %s.', $objective_id), ['objective_id' => $objective_id]);
        return self::finish('objective', $objective_id, $publication, 'Published objective intact', '', $violations, ['objective_id' => $objective_id]);
      }
    }
    $task_id = trim((string) ($row['task_id'] ?? ''));
    if ($task_id === '' && is_array($context['objective'] ?? NULL)) {
      $task_id = trim((string) ($context['objective']['task_id'] ?? ''));
    }
    if ($task_id === '') {
      $add('pub_objective_target_missing', sprintf('Objective %s task binding was removed.', $objective_id), ['objective_id' => $objective_id]);
    }
    else {
      $bound = isset($index['quests'][$task_id])
        || isset($index['quests'][(string) ($index['task_map'][$task_id] ?? '')]);
      if (!$bound && ($index['template_id'] ?? '') !== '') {
        $bound = isset($index['quests'][StorylineQuestRecordBuilder::scopedQuestId((string) $index['template_id'], $task_id)]);
      }
      if (!$bound) {
        $add('pub_objective_target_missing', sprintf('Objective %s task binding %s does not resolve in the snapshot.', $objective_id, $task_id), ['objective_id' => $objective_id, 'task_id' => $task_id]);
      }
    }

    $scene_id = trim((string) ($row['scene_id'] ?? ($row['target_scene_id'] ?? '')));
    if ($scene_id !== '' && !isset($index['real_scenes'][$scene_id])) {
      $add('pub_objective_target_missing', sprintf('Objective %s references missing scene %s.', $objective_id, $scene_id), ['objective_id' => $objective_id, 'scene_id' => $scene_id]);
    }

    if ($database !== NULL) {
      foreach (self::objectiveCanonicalTargets($row) as $target) {
        self::appendPinnedTargetViolations($database, $snapshot, $index, $target['family'], $target['id'], 'pub_objective', $add, $context);
      }
    }

    return self::finish('objective', $objective_id, $publication, 'Published objective intact', 'Published objective is intact in the verified snapshot.', $violations, ['objective_id' => $objective_id]);
  }

  /**
   * Returns unpublished/error early results shared by all evaluators.
   */
  private static function earlyResult(string $type, string $object_id, array $publication, string $label, bool $non_blocking = FALSE): ?array {
    $status = (string) ($publication['status'] ?? '');
    if ($status === '' && isset($publication['template_data'])) {
      $status = 'loaded';
    }
    if ($status === 'unpublished' || $status === '') {
      $detail = 'Not published; published integrity is not applicable.';
      $check = EditorDraftStatusProjection::check(
        'pub:' . $type . ':' . $object_id,
        'pub',
        $label,
        'na',
        [
          'object_type' => $type,
          'object_id' => $object_id,
          'detail' => $detail,
          'blocks_publish' => FALSE,
          'counts_toward_completion' => FALSE,
          'source' => self::SOURCE,
          'evidence' => ['reason' => 'unpublished'],
          'resolution' => NULL,
        ],
      );
      return self::bundle('na', $check, ['reason' => 'unpublished'], []);
    }
    if ($status !== 'loaded') {
      $error = (string) ($publication['error'] ?? 'publication_snapshot_invalid');
      $violations = [[
        'code' => 'pub_snapshot_invalid',
        'detail' => 'Published snapshot cannot be verified: ' . $error,
        'evidence' => ['error' => $error, 'template_id' => (string) ($publication['template_id'] ?? '')],
      ]];
      $check = self::failedCheck($type, $object_id, $label, $violations, [], $non_blocking);
      return self::bundle($check['state'] ?? 'fail', $check, ['error' => $error], $violations);
    }
    return NULL;
  }

  /**
   * Builds the final result bundle from collected violations.
   */
  private static function finish(string $type, string $object_id, array $publication, string $label, string $pass_detail, array $violations, array $base_evidence, bool $non_blocking = FALSE): array {
    $evidence = $base_evidence + [
      'template_id' => (string) ($publication['template_id'] ?? (self::snapshotOf($publication)['template_id'] ?? '')),
      'publication_id' => $publication['publication_id'] ?? NULL,
      'version' => $publication['version'] ?? NULL,
    ];
    if ($violations === []) {
      $check = EditorDraftStatusProjection::check(
        'pub:' . $type . ':' . $object_id,
        'pub',
        $label,
        'pass',
        [
          'object_type' => $type,
          'object_id' => $object_id,
          'detail' => $pass_detail,
          'blocks_publish' => FALSE,
          'counts_toward_completion' => TRUE,
          'source' => self::SOURCE,
          'evidence' => $evidence,
          'resolution' => 'automated',
        ],
      );
      return self::bundle('pass', $check, $evidence, []);
    }
    $check = self::failedCheck($type, $object_id, $label, $violations, $evidence, $non_blocking);
    return self::bundle((string) ($check['state'] ?? 'fail'), $check, $check['evidence'], $violations);
  }

  /**
   * Builds a failed check row.
   */
  private static function failedCheck(string $type, string $object_id, string $label, array $violations, array $base_evidence = [], bool $non_blocking = FALSE): array {
    $first = $violations[0];
    $details = array_map(static fn(array $violation): string => (string) $violation['detail'], $violations);
    $evidence = $base_evidence + [
      'finding_code' => (string) $first['code'],
      'violations' => $violations,
    ];
    return EditorDraftStatusProjection::check(
      'pub:' . $type . ':' . $object_id,
      'pub',
      $label,
      $non_blocking ? 'warn' : 'fail',
      [
        'object_type' => $type,
        'object_id' => $object_id,
        'detail' => implode(' ', array_filter($details)),
        'blocks_publish' => !$non_blocking,
        'counts_toward_completion' => !$non_blocking,
        'source' => self::SOURCE,
        'evidence' => $evidence,
        'finding_code' => (string) $first['code'],
        'resolution' => 'automated',
      ],
    );
  }

  /**
   * Wraps one check into the dependency-style result bundle.
   */
  private static function bundle(string $state, array $check, array $evidence, array $violations): array {
    $checks = [$check];
    return [
      'state' => $state,
      'check' => $check,
      'counts' => EditorDraftStatusProjection::checkCounts($checks),
      'evidence' => $evidence,
      'violations' => $violations,
    ];
  }

  /**
   * Returns a normalized snapshot array from a publication bundle.
   */
  private static function snapshotOf(array $publication): array {
    if (isset($publication['snapshot']) && is_array($publication['snapshot'])) {
      return $publication['snapshot'];
    }
    if (isset($publication['template_data']) && is_array($publication['template_data'])) {
      return $publication['template_data'];
    }
    return [];
  }

  /**
   * Returns the database connection from context, when present.
   */
  private static function databaseOf(array $context): ?Connection {
    return ($context['database'] ?? NULL) instanceof Connection ? $context['database'] : NULL;
  }

  /**
   * Builds a violation collector closure.
   */
  private static function collector(array &$violations): \Closure {
    return static function (string $code, string $detail, array $evidence = []) use (&$violations): void {
      foreach ($violations as $existing) {
        if (($existing['code'] ?? '') === $code && ($existing['detail'] ?? '') === $detail) {
          return;
        }
      }
      $violations[] = ['code' => $code, 'detail' => $detail, 'evidence' => $evidence];
    };
  }

  /**
   * Tests whether a storage table exists.
   */
  private static function hasTable(Connection $database, string $table): bool {
    try {
      return $database->schema()->tableExists($table);
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * Appends quarantine/lifecycle violations for a canonical definition.
   */
  private static function appendCanonicalStateViolations(Connection $database, string $family, string $id, string $code_prefix, \Closure $add): void {
    if (self::hasTable($database, self::QUARANTINE_TABLE)) {
      try {
        $row = $database->select(self::QUARANTINE_TABLE, 'q')
          ->fields('q')
          ->condition('family', $family)
          ->condition('definition_id', $id)
          ->execute()
          ->fetchAssoc();
        if ($row) {
          $add($code_prefix . '_quarantined', sprintf('Canonical %s definition %s is quarantined.', $family, $id), ['family' => $family, 'definition_id' => $id]);
        }
      }
      catch (\Throwable) {
      }
    }
    if (self::hasTable($database, self::LIFECYCLE_TABLE)) {
      try {
        $status = $database->select(self::LIFECYCLE_TABLE, 'l')
          ->fields('l', ['status'])
          ->condition('family', $family)
          ->condition('definition_id', $id)
          ->execute()
          ->fetchField();
        if ($status !== FALSE && strtolower(trim((string) $status)) === 'retired') {
          $add($code_prefix . '_retired', sprintf('Canonical %s definition %s is retired.', $family, $id), ['family' => $family, 'definition_id' => $id]);
        }
      }
      catch (\Throwable) {
      }
    }
  }

  /**
   * Loads the current registry row for an item.
   */
  private static function registryItemRow(Connection $database, string $item_id): ?array {
    try {
      $row = $database->select('dungeoncrawler_content_registry', 'r')
        ->fields('r')
        ->condition('content_type', 'item')
        ->condition('content_id', $item_id)
        ->execute()
        ->fetchAssoc();
    }
    catch (\Throwable) {
      return NULL;
    }
    return is_array($row) && ($row['content_id'] ?? NULL) === $item_id ? $row : NULL;
  }

  /**
   * Returns versions recorded for an item when no registry row exists.
   *
   * @return array<int, string>
   */
  private static function publishedItemVersions(Connection $database, string $item_id): array {
    try {
      $rows = $database->select('dc_canonical_item_publications', 'p')
        ->fields('p', ['version'])
        ->condition('item_id', $item_id)
        ->execute()
        ->fetchCol();
    }
    catch (\Throwable) {
      return [];
    }
    return array_values(array_filter(array_map(static fn($value) => trim((string) $value), $rows), static fn($value) => $value !== ''));
  }

  /**
   * Returns the first mismatched canonical item source field, if any.
   */
  private static function itemSourceMismatch(array $loaded, array $registry): ?string {
    foreach (['name', 'level', 'rarity', 'tags', 'schema_data'] as $field) {
      if (!array_key_exists($field, $loaded) || !array_key_exists($field, $registry)) {
        continue;
      }
      $left = $loaded[$field];
      $right = $registry[$field];
      if (in_array($field, ['tags', 'schema_data'], TRUE)) {
        if (is_string($left)) {
          $decoded = json_decode($left, TRUE);
          if (json_last_error() === JSON_ERROR_NONE) {
            $left = $decoded;
          }
        }
        if (is_string($right)) {
          $decoded = json_decode($right, TRUE);
          if (json_last_error() === JSON_ERROR_NONE) {
            $right = $decoded;
          }
        }
      }
      if (is_array($left) || is_array($right)) {
        if ($left != $right) {
          return $field;
        }
        continue;
      }
      if ((string) $left !== (string) $right) {
        return $field;
      }
    }
    return NULL;
  }

  /**
   * Decodes and validates actor sheet character data.
   */
  private static function decodeCharacterData(mixed $value): ?array {
    if (is_string($value)) {
      if (trim($value) === '') {
        return NULL;
      }
      try {
        $value = json_decode($value, TRUE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\Throwable) {
        return NULL;
      }
    }
    return is_array($value) && $value !== [] ? $value : NULL;
  }

  /**
   * Returns the captured source pins for a family when the key is present.
   */
  private static function captures(array $snapshot, string $family): ?array {
    $metadata = is_array($snapshot['metadata'] ?? NULL) ? $snapshot['metadata'] : [];
    $key = match ($family) {
      'item' => 'item_source_captures',
      'actor' => 'actor_source_captures',
      'quest' => 'quest_source_captures',
      default => '',
    };
    if ($key === '' || !array_key_exists($key, $metadata) || !is_array($metadata[$key])) {
      return NULL;
    }
    return array_values(array_filter($metadata[$key], 'is_array'));
  }

  /**
   * Finds one capture entry by identity field.
   */
  private static function findCapture(array $captures, string $id_field, string|array $ids): ?array {
    $ids = is_array($ids) ? $ids : [$ids];
    foreach ($captures as $capture) {
      $value = trim((string) ($capture[$id_field] ?? ''));
      if ($value !== '' && in_array($value, $ids, TRUE)) {
        return $capture;
      }
    }
    return NULL;
  }

  /**
   * Appends quest pin verification violations.
   */
  private static function appendQuestPinViolations(Connection $database, string $quest_id, string $version, string $code_prefix, \Closure $add): void {
    if (self::hasTable($database, self::QUARANTINE_TABLE)) {
      try {
        $row = $database->select(self::QUARANTINE_TABLE, 'q')
          ->fields('q')
          ->condition('family', 'quest')
          ->condition('definition_id', $quest_id)
          ->execute()
          ->fetchAssoc();
        if ($row) {
          $add($code_prefix . '_pin_quarantined', sprintf('Pinned quest source %s@%s is quarantined.', $quest_id, $version), ['quest_id' => $quest_id, 'version' => $version]);
        }
      }
      catch (\Throwable) {
      }
    }
    if (self::hasTable($database, self::LIFECYCLE_TABLE)) {
      try {
        $status = $database->select(self::LIFECYCLE_TABLE, 'l')
          ->fields('l', ['status'])
          ->condition('family', 'quest')
          ->condition('definition_id', $quest_id)
          ->execute()
          ->fetchField();
        if ($status !== FALSE && strtolower(trim((string) $status)) === 'retired') {
          $add($code_prefix . '_pin_retired', sprintf('Pinned quest source %s@%s is retired.', $quest_id, $version), ['quest_id' => $quest_id, 'version' => $version]);
        }
      }
      catch (\Throwable) {
      }
    }
    if (self::hasTable($database, 'dc_canonical_quest_publications')) {
      try {
        $service = new CanonicalQuestTemplateService($database);
        $service->describePublishedStorylineQuestSource($quest_id, $version);
      }
      catch (\Throwable $exception) {
        $message = $exception->getMessage();
        $code = str_contains($message, 'quarantin')
          ? $code_prefix . '_pin_quarantined'
          : $code_prefix . '_pin_invalid';
        $add($code, sprintf('Pinned quest source %s@%s cannot be resolved: %s', $quest_id, $version, $message), ['quest_id' => $quest_id, 'version' => $version]);
      }
    }
  }

  /**
   * Appends pinned item/actor target verification violations.
   */
  private static function appendPinnedTargetViolations(Connection $database, array $snapshot, array $index, string $family, string $target_id, string $code_prefix, \Closure $add, array $context): void {
    $target_id = trim($target_id);
    if ($target_id === '') {
      return;
    }
    $known = $family === 'item' ? $index['items'] : $index['actors'];
    if (!isset($known[$target_id])) {
      $add($code_prefix . '_target_missing', sprintf('Pinned %s target %s does not resolve in the snapshot.', $family, $target_id), ['family' => $family, 'target_id' => $target_id]);
      return;
    }
    self::appendCanonicalStateViolations($database, $family, $target_id, $code_prefix . '_target', $add);

    $captures = self::captures($snapshot, $family === 'item' ? 'item' : 'actor');
    if ($captures !== NULL) {
      $id_field = $family === 'item' ? 'item_id' : 'actor_id';
      $capture = self::findCapture($captures, $id_field, $target_id);
      if ($capture === NULL) {
        $add($code_prefix . '_target_pin_missing', sprintf('Published snapshot has no pinned version for %s target %s.', $family, $target_id), ['family' => $family, 'target_id' => $target_id]);
        return;
      }
      $version = trim((string) ($capture['version'] ?? ''));
      if ($version === '') {
        $add($code_prefix . '_target_pin_invalid', sprintf('Pinned %s target %s has no version.', $family, $target_id), ['family' => $family, 'target_id' => $target_id]);
        return;
      }
      if ($family === 'item') {
        if (self::hasTable($database, 'dc_canonical_item_publications')) {
          try {
            $loaded = (new CanonicalItemVersionStorage($database))->load($target_id, $version);
            if (!is_array($loaded) || $loaded === []) {
              $add($code_prefix . '_target_pin_invalid', sprintf('Pinned item target %s@%s is empty.', $target_id, $version), ['family' => 'item', 'target_id' => $target_id, 'version' => $version]);
            }
          }
          catch (\Throwable $exception) {
            $add($code_prefix . '_target_pin_invalid', sprintf('Pinned item target %s@%s cannot be resolved: %s', $target_id, $version, $exception->getMessage()), ['family' => 'item', 'target_id' => $target_id, 'version' => $version]);
          }
        }
        if (self::hasTable($database, 'dungeoncrawler_content_registry')) {
          $row = self::registryItemRow($database, $target_id);
          if ($row === NULL) {
            $add($code_prefix . '_target_missing', sprintf('Canonical item target %s is missing from the registry.', $target_id), ['family' => 'item', 'target_id' => $target_id]);
          }
        }
      }
      else {
        if (self::hasTable($database, 'dc_canonical_actor_publications')) {
          try {
            $loaded = (new CanonicalActorVersionStorage($database))->load($target_id, $version);
            if (!is_array($loaded) || $loaded === []) {
              $add($code_prefix . '_target_pin_invalid', sprintf('Pinned actor target %s@%s is empty.', $target_id, $version), ['family' => 'actor', 'target_id' => $target_id, 'version' => $version]);
            }
            else {
              $character = self::decodeCharacterData($loaded['character_data'] ?? NULL);
              if ($character === NULL || !is_string($character['canonical_actor_version'] ?? NULL) || trim((string) $character['canonical_actor_version']) === '') {
                $add($code_prefix . '_target_sheet_invalid', sprintf('Pinned actor target %s@%s has broken sheet provenance.', $target_id, $version), ['family' => 'actor', 'target_id' => $target_id, 'version' => $version]);
              }
            }
          }
          catch (\Throwable $exception) {
            $add($code_prefix . '_target_pin_invalid', sprintf('Pinned actor target %s@%s cannot be resolved: %s', $target_id, $version, $exception->getMessage()), ['family' => 'actor', 'target_id' => $target_id, 'version' => $version]);
          }
        }
        if (self::hasTable($database, 'dc_campaign_characters')) {
          try {
            $row = $database->select('dc_campaign_characters', 'c')
              ->fields('c')
              ->condition('campaign_id', 0)
              ->condition('instance_id', $target_id)
              ->execute()
              ->fetchAssoc();
          }
          catch (\Throwable) {
            $row = NULL;
          }
          if (!$row) {
            $add($code_prefix . '_target_missing', sprintf('Canonical actor target %s is missing from the library.', $target_id), ['family' => 'actor', 'target_id' => $target_id]);
          }
        }
      }
    }
    elseif ($family === 'item' && self::hasTable($database, 'dungeoncrawler_content_registry')) {
      if (self::registryItemRow($database, $target_id) === NULL) {
        $add($code_prefix . '_target_missing', sprintf('Canonical item target %s is missing from the registry.', $target_id), ['family' => 'item', 'target_id' => $target_id]);
      }
    }
    elseif ($family === 'actor' && self::hasTable($database, 'dc_campaign_characters')) {
      try {
        $row = $database->select('dc_campaign_characters', 'c')
          ->fields('c')
          ->condition('campaign_id', 0)
          ->condition('instance_id', $target_id)
          ->execute()
          ->fetchAssoc();
      }
      catch (\Throwable) {
        $row = NULL;
      }
      if (!$row) {
        $add($code_prefix . '_target_missing', sprintf('Canonical actor target %s is missing from the library.', $target_id), ['family' => 'actor', 'target_id' => $target_id]);
      }
    }
  }

  /**
   * Returns snapshot institution rows and whether the list was present.
   *
   * @return array{0: array<int, array>, 1: bool}
   */
  private static function snapshotInstitutions(array $snapshot): array {
    $metadata = is_array($snapshot['metadata'] ?? NULL) ? $snapshot['metadata'] : [];
    $builder = is_array($metadata['storyline_builder'] ?? NULL) ? $metadata['storyline_builder'] : NULL;
    if ($builder !== NULL && array_key_exists('institutions', $builder)) {
      $rows = is_array($builder['institutions']) ? array_values(array_filter($builder['institutions'], 'is_array')) : [];
      return [$rows, TRUE];
    }
    if (array_key_exists('institutions', $metadata)) {
      $rows = is_array($metadata['institutions']) ? array_values(array_filter($metadata['institutions'], 'is_array')) : [];
      return [$rows, TRUE];
    }
    return [[], FALSE];
  }

  /**
   * Computes an institution's deterministic subject identity.
   */
  private static function institutionSubjectId(array $row): ?string {
    $domain = trim((string) ($row['domain'] ?? ''));
    $name = trim((string) ($row['name'] ?? ($row['display_name'] ?? '')));
    if ($domain === '' || $name === '') {
      return NULL;
    }
    try {
      $normalized = (new InstitutionNormalizationService())->normalizeInstitutionInput([
        'domain' => $domain,
        'display_name' => $name,
      ]);
    }
    catch (\Throwable) {
      return NULL;
    }
    $subject_id = trim((string) ($normalized['subject_id'] ?? ''));
    return $subject_id !== '' ? $subject_id : NULL;
  }

  /**
   * Normalizes a token like InstitutionNormalizationService.
   */
  private static function normalizeToken(string $value): string {
    $value = strtolower(trim($value));
    $value = (string) preg_replace('/[^a-z0-9_-]+/', '-', $value);
    return trim($value, '-_');
  }

  /**
   * Builds the snapshot realization index used by evaluators.
   */
  private static function snapshotIndexes(array $snapshot): array {
    $index = [
      'template_id' => trim((string) ($snapshot['template_id'] ?? '')),
      'items' => [],
      'item_references' => [],
      'actors' => [],
      'actor_references' => [],
      'contacts' => [],
      'contacts_by_actor' => [],
      'rooms' => [],
      'districts' => [],
      'locations' => [],
      'seats' => [],
      'quests' => [],
      'quest_nodes' => [],
      'linked_quests' => [],
      'task_map' => [],
      'objectives' => [],
      'objectives_present' => FALSE,
      'objective_triggers' => [],
      'chapters' => [],
      'real_chapters' => [],
      'real_scenes' => [],
      'chapters_present' => FALSE,
      'scenes_present' => FALSE,
    ];
    $metadata = is_array($snapshot['metadata'] ?? NULL) ? $snapshot['metadata'] : [];
    if (isset($metadata['generated_outline']['dungeons']) && is_array($metadata['generated_outline']['dungeons'])) {
      foreach ($metadata['generated_outline']['dungeons'] as $dungeon) {
        if (!is_array($dungeon)) {
          continue;
        }
        foreach ((array) ($dungeon['rooms'] ?? []) as $room) {
          if (!is_array($room)) {
            continue;
          }
          foreach ((array) ($room['item_ids'] ?? []) as $item_id) {
            $item_id = trim((string) $item_id);
            if ($item_id !== '') {
              $index['items'][$item_id] = TRUE;
            }
          }
        }
      }
    }
    if (isset($metadata['storyline_builder']['objectives']) && is_array($metadata['storyline_builder']['objectives'])) {
      $index['objectives_present'] = TRUE;
      foreach ($metadata['storyline_builder']['objectives'] as $row) {
        if (!is_array($row)) {
          continue;
        }
        $objective_id = trim((string) ($row['objective_id'] ?? ''));
        if ($objective_id !== '') {
          $index['objectives'][$objective_id] = $row;
        }
      }
    }
    elseif (isset($metadata['storyline_builder']) && is_array($metadata['storyline_builder'])) {
      $index['objectives_present'] = TRUE;
    }
    if (isset($metadata['quest_id_map']) && is_array($metadata['quest_id_map'])) {
      foreach ($metadata['quest_id_map'] as $raw_task_id => $scoped_quest_id) {
        $raw_task_id = trim((string) $raw_task_id);
        $scoped_quest_id = trim((string) $scoped_quest_id);
        if ($raw_task_id !== '' && $scoped_quest_id !== '') {
          $index['task_map'][$raw_task_id] = $scoped_quest_id;
        }
      }
    }
    foreach ((array) ($metadata['draft_owned_quest_ids'] ?? []) as $quest_id) {
      $quest_id = trim((string) $quest_id);
      if ($quest_id !== '') {
        $index['quests'][$quest_id] = TRUE;
      }
    }

    $asset_references = [];
    try {
      $asset_references = StorylineRealizationService::collectStorylineAssetReferences($snapshot);
    }
    catch (\Throwable) {
      $asset_references = [];
      foreach (['asset_references', 'chapters'] as $key) {
        if (!is_array($snapshot[$key] ?? NULL)) {
          continue;
        }
        foreach ($snapshot[$key] as $node) {
          if (!is_array($node)) {
            continue;
          }
          if ($key === 'asset_references') {
            $asset_references[] = $node;
            continue;
          }
          foreach ((array) ($node['scenes'] ?? []) as $scene) {
            if (!is_array($scene)) {
              continue;
            }
            foreach ((array) ($scene['asset_references'] ?? []) as $reference) {
              if (is_array($reference)) {
                $asset_references[] = $reference;
              }
            }
          }
        }
      }
    }
    foreach ($asset_references as $reference) {
      if (!is_array($reference)) {
        continue;
      }
      $asset_type = strtolower(trim((string) ($reference['asset_type'] ?? '')));
      $asset_id = trim((string) ($reference['asset_id'] ?? ''));
      $link = is_array($reference['link_data'] ?? NULL) ? $reference['link_data'] : [];
      $chapter_id = trim((string) ($reference['chapter_id'] ?? ''));
      $scene_id = trim((string) ($reference['scene_id'] ?? ''));
      switch ($asset_type) {
        case 'item':
          if ($asset_id !== '') {
            $index['items'][$asset_id] = TRUE;
            $index['item_references'][$asset_id][] = $reference;
          }
          break;

        case 'npc':
          if ($asset_id !== '') {
            $index['actors'][$asset_id] = TRUE;
            $index['actor_references'][$asset_id][] = $reference;
          }
          break;

        case 'room':
          if ($asset_id !== '') {
            $index['rooms'][$asset_id] = TRUE;
            $index['locations'][$asset_id] = TRUE;
            $index['seats'][$asset_id] = TRUE;
          }
          if (is_string($link['location_id'] ?? NULL) && trim($link['location_id']) !== '') {
            $index['locations'][trim($link['location_id'])] = TRUE;
          }
          break;

        case 'district':
          if ($asset_id !== '') {
            $index['districts'][$asset_id] = TRUE;
            $index['locations'][$asset_id] = TRUE;
            $index['seats'][$asset_id] = TRUE;
          }
          foreach (['district_id', 'entrance_room_id', 'location_id'] as $field) {
            if (is_string($link[$field] ?? NULL) && trim($link[$field]) !== '') {
              $index['locations'][trim($link[$field])] = TRUE;
            }
          }
          break;
      }
    }

    if (isset($snapshot['contacts']) && is_array($snapshot['contacts'])) {
      foreach ($snapshot['contacts'] as $contact) {
        if (!is_array($contact)) {
          continue;
        }
        $actor_id = trim((string) ($contact['entity_id'] ?? ''));
        $index['contacts'][] = $contact;
        if ($actor_id === '') {
          continue;
        }
        $index['actors'][$actor_id] = TRUE;
        $index['contacts_by_actor'][$actor_id][] = $contact;
        $state = is_array($contact['relationship_state'] ?? NULL) ? $contact['relationship_state'] : [];
        $runtime = is_array($state['runtime_materialization'] ?? NULL) ? $state['runtime_materialization'] : [];
        $canonical_actor_id = trim((string) ($runtime['canonical_actor_id'] ?? ''));
        if ($canonical_actor_id !== '') {
          $index['actors'][$canonical_actor_id] = TRUE;
        }
      }
    }

    if (isset($snapshot['chapters']) && is_array($snapshot['chapters'])) {
      $index['chapters_present'] = $snapshot['chapters'] !== [];
      foreach ($snapshot['chapters'] as $chapter) {
        if (!is_array($chapter)) {
          continue;
        }
        $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
        if ($chapter_id !== '') {
          $index['chapters'][$chapter_id] = TRUE;
          $index['real_chapters'][$chapter_id] = TRUE;
        }
        foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
          if (!is_array($scene)) {
            continue;
          }
          $scene_id = trim((string) ($scene['scene_id'] ?? ''));
          if ($scene_id !== '') {
            $index['real_scenes'][$scene_id] = TRUE;
            $index['scenes_present'] = TRUE;
          }
          foreach (['room_id', 'district_id', 'location_id'] as $field) {
            $value = trim((string) ($scene[$field] ?? ''));
            if ($value !== '') {
              $index['locations'][$value] = TRUE;
              if (isset($scene['rooms'])) {
                $index['locations'][$value] = TRUE;
              }
            }
          }
        }
      }
    }

    if (isset($snapshot['linked_quests']) && is_array($snapshot['linked_quests'])) {
      foreach ($snapshot['linked_quests'] as $key => $entry) {
        if (!is_array($entry)) {
          continue;
        }
        $quest_id = trim((string) ($entry['quest_id'] ?? (is_string($key) ? $key : '')));
        if ($quest_id === '') {
          continue;
        }
        $entry['quest_id'] = $quest_id;
        $index['linked_quests'][$quest_id] = $entry;
        $index['quests'][$quest_id] = TRUE;
      }
    }
    $questline = is_array($snapshot['questline'] ?? NULL) ? $snapshot['questline'] : [];
    foreach ((array) ($questline['quest_nodes'] ?? []) as $node) {
      if (!is_array($node)) {
        continue;
      }
      $quest_id = trim((string) ($node['quest_id'] ?? ''));
      if ($quest_id !== '') {
        $index['quest_nodes'][$quest_id] = $node;
        $index['quests'][$quest_id] = TRUE;
      }
      foreach ((array) ($node['choices'] ?? []) as $choice) {
        if (!is_array($choice) || !is_array($choice['trigger'] ?? NULL)) {
          continue;
        }
        foreach (['source_id', 'objective_id'] as $field) {
          $source_id = trim((string) ($choice['trigger'][$field] ?? ''));
          if ($source_id !== '') {
            $index['objective_triggers'][$source_id] = TRUE;
          }
        }
      }
    }
    foreach (['ordered_quest_ids'] as $field) {
      foreach ((array) ($questline[$field] ?? []) as $quest_id) {
        $quest_id = trim((string) $quest_id);
        if ($quest_id !== '') {
          $index['quests'][$quest_id] = TRUE;
        }
      }
    }
    foreach ((array) ($questline['storyline_choices'] ?? []) as $choice) {
      if (!is_array($choice)) {
        continue;
      }
      foreach (['target_quest_id'] as $field) {
        $quest_id = trim((string) ($choice[$field] ?? ''));
        if ($quest_id !== '') {
          $index['quests'][$quest_id] = TRUE;
        }
      }
    }
    foreach ($index['task_map'] as $scoped) {
      $index['quests'][$scoped] = TRUE;
    }
    foreach (self::captures($snapshot, 'quest') ?? [] as $capture) {
      $quest_id = trim((string) ($capture['quest_id'] ?? ''));
      if ($quest_id !== '') {
        $index['quests'][$quest_id] = TRUE;
      }
    }
    return $index;
  }

  /**
   * Returns candidate quest identities for a raw task identifier.
   *
   * @return array<int, string>
   */
  private static function taskCandidateIds(array $snapshot, string $task_id): array {
    $candidates = [];
    $metadata = is_array($snapshot['metadata'] ?? NULL) ? $snapshot['metadata'] : [];
    if (isset($metadata['quest_id_map'][$task_id]) && is_string($metadata['quest_id_map'][$task_id]) && trim($metadata['quest_id_map'][$task_id]) !== '') {
      $candidates[] = trim($metadata['quest_id_map'][$task_id]);
    }
    $template_id = trim((string) ($snapshot['template_id'] ?? ''));
    if ($template_id !== '' && $task_id !== '') {
      try {
        $candidates[] = StorylineQuestRecordBuilder::scopedQuestId($template_id, $task_id);
      }
      catch (\Throwable) {
      }
    }
    $candidates[] = $task_id;
    return array_values(array_unique($candidates));
  }

  /**
   * Resolves a task's snapshot quest node/linked entry.
   */
  private static function resolveTask(array $snapshot, array $index, string $task_id): ?array {
    $candidates = self::taskCandidateIds($snapshot, $task_id);
    foreach ($candidates as $candidate) {
      if (isset($index['quest_nodes'][$candidate]) || isset($index['linked_quests'][$candidate])) {
        $node = is_array($index['quest_nodes'][$candidate] ?? NULL) ? $index['quest_nodes'][$candidate] : [];
        $linked = is_array($index['linked_quests'][$candidate] ?? NULL) ? $index['linked_quests'][$candidate] : [];
        $merged = [];
        foreach (['quest_id', 'chapter_id', 'scene_id', 'status', 'unlocks_to', 'unlocks_after', 'choices', 'unlock_condition', 'prerequisite_mode'] as $field) {
          if (array_key_exists($field, $node)) {
            $merged[$field] = $node[$field];
          }
          elseif (array_key_exists($field, $linked)) {
            $merged[$field] = $linked[$field];
          }
        }
        $merged['quest_id'] = $candidate;
        return $merged;
      }
    }
    foreach (['quest_nodes', 'linked_quests'] as $source) {
      foreach ($index[$source] as $candidate => $entry) {
        if (is_array($entry) && trim((string) ($entry['task_id'] ?? '')) === $task_id) {
          return $entry + ['quest_id' => $candidate];
        }
      }
    }
    return NULL;
  }

  /**
   * Extracts objective canonical targets like the draft service.
   *
   * @return array<int, array{family: string, id: string}>
   */
  private static function objectiveCanonicalTargets(array $objective): array {
    $targets = [];
    $type = strtolower(trim((string) ($objective['type'] ?? '')));
    $add = static function (string $family, mixed $value) use (&$targets): void {
      $ids = [];
      if (is_string($value)) {
        $ids[] = $value;
      }
      elseif (is_array($value)) {
        if (isset($value['item_id']) || isset($value['actor_id']) || isset($value['asset_id']) || isset($value['target_id']) || isset($value['id']) || isset($value['entity_ref'])) {
          $ids[] = (string) ($value['item_id'] ?? ($value['actor_id'] ?? ($value['asset_id'] ?? ($value['target_id'] ?? ($value['id'] ?? ($value['entity_ref'] ?? ''))))));
        }
        else {
          foreach ($value as $entry) {
            if (is_string($entry)) {
              $ids[] = $entry;
            }
            elseif (is_array($entry)) {
              $ids[] = (string) ($entry['item_id'] ?? ($entry['actor_id'] ?? ($entry['asset_id'] ?? ($entry['id'] ?? ''))));
            }
          }
        }
      }
      foreach ($ids as $id) {
        $id = trim($id);
        if ($id !== '') {
          $targets[] = ['family' => $family, 'id' => $id];
        }
      }
    };
    $add('item', $objective['item'] ?? NULL);
    if (isset($objective['item_id'])) {
      $add('item', $objective['item_id']);
    }
    if (in_array($type, ['kill', 'interact', 'investigate'], TRUE) || strtolower(trim((string) ($objective['target_type'] ?? ''))) === 'actor') {
      $add('actor', $objective['target'] ?? ($objective['target_id'] ?? ($objective['actor_id'] ?? NULL)));
    }
    if (in_array($type, ['fight', 'combat', 'kill'], TRUE) && isset($objective['target'])) {
      $add('actor', $objective['target']);
    }
    $unique = [];
    foreach ($targets as $target) {
      $unique[$target['family'] . ':' . $target['id']] = $target;
    }
    return array_values($unique);
  }

  /**
   * Extracts task canonical targets like the draft service.
   *
   * @return array<int, array{family: string, id: string}>
   */
  private static function taskCanonicalTargets(?array $task, array $process_flow): array {
    $targets = [];
    $collect_ids = static function (mixed $value) use (&$targets): void {
      $walk = static function (mixed $node) use (&$walk, &$targets): void {
        if (is_string($node)) {
          $node = trim($node);
          if ($node !== '') {
            $targets[] = ['family' => 'item', 'id' => $node];
          }
          return;
        }
        if (!is_array($node)) {
          return;
        }
        foreach (['item_id', 'item'] as $field) {
          if (isset($node[$field]) && is_string($node[$field]) && trim($node[$field]) !== '') {
            $targets[] = ['family' => 'item', 'id' => trim($node[$field])];
          }
        }
        foreach ($node as $value) {
          if (is_array($value)) {
            $walk($value);
          }
        }
      };
      $walk($value);
    };
    $collect_actors = static function (mixed $value) use (&$targets): void {
      if (is_string($value)) {
        $value = trim($value);
        if ($value !== '') {
          $targets[] = ['family' => 'actor', 'id' => $value];
        }
        return;
      }
      if (!is_array($value)) {
        return;
      }
      foreach ($value as $entry) {
        if (is_string($entry)) {
          $entry = trim($entry);
          if ($entry !== '') {
            $targets[] = ['family' => 'actor', 'id' => $entry];
          }
        }
      }
    };
    if ($task !== NULL) {
      foreach ((array) ($task['quest_metadata']['prerequisites']['items'] ?? []) as $prerequisite) {
        if (is_array($prerequisite)) {
          $item_id = trim((string) ($prerequisite['item_id'] ?? ''));
          if ($item_id !== '') {
            $targets[] = ['family' => 'item', 'id' => $item_id];
          }
        }
      }
    }
    $sources = [];
    if (is_array($process_flow['quest_defaults'] ?? NULL)) {
      $sources[] = $process_flow['quest_defaults'];
    }
    if ($task !== NULL && is_array($task['quest_metadata'] ?? NULL)) {
      $sources[] = $task['quest_metadata'];
    }
    foreach ($sources as $source) {
      foreach ((array) ($source['rewards']['items'] ?? []) as $reward) {
        if (is_array($reward)) {
          $item_id = trim((string) ($reward['item_id'] ?? ''));
          if ($item_id !== '') {
            $targets[] = ['family' => 'item', 'id' => $item_id];
          }
        }
      }
      $story_impact = $source['story_impact'] ?? [];
      if (is_array($story_impact)) {
        foreach ($story_impact as $impact) {
          if (!is_array($impact)) {
            continue;
          }
          foreach (['actor_id', 'actor', 'actor_ref', 'target_actor', 'target_actor_id'] as $field) {
            if (array_key_exists($field, $impact)) {
              $collect_actors($impact[$field]);
            }
          }
        }
      }
    }
    if ($task !== NULL) {
      foreach (['target_type'] as $field) {
        if (strtolower(trim((string) ($task[$field] ?? ''))) === 'actor' && is_string($task['target_id'] ?? NULL) && trim($task['target_id']) !== '') {
          $targets[] = ['family' => 'actor', 'id' => trim($task['target_id'])];
        }
      }
      foreach ((array) ($task['story_impact'] ?? []) as $impact) {
        if (is_array($impact)) {
          foreach (['actor_id', 'actor', 'actor_ref', 'target_actor', 'target_actor_id'] as $field) {
            if (array_key_exists($field, $impact)) {
              $collect_actors($impact[$field]);
            }
          }
        }
      }
    }
    $unique = [];
    foreach ($targets as $target) {
      $unique[$target['family'] . ':' . $target['id']] = $target;
    }
    return array_values($unique);
  }

}
