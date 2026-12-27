<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Pure DG-034 adapter from a receipt binding index to quest generation input.
 *
 * Converts the DG-033 ReceiptObjectBindingIndex document into the campaign
 * identifier, request array, and bootstrap flag expected by
 * CanonicalTemplateGenerationService::generateStorylineBundle(). It only
 * returns data: it never invokes generation, models, storage, or publication.
 * Every canonical reference is resolved through the binding index; missing
 * required giver/location bindings are reported explicitly instead of being
 * invented, and explicitly supplied references that are missing or ambiguous
 * are rejected.
 */
final class DistrictQuestGenerationAdapter {

  public const SCHEMA_VERSION = 'district-quest-generation-adapter-v1';

  private const REFERENCE_TYPES = [
    ReceiptObjectBindingIndex::TYPE_DISTRICT,
    ReceiptObjectBindingIndex::TYPE_ROOM,
    ReceiptObjectBindingIndex::TYPE_ACTOR,
    ReceiptObjectBindingIndex::TYPE_ITEM,
  ];

  private const LOCATION_TYPES = [
    ReceiptObjectBindingIndex::TYPE_ROOM,
    ReceiptObjectBindingIndex::TYPE_DISTRICT,
    ReceiptObjectBindingIndex::TYPE_DUNGEON,
  ];

  /**
   * Produces CanonicalTemplateGenerationService input from a binding index.
   *
   * @param int $campaign_id
   *   Positive campaign identifier that owns the generated storyline.
   * @param array<string,mixed> $index
   *   ReceiptObjectBindingIndex::build() output.
   * @param array<string,mixed> $input
   *   Adapter input. Required: non-empty prompt. Optional Passthrough keys:
   *   name, level_range, tone, theme, tags, template_id, first_quest_id,
   *   speaker_name, seed, bootstrap. Reference keys: speaker_npc_id or
   *   quest_giver_id (actor), lead_location_id or location_id (location),
   *   entry_district_id (district), lead_location_type (room|district|
   *   dungeon), and room_ids, actor_ids, item_ids lists.
   *
   * @return array<string,mixed>
   *   Adapter result with request, bindings, unresolved references, and
   *   evidence.
   */
  public function adapt(int $campaign_id, array $index, array $input = []): array {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('quest_generation_campaign_invalid');
    }
    $this->assertIndex($index);

    $prompt = isset($input['prompt']) && is_string($input['prompt']) ? trim($input['prompt']) : '';
    if ($prompt === '') {
      throw new \InvalidArgumentException('quest_generation_prompt_required');
    }

    $unresolved = [];

    $entry_district_id = $this->firstNonEmptyString([
      $input['entry_district_id'] ?? NULL,
      $index['district_id'] ?? NULL,
    ]);
    $district = NULL;
    if ($entry_district_id === NULL) {
      $unresolved[] = [
        'field' => 'entry_district_id',
        'type' => ReceiptObjectBindingIndex::TYPE_DISTRICT,
        'id' => NULL,
        'reason' => 'binding_missing',
      ];
    }
    elseif (array_key_exists('entry_district_id', $input)) {
      $district = $this->resolveReference($index, ReceiptObjectBindingIndex::TYPE_DISTRICT, $entry_district_id);
    }
    else {
      $district = $this->resolveOptionalReference($index, ReceiptObjectBindingIndex::TYPE_DISTRICT, $entry_district_id);
      if ($district === NULL) {
        $unresolved[] = [
          'field' => 'entry_district_id',
          'type' => ReceiptObjectBindingIndex::TYPE_DISTRICT,
          'id' => $entry_district_id,
          'reason' => 'binding_missing',
        ];
      }
    }

    $giver_id = $this->firstNonEmptyString([
      $input['speaker_npc_id'] ?? NULL,
      $input['quest_giver_id'] ?? NULL,
    ]);
    $giver = NULL;
    if ($giver_id === NULL) {
      $unresolved[] = [
        'field' => 'speaker_npc_id',
        'type' => ReceiptObjectBindingIndex::TYPE_ACTOR,
        'id' => NULL,
        'reason' => 'binding_missing',
      ];
    }
    else {
      $giver = $this->resolveReference($index, ReceiptObjectBindingIndex::TYPE_ACTOR, $giver_id);
    }

