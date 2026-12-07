<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Session\AccountInterface;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;

/**
 * Plans conflict-safe canonical storyline attachment to a campaign.
 */
final class StorylineCampaignAttachmentService {

  public function __construct(
    private readonly Connection $database,
    private readonly StorylineManagerService $storylineManager,
    private readonly StorylineRealizationService $storylineRealization,
    private readonly RuntimeCanonicalContentResolver $canonicalContentResolver,
    private readonly CampaignInitializationService $campaignInitialization,
    private readonly RelationshipManagerService $relationshipManager,
    private readonly ExitConnectorAuthorityService $connectorAuthority,
    private readonly StorylineInstitutionRealizationService $storylineInstitutionRealization,
    private readonly ?StorylineAuthoringDraftService $storylineDrafts = NULL,
    private readonly ?AccountInterface $currentUser = NULL,
  ) {}

  /**
   * Build a deterministic, read-only attachment plan.
   *
   * @param array<string, mixed> $decisions
   *   Explicit mappings and activation intent selected by the campaign owner.
   *
   * @return array<string, mixed>
   *   Attachment plan, findings, required decisions, and stale-plan tokens.
   */
  public function plan(int $campaign_id, string $template_id, array $decisions = []): array {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('Storyline attachment requires campaign_id.');
    }
    $template_id = trim($template_id);
    if ($template_id === '') {
      throw new \InvalidArgumentException('Storyline attachment requires template_id.');
    }
    if (array_key_exists('hook_room_id', $decisions)) {
      throw new \InvalidArgumentException(
        'Storyline attachment no longer accepts hook_room_id. The authored storyline hook is immutable; select campaign_gateway_room_id instead.'
      );
    }
    $campaign = $this->database->select('dc_campaigns', 'c')
      ->fields('c')
      ->condition('id', $campaign_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($campaign)) {
      throw new \InvalidArgumentException('Campaign not found.', 404);
    }

    $template = $this->storylineManager->getTemplate($template_id);
    if (!is_array($template)) {
      throw new \InvalidArgumentException('Storyline template not found.', 404);
    }
    if (($this->currentUser ?? \Drupal::currentUser())->hasPermission('edit canonical dungeoncrawler storylines')) {
      $draft = $this->draftService()->findLatestDraftForTemplate($template_id, TRUE);
      $authorship = $template['template_data']['metadata']['authorship'] ?? [];
      $published_at = (int) ($authorship['authored_at'] ?? $template['updated_at'] ?? 0);
      $same_draft = $draft !== NULL
        && isset($authorship['draft_id'], $authorship['draft_revision'])
        && $authorship['draft_id'] === $draft['draft_id'];
      $use_draft = $draft !== NULL && ($same_draft
        ? (int) $draft['revision'] > (int) $authorship['draft_revision']
        : (int) $draft['updated_at'] >= $published_at);
      if ($use_draft) {
        $source = $this->draftService()->buildCampaignDraftSource($draft);
        $template = array_replace($template, $source, ['contract_hash' => '']);
      }
    }
    $template_data = is_array($template['template_data'] ?? NULL) ? $template['template_data'] : [];
    if ($template_data === []) {
      throw new \RuntimeException(sprintf(
        'Storyline attachment contract violation: template %s has no canonical template_data.',
        $template_id
      ));
    }
    StorylineDependencyResolver::assertCompositionAvailable($template_id, $template_data);

    $manifest = $this->storylineRealization->describeStorylineAssets([
      'template_data' => $template_data,
    ]);
    $snapshot = $this->loadCampaignSnapshot($campaign_id);
    $findings = [];
    $operations = [];
    $normalized_template = $this->storylineManager->prepareStorylineDefinition($template_data);
    $validation = $this->storylineManager->validateNormalizedStorylineDefinition($normalized_template);
    if (empty($validation['valid'])) {
      foreach ((array) ($validation['errors'] ?? []) as $error) {
        $findings[] = $this->finding(
          'storyline_definition_invalid',
          'error',
          'blocking_conflict',
          'storyline',
          $template_id,
          (string) $error
        );
      }
      if (empty($validation['errors'])) {
        throw new \RuntimeException('Storyline validation failed without a diagnostic.');
      }
    }
    foreach ((array) ($template_data['contacts'] ?? []) as $contact) {
      if (is_array($contact) && trim((string) ($contact['relationship_state']['authored_details']['knowledge'] ?? '')) !== '') {
        $operations[] = [
          'authority' => 'ActorNarrativeContextService',
          'operation' => 'deliver_actor_private_report',
          'source_id' => (string) ($contact['entity_id'] ?? ''),
          'contact_id' => (string) ($contact['contact_id'] ?? ''),
        ];
      }
    }

    $existing_storyline = $this->database->select('dc_campaign_storylines', 's')
      ->fields('s', ['storyline_id', 'template_id', 'template_version', 'contract_hash', 'status', 'is_primary'])
      ->condition('campaign_id', $campaign_id)
      ->condition('template_id', $template_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (is_array($existing_storyline)) {
      $findings[] = $this->finding(
        'storyline_already_attached',
        'info',
        'exact_reuse',
        'storyline',
        $template_id,
        'This canonical storyline is already attached to the campaign.',
        [],
        ['storyline_id' => (string) $existing_storyline['storyline_id']]
      );
    }
    else {
      $operations[] = [
        'authority' => 'StorylineManagerService',
        'operation' => 'instantiate_template',
        'source_id' => $template_id,
      ];
    }

    foreach ((array) ($manifest['dungeons'] ?? []) as $dungeon) {
      $dungeon_id = (string) $dungeon['dungeon_id'];
      $published = $this->loadCurrentPublishedDungeon($dungeon_id);
      if ($published === NULL) {
        $findings[] = $this->finding(
          'canonical_dungeon_version_missing',
          'error',
          'blocking_conflict',
          'dungeon',
          $dungeon_id,
          sprintf('Storyline dungeon %s has no published canonical dungeon version.', $dungeon_id),
          [],
          ['required_authority' => 'DungeonEditorService']
        );
        continue;
      }
      $room_mappings = [];
      $district_surface_id = ($published['aggregate']['kind'] ?? 'dungeon') === 'district'
        ? trim((string) ($published['aggregate']['metadata']['compiled_surface']['surface_id'] ?? ''))
        : NULL;
      if ($district_surface_id === '') {
        $findings[] = $this->finding(
          'district_surface_not_compiled',
          'error',
          'blocking_conflict',
          'dungeon',
          $dungeon_id,
          'The published district has no compiled surface; republish it.',
          [],
          ['required_authority' => 'DungeonEditorService']
        );
        continue;
      }
      foreach ((array) ($published['aggregate']['room_placements'] ?? []) as $placement) {
        if (!is_array($placement)) {
          continue;
        }
        $source_room_id = trim((string) ($placement['room_id'] ?? ''));
        $runtime_room_id = $district_surface_id ?? trim((string) ($placement['placement_id'] ?? ''));
        if ($source_room_id === '' || $runtime_room_id === '') {
          continue;
        }
        if (isset($room_mappings[$source_room_id]) && $district_surface_id === NULL) {
          $findings[] = $this->finding(
            'storyline_room_runtime_mapping_ambiguous',
            'error',
            'blocking_conflict',
            'room',
            $source_room_id,
            'The published dungeon places the same canonical room more than once, so the storyline reference requires an explicit placement mapping.',
            [],
            ['required_authority' => 'DungeonEditorService']
          );
          continue;
        }
        $room_mappings[$source_room_id] = $runtime_room_id;
      }
      $runtime_dungeon_id = 'story-' . substr(hash('sha256', $campaign_id . ':' . $template_id . ':' . $dungeon_id), 0, 24);
      $existing_runtimes = $this->database->select('dc_campaign_dungeons', 'd')
        ->fields('d', ['dungeon_id', 'source_dungeon_id', 'dungeon_data'])
        ->condition('campaign_id', $campaign_id)
        ->condition('source_dungeon_id', $dungeon_id)
        ->orderBy('dungeon_id')
        ->range(0, 2)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC);
      if (count($existing_runtimes) > 1) {
        $findings[] = $this->finding(
          'campaign_dungeon_source_instance_ambiguous',
          'error',
          'blocking_conflict',
          'dungeon',
          $dungeon_id,
          'The campaign contains multiple instances of this dungeon source; automatic reuse is ambiguous.',
          [],
          ['runtime_dungeon_ids' => array_column($existing_runtimes, 'dungeon_id')]
        );
        continue;
      }
      $existing_runtime = $existing_runtimes[0] ?? NULL;
      if (!is_array($existing_runtime)) {
        foreach ($room_mappings as $source_room_id => $placement_id) {
          if (isset($snapshot['rooms'][$placement_id])) {
            $findings[] = $this->finding(
              'campaign_room_placement_already_exists',
              'error',
              'blocking_conflict',
              'room',
              $source_room_id,
              'The published dungeon would create a placement id already used in this campaign. Publish a dungeon version with a distinct placement id.',
              [],
              ['runtime_room_id' => $placement_id, 'required_authority' => 'DungeonEditorService']
            );
          }
        }
      }
      if (is_array($existing_runtime)) {
        $runtime_dungeon_id = (string) $existing_runtime['dungeon_id'];
        $runtime_data = json_decode((string) ($existing_runtime['dungeon_data'] ?? '{}'), TRUE);
        $runtime_source_version = is_array($runtime_data)
          ? trim((string) ($runtime_data['source_version_id'] ?? ''))
          : '';
        $required_source_version = (string) $published['source']['version_id'];
        if ($runtime_source_version !== $required_source_version) {
          $findings[] = $this->finding(
            'campaign_dungeon_source_version_conflict',
            'error',
            'blocking_conflict',
            'dungeon',
            $dungeon_id,
            'The campaign already contains a different published version of this dungeon source.',
            [],
            [
              'runtime_dungeon_id' => $runtime_dungeon_id,
              'current_source_version_id' => $runtime_source_version,
              'required_source_version_id' => $required_source_version,
            ]
          );
          continue;
        }
        $findings[] = $this->finding(
          'campaign_dungeon_source_already_instantiated',
          'info',
          'exact_reuse',
          'dungeon',
          $dungeon_id,
          'The same published dungeon source is already instantiated in this campaign.',
          [],
          ['runtime_dungeon_id' => $runtime_dungeon_id]
        );
        $operations[] = [
          'authority' => 'CampaignInitializationService',
          'operation' => 'reuse_published_dungeon',
          'source_id' => $dungeon_id,
          'version_id' => $required_source_version,
          'payload_hash' => (string) $published['version_row']['payload_hash'],
          'runtime_dungeon_id' => $runtime_dungeon_id,
          'room_mappings' => $room_mappings,
        ];
      }
      elseif (isset($snapshot['dungeons'][$runtime_dungeon_id])) {
        $findings[] = $this->finding(
          'campaign_dungeon_runtime_id_conflict',
          'error',
          'blocking_conflict',
          'dungeon',
          $dungeon_id,
          sprintf('Deterministic runtime dungeon id %s is already used by another source.', $runtime_dungeon_id),
          [],
          ['runtime_dungeon_id' => $runtime_dungeon_id]
        );
      }
      else {
        $this->validatePublishedDungeonProjection($published, $findings);
        $operations[] = [
          'authority' => 'CampaignInitializationService',
          'operation' => 'instantiate_published_dungeon',
          'source_id' => $dungeon_id,
          'version_id' => (string) $published['source']['version_id'],
          'payload_hash' => (string) $published['version_row']['payload_hash'],
          'runtime_dungeon_id' => $runtime_dungeon_id,
          'room_mappings' => $room_mappings,
        ];
      }
    }

    foreach ((array) ($manifest['rooms'] ?? []) as $room) {
      $room_id = (string) $room['room_id'];
      $canonical = $this->loadPublishedRoom($room_id);
      if ($canonical === NULL) {
        $findings[] = $this->finding(
          'canonical_room_version_missing',
          'error',
          'blocking_conflict',
          'room',
          $room_id,
          sprintf('Storyline room %s has no current published canonical room version.', $room_id),
          [],
          ['required_authority' => 'RoomEditorService']
        );
        continue;
      }
      if (!isset($snapshot['rooms'][$room_id])) {
        continue;
      }
      $existing = $snapshot['rooms'][$room_id];
      $existing_source = trim((string) ($existing['source_room_id'] ?? ''));
      $existing_version = $this->campaignRoomSourceVersion($existing);
      if ($existing_source === $room_id && $existing_version === (string) $canonical['version_id']) {
        $findings[] = $this->finding(
          'campaign_room_exact_source_reuse',
          'info',
          'exact_reuse',
          'room',
          $room_id,
          'Campaign room already uses the exact published canonical room version.',
          [],
          ['version_id' => $existing_version]
        );
        continue;
      }
      $findings[] = $this->finding(
        'campaign_room_source_conflict',
        'error',
        'blocking_conflict',
        'room',
        $room_id,
        'A campaign room already uses this placement id with different source lineage. Publish a dungeon version with a distinct placement id.',
        [],
        [
          'current_source_room_id' => $existing_source,
          'current_source_version_id' => $existing_version,
          'required_source_version_id' => (string) $canonical['version_id'],
          'required_authority' => 'DungeonEditorService',
        ]
      );
    }

    $actor_versions = ($template_data['metadata']['actor_capture_contract'] ?? NULL) === 'published-v1'
      ? array_column((array) ($template_data['metadata']['actor_source_captures'] ?? []), 'version', 'actor_id')
      : NULL;
    foreach ((array) ($manifest['actors'] ?? []) as $actor) {
      $instance_id = (string) $actor['runtime_instance_id'];
      $entity_ref = (string) $actor['entity_ref'];
      $has_source_version = $actor_versions !== NULL && isset($actor_versions[$entity_ref]);
      $source_match = FALSE;
      if (!array_key_exists($entity_ref, (array) ($decisions['actors'] ?? []))) {
        $source_actor = $this->storylineRealization->findCampaignActorBySource($campaign_id, $entity_ref);
        if ($source_actor !== NULL) {
          if (isset($snapshot['actors'][$instance_id]) && $source_actor['instance_id'] !== $instance_id) {
            $findings[] = $this->finding(
              'campaign_actor_source_instance_ambiguous',
              'error',
              'blocking_conflict',
              'actor',
              $entity_ref,
              'The default actor instance conflicts with another actor from the same source. Choose an explicit mapping.',
              ['map', 'clone'],
              ['runtime_instance_id' => $instance_id, 'source_instance_id' => $source_actor['instance_id']]
            );
            continue;
          }
          $instance_id = (string) $source_actor['instance_id'];
          $source_match = TRUE;
        }
      }
      if (array_key_exists($entity_ref, (array) ($decisions['actors'] ?? []))) {
        $decision = $decisions['actors'][$entity_ref];
        $action = is_array($decision) ? (string) ($decision['action'] ?? '') : '';
        $target_instance_id = is_array($decision) ? trim((string) ($decision['runtime_instance_id'] ?? '')) : '';
        $target = $snapshot['actors'][$target_instance_id] ?? NULL;
        $valid_map = $action === 'map' && $target_instance_id !== '' && is_array($target) && in_array($target['type'] ?? '', ['npc', 'pc'], TRUE);
        if ($valid_map && $has_source_version) {
          $target_state = json_decode((string) ($target['state_data'] ?? '{}'), TRUE);
          $target_source = is_array($target_state) ? ($target_state['source_canonical_actor_id'] ?? $target_state['content_id'] ?? NULL) : NULL;
          if ($target_source === NULL) {
            $source_actor = $this->storylineRealization->findCampaignActorBySource($campaign_id, $entity_ref);
            $valid_map = $source_actor !== NULL && ($source_actor['instance_id'] ?? NULL) === $target_instance_id;
          }
          else {
            $valid_map = $target_source === $entity_ref;
          }
        }
        $valid_clone = $action === 'clone' && $target_instance_id !== '' && $target === NULL;
        if (!$valid_map && !$valid_clone) {
          $findings[] = $this->finding(
            'campaign_actor_mapping_invalid',
            'error',
            'blocking_conflict',
            'actor',
            $entity_ref,
            'Map to an existing actor, or clone to an unused campaign actor instance id.',
            ['map', 'clone'],
            ['runtime_instance_id' => $target_instance_id]
          );
        }
        continue;
      }
      if (!isset($snapshot['actors'][$instance_id])) {
        continue;
      }
      $existing = $snapshot['actors'][$instance_id];
      $state = json_decode((string) ($existing['state_data'] ?? '{}'), TRUE);
      if (is_array($state) && ($state['_campaign_identity']['explicit_clone'] ?? FALSE) === TRUE) {
        $findings[] = $this->finding(
          'campaign_actor_mapping_required',
          'warning',
          'mapping_required',
          'actor',
          $entity_ref,
          'This instance is an explicit clone. Choose a mapping or a new clone instance.',
          ['map', 'clone'],
          ['runtime_instance_id' => $instance_id]
        );
        continue;
      }
      $content_id = is_array($state) ? trim((string) ($state['content_id'] ?? '')) : '';
      if ($source_match && $content_id !== '' && $content_id !== $entity_ref) {
        throw new \DomainException('storyline_actor_source_conflict:' . $entity_ref);
      }
      if (in_array($existing['type'] ?? '', ['npc', 'pc'], TRUE) && ($content_id === $entity_ref || $source_match)) {
        if ($has_source_version && isset($state['source_canonical_actor_id']) && $state['source_canonical_actor_id'] !== $entity_ref) {
          $findings[] = $this->finding(
            'campaign_actor_mapping_required',
            'warning',
            'mapping_required',
            'actor',
            $entity_ref,
            'This campaign actor has a different source identity. Choose an unused instance id.',
            ['clone'],
            ['runtime_instance_id' => $instance_id, 'source_version' => $actor_versions[$entity_ref] ?? NULL]
          );
          continue;
        }
        $findings[] = $this->finding(
          'campaign_actor_exact_identity_reuse',
          'info',
          'exact_reuse',
          'actor',
          (string) $actor['entity_ref'],
          'Campaign actor already has the exact canonical identity.',
          [],
          ['runtime_instance_id' => $instance_id]
        );
        continue;
      }
      $suggested_clone_id = substr(
        $instance_id . '-story-' . substr(hash('sha256', $campaign_id . ':' . $template_id . ':' . $actor['entity_ref']), 0, 10),
        0,
        100
      );
      $findings[] = $this->finding(
        'campaign_actor_mapping_required',
        'warning',
        'mapping_required',
        'actor',
        $entity_ref,
        sprintf('Runtime actor id %s belongs to a different actor.', $instance_id),
        ['map', 'clone'],
        [
          'current_content_id' => $content_id,
          'runtime_instance_id' => $instance_id,
          'suggested_clone_instance_id' => $suggested_clone_id,
        ]
      );
    }

    $item_versions = ($template_data['metadata']['item_capture_contract'] ?? NULL) === 'published-v1'
      ? array_column((array) ($template_data['metadata']['item_source_captures'] ?? []), 'version', 'item_id')
      : NULL;
    foreach ((array) ($manifest['items'] ?? []) as $item) {
      $content_id = (string) $item['content_id'];
      if ($item_versions !== NULL && empty($item_versions[$content_id])) {
        $findings[] = $this->finding(
          'storyline_item_version_missing',
          'error',
          'blocking_conflict',
          'item',
          $content_id,
          'The storyline does not identify a source version for this item.'
        );
        continue;
      }
      if (!isset($snapshot['items'][$content_id])) {
        continue;
      }
      $existing_source = trim((string) ($snapshot['items'][$content_id]['source_content_id'] ?? ''));
      $existing_version = (string) ($snapshot['items'][$content_id]['source_version'] ?? '');
      if ($existing_source === $content_id) {
        $findings[] = $this->finding(
          'campaign_item_exact_identity_reuse',
          'info',
          'exact_reuse',
          'item',
          $content_id,
          'The existing campaign item will be reused without replacing its content.'
        );
      }
      else {
        $findings[] = $this->finding(
          'campaign_item_source_conflict',
          'error',
          'blocking_conflict',
          'item',
          $content_id,
          'A campaign item already uses this content id with different source lineage. Resolve the canonical room contents before attachment.',
          [],
          [
            'current_source_content_id' => $existing_source,
            'current_source_version' => $existing_version,
            'required_authority' => 'CanonicalDefinitionService',
          ]
        );
      }
    }