    $location_id = $this->firstNonEmptyString([
      $input['lead_location_id'] ?? NULL,
      $input['location_id'] ?? NULL,
    ]);
    $location_type = $this->firstNonEmptyString([$input['lead_location_type'] ?? NULL]) ?? ReceiptObjectBindingIndex::TYPE_ROOM;
    if (!in_array($location_type, self::LOCATION_TYPES, TRUE)) {
      throw new \InvalidArgumentException('quest_generation_location_type_invalid:' . $location_type);
    }
    $location = NULL;
    if ($location_id === NULL) {
      $unresolved[] = [
        'field' => 'lead_location_id',
        'type' => $location_type,
        'id' => NULL,
        'reason' => 'binding_missing',
      ];
    }
    else {
      $location = $this->resolveReference($index, $location_type, $location_id);
    }

    $selected = [];
    foreach ([
      'room_ids' => ReceiptObjectBindingIndex::TYPE_ROOM,
      'actor_ids' => ReceiptObjectBindingIndex::TYPE_ACTOR,
      'item_ids' => ReceiptObjectBindingIndex::TYPE_ITEM,
    ] as $key => $type) {
      if (!array_key_exists($key, $input)) {
        continue;
      }
      if (!is_array($input[$key])) {
        throw new \InvalidArgumentException('quest_generation_reference_list_invalid:' . $key);
      }
      $selected[$key] = [];
      foreach ($input[$key] as $raw_id) {
        if (!is_string($raw_id) || trim($raw_id) === '') {
          throw new \InvalidArgumentException('quest_generation_reference_list_invalid:' . $key);
        }
        $ref = $this->resolveReference($index, $type, trim($raw_id));
        $selected[$key][] = $ref['id'];
      }
    }