    $authored_hook_source_room_id = trim((string) ($manifest['entry_point']['room_id'] ?? ''));
    $authored_hook_source_dungeon_id = trim((string) ($manifest['entry_point']['dungeon_id'] ?? ''));
    $road_connector_rooms = $this->roadConnectorRoomsByDungeon($manifest, $findings);
    $room_mappings = $this->collectRoomMappings($operations);
    $storyline_hook_room_id = trim((string) ($room_mappings[$authored_hook_source_room_id] ?? ''));
    $storyline_hook_dungeon_id = $this->runtimeDungeonIdForSource($operations, $authored_hook_source_dungeon_id);
    $hook_gateway_source_room_id = $road_connector_rooms[$authored_hook_source_dungeon_id]
      ?? $authored_hook_source_room_id;
    $hook_gateway_room_id = trim((string) ($room_mappings[$hook_gateway_source_room_id] ?? ''));
    if (
      $authored_hook_source_room_id === ''
      || $authored_hook_source_dungeon_id === ''
      || $storyline_hook_room_id === ''
      || $storyline_hook_dungeon_id === ''
    ) {
      $findings[] = $this->finding(
        'storyline_hook_contract_unresolved',
        'error',
        'blocking_conflict',
        'storyline_hook',
        $authored_hook_source_room_id !== '' ? $authored_hook_source_room_id : $template_id,
        'The published storyline must resolve one authored hook room inside its entry dungeon.',
        [],
        [
          'authored_hook_source_room_id' => $authored_hook_source_room_id,
          'authored_hook_source_dungeon_id' => $authored_hook_source_dungeon_id,
        ]
      );
    }

    $storyline_source_rooms = [];
    foreach ((array) ($manifest['rooms'] ?? []) as $room) {
      $source_room_id = trim((string) ($room['room_id'] ?? ''));
      if ($source_room_id !== '') {
        $storyline_source_rooms[$source_room_id] = TRUE;
      }
    }
    $gateway_options = $this->buildCampaignGatewayOptions($snapshot, $storyline_source_rooms);
    $setting_placements = [];
    $hook_is_reused = FALSE;
    foreach ($operations as $operation) {
      if (($operation['source_id'] ?? NULL) === $authored_hook_source_dungeon_id
        && ($operation['operation'] ?? NULL) === 'reuse_published_dungeon') {
        $hook_is_reused = TRUE;
        break;
      }
    }
    $connect_hook = !$hook_is_reused
      || trim((string) ($decisions['campaign_gateway_room_id'] ?? '')) !== '';
    $selected_gateway_room_id = trim((string) ($decisions['campaign_gateway_room_id'] ?? ''));
    if ($connect_hook && $selected_gateway_room_id === '') {
      $default_gateways = array_values(array_filter(
        $gateway_options,
        static fn(array $option): bool => !empty($option['is_default'])
      ));
      $eligible_gateways = array_values(array_filter(
        $gateway_options,
        static fn(array $option): bool => !empty($option['is_gateway'])
      ));
      if (count($default_gateways) === 1) {
        $selected_gateway_room_id = (string) $default_gateways[0]['room_id'];
      }
      elseif (count($eligible_gateways) === 1) {
        $selected_gateway_room_id = (string) $eligible_gateways[0]['room_id'];
      }
      else {
        $findings[] = $this->finding(
          'campaign_gateway_room_mapping_required',
          'warning',
          'mapping_required',
          'campaign_gateway',
          $template_id,
          $eligible_gateways === []
            ? 'Select an existing campaign room to designate as the gateway into this storyline.'
            : 'Select which campaign gateway room should connect to this storyline.',
          ['map'],
          ['eligible_gateway_count' => count($eligible_gateways)]
        );
      }
    }

    $selected_gateway = NULL;
    foreach ($gateway_options as $option) {
      if ((string) $option['room_id'] === $selected_gateway_room_id) {
        $selected_gateway = $option;
        break;
      }
    }
    if ($selected_gateway_room_id !== '' && !is_array($selected_gateway)) {
      $findings[] = $this->finding(
        'campaign_gateway_room_not_found',
        'error',
        'blocking_conflict',
        'campaign_gateway',
        $selected_gateway_room_id,
        'Selected campaign gateway room does not exist or belongs to the storyline being attached.'
      );
    }

    $selected_gateway_port_id = trim((string) ($decisions['campaign_gateway_port_id'] ?? ''));
    $selected_travel_distance = $this->normalizeTravelDistance($decisions['travel_distance'] ?? NULL);
    if ($connect_hook && $selected_travel_distance === NULL) {
      $findings[] = $this->finding(
        'campaign_setting_travel_distance_required',
        'warning',
        'mapping_required',
        'campaign_setting',
        $authored_hook_source_dungeon_id,
        'Set the road travel distance from the selected campaign gateway to this separate setting.',
        ['map'],
        ['minimum_distance' => 1]
      );
    }
    if (is_array($selected_gateway)) {
      $ports = is_array($selected_gateway['ports'] ?? NULL) ? $selected_gateway['ports'] : [];
      $recommended_ports = array_values(array_filter(
        $ports,
        static fn(array $port): bool => !empty($port['recommended'])
      ));
      if ($ports === []) {
        $findings[] = $this->finding(
          'campaign_gateway_anchor_missing',
          'error',
          'blocking_conflict',
          'campaign_gateway_port',
          $selected_gateway_room_id,
          'Selected campaign gateway room has no boundary hex with an H3 anchor.'
        );
      }
      elseif (
        $selected_gateway_port_id === ''
        && !empty($selected_gateway['is_default'])
        && count($recommended_ports) === 1
      ) {
        $selected_gateway_port_id = (string) $recommended_ports[0]['port_id'];
      }
      elseif ($selected_gateway_port_id === '' && count($ports) === 1) {
        $selected_gateway_port_id = (string) $ports[0]['port_id'];
      }
      $selected_port_exists = FALSE;
      foreach ($ports as $port) {
        if ((string) ($port['port_id'] ?? '') === $selected_gateway_port_id) {
          $selected_port_exists = TRUE;
          break;
        }
      }
      if ($selected_gateway_port_id === '' && count($ports) > 1) {
        $findings[] = $this->finding(
          'campaign_gateway_port_mapping_required',
          'warning',
          'mapping_required',
          'campaign_gateway_port',
          $selected_gateway_room_id,
          'Select the gateway room exit or boundary anchor that should lead to the storyline.',
          ['map'],
          ['port_count' => count($ports)]
        );
      }
      elseif ($selected_gateway_port_id !== '' && !$selected_port_exists) {
        $findings[] = $this->finding(
          'campaign_gateway_port_not_found',
          'error',
          'blocking_conflict',
          'campaign_gateway_port',
          $selected_gateway_port_id,
          'Selected campaign gateway port is not available.'
        );
      }
      if (
        $selected_gateway_port_id !== ''
        && $selected_port_exists
        && $hook_gateway_room_id !== ''
        && $storyline_hook_dungeon_id !== ''
        && $selected_travel_distance !== NULL
      ) {
        $operations[] = [
          'authority' => 'ExitConnectorAuthorityService',
          'operation' => 'create_campaign_storyline_gateway',
          'connection_id' => $this->gatewayConnectionId($campaign_id, $template_id, $authored_hook_source_dungeon_id),
          'source_dungeon_id' => $authored_hook_source_dungeon_id,
          'from_dungeon_id' => (string) $selected_gateway['dungeon_id'],
          'from_room_id' => $selected_gateway_room_id,
          'from_port_id' => $selected_gateway_port_id,
          'to_dungeon_id' => $storyline_hook_dungeon_id,
          'to_room_id' => $hook_gateway_room_id,
          'travel_distance' => $selected_travel_distance,
        ];
      }
    }
    $setting_placements[] = [
      'source_dungeon_id' => $authored_hook_source_dungeon_id,
      'runtime_dungeon_id' => $storyline_hook_dungeon_id,
      'entry_source_room_id' => $hook_gateway_source_room_id,
      'entry_runtime_room_id' => $hook_gateway_room_id,
      'campaign_gateway_room_id' => $selected_gateway_room_id,
      'campaign_gateway_port_id' => $selected_gateway_port_id,
      'travel_distance' => $selected_travel_distance,
      'is_storyline_hook' => TRUE,
    ];