    $request = ['prompt' => $prompt];
    foreach (['name', 'level_range', 'tone', 'theme'] as $key) {
      if (isset($input[$key]) && is_string($input[$key]) && trim($input[$key]) !== '') {
        $request[$key] = trim($input[$key]);
      }
    }
    if (isset($input['tags'])) {
      if (!is_array($input['tags'])) {
        throw new \InvalidArgumentException('quest_generation_tags_invalid');
      }
      $tags = [];
      foreach ($input['tags'] as $tag) {
        if (is_string($tag) && trim($tag) !== '') {
          $tags[] = trim($tag);
        }
      }
      $request['tags'] = array_values(array_unique($tags));
    }
    if ($district !== NULL) {
      $request['entry_district_id'] = $district['id'];
    }
    if ($giver !== NULL) {
      $request['speaker_npc_id'] = $giver['id'];
    }
    if ($location !== NULL) {
      $request['lead_location_id'] = $location['id'];
    }
    if (isset($input['speaker_name']) && is_string($input['speaker_name']) && trim($input['speaker_name']) !== '') {
      $request['speaker_name'] = trim($input['speaker_name']);
    }
    foreach (['template_id', 'first_quest_id'] as $key) {
      if (isset($input[$key]) && is_string($input[$key]) && trim($input[$key]) !== '') {
        $request[$key] = trim($input[$key]);
      }
    }
    if (isset($input['seed']) && is_numeric($input['seed'])) {
      $request['seed'] = max(0, min(2147483647, (int) $input['seed']));
    }

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'status' => $unresolved === [] ? 'ready' : 'unresolved',
      'campaign_id' => $campaign_id,
      'bootstrap' => (bool) ($input['bootstrap'] ?? FALSE),
      'request' => $request,
      'bindings' => [
        'district' => $district,
        'giver' => $giver,
        'location' => $location,
        'rooms' => $this->uniqueBindings($index, ReceiptObjectBindingIndex::TYPE_ROOM),
        'actors' => $this->uniqueBindings($index, ReceiptObjectBindingIndex::TYPE_ACTOR),
        'items' => $this->uniqueBindings($index, ReceiptObjectBindingIndex::TYPE_ITEM),
        'selected' => $selected,
      ],
      'unresolved' => $unresolved,
      'source' => [
        'schema_version' => $index['schema_version'],
        'basis' => $index['basis'],
        'receipt_id' => $index['receipt_id'] ?? NULL,
        'district_id' => $index['district_id'],
      ],
      'evidence' => [
        'pure_adapter' => TRUE,
        'generation_invoked' => FALSE,
        'published' => FALSE,
        'database_mutated' => FALSE,
        'model_invoked' => FALSE,
      ],
    ];
  }

  /**
   * Validates a ReceiptObjectBindingIndex document shape.
   *
   * @param array<string,mixed> $index
   *   Candidate binding index.
   */
  private function assertIndex(array $index): void {
    if (
      ($index['schema_version'] ?? NULL) !== ReceiptObjectBindingIndex::SCHEMA_VERSION
      || ($index['basis'] ?? NULL) !== ReceiptObjectBindingIndex::BASIS
      || !isset($index['district_id'])
      || !is_string($index['district_id'])
      || trim($index['district_id']) === ''
      || !isset($index['bindings'])
      || !is_array($index['bindings'])
    ) {
      throw new \InvalidArgumentException('quest_generation_binding_index_invalid');
    }
    foreach (ReceiptObjectBindingIndex::TYPES as $type) {
      if (!isset($index['bindings'][$type]) || !is_array($index['bindings'][$type])) {
        throw new \InvalidArgumentException('quest_generation_binding_index_invalid:' . $type);
      }
    }
  }

  /**
   * Resolves one explicitly referenced binding or rejects it.
   *
   * @return array{type:string,id:string,kind:string,source:string}
   *   Canonical reference.
   */
  private function resolveReference(array $index, string $type, string $id): array {
    $ref = $this->resolveOptionalReference($index, $type, $id);
    if ($ref === NULL) {
      throw new \DomainException('quest_generation_reference_unresolved:' . $type . ':' . $id);
    }
    return $ref;
  }

  /**
   * Resolves one binding when present and unambiguous.
   *
   * @return array{type:string,id:string,kind:string,source:string}|null
   *   Canonical reference or NULL when missing/ambiguous.
   */
  private function resolveOptionalReference(array $index, string $type, string $id): ?array {
    if (!in_array($type, self::REFERENCE_TYPES, TRUE)) {
      throw new \InvalidArgumentException('quest_generation_reference_type_invalid:' . $type);
    }
    $id = trim($id);
    $entries = $index['bindings'][$type][$id] ?? [];
    if (!is_array($entries) || count($entries) !== 1) {
      return NULL;
    }
    $entry = $entries[0];
    return [
      'type' => (string) $entry['type'],
      'id' => (string) $entry['id'],
      'kind' => (string) $entry['kind'],
      'source' => (string) $entry['source'],
    ];
  }

  /**
   * Returns compact references for all unique bindings of a type.
   *
   * @return array<string,array{type:string,id:string,kind:string,source:string}>
   *   Canonical references keyed by bound identifier.
   */
  private function uniqueBindings(array $index, string $type): array {
    $refs = [];
    foreach ($index['bindings'][$type] as $id => $entries) {
      if (!is_array($entries) || count($entries) !== 1) {
        continue;
      }
      $entry = $entries[0];
      $refs[(string) $id] = [
        'type' => (string) $entry['type'],
        'id' => (string) $entry['id'],
        'kind' => (string) $entry['kind'],
        'source' => (string) $entry['source'],
      ];
    }
    ksort($refs);
    return $refs;
  }

  /**
   * Returns the first trimmed non-empty string.
   *
   * @param array<int,mixed> $values
   *   Candidate values.
   */
  private function firstNonEmptyString(array $values): ?string {
    foreach ($values as $value) {
      if (is_string($value) && trim($value) !== '') {
        return trim($value);
      }
    }
    return NULL;
  }

}