    $dungeon_specs = [];
    foreach ((array) ($template_data['objects']['dungeons']['generation_specs'] ?? []) as $spec) {
      if (!is_array($spec)) {
        continue;
      }
      $source_dungeon_id = trim((string) ($spec['dungeon_id'] ?? ''));
      if ($source_dungeon_id !== '') {
        $dungeon_specs[$source_dungeon_id] = $spec;
      }
    }
    $dungeon_operations = $operations;
    foreach ($dungeon_operations as $dungeon_operation) {
      if (!in_array((string) ($dungeon_operation['operation'] ?? ''), ['instantiate_published_dungeon', 'reuse_published_dungeon'], TRUE)) {
        continue;
      }
      $source_dungeon_id = trim((string) ($dungeon_operation['source_id'] ?? ''));
      if ($source_dungeon_id === '' || $source_dungeon_id === $authored_hook_source_dungeon_id) {
        continue;
      }
      $setting_decision = is_array($decisions['setting_placements'][$source_dungeon_id] ?? NULL)
        ? $decisions['setting_placements'][$source_dungeon_id]
        : [];
      $reuse_without_gateway = ($dungeon_operation['operation'] ?? '') === 'reuse_published_dungeon'
        && trim((string) ($setting_decision['campaign_gateway_room_id'] ?? '')) === '';
      $source_entry_room_id = trim((string) ($setting_decision['entry_room_id'] ?? ''));
      if ($source_entry_room_id === '') {
        $source_entry_room_id = trim((string) (
          $road_connector_rooms[$source_dungeon_id]
          ?? $dungeon_specs[$source_dungeon_id]['entrance_room']
          ?? ''
        ));
      }
      $setting_room_mappings = is_array($dungeon_operation['room_mappings'] ?? NULL)
        ? $dungeon_operation['room_mappings']
        : [];
      if ($source_entry_room_id === '' && count($setting_room_mappings) === 1) {
        $source_entry_room_id = (string) array_key_first($setting_room_mappings);
      }
      $runtime_entry_room_id = trim((string) ($setting_room_mappings[$source_entry_room_id] ?? ''));
      if (!$reuse_without_gateway && $runtime_entry_room_id === '') {
        $findings[] = $this->finding(
          'campaign_setting_entry_room_required',
          'warning',
          'mapping_required',
          'campaign_setting',
          $source_dungeon_id,
          'Select the authored entry room for this separate setting.',
          ['map'],
          ['room_options' => array_keys($setting_room_mappings)]
        );
      }

      if ($reuse_without_gateway) {
        $setting_placements[] = [
          'source_dungeon_id' => $source_dungeon_id,
          'runtime_dungeon_id' => (string) ($dungeon_operation['runtime_dungeon_id'] ?? ''),
          'entry_source_room_id' => $source_entry_room_id,
          'entry_runtime_room_id' => $runtime_entry_room_id,
          'room_options' => array_keys($setting_room_mappings),
          'campaign_gateway_room_id' => '',
          'campaign_gateway_port_id' => '',
          'travel_distance' => NULL,
          'is_storyline_hook' => FALSE,
        ];
        continue;
      }

      $setting_gateway_room_id = trim((string) ($setting_decision['campaign_gateway_room_id'] ?? ''));
      if ($setting_gateway_room_id === '') {
        $setting_gateway_room_id = $this->defaultGatewayRoomId($gateway_options);
      }
      $setting_gateway = $this->gatewayOption($gateway_options, $setting_gateway_room_id);
      if (!is_array($setting_gateway)) {
        $findings[] = $this->finding(
          'campaign_setting_gateway_room_required',
          'warning',
          'mapping_required',
          'campaign_setting',
          $source_dungeon_id,
          'Select the campaign road gateway room for this separate setting.',
          ['map']
        );
      }
      $setting_gateway_port_id = trim((string) ($setting_decision['campaign_gateway_port_id'] ?? ''));
      if (is_array($setting_gateway) && $setting_gateway_port_id === '') {
        $setting_gateway_port_id = $this->defaultGatewayPortId($setting_gateway);
      }
      $setting_port_exists = is_array($setting_gateway)
        && $this->gatewayPortExists($setting_gateway, $setting_gateway_port_id);
      if (!$setting_port_exists) {
        $findings[] = $this->finding(
          'campaign_setting_gateway_port_required',
          'warning',
          'mapping_required',
          'campaign_setting',
          $source_dungeon_id,
          'Select the campaign road exit that should lead to this separate setting.',
          ['map']
        );
      }
      $setting_travel_distance = $this->normalizeTravelDistance($setting_decision['travel_distance'] ?? NULL);
      if ($setting_travel_distance === NULL) {
        $findings[] = $this->finding(
          'campaign_setting_travel_distance_required',
          'warning',
          'mapping_required',
          'campaign_setting',
          $source_dungeon_id,
          'Set the road travel distance from the selected campaign gateway to this separate setting.',
          ['map'],
          ['minimum_distance' => 1]
        );
      }
      $runtime_dungeon_id = trim((string) ($dungeon_operation['runtime_dungeon_id'] ?? ''));
      if (
        $runtime_entry_room_id !== ''
        && is_array($setting_gateway)
        && $setting_port_exists
        && $setting_travel_distance !== NULL
        && $runtime_dungeon_id !== ''
      ) {
        $operations[] = [
          'authority' => 'ExitConnectorAuthorityService',
          'operation' => 'create_campaign_storyline_gateway',
          'connection_id' => $this->gatewayConnectionId($campaign_id, $template_id, $source_dungeon_id),
          'source_dungeon_id' => $source_dungeon_id,
          'from_dungeon_id' => (string) $setting_gateway['dungeon_id'],
          'from_room_id' => $setting_gateway_room_id,
          'from_port_id' => $setting_gateway_port_id,
          'to_dungeon_id' => $runtime_dungeon_id,
          'to_room_id' => $runtime_entry_room_id,
          'travel_distance' => $setting_travel_distance,
        ];
      }
      $setting_placements[] = [
        'source_dungeon_id' => $source_dungeon_id,
        'runtime_dungeon_id' => $runtime_dungeon_id,
        'entry_source_room_id' => $source_entry_room_id,
        'entry_runtime_room_id' => $runtime_entry_room_id,
        'room_options' => array_keys($setting_room_mappings),
        'campaign_gateway_room_id' => $setting_gateway_room_id,
        'campaign_gateway_port_id' => $setting_gateway_port_id,
        'travel_distance' => $setting_travel_distance,
        'is_storyline_hook' => FALSE,
      ];
    }

    if (
      !empty($decisions['make_primary'])
      && $snapshot['primary_storyline'] !== NULL
      && (string) ($decisions['replace_primary_storyline_id'] ?? '') !== $snapshot['primary_storyline']
    ) {
      $findings[] = $this->finding(
        'campaign_primary_storyline_replacement_confirmation_required',
        'warning',
        'mapping_required',
        'storyline',
        $template_id,
        'The campaign already has a primary storyline. Confirm replacement explicitly.',
        ['replace_primary', 'attach_without_primary'],
        ['current_primary_storyline_id' => $snapshot['primary_storyline']]
      );
    }

    $required_decisions = array_values(array_filter(
      $findings,
      static fn(array $finding): bool => in_array(
        $finding['classification'],
        ['mapping_required', 'clone_required'],
        TRUE
      )
    ));
    $blocking = array_values(array_filter(
      $findings,
      static fn(array $finding): bool => $finding['severity'] === 'error'
    ));
    $template_hash = trim((string) ($template['contract_hash'] ?? ''));
    if ($template_hash === '' && !isset($template['draft_id'])) {
      $template_hash = hash('sha256', json_encode($template_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $campaign_hash = $this->hashValue(['campaign' => $campaign, 'snapshot' => $snapshot['version_source']]);
    $plan_source = [
      'schema_version' => 'storyline-campaign-attachment-plan-v2',
      'campaign_id' => $campaign_id,
      'template_id' => $template_id,
      'template_version' => (string) ($template['version'] ?? '1.0.0'),
      'draft_id' => $template['draft_id'] ?? NULL,
      'draft_revision' => $template['revision'] ?? NULL,
      'actor_source_captures' => $template_data['metadata']['actor_source_captures'] ?? [],
      'item_source_captures' => $template_data['metadata']['item_source_captures'] ?? [],
      'template_contract_hash' => $template_hash,
      'campaign_contract_hash' => $campaign_hash,
      'decisions' => $decisions,
      'manifest' => $manifest,
      'storyline_hook' => [
        'source_dungeon_id' => $authored_hook_source_dungeon_id,
        'source_room_id' => $authored_hook_source_room_id,
        'runtime_dungeon_id' => $storyline_hook_dungeon_id,
        'runtime_room_id' => $storyline_hook_room_id,
      ],
      'campaign_gateway' => [
        'room_id' => $selected_gateway_room_id,
        'port_id' => $selected_gateway_port_id,
        'dungeon_id' => is_array($selected_gateway) ? (string) $selected_gateway['dungeon_id'] : '',
        'travel_distance' => $selected_travel_distance,
      ],
      'setting_placements' => $setting_placements,
      'campaign_options' => [
        'rooms' => array_values(array_map(static fn(array $room): array => [
          'room_id' => (string) $room['room_id'],
          'name' => (string) ($room['name'] ?? $room['room_id']),
          'source_room_id' => (string) ($room['source_room_id'] ?? ''),
        ], $snapshot['rooms'])),
        'gateway_rooms' => $gateway_options,
        'actors' => array_values(array_map(static function (array $actor): array {
          $state = json_decode((string) ($actor['state_data'] ?? '{}'), TRUE);
          $state = is_array($state) ? $state : [];
          return [
            'runtime_instance_id' => (string) $actor['instance_id'],
            'name' => trim((string) (
              $state['name']
              ?? $state['display_name']
              ?? $state['actor_name']
              ?? $actor['instance_id']
            )),
            'content_id' => trim((string) ($state['content_id'] ?? '')),
          ];
        }, array_filter($snapshot['actors'], static fn(array $actor): bool => in_array($actor['type'] ?? '', ['npc', 'pc'], TRUE)))),
      ],
      'operations' => $operations,
      'findings' => $findings,
    ];

    return $plan_source + [
      'plan_id' => $this->hashValue($plan_source),
      'can_apply' => $blocking === [] && $required_decisions === [] && !is_array($existing_storyline),
      'already_attached_storyline_id' => is_array($existing_storyline)
        ? (string) $existing_storyline['storyline_id']
        : NULL,
      'required_decisions' => $required_decisions,
      'counts' => [
        'errors' => count($blocking),
        'decisions' => count($required_decisions),
        'operations' => count($operations),
      ],
    ];
  }

  /**
   * Apply an unchanged, conflict-free attachment plan atomically.
   *
   * @return array<string, mixed>
   *   Applied plan, storyline instance, projections, and realized actors.
   */
  public function apply(
    int $campaign_id,
    string $template_id,
    string $expected_plan_id,
    array $decisions = [],
  ): array {
    $expected_plan_id = trim($expected_plan_id);
    if ($expected_plan_id === '') {
      throw new \InvalidArgumentException('Storyline attachment apply requires plan_id.');
    }
    if ($this->database->driver() === 'mysql') {
      if ($this->database->inTransaction()) {
        throw new \RuntimeException('Storyline attachment requires its own transaction to protect concurrent inserts.');
      }
      $this->database->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    $transaction = $this->database->startTransaction('storyline_campaign_attachment');
    try {
      $this->lockCampaignAttachmentState($campaign_id);
      $plan = $this->plan($campaign_id, $template_id, $decisions);
      if (is_string($plan['already_attached_storyline_id'] ?? NULL)) {
        $storyline = $this->storylineManager->getCampaignStoryline(
          $campaign_id,
          (string) $plan['already_attached_storyline_id'],
          FALSE
        );
        $original_plan_id = (string) ($storyline['storyline_data']['metadata']['campaign_attachment']['plan_id'] ?? '');
        if (!hash_equals((string) $plan['plan_id'], $expected_plan_id)
          && ($original_plan_id === '' || !hash_equals($original_plan_id, $expected_plan_id))) {
          throw new \RuntimeException('storyline_attachment_plan_stale');
        }
        unset($transaction);
        return [
          'applied' => FALSE,
          'idempotent' => TRUE,
          'plan' => $plan,
          'storyline' => $storyline,
          'dungeon_projections' => [],
          'actors' => [],
          'relationships' => [],
        ];
      }
      if (!hash_equals((string) $plan['plan_id'], $expected_plan_id)) {
        throw new \RuntimeException('storyline_attachment_plan_stale');
      }
      if (empty($plan['can_apply'])) {
        throw new \DomainException('storyline_attachment_plan_unresolved');
      }
      $actor_narrative_context = \Drupal::service('dungeoncrawler_content.actor_narrative_context_service');
      $campaign_state_service = \Drupal::service('dungeoncrawler_content.campaign_state_service');
      if (!$actor_narrative_context instanceof ActorNarrativeContextService || !$campaign_state_service instanceof CampaignStateService) {
        throw new \RuntimeException('Storyline attachment requires actor narrative context and campaign state services.');
      }
      $options = [
        'status' => 'available',
        'activate' => FALSE,
        'is_primary' => FALSE,
        'realize_storyline_assets' => FALSE,
        'preserve_existing_quest_links' => TRUE,
      ];
      if ($plan['draft_id'] !== NULL) {
        $draft = $this->draftService()->getDraftRevisionForViewing(
          (string) $plan['draft_id'], (int) $plan['draft_revision']
        );
        $source = $this->draftService()->buildCampaignDraftSource($draft);
        if (($source['template_data']['metadata']['actor_capture_contract'] ?? NULL) === 'published-v1'
          && $this->storylineRealization->captureStorylineActorVersions($source['template_data'])
            !== $source['template_data']['metadata']['actor_source_captures']) {
          throw new \RuntimeException('storyline_attachment_plan_stale');
        }
        if (($source['template_data']['metadata']['item_capture_contract'] ?? NULL) === 'published-v1'
          && $this->storylineRealization->captureStorylineItemVersions($source['template_data'])
            !== $source['template_data']['metadata']['item_source_captures']) {
          throw new \RuntimeException('storyline_attachment_plan_stale');
        }
        $options['source_template'] = [
          'template_id' => $template_id,
          'version' => $source['version'],
          'draft_id' => $source['draft_id'],
          'draft_revision' => $source['revision'],
          'is_publication' => FALSE,
        ];
        $storyline = $this->storylineManager->createCampaignStoryline(
          $campaign_id, $source['template_data'], $options + ['template_id' => $template_id]
        );
      }
      else {
        $storyline = $this->storylineManager->instantiateStorylineTemplate($campaign_id, $template_id, $options);
      }
      $storyline_data = (array) ($storyline['storyline_data'] ?? []);
      $item_captures = ($storyline_data['metadata']['item_capture_contract'] ?? NULL) === 'published-v1'
        ? (array) ($storyline_data['metadata']['item_source_captures'] ?? [])
        : $this->storylineRealization->captureStorylineItemVersions($storyline_data);
      $this->projectCapturedItems($campaign_id, $item_captures);
      $projections = [];
      foreach ((array) $plan['operations'] as $operation) {
        if (($operation['operation'] ?? '') !== 'instantiate_published_dungeon') {
          continue;
        }
        $projections[] = $this->campaignInitialization->instantiatePublishedDungeonIntoCampaign(
          $campaign_id,
          [
            'kind' => 'published_dungeon',
            'dungeon_id' => (string) $operation['source_id'],
            'version_id' => (string) $operation['version_id'],
          ],
          (string) $operation['runtime_dungeon_id']
        );
      }

      $gateway_connection_id = '';
      $gateway_connection_ids = [];
      foreach ((array) $plan['operations'] as $operation) {
        if (($operation['operation'] ?? '') !== 'create_campaign_storyline_gateway') {
          continue;
        }
        $from_endpoint = $this->loadCampaignRoomGatewayEndpoint(
          $campaign_id,
          (string) $operation['from_room_id'],
          (string) $operation['from_port_id'],
          FALSE
        );
        $to_endpoint = $this->loadCampaignRoomGatewayEndpoint(
          $campaign_id,
          (string) $operation['to_room_id'],
          '',
          TRUE
        );
        $gateway_connection_id = $this->connectorAuthority->saveCampaignConnector(
          $campaign_id,
          [
            'connection_id' => (string) $operation['connection_id'],
            'dungeon_id' => (string) $operation['from_dungeon_id'],
            'to_dungeon_id' => (string) $operation['to_dungeon_id'],
            'from_room_id' => (string) $operation['from_room_id'],
            'to_room_id' => (string) $operation['to_room_id'],
            'from_hex' => $from_endpoint['hex'],
            'to_hex' => $to_endpoint['hex'],
            'from_h3_index_res14' => $from_endpoint['h3_index_res14'],
            'to_h3_index_res14' => $to_endpoint['h3_index_res14'],
            'direction' => 'bidirectional',
            'kind' => 'archway',
            'state' => 'open',
            'description' => sprintf(
              'Campaign road gateway into storyline %s setting %s.',
              $template_id,
              (string) ($operation['source_dungeon_id'] ?? '')
            ),
            'travel_cost' => (int) $operation['travel_distance'],
            'is_discovered_default' => 1,
          ]
        );
        $gateway_connection_ids[(string) ($operation['source_dungeon_id'] ?? '')] = $gateway_connection_id;
        $this->applyCampaignGatewayOverlay(
          $campaign_id,
          (string) $operation['from_room_id'],
          $from_endpoint,
          (string) $operation['to_room_id'],
          $gateway_connection_id
        );
      }

      // Future enhancement seam: initial party-relative actor level & retinue
      // scaling materializes here with scaling_locked=false until room entry.
      // @see /docs/dungeoncrawler/STORYLINE_ACTOR_LEVEL_AND_RETINUE_SCALING_DESIGN.md
      $actors = $this->storylineRealization->realizeStorylineNpcs(
        $campaign_id,
        $storyline,
        is_array($decisions['actors'] ?? NULL) ? $decisions['actors'] : [],
        $this->collectRoomMappings((array) $plan['operations']),
        $this->currentUser ?? \Drupal::currentUser(),
      );
      $attachment = [
        'schema_version' => 'storyline-campaign-attachment-v2',
        'plan_id' => (string) $plan['plan_id'],
        'template_contract_hash' => (string) $plan['template_contract_hash'],
        'campaign_contract_hash' => (string) $plan['campaign_contract_hash'],
        'storyline_hook_source_room_id' => (string) $plan['storyline_hook']['source_room_id'],
        'storyline_hook_room_id' => (string) $plan['storyline_hook']['runtime_room_id'],
        'storyline_hook_dungeon_id' => (string) $plan['storyline_hook']['runtime_dungeon_id'],
        'campaign_gateway_room_id' => (string) $plan['campaign_gateway']['room_id'],
        'campaign_gateway_dungeon_id' => (string) $plan['campaign_gateway']['dungeon_id'],
        'gateway_connection_id' => $gateway_connection_id,
        'gateway_connection_ids' => $gateway_connection_ids,
        'setting_placements' => (array) ($plan['setting_placements'] ?? []),
        'dungeons' => array_values(array_map(static fn(array $operation): array => [
          'source_dungeon_id' => (string) $operation['source_id'],
          'source_version_id' => (string) $operation['version_id'],
          'runtime_dungeon_id' => (string) $operation['runtime_dungeon_id'],
        ], array_filter(
          (array) $plan['operations'],
          static fn(array $operation): bool => in_array(
            (string) ($operation['operation'] ?? ''),
            ['instantiate_published_dungeon', 'reuse_published_dungeon'],
            TRUE
          )
        ))),
        'room_mappings' => $this->collectRoomMappings((array) $plan['operations']),
        'actor_mappings' => is_array($decisions['actors'] ?? NULL) ? $decisions['actors'] : [],
        'attached_at' => time(),
      ];
      $storyline = $this->storylineManager->recordCampaignAttachment(
        $campaign_id,
        (string) $storyline['storyline_id'],
        $attachment
      );
      $campaign_state = $campaign_state_service->getState($campaign_id);
      $world_time = (array) ($campaign_state['state'][CampaignClockService::STATE_KEY] ?? []);
      $actor_narrative_context->deliverStorylineInformation($campaign_id, $storyline, $world_time);
      $this->relationshipManager->seedLibraryRelationships($campaign_id);
      $relationships = $this->relationshipManager->seedStorylineContacts(
        $campaign_id,
        $storyline,
        ['attachment_plan_id' => (string) $plan['plan_id']]
      );
      $this->storylineInstitutionRealization->realizeStorylineInstitutions($campaign_id, $storyline);
      $this->relationshipManager->refreshCampaignStorylineContacts($campaign_id, 'npc_tavern_keeper');

      $storyline = $this->storylineManager->activateCampaignStoryline(
        $campaign_id,
        (string) $storyline['storyline_id'],
        !empty($decisions['make_primary'])
      );
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    return [
      'applied' => TRUE,
      'idempotent' => FALSE,
      'plan' => $plan,
      'storyline' => $storyline,
      'dungeon_projections' => $projections,
      'actors' => $actors,
      'relationships' => $relationships,
    ];
  }

  private function draftService(): StorylineAuthoringDraftService {
    return $this->storylineDrafts ?? \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts');
  }

  /**
   * @return array<string, mixed>
   */
  private function lockCampaignAttachmentState(int $campaign_id): void {
    $this->database->select('dc_campaigns', 'c')
      ->fields('c', ['id'])
      ->condition('id', $campaign_id)
      ->forUpdate()
      ->execute()
      ->fetchAll();
    foreach ([
      'dc_campaign_characters' => 'id',
      'dc_campaign_relationships' => 'id',
      'dc_campaign_subject_registry' => 'id',
      'dc_campaign_storylines' => 'id',
      'dc_campaign_dungeons' => 'id',
      'dc_campaign_rooms' => 'id',
      'dc_campaign_connections' => 'id',
      'dc_campaign_content_registry' => 'id',
      'dc_campaign_quests' => 'id',
      'dc_campaign_quest_progress' => 'id',
      'dc_stance_state' => 'id',
      'dc_campaign_item_instances' => 'id',
      'dc_actor_received_information' => 'event_id',
    ] as $table => $key) {
      $this->database->select($table, 't')
        ->fields('t', [$key])
        ->condition('campaign_id', $campaign_id)
        ->forUpdate()
        ->execute()
        ->fetchAll();
    }
  }

  private function projectCapturedItems(int $campaign_id, array $captures): void {
    $storage = new CanonicalItemVersionStorage($this->database);
    foreach ($captures as $capture) {
      $item_id = (string) $capture['item_id'];
      $version = (string) $capture['version'];
      $existing = $this->database->select('dc_campaign_content_registry', 'i')
        ->fields('i', ['id', 'source_content_id', 'source_version', 'schema_data', 'tags'])
        ->condition('campaign_id', $campaign_id)->condition('content_type', 'item')
        ->condition('content_id', $item_id)->forUpdate()->execute()->fetchAssoc();
      $source = $storage->load($item_id, $version);
      if ($existing) {
        if ($existing['source_content_id'] !== $item_id) {
          throw new \DomainException('storyline_item_version_conflict:' . $item_id . ':' . $version);
        }
        if (!is_string($source['schema_data'] ?? NULL)) {
          throw new \UnexpectedValueException('storyline_item_source_invalid:' . $item_id . ':' . $version);
        }
        try {
          $incoming = json_decode($source['schema_data'], FALSE, 512, JSON_THROW_ON_ERROR);
        }
        catch (\JsonException $exception) {
          throw new \UnexpectedValueException('storyline_item_source_invalid:' . $item_id . ':' . $version, 0, $exception);
        }
        if (!$incoming instanceof \stdClass) {
          throw new \UnexpectedValueException('storyline_item_source_invalid:' . $item_id . ':' . $version);
        }
        $overlay = new StorylineAdditiveOverlayService();
        $updated = $overlay->addToJsonObject(
          $existing['schema_data'] ?? NULL,
          (array) $incoming,
          'campaign item definition: ' . $item_id
        );
        $fields = [];
        if ($updated !== NULL) {
          $definition = json_decode($updated, TRUE, 512, JSON_THROW_ON_ERROR);
          if (!is_array($definition) || ($definition['item_id'] ?? NULL) !== $item_id) {
            throw new \UnexpectedValueException('storyline_campaign_item_identity_invalid:' . $item_id);
          }
          $definitions = \Drupal::service('dungeoncrawler_content.canonical_definitions');
          if (!$definitions instanceof CanonicalDefinitionService) {
            throw new \RuntimeException('Storyline attachment requires the canonical definition service.');
          }
          $findings = $definitions->validateDefinition('item', $definition);
          if ($findings !== []) {
            throw new \DomainException(sprintf(
              'storyline_campaign_item_invalid:%s:%s:%s',
              $item_id,
              $findings[0]['pointer'],
              $findings[0]['message']
            ));
          }
          $fields['schema_data'] = $updated;
        }
        $incoming_tags = $this->decodeItemRegistryTags($source['tags'] ?? NULL, 'source', $item_id);
        if ($incoming_tags !== []) {
          $current_tags = $this->decodeItemRegistryTags($existing['tags'] ?? NULL, 'campaign', $item_id);
          $tag_operations = $overlay->additiveDiff(['tags' => $current_tags], ['tags' => $incoming_tags]);
          if ($tag_operations !== []) {
            $fields['tags'] = json_encode(
              $overlay->apply(['tags' => $current_tags], $tag_operations)['tags'],
              JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );
          }
        }
        if ($fields !== []) {
          $this->database->update('dc_campaign_content_registry')
            ->fields($fields + ['updated' => time()])
            ->condition('id', (int) $existing['id'])
            ->execute();
        }
        continue;
      }
      $this->database->insert('dc_campaign_content_registry')->fields([
        'campaign_id' => $campaign_id,
        'content_type' => 'item',
        'content_id' => $item_id,
        'source_content_id' => $item_id,
        'source_version' => $version,
        'name' => $source['name'],
        'level' => $source['level'],
        'rarity' => $source['rarity'],
        'tags' => $source['tags'],
        'schema_data' => $source['schema_data'],
        'created' => time(),
        'updated' => time(),
      ])->execute();
    }
  }

  /**
   * Decodes the nullable registry tag list without discarding invalid data.
   */
  private function decodeItemRegistryTags(?string $encoded, string $scope, string $item_id): array {
    if ($encoded === NULL) {
      return [];
    }
    try {
      $tags = json_decode($encoded, FALSE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new \UnexpectedValueException('storyline_item_tags_invalid:' . $scope . ':' . $item_id, 0, $exception);
    }
    if (!is_array($tags) || !array_is_list($tags) || array_filter($tags, static fn($tag): bool => !is_string($tag)) !== []) {
      throw new \UnexpectedValueException('storyline_item_tags_invalid:' . $scope . ':' . $item_id);
    }
    return $tags;
  }

  private function loadCampaignSnapshot(int $campaign_id): array {
    $dungeons = $this->indexRows(
      $this->database->select('dc_campaign_dungeons', 'd')
        ->fields('d', ['dungeon_id', 'source_dungeon_id', 'dungeon_data', 'updated'])
        ->condition('campaign_id', $campaign_id)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC) ?: [],
      'dungeon_id'
    );
    $rooms = $this->indexRows(
      $this->database->select('dc_campaign_rooms', 'r')
        ->fields('r', ['room_id', 'name', 'source_room_id', 'environment_tags', 'layout_data', 'updated'])
        ->condition('campaign_id', $campaign_id)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC) ?: [],
      'room_id'
    );
    $actors = $this->indexRows(
      $this->database->select('dc_campaign_characters', 'a')
        ->fields('a', ['instance_id', 'type', 'state_data', 'updated'])
        ->condition('campaign_id', $campaign_id)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC) ?: [],
      'instance_id'
    );
    $items = $this->indexRows(
      $this->database->select('dc_campaign_content_registry', 'i')
        ->fields('i', ['content_id', 'source_content_id', 'source_version', 'updated'])
        ->condition('campaign_id', $campaign_id)
        ->condition('content_type', 'item')
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC) ?: [],
      'content_id'
    );
    $storyline_rows = $this->database->select('dc_campaign_storylines', 's')
      ->fields('s', ['storyline_id', 'template_id', 'contract_hash', 'updated_at', 'is_primary'])
      ->condition('campaign_id', $campaign_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    $primary = NULL;
    foreach ($storyline_rows as $row) {
      if ((int) ($row['is_primary'] ?? 0) === 1) {
        $primary = (string) $row['storyline_id'];
        break;
      }
    }

    $connections = $this->database->select('dc_campaign_connections', 'c')
      ->fields('c', [
        'connection_id',
        'dungeon_id',
        'to_dungeon_id',
        'from_room_id',
        'to_room_id',
        'from_hex_q',
        'from_hex_r',
        'to_hex_q',
        'to_hex_r',
        'updated',
      ])
      ->condition('campaign_id', $campaign_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    $room_dungeons = [];
    foreach ($dungeons as $dungeon) {
      $payload = json_decode((string) ($dungeon['dungeon_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      foreach ((array) ($payload['rooms'] ?? []) as $room) {
        if (!is_array($room)) {
          continue;
        }
        $room_id = trim((string) ($room['room_id'] ?? $room['placement_id'] ?? ''));
        if ($room_id !== '') {
          $room_dungeons[$room_id] = (string) $dungeon['dungeon_id'];
        }
      }
    }

    $protected_rows = [];
    foreach ([
      'dc_campaign_characters' => 'id',
      'dc_campaign_relationships' => 'id',
      'dc_campaign_subject_registry' => 'id',
      'dc_campaign_quests' => 'id',
      'dc_campaign_quest_progress' => 'id',
      'dc_stance_state' => 'id',
      'dc_campaign_item_instances' => 'id',
      'dc_actor_received_information' => 'event_id',
    ] as $table => $key) {
      $protected_rows[$table] = $this->database->select($table, 't')
        ->fields('t')
        ->condition('campaign_id', $campaign_id)
        ->orderBy($key)
        ->execute()
        ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }

    return [
      'dungeons' => $dungeons,
      'rooms' => $rooms,
      'actors' => $actors,
      'items' => $items,
      'connections' => $connections,
      'room_dungeons' => $room_dungeons,
      'primary_storyline' => $primary,
      'version_source' => [
        'dungeons' => array_values($dungeons),
        'rooms' => array_values($rooms),
        'actors' => array_values($actors),
        'items' => array_values($items),
        'storylines' => $storyline_rows,
        'connections' => $connections,
        'protected_rows' => $protected_rows,
      ],
    ];
  }

  /**
   * @return array<string, string>
   */
  private function collectRoomMappings(array $operations): array {
    $mappings = [];
    foreach ($operations as $operation) {
      if (!is_array($operation)) {
        continue;
      }
      foreach ((array) ($operation['room_mappings'] ?? []) as $source_room_id => $runtime_room_id) {
        $source_room_id = trim((string) $source_room_id);
        $runtime_room_id = trim((string) $runtime_room_id);
        if ($source_room_id !== '' && $runtime_room_id !== '') {
          $mappings[$source_room_id] = $runtime_room_id;
        }
      }
    }
    return $mappings;
  }

  private function runtimeDungeonIdForSource(array $operations, string $source_dungeon_id): string {
    foreach ($operations as $operation) {
      if (
        is_array($operation)
        && (string) ($operation['source_id'] ?? '') === $source_dungeon_id
        && in_array(
          (string) ($operation['operation'] ?? ''),
          ['instantiate_published_dungeon', 'reuse_published_dungeon'],
          TRUE
        )
      ) {
        return trim((string) ($operation['runtime_dungeon_id'] ?? ''));
      }
    }
    return '';
  }

  private function gatewayConnectionId(int $campaign_id, string $template_id, string $source_dungeon_id): string {
    return 'storyline-gateway::' . $campaign_id . '::' . substr(hash('sha256', $template_id . ':' . $source_dungeon_id), 0, 24);
  }

  private function normalizeTravelDistance(mixed $value): ?int {
    if (!is_numeric($value)) {
      return NULL;
    }
    $distance = (int) $value;
    return $distance > 0 ? $distance : NULL;
  }

  /**
   * Resolve the unique road connector room authored for each setting.
   *
   * @param array<string, mixed> $manifest
   * @param array<int, array<string, mixed>> $findings
   *
   * @return array<string, string>
   */
  private function roadConnectorRoomsByDungeon(array $manifest, array &$findings): array {
    $rooms_by_dungeon = [];
    foreach ((array) ($manifest['rooms'] ?? []) as $room) {
      if (!is_array($room) || (string) ($room['room_role'] ?? '') !== 'road-connector') {
        continue;
      }
      $dungeon_id = trim((string) ($room['dungeon_id'] ?? ''));
      $room_id = trim((string) ($room['room_id'] ?? ''));
      if ($dungeon_id !== '' && $room_id !== '') {
        $rooms_by_dungeon[$dungeon_id][$room_id] = TRUE;
      }
    }

    $resolved = [];
    foreach ($rooms_by_dungeon as $dungeon_id => $room_ids) {
      if (count($room_ids) !== 1) {
        $findings[] = $this->finding(
          'campaign_setting_road_connector_ambiguous',
          'error',
          'blocking_conflict',
          'campaign_setting',
          $dungeon_id,
          'Each separate setting may define at most one road connector room.',
          [],
          ['room_ids' => array_keys($room_ids)]
        );
        continue;
      }
      $resolved[$dungeon_id] = (string) array_key_first($room_ids);
    }
    return $resolved;
  }

  /**
   * @param array<int, array<string, mixed>> $gateway_options
   */
  private function defaultGatewayRoomId(array $gateway_options): string {
    $defaults = array_values(array_filter(
      $gateway_options,
      static fn(array $option): bool => !empty($option['is_default'])
    ));
    if (count($defaults) === 1) {
      return (string) $defaults[0]['room_id'];
    }
    $eligible = array_values(array_filter(
      $gateway_options,
      static fn(array $option): bool => !empty($option['is_gateway'])
    ));
    return count($eligible) === 1 ? (string) $eligible[0]['room_id'] : '';
  }

  /**
   * @param array<int, array<string, mixed>> $gateway_options
   */
  private function gatewayOption(array $gateway_options, string $room_id): ?array {
    foreach ($gateway_options as $option) {
      if ((string) ($option['room_id'] ?? '') === $room_id) {
        return $option;
      }
    }
    return NULL;
  }

  private function defaultGatewayPortId(array $gateway): string {
    $ports = is_array($gateway['ports'] ?? NULL) ? $gateway['ports'] : [];
    $recommended = array_values(array_filter(
      $ports,
      static fn(array $port): bool => !empty($port['recommended'])
    ));
    if (!empty($gateway['is_default']) && count($recommended) === 1) {
      return (string) $recommended[0]['port_id'];
    }
    return count($ports) === 1 ? (string) $ports[0]['port_id'] : '';
  }

  private function gatewayPortExists(array $gateway, string $port_id): bool {
    if ($port_id === '') {
      return FALSE;
    }
    foreach ((array) ($gateway['ports'] ?? []) as $port) {
      if ((string) ($port['port_id'] ?? '') === $port_id) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * @param array<string, bool> $storyline_source_rooms
   *
   * @return array<int, array<string, mixed>>
   */
  private function buildCampaignGatewayOptions(array $snapshot, array $storyline_source_rooms): array {
    $options = [];
    foreach ($snapshot['rooms'] as $room) {
      $room_id = trim((string) ($room['room_id'] ?? ''));
      $source_room_id = trim((string) ($room['source_room_id'] ?? ''));
      if (
        $room_id === ''
        || isset($storyline_source_rooms[$room_id])
        || ($source_room_id !== '' && isset($storyline_source_rooms[$source_room_id]))
      ) {
        continue;
      }
      $dungeon_id = trim((string) ($snapshot['room_dungeons'][$room_id] ?? ''));
      if ($dungeon_id === '') {
        continue;
      }
      $layout = json_decode((string) ($room['layout_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($layout)) {
        throw new \RuntimeException(sprintf(
          'Campaign gateway contract violation: room %s layout_data must decode to an object.',
          $room_id
        ));
      }
      $gateway = is_array($layout['metadata']['gateway'] ?? NULL)
        ? $layout['metadata']['gateway']
        : [];
      $roles = array_values(array_unique(array_filter(array_map(
        static fn($role): string => strtolower(trim((string) $role)),
        is_array($gateway['roles'] ?? NULL) ? $gateway['roles'] : []
      ))));
      $options[] = [
        'room_id' => $room_id,
        'name' => (string) ($room['name'] ?? $room_id),
        'dungeon_id' => $dungeon_id,
        'source_room_id' => $source_room_id,
        'is_gateway' => $roles !== [],
        'is_default' => !empty($gateway['default']),
        'roles' => $roles,
        'ports' => $this->resolveAvailableGatewayPorts($room, $snapshot['connections']),
      ];
    }
    usort($options, static function (array $left, array $right): int {
      $default_order = (int) !empty($right['is_default']) <=> (int) !empty($left['is_default']);
      return $default_order !== 0
        ? $default_order
        : strcasecmp((string) $left['name'], (string) $right['name']);
    });
    return $options;
  }

  /**
   * @return array<int, array<string, mixed>>
   */
  private function resolveAvailableGatewayPorts(array $room, array $connections): array {
    $room_id = trim((string) ($room['room_id'] ?? ''));
    $layout = json_decode((string) ($room['layout_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($layout)) {
      throw new \RuntimeException(sprintf(
        'Campaign gateway contract violation: room %s layout_data must decode to an object.',
        $room_id
      ));
    }
    $hexes = [];
    foreach ((array) ($layout['hexes'] ?? []) as $hex) {
      if (!is_array($hex) || !is_numeric($hex['q'] ?? NULL) || !is_numeric($hex['r'] ?? NULL)) {
        continue;
      }
      $q = (int) $hex['q'];
      $r = (int) $hex['r'];
      $hexes[$q . ':' . $r] = [
        'q' => $q,
        'r' => $r,
        'h3_index_res14' => strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''))),
      ];
    }
    $used = [];
    foreach ($connections as $connection) {
      if ((string) ($connection['from_room_id'] ?? '') === $room_id) {
        $used[(int) $connection['from_hex_q'] . ':' . (int) $connection['from_hex_r']] = TRUE;
      }
      if ((string) ($connection['to_room_id'] ?? '') === $room_id) {
        $used[(int) $connection['to_hex_q'] . ':' . (int) $connection['to_hex_r']] = TRUE;
      }
    }

    $ports = [];
    foreach (array_values((array) ($layout['exit_points'] ?? [])) as $index => $exit) {
      if (!is_array($exit) || !is_numeric($exit['q'] ?? NULL) || !is_numeric($exit['r'] ?? NULL)) {
        continue;
      }
      $key = (int) $exit['q'] . ':' . (int) $exit['r'];
      if (
        isset($used[$key])
        || trim((string) ($exit['target_room_id'] ?? '')) !== ''
        || trim((string) ($exit['connection_id'] ?? '')) !== ''
        || empty($hexes[$key]['h3_index_res14'])
      ) {
        continue;
      }
      $ports[] = [
        'port_id' => 'exit:' . $index,
        'label' => trim((string) ($exit['label'] ?? '')) ?: sprintf('Exit at %s', $key),
        'q' => $hexes[$key]['q'],
        'r' => $hexes[$key]['r'],
        'h3_index_res14' => $hexes[$key]['h3_index_res14'],
        'generated' => FALSE,
        'recommended' => FALSE,
      ];
    }

    $boundary = [];
    $directions = [[1, 0], [1, -1], [0, -1], [-1, 0], [-1, 1], [0, 1]];
    $reserved = $used;
    foreach ((array) ($layout['exit_points'] ?? []) as $exit) {
      if (is_array($exit) && is_numeric($exit['q'] ?? NULL) && is_numeric($exit['r'] ?? NULL)) {
        $reserved[(int) $exit['q'] . ':' . (int) $exit['r']] = TRUE;
      }
    }
    foreach ($hexes as $key => $hex) {
      if (isset($reserved[$key]) || $hex['h3_index_res14'] === '') {
        continue;
      }
      foreach ($directions as [$dq, $dr]) {
        if (!isset($hexes[($hex['q'] + $dq) . ':' . ($hex['r'] + $dr)])) {
          $boundary[$key] = $hex;
          break;
        }
      }
    }
    if ($boundary === []) {
      return $ports;
    }
    ksort($boundary, SORT_NATURAL);
    $hex = end($boundary);
    $key = $hex['q'] . ':' . $hex['r'];
    $ports[] = [
      'port_id' => 'boundary:' . $key,
      'label' => sprintf('New campaign gateway at %s', $key),
      'q' => $hex['q'],
      'r' => $hex['r'],
      'h3_index_res14' => $hex['h3_index_res14'],
      'generated' => TRUE,
      'recommended' => TRUE,
    ];
    return $ports;
  }

  /**
   * @return array{hex:array{q:int,r:int},h3_index_res14:string,generated:bool,label:string}
   */
  private function loadCampaignRoomGatewayEndpoint(
    int $campaign_id,
    string $room_id,
    string $port_id,
    bool $prefer_entry,
  ): array {
    $row = $this->database->select('dc_campaign_rooms', 'r')
      ->fields('r', ['layout_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      throw new \RuntimeException(sprintf('Campaign gateway room %s no longer exists.', $room_id));
    }
    $layout = json_decode((string) $row['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($layout)) {
      throw new \RuntimeException(sprintf('Campaign gateway room %s layout is invalid.', $room_id));
    }
    $point = NULL;
    $generated = str_starts_with($port_id, 'boundary:');
    if ($prefer_entry) {
      foreach ((array) ($layout['entry_points'] ?? []) as $entry) {
        if (is_array($entry) && !empty($entry['is_default'])) {
          $point = $entry;
          break;
        }
      }
      $point ??= is_array(($layout['entry_points'] ?? [])[0] ?? NULL)
        ? $layout['entry_points'][0]
        : NULL;
    }
    elseif (preg_match('/^exit:(\d+)$/', $port_id, $matches) === 1) {
      $candidate = ($layout['exit_points'] ?? [])[(int) $matches[1]] ?? NULL;
      $point = is_array($candidate) ? $candidate : NULL;
    }
    elseif (preg_match('/^boundary:(-?\d+):(-?\d+)$/', $port_id, $matches) === 1) {
      $point = ['q' => (int) $matches[1], 'r' => (int) $matches[2]];
    }
    if (!is_array($point) || !is_numeric($point['q'] ?? NULL) || !is_numeric($point['r'] ?? NULL)) {
      throw new \RuntimeException(sprintf(
        'Campaign gateway room %s has no endpoint coordinate for %s.',
        $room_id,
        $prefer_entry ? 'its authored entry point' : $port_id
      ));
    }
    $q = (int) $point['q'];
    $r = (int) $point['r'];
    $h3 = '';
    foreach ((array) ($layout['hexes'] ?? []) as $hex) {
      if (
        is_array($hex)
        && (int) ($hex['q'] ?? PHP_INT_MIN) === $q
        && (int) ($hex['r'] ?? PHP_INT_MIN) === $r
      ) {
        $h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? '')));
        break;
      }
    }
    if ($h3 === '') {
      throw new \RuntimeException(sprintf(
        'Campaign gateway room %s endpoint (%d,%d) has no H3 authority.',
        $room_id,
        $q,
        $r
      ));
    }
    return [
      'hex' => ['q' => $q, 'r' => $r],
      'h3_index_res14' => $h3,
      'generated' => $generated,
      'label' => trim((string) ($point['label'] ?? '')),
    ];
  }

  private function applyCampaignGatewayOverlay(
    int $campaign_id,
    string $room_id,
    array $endpoint,
    string $target_room_id,
    string $connection_id,
  ): void {
    $row = $this->database->select('dc_campaign_rooms', 'r')
      ->fields('r', ['layout_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      throw new \RuntimeException(sprintf('Campaign gateway overlay room %s no longer exists.', $room_id));
    }
    $layout = json_decode((string) $row['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($layout)) {
      throw new \RuntimeException(sprintf('Campaign gateway overlay room %s layout is invalid.', $room_id));
    }
    $layout['metadata'] = is_array($layout['metadata'] ?? NULL) ? $layout['metadata'] : [];
    $gateway = is_array($layout['metadata']['gateway'] ?? NULL) ? $layout['metadata']['gateway'] : [];
    $roles = is_array($gateway['roles'] ?? NULL) ? $gateway['roles'] : [];
    $roles[] = 'storyline';
    $gateway['roles'] = array_values(array_unique(array_filter(array_map('strval', $roles))));
    $layout['metadata']['gateway'] = $gateway;
    $layout['exit_points'] = is_array($layout['exit_points'] ?? NULL) ? $layout['exit_points'] : [];
    $matched = FALSE;
    foreach ($layout['exit_points'] as &$exit) {
      if (
        is_array($exit)
        && (int) ($exit['q'] ?? PHP_INT_MIN) === (int) $endpoint['hex']['q']
        && (int) ($exit['r'] ?? PHP_INT_MIN) === (int) $endpoint['hex']['r']
      ) {
        $exit['target_room_id'] = $target_room_id;
        $exit['connection_id'] = $connection_id;
        $exit['label'] = trim((string) ($exit['label'] ?? '')) ?: 'Storyline gateway';
        $matched = TRUE;
        break;
      }
    }
    unset($exit);
    if (!$matched) {
      $layout['exit_points'][] = [
        'q' => (int) $endpoint['hex']['q'],
        'r' => (int) $endpoint['hex']['r'],
        'label' => 'Storyline gateway',
        'kind' => 'archway',
        'direction' => 'bidirectional',
        'default_state' => 'open',
        'target_room_id' => $target_room_id,
        'connection_id' => $connection_id,
      ];
    }
    $this->database->update('dc_campaign_rooms')
      ->fields([
        'layout_data' => json_encode($layout, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        'updated' => time(),
      ])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_id)
      ->execute();
  }

  /**
   * @return array<string, mixed>|null
   */
  private function loadCurrentPublishedDungeon(string $dungeon_id): ?array {
    $identity = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['published_version_id', 'publication_status'])
      ->condition('dungeon_id', $dungeon_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    $version_id = is_array($identity) ? trim((string) ($identity['published_version_id'] ?? '')) : '';
    if ($version_id === '' || (string) ($identity['publication_status'] ?? '') !== 'published') {
      return NULL;
    }
    return $this->canonicalContentResolver->resolvePublishedDungeonSource([
      'dungeon_id' => $dungeon_id,
    ]);
  }

  private function validatePublishedDungeonProjection(array $published, array &$findings): void {
    $projection = new CanonicalRoomProjectionService($this->database);
    foreach ((array) ($published['aggregate']['room_placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $placement_id = trim((string) ($placement['placement_id'] ?? ''));
      $room_version = $published['room_versions_by_placement'][$placement_id] ?? NULL;
      if (!is_array($room_version) || !is_array($room_version['room'] ?? NULL)) {
        $findings[] = $this->finding(
          'campaign_source_room_version_not_found',
          'error',
          'blocking_conflict',
          'room',
          $placement_id,
          'The published dungeon room version could not be resolved.'
        );
        continue;
      }
      try {
        $projection->buildRuntimeRoom([
          'room_id' => (string) ($placement['room_id'] ?? ''),
          'room_version_id' => (string) ($placement['version_id'] ?? ''),
          'room_payload' => $room_version['room'],
          'row' => $room_version['row'],
        ], [
          'runtime_room_id' => $placement_id,
          'placement' => $placement,
          'source_kind' => 'published_dungeon',
        ]);
      }
      catch (RuntimeGenerationException $exception) {
        foreach ($exception->getFindings() as $projection_finding) {
          $findings[] = $this->finding(
            (string) ($projection_finding['code'] ?? $exception->getMessage()),
            'error',
            'blocking_conflict',
            'room',
            $placement_id,
            (string) ($projection_finding['message'] ?? $exception->getMessage()),
            [],
            ['required_authority' => 'RoomEditorService']
          );
        }
        if ($exception->getFindings() === []) {
          throw $exception;
        }
      }
    }
  }

  /**
   * @return array<string, mixed>|null
   */
  private function loadPublishedRoom(string $room_id): ?array {
    $identity = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['published_version_id', 'publication_status'])
      ->condition('room_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    $version_id = is_array($identity) ? trim((string) ($identity['published_version_id'] ?? '')) : '';
    if ($version_id === '' || (string) ($identity['publication_status'] ?? '') !== 'published') {
      return NULL;
    }
    $row = $this->database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['version_id', 'version', 'payload_hash'])
      ->condition('version_id', $version_id)
      ->condition('room_id', $room_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    return is_array($row) ? $row : NULL;
  }

  private function campaignRoomSourceVersion(array $room): string {
    $layout = json_decode((string) ($room['layout_data'] ?? '{}'), TRUE);
    return is_array($layout)
      ? trim((string) ($layout['metadata']['campaign_source']['room_version_id'] ?? ''))
      : '';
  }

  /**
   * @param array<int, array<string, mixed>> $rows
   *
   * @return array<string, array<string, mixed>>
   */
  private function indexRows(array $rows, string $key): array {
    $indexed = [];
    foreach ($rows as $row) {
      $id = trim((string) ($row[$key] ?? ''));
      if ($id !== '') {
        $indexed[$id] = $row;
      }
    }
    ksort($indexed, SORT_NATURAL | SORT_FLAG_CASE);
    return $indexed;
  }

  /**
   * @param array<int, string> $options
   * @param array<string, mixed> $evidence
   *
   * @return array<string, mixed>
   */
  private function finding(
    string $code,
    string $severity,
    string $classification,
    string $asset_type,
    string $asset_id,
    string $message,
    array $options = [],
    array $evidence = [],
  ): array {
    return [
      'code' => $code,
      'severity' => $severity,
      'classification' => $classification,
      'asset_type' => $asset_type,
      'asset_id' => $asset_id,
      'message' => $message,
      'options' => $options,
      'evidence' => $evidence,
    ];
  }

  private function hashValue(array $value): string {
    $normalized = $this->normalizeForHash($value);
    $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
      throw new \RuntimeException('Storyline attachment plan could not be encoded.');
    }
    return hash('sha256', $encoded);
  }

  private function normalizeForHash(mixed $value): mixed {
    if (!is_array($value)) {
      return $value;
    }
    if (!array_is_list($value)) {
      ksort($value, SORT_STRING);
    }
    foreach ($value as $key => $item) {
      $value[$key] = $this->normalizeForHash($item);
    }
    return $value;
  }

}
