<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\ActiveEffectStoreService;
use Drupal\dungeoncrawler_content\Service\Actor\CanonicalActorVersionStorage;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\ActorDocumentConverter;
use Drupal\dungeoncrawler_content\Service\ActorCatalogService;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\CampaignStateService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\ImpactContractService;
use Drupal\dungeoncrawler_content\Service\NpcSheetGenerationService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\Validation\ActorDocumentValidator;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class StorylineActorContinuityTest extends UnitTestCase {

  #[DataProvider('actorTypes')]
  public function testStorylineAddsMissingActorDetailsThroughRevisionAuthority(string $type): void {
    $db = $this->database();
    $db->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => $type, 'lifecycle_state' => 'canonical_template', 'status' => 1,
      'character_data' => '{"canonical_actor_version":"1.0.0","backstory":"Incoming","fears":"Deep water","personality":"Observant","description":"Incoming","title":"Pathfinder","motivations":"Protect the harbor","additional_attributes":{"source_fact":"Canonical","trusted_by":["sailors"],"priority":"Character"}}',
      'state_data' => '{"additional_attributes":{"priority":"State","trusted_by":["scouts"]}}',
      'default_character_data' => '{"appearance":"Incoming appearance","concept":"Source default concept","additional_attributes":{"source_default":true,"priority":"Default","trusted_by":["farmers","scouts"]}}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'uid' => 1, 'campaign_id' => 4,
      'source_character_id' => 17, 'instance_id' => $type === 'pc' ? 'pc-4-17' : 'npc_guide',
      'name' => 'Campaign Guide', 'type' => $type, 'lifecycle_state' => $type === 'pc' ? 'campaign_runtime' : 'campaign_npc', 'status' => 1,
      'version' => 3, 'hp_current' => 0, 'hp_max' => 10,
      'character_data' => '{"backstory":"Campaign history","description":"","inventory":["key"],"metadata":{},"weight":1.0,"additional_attributes":{"source_fact":"Campaign"}}',
      'state_data' => $type === 'pc'
        ? '{"stats":{"currentHp":0},"dead":true}'
        : '{"content_id":"guide","stats":{"currentHp":0},"dead":true}',
      'default_character_data' => '{"appearance":"Campaign appearance"}',
    ])->execute();
    $transaction = $db->startTransaction();
    (new CanonicalActorVersionStorage($db))->record($db->select('dc_campaign_characters', 'c')
      ->fields('c')->condition('id', 17)->execute()->fetchAssoc());
    unset($transaction);
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturnCallback(static fn(int $campaign, int $uid): bool => $campaign === 4 && $uid === 9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_command_processor', $processor);
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    try {
      $storyline = $this->storyline('guide', 'Story');
      $storyline['storyline_data']['contacts'][0]['relationship_state']['storyline_attributes'] = [
        'fears' => 'Storms',
        'bonds' => 'The harbor',
        'backstory' => 'Story history',
        'story_fact' => 'Knows the harbor',
        'trusted_by' => ['sailors', 'merchants'],
        'has_key' => TRUE,
        'favored_number' => 3,
        'unknown_fact' => NULL,
      ];
      $storyline['storyline_data']['metadata'] = [
        'actor_capture_contract' => 'published-v1',
        'actor_source_captures' => [['actor_id' => 'guide', 'version' => '1.0.0']],
      ];
      $realization = new StorylineRealizationService($db);
      $transaction = $db->startTransaction();
      $this->assertSame(['guide'], $realization->realizeStorylineNpcs(4, $storyline, [], [], NULL, $principal));
      $mapping = ['guide' => ['action' => 'map', 'runtime_instance_id' => $type === 'pc' ? 'pc-4-17' : 'npc_guide']];
      $this->assertSame(['guide'], $realization->realizeStorylineNpcs(4, $storyline, $mapping, [], NULL, $principal));
      unset($transaction);
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
    $after = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $this->assertSame($before['state_data'], $after['state_data']);
    $this->assertSame($type, $after['type']);
    $this->assertSame(0, (int) $after['hp_current']);
    $this->assertSame(4, (int) $after['version']);
    $this->assertSame(100, (int) $after['updated']);
    $data = json_decode($after['character_data'], FALSE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('Campaign history', $data->backstory);
    $this->assertSame('', $data->description);
    $this->assertSame('Storms', $data->fears);
    $this->assertSame('The harbor', $data->bonds);
    $this->assertObjectNotHasProperty('story_fact', $data);
    $this->assertSame('Knows the harbor', $data->additional_attributes->story_fact);
    $this->assertSame(['scouts', 'sailors', 'farmers', 'merchants'], $data->additional_attributes->trusted_by);
    $this->assertSame('Campaign', $data->additional_attributes->source_fact);
    $this->assertTrue($data->additional_attributes->source_default);
    $this->assertSame('State', $data->additional_attributes->priority);
    $this->assertTrue($data->additional_attributes->has_key);
    $this->assertSame(3, $data->additional_attributes->favored_number);
    $this->assertNull($data->additional_attributes->unknown_fact);
    $this->assertSame('Observant', $data->personality);
    $this->assertSame('Pathfinder', $data->title);
    $this->assertSame('Protect the harbor', $data->motivations);
    $this->assertSame('Source default concept', $data->concept);
    $this->assertObjectNotHasProperty('appearance', $data);
    $this->assertSame(['key'], $data->inventory);
    $this->assertInstanceOf(\stdClass::class, $data->metadata);
    $this->assertSame(1.0, $data->weight);
    $history = $db->select('dc_actor_revisions', 'r')->fields('r')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $history);
    $this->assertSame('actor.storyline.add', $history[0]['command_type']);
    $this->assertSame(9, (int) $history[0]['principal_uid']);
  }

  public static function actorTypes(): array {
    return [['npc'], ['pc']];
  }

  #[DataProvider('actorTypes')]
  public function testCampaignActorCreationUsesSourceOwnerAndRollsBackWithCaller(string $type): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'uid' => 8, 'campaign_id' => 0,
      'instance_id' => 'guide', 'name' => 'Guide', 'type' => $type,
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $fields = [
      'campaign_id' => 4, 'instance_id' => 'guide-instance', 'source_character_id' => 17,
      'type' => $type, 'name' => 'Guide',
      'lifecycle_state' => $type === 'pc' ? 'campaign_runtime' : 'campaign_npc',
      'character_data' => '{"name":"Guide"}', 'state_data' => '{}',
    ];
    $transaction = $db->startTransaction();
    $receipt = $processor->createPrepared('actor.campaign.instantiate', $fields, $principal);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', $receipt['actor_row_id'])->execute()->fetchAssoc();
    $this->assertSame($type, $row['type']);
    $this->assertSame(8, (int) $row['uid']);
    $this->assertSame(17, (int) $row['character_id']);
    $this->assertSame(17, (int) $row['source_character_id']);
    $this->assertSame(0, (int) $row['version']);
    $this->assertSame(1, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    try {
      $processor->createPrepared('actor.campaign.instantiate', $fields, $principal);
      $this->fail('A duplicate campaign instance must fail.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('actor_campaign_instance_exists:guide-instance', $exception->getMessage());
    }
    $transaction->rollBack();
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  public function testCampaignActorCreationRequiresCampaignAuthorization(): void {
    $db = $this->database();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(FALSE);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $transaction = $db->startTransaction();
    try {
      $processor->createPrepared('actor.campaign.instantiate', [
        'campaign_id' => 4, 'instance_id' => 'guide', 'type' => 'npc', 'name' => 'Guide',
      ], $principal);
      $this->fail('An unauthorized campaign actor must not be created.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $transaction->rollBack();
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->countQuery()->execute()->fetchField());
  }

  public function testNewActorReceivesContactAttributesThroughActorAuthority(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'character_data' => '{"additional_attributes":{"fact":"Canonical"}}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $permitted = TRUE;
    $authorization->method('canManageCampaign')->willReturnCallback(static function () use (&$permitted): bool {
      return $permitted;
    });
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_command_processor', $this->storylineDetailsProcessor($db, $authorization));
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    try {
      $storyline = $this->storyline('guide', 'Guide');
      $storyline['storyline_data']['contacts'][0]['relationship_state']['storyline_attributes'] = [
        'fact' => 'Story', 'clues' => ['river'], 'fears' => 'Storms',
      ];
      $service = new StorylineRealizationService($db);
      $transaction = $db->startTransaction();
      $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $storyline, [], [], NULL, $principal));
      $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $storyline, [], [], NULL, $principal));
      $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('campaign_id', 4)->execute()->fetchAssoc();
      $character = json_decode($row['character_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame(['fact' => 'Canonical', 'clues' => ['river']], $character['additional_attributes']);
      $this->assertSame('Storms', $character['fears']);
      $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_revisions}')->fetchField());
      $transaction->rollBack();
      unset($transaction);
      $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 4')->fetchField());
      $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_revisions}')->fetchField());
      $permitted = FALSE;
      $transaction = $db->startTransaction();
      try {
        $service->realizeStorylineNpcs(4, $storyline, [], [], NULL, $principal);
        $this->fail('Unauthorized additions must fail.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('actor_not_found', $exception->getMessage());
        $transaction->rollBack();
      }
      unset($transaction);
      $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_characters} WHERE campaign_id = 4')->fetchField());
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testMalformedSourceAttributeMapDoesNotChangeReusedActor(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'character_data' => '{"additional_attributes":[]}',
      'state_data' => '{}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'character_data' => '{}',
      'state_data' => '{"content_id":"guide"}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $transaction = $db->startTransaction();
    try {
      (new StorylineRealizationService($db))->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'), [], [], NULL, $principal);
      $this->fail('Malformed source attributes must fail before changing the campaign actor.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_attributes_invalid:guide', $exception->getMessage());
    }
    $transaction->rollBack();
    unset($transaction);
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc());
  }

  public function testStorylineAttributesPreserveCurrentValuesAndAppendNewListEntries(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'uid' => 1, 'campaign_id' => 4,
      'instance_id' => 'npc_guide', 'name' => 'Guide', 'type' => 'npc',
      'lifecycle_state' => 'campaign_npc', 'status' => 1, 'version' => 3,
      'character_data' => '{"age":"Old","additional_attributes":{"fact":"Campaign","tags":["old"]}}',
      'default_character_data' => '{"additional_attributes":{"inherited":"Original","unchanged":false}}',
      'state_data' => '{"additional_attributes":{"fact":"Current","tags":["current"],"unknown":null},"hp":0}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $attributes = [
      'fact' => 'Story',
      'tags' => ['current', 'new'],
      'unknown' => 'Now known',
      'inherited' => 'Replacement',
      'age' => 42,
      '0' => 'numeric key',
    ];
    $transaction = $db->startTransaction();
    $processor->addStorylineDetails(4, 'played-actor', [], $principal, $attributes);
    $processor->addStorylineDetails(4, 'played-actor', [], $principal, $attributes);
    unset($transaction);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $character = json_decode($row['character_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $state = json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
    $expected = [
      'inherited' => 'Original', 'unchanged' => FALSE, 'fact' => 'Current',
      'tags' => ['current', 'new'], 'unknown' => NULL, '0' => 'numeric key',
    ];
    $character_expected = $expected;
    $character_expected['fact'] = 'Campaign';
    $character_expected['tags'] = ['old', 'current', 'new'];
    $this->assertSame($character_expected, $character['additional_attributes']);
    $this->assertSame($expected, $state['additional_attributes']);
    $this->assertSame(0, $state['hp']);
    $this->assertSame('Old', $character['age']);
    $this->assertSame(4, (int) $row['version']);
    $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_revisions}')->fetchField());

    $service = new class(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    ) extends CharacterStateService {
      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }

      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };
    $runtime = $service->getState('40', 4);
    $this->assertSame($expected, $runtime['additional_attributes']);
    $runtime['additional_attributes']['fact'] = 'Stale replacement';
    unset($runtime['additional_attributes']['tags']);
    $saved = $service->setState('40', $runtime, NULL, 4);
    $this->assertSame($expected, $saved['additional_attributes']);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $this->assertInstanceOf(\stdClass::class, json_decode($row['state_data'], FALSE, 512, JSON_THROW_ON_ERROR)->additional_attributes);

    $db->update('dc_campaign_characters')->fields([
      'character_data' => '{"additional_attributes":{"character_only":"C","shared":["old"]}}',
      'state_data' => '{"additional_attributes":{"state_only":"S","shared":["new"]}}',
    ])->condition('id', 40)->execute();
    $service->setState('40', $runtime, NULL, 4);
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $this->assertSame(
      ['character_only' => 'C', 'shared' => ['new'], 'state_only' => 'S'],
      json_decode($row['state_data'], TRUE, 512, JSON_THROW_ON_ERROR)['additional_attributes']
    );
    $db->update('dc_campaign_characters')->fields(['state_data' => '{"additional_attributes":{}}'])
      ->condition('id', 40)->execute();
    $this->assertSame('C', $service->getState('40', 4)['additional_attributes']['character_only']);

    foreach ([
      ['state_data' => '{"additional_attributes":null}', 'character_data' => '{}'],
      ['state_data' => '{"additional_attributes":[]}', 'character_data' => '{}'],
      ['state_data' => '{"additional_attributes":{}}', 'character_data' => '{"additional_attributes":null}'],
      ['state_data' => '{"additional_attributes":{"fact":{"nested":true}}}', 'character_data' => '{}'],
      ['state_data' => '{}', 'character_data' => '{"additional_attributes":{"tags":[]}}'],
    ] as $invalid) {
      $db->update('dc_campaign_characters')->fields($invalid)->condition('id', 40)->execute();
      try {
        $service->setState('40', $runtime, NULL, 4);
        $this->fail('Invalid stored storyline attributes must not be overwritten.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_actor_attributes_storage_invalid', $exception->getMessage());
      }
      try {
        $processor->addStorylineDetails(4, 'played-actor', [], $principal);
        $this->fail('Invalid stored storyline attributes must not be accepted as a no-op.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_actor_attributes_storage_invalid', $exception->getMessage());
      }
      $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
      $this->assertSame($invalid['state_data'], $row['state_data']);
      $this->assertSame($invalid['character_data'], $row['character_data']);
    }
  }

  public function testStorylineAttributesRejectNestedObjectsWithoutWriting(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'campaign_id' => 4,
      'instance_id' => 'npc_guide', 'name' => 'Guide', 'type' => 'npc',
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    try {
      $processor->addStorylineDetails(4, 'played-actor', [], $principal, ['nested' => ['a' => 'value']]);
      $this->fail('Nested attributes must not be written.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('storyline_actor_attributes_invalid', $exception->getMessage());
    }
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc());
  }

  public function testAmbiguousSourceActorsAreNotReused(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'pc', 'status' => 1,
    ])->execute();
    foreach ([40, 41] as $id) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'uuid' => 'actor-' . $id, 'campaign_id' => 4,
        'source_character_id' => 17, 'instance_id' => 'pc-' . $id,
        'name' => 'Guide', 'type' => 'pc', 'status' => 1,
      ])->execute();
    }
    $this->expectExceptionMessage('storyline_actor_source_instance_ambiguous:guide');
    (new StorylineRealizationService($db))->findCampaignActorBySource(4, 'guide');
  }

  public function testSourceIdentityDoesNotOverrideConflictingContentIdentity(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'pc', 'status' => 1,
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'campaign_id' => 4, 'source_character_id' => 17,
      'instance_id' => 'pc-4-17', 'name' => 'Guide', 'type' => 'pc', 'status' => 1,
      'state_data' => '{"content_id":"different"}',
    ])->execute();
    $this->expectExceptionMessage('storyline_actor_source_conflict:guide');
    (new StorylineRealizationService($db))->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'));
  }

  public function testStorylineActorDetailsRequireCampaignAuthorization(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'played-actor', 'uid' => 1, 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'version' => 3, 'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(FALSE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    try {
      $processor->addStorylineDetails(4, 'played-actor', [], $principal, ['secret' => 'Deep water']);
      $this->fail('A non-member cannot add actor details.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('actor_not_found', $exception->getMessage());
    }
    $this->assertSame('{}', $db->query("SELECT character_data FROM {dc_campaign_characters} WHERE uuid = 'played-actor'")->fetchField());
    $this->assertSame(3, (int) $db->query("SELECT version FROM {dc_campaign_characters} WHERE uuid = 'played-actor'")->fetchField());
  }

  public function testInvalidStorylineActorDetailsRollBackRevision(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'played-actor', 'uid' => 1, 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'version' => 3, 'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('uuid', 'played-actor')->execute()->fetchAssoc();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization, FALSE);
    try {
      $processor->addStorylineDetails(4, 'played-actor', ['fears' => 'Invalid'], $principal);
      $this->fail('Invalid actor details must roll back.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringStartsWith('actor_contract_invalid:', $exception->getMessage());
    }
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('uuid', 'played-actor')->execute()->fetchAssoc());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_revisions}')->fetchField());
  }

  public function testStorylineDoesNotModifyArchivedActors(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'archived-actor', 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 2, 'version' => 3,
      'character_data' => '{"fears":"Existing"}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $this->assertSame(3, $processor->addStorylineDetails(4, 'archived-actor', ['fears' => 'Incoming'], $principal)['new_revision']);
    try {
      $processor->addStorylineDetails(4, 'archived-actor', ['bonds' => 'Incoming'], $principal);
      $this->fail('Archived actor details must not be modified.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_archived:40', $exception->getMessage());
    }
    $row = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $this->assertSame('{"fears":"Existing"}', $row['character_data']);
    $this->assertSame(3, (int) $row['version']);
  }

  public function testActorAdditionRollsBackWithStorylineAttachment(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'played-actor', 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1, 'version' => 3,
      'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $transaction = $db->startTransaction();
    $this->assertSame(4, $processor->addStorylineDetails(4, 'played-actor', ['fears' => 'Deep water'], $principal, ['secret' => 'A clue'])['new_revision']);
    $transaction->rollBack();
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 40)->execute()->fetchAssoc());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_revisions}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_actor_command_receipts}')->fetchField());
  }

  public function testStorylineDetailsPreserveInheritedRuntimeDefaults(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'default_character_data' => '{"fears":"Inherited"}',
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'played-actor', 'uid' => 1, 'campaign_id' => 4, 'source_character_id' => 17,
      'instance_id' => 'npc_guide', 'name' => 'Guide', 'type' => 'npc', 'version' => 3,
      'character_data' => '{}', 'default_character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $processor = $this->storylineDetailsProcessor($db, $authorization);
    $result = $processor->addStorylineDetails(4, 'played-actor', ['fears' => 'Incoming'], $principal);
    $this->assertSame(3, $result['new_revision']);
    $this->assertSame('{}', $db->query("SELECT character_data FROM {dc_campaign_characters} WHERE uuid = 'played-actor'")->fetchField());
  }

  private function storylineDetailsProcessor(Connection $db, CampaignAuthorizationService $authorization, bool $valid = TRUE): ActorCommandProcessor {
    $catalog = $this->createMock(ActorCatalogService::class);
    $validation = $this->createMock(\Drupal\dungeoncrawler_content\Service\StateValidationService::class);
    if ($valid) {
      $validator = new ActorDocumentValidator(new DefinitionSchemaValidator(), $catalog);
      $validation->method('validateActor')->willReturnCallback($validator->validate(...));
    }
    else {
      $validation->method('validateActor')->willReturn([
        'valid_for_save' => FALSE, 'profile' => 'actor_authoring', 'rules_version' => '1',
        'ready_for_publication' => FALSE, 'checks' => [], 'next_steps' => [],
        'findings' => [['blocking' => TRUE, 'path' => '/narrative/fears', 'message' => 'Invalid']],
      ]);
    }
    $time = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $uuid = $this->createMock(\Drupal\Component\Uuid\UuidInterface::class);
    $next_uuid = 0;
    $uuid->method('generate')->willReturnCallback(static function () use (&$next_uuid): string {
      return sprintf('00000000-0000-4000-8000-%012d', ++$next_uuid);
    });
    $character_state = new CharacterStateService(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    );
    return new ActorCommandProcessor(
      $db, new DefinitionSchemaValidator(),
      new ActorDocumentConverter($catalog),
      $validation, $time, $uuid, $authorization, $character_state
    );
  }

  public function testActorAuthorityRecordsVersionsWithItsWrite(): void {
    $db = $this->database();
    $db->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'uid' => 1, 'campaign_id' => 0,
      'instance_id' => 'guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'name' => 'Guide', 'version' => 1,
      'character_data' => '{"canonical_actor_version":"1.0.0","history":"First"}',
    ])->execute();
    $converter = $this->createMock(ActorDocumentConverter::class);
    $converter->method('convertRow')->willReturnCallback(static fn(array $row): array => [
      'issues' => [], 'document' => ['name' => $row['name']],
    ]);
    $validation = $this->createMock(\Drupal\dungeoncrawler_content\Service\StateValidationService::class);
    $validation->method('validateActor')->willReturn([
      'valid_for_save' => TRUE, 'profile' => 'actor_authoring', 'rules_version' => '1',
      'ready_for_publication' => TRUE, 'checks' => [], 'next_steps' => [],
    ]);
    $time = $this->createMock(\Drupal\Component\Datetime\TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $uuid = $this->createMock(\Drupal\Component\Uuid\UuidInterface::class);
    $uuid->method('generate')->willReturn('command-1');
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn('1');
    $processor = new ActorCommandProcessor($db, new DefinitionSchemaValidator(), $converter, $validation, $time, $uuid);
    $storage = new CanonicalActorVersionStorage($db);
    try {
      $processor->commitPrepared('library-actor', 1, 'actor.template.import', [
        'name' => 'Changed without a new version',
        'character_data' => '{"canonical_actor_version":"1.0.0","history":"Changed"}',
      ], $principal);
      $this->fail('A first edit must not change an existing canonical version.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_actor_version_conflict:guide:1.0.0', $exception->getMessage());
    }
    $this->assertSame('Guide', $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['name'])->condition('id', 17)->execute()->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_actor_publications}')->fetchField());
    $processor->commitPrepared('library-actor', 1, 'actor.template.import', [
      'name' => 'Changed guide',
      'character_data' => '{"canonical_actor_version":"1.0.1","history":"Second"}',
    ], $principal);
    $this->assertSame('Guide', $storage->load('guide', '1.0.0')['name']);
    $this->assertSame('Changed guide', $storage->load('guide', '1.0.1')['name']);
    $this->assertSame(2, (int) $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['version'])->condition('id', 17)->execute()->fetchField());

    try {
      $processor->commitPrepared('library-actor', 2, 'actor.template.import', [
        'name' => 'Changed again',
        'character_data' => '{"canonical_actor_version":"1.0.1","history":"Wrong"}',
      ], $principal);
      $this->fail('A changed actor must have a new canonical version.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_actor_version_conflict:guide:1.0.1', $exception->getMessage());
    }
    $this->assertSame('Changed guide', $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['name'])->condition('id', 17)->execute()->fetchField());
  }

  public function testTemplateImportAcceptsCanonicalExperiencePoints(): void {
    $this->assertContains(
      'experience_points',
      ActorCommandProcessor::PREPARED_CREATES['actor.template.import']
    );
  }

  public function testCanonicalActorVersionsKeepPortableSources(): void {
    $db = $this->database();
    $db->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
    $storage = new CanonicalActorVersionStorage($db);
    $row = [
      'id' => 17, 'uuid' => 'host-specific', 'uid' => 42, 'campaign_id' => 0,
      'instance_id' => 'guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'name' => 'Guide', 'character_data' => '{"canonical_actor_version":"1.0.0","history":"First"}',
      'state_data' => '{"stats":{"currentHp":10}}',
    ];
    $transaction = $db->startTransaction();
    $this->assertSame(['actor_id' => 'guide', 'version' => '1.0.0'], $storage->record($row));
    $this->assertSame(['actor_id' => 'guide', 'version' => '1.0.0'], $storage->record($row));
    $first = $storage->load('guide', '1.0.0');
    $this->assertArrayNotHasKey('id', $first);
    $this->assertArrayNotHasKey('uuid', $first);
    $this->assertArrayNotHasKey('uid', $first);
    $row['character_data'] = '{"canonical_actor_version":"1.0.0","history":"Changed"}';
    try {
      $storage->capture($row);
      $this->fail('Capture cannot select a stale version for a changed source.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_actor_version_conflict:guide:1.0.0', $exception->getMessage());
    }
    $row['character_data'] = '{"canonical_actor_version":"1.0.1","history":"Changed"}';
    $storage->record($row);
    unset($transaction);
    $this->assertSame('First', json_decode($storage->load('guide', '1.0.0')['character_data'], TRUE)['history']);
    $this->assertSame('Changed', json_decode($storage->load('guide', '1.0.1')['character_data'], TRUE)['history']);

    $transaction = $db->startTransaction();
    $row['character_data'] = '{"canonical_actor_version":"1.0.2","history":"Rolled back"}';
    $storage->record($row);
    $transaction->rollBack();
    unset($transaction);
    $this->expectExceptionMessage('canonical_actor_version_not_found:guide:1.0.2');
    $storage->load('guide', '1.0.2');
  }

  public function testActorCapturesIncludeDirectReferencesAndDeduplicateCast(): void {
    $db = $this->database();
    $db->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
    foreach (['guide' => 'npc', 'hero' => 'pc', 'ally' => 'pc'] as $id => $type) {
      $db->insert('dc_campaign_characters')->fields([
        'uuid' => $id . '-uuid', 'campaign_id' => 0, 'instance_id' => $id,
        'type' => $type, 'name' => $id, 'status' => 1, 'lifecycle_state' => 'canonical_template',
        'character_data' => '{"canonical_actor_version":"1.0.0"}', 'state_data' => '{}',
      ])->execute();
    }
    $definition = [
      'metadata' => ['storyline_builder' => []],
      'contacts' => [
        ['entity_type' => 'campaign_npc', 'entity_id' => 'guide'],
        ['entity_type' => 'character_template', 'entity_id' => 'ally'],
      ],
      'asset_references' => [
        ['asset_type' => 'actor', 'asset_id' => 'guide'],
        ['asset_type' => 'character', 'asset_id' => 'hero'],
        ['asset_type' => 'room', 'asset_id' => 'unassigned-room'],
      ],
    ];
    $service = new StorylineRealizationService($db);
    $expected = [
      ['actor_id' => 'guide', 'version' => '1.0.0'],
      ['actor_id' => 'hero', 'version' => '1.0.0'],
      ['actor_id' => 'ally', 'version' => '1.0.0'],
    ];
    $this->assertSame($expected, $service->describeStorylineActorVersions($definition));
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_canonical_actor_publications}')->fetchField());
    $transaction = $db->startTransaction();
    $this->assertSame($expected, $service->captureStorylineActorVersions($definition));
    unset($transaction);
    $this->assertSame('pc', (new CanonicalActorVersionStorage($db))->load('hero', '1.0.0')['type']);
  }

  public function testStorylineRealizesAndReusesTheCapturedActorVersion(): void {
    $db = $this->database();
    $db->schema()->createTable('dc_canonical_actor_publications', dungeoncrawler_content_schema()['dc_canonical_actor_publications']);
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'First guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template', 'status' => 1,
      'character_data' => '{"canonical_actor_version":"1.0.0","backstory":"First"}', 'state_data' => '{}',
    ])->execute();
    $storage = new CanonicalActorVersionStorage($db);
    $transaction = $db->startTransaction();
    $storage->record($db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 17)->execute()->fetchAssoc());
    $db->update('dc_campaign_characters')->fields([
      'name' => 'Second guide',
      'character_data' => '{"canonical_actor_version":"1.0.1","backstory":"Second"}',
    ])->condition('id', 17)->execute();
    $storage->record($db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 17)->execute()->fetchAssoc());
    unset($transaction);
    $storyline = $this->storyline('guide', 'Story');
    $storyline['storyline_data']['metadata'] = [
      'actor_capture_contract' => 'published-v1',
      'actor_source_captures' => [['actor_id' => 'guide', 'version' => '1.0.0']],
    ];
    $realization = $this->realizationWithActorAuthority($db);
    $realization->realizeStorylineNpcs(4, $storyline);
    $first = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc();
    $this->assertSame('First guide', $first['name']);
    $this->assertSame('First', json_decode($first['character_data'], TRUE)['backstory']);
    $realization->realizeStorylineNpcs(4, $storyline);
    $this->assertSame($first, $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc());

    $db->update('dc_campaign_characters')->fields(['name' => 'Campaign guide', 'version' => 3])
      ->condition('id', $first['id'])->execute();
    $first = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc();
    $storyline['storyline_data']['metadata']['actor_source_captures'][0]['version'] = '1.0.1';
    $realization->realizeStorylineNpcs(4, $storyline);
    $this->assertSame($first, $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc());
    $db->delete('dc_campaign_characters')->condition('id', 17)->execute();
    $realization->realizeStorylineNpcs(5, $storyline);
    $second = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 5)->execute()->fetchAssoc();
    $this->assertSame('Second guide', $second['name']);
    $this->assertSame('Second', json_decode($second['character_data'], TRUE)['backstory']);
    $this->assertNull($second['source_character_id']);
  }

  public function testVersionedCampaignActorDoesNotBackfillChangedCanonicalDefaults(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'default_character_data' => '{"backstory":"Later canonical history"}',
    ])->execute();
    foreach ([
      40 => ['{"name":"Guide","source_canonical_actor_id":"guide","source_canonical_actor_version":"1.0.0"}', '{}'],
      41 => ['{"name":"Guide"}', '{"source_canonical_actor_id":"guide","source_canonical_actor_version":"1.0.0"}'],
      42 => ['{"name":"Guide"}', '{}'],
    ] as $id => [$character_data, $state_data]) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $id, 'uuid' => 'campaign-' . $id, 'campaign_id' => 4,
        'source_character_id' => 17, 'instance_id' => 'npc_' . $id,
        'name' => 'Guide', 'type' => 'npc', 'hp_current' => 10, 'hp_max' => 10,
        'character_data' => $character_data, 'state_data' => $state_data,
      ])->execute();
    }
    $service = new class(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    ) extends CharacterStateService {
      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }

      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };

    $this->assertNull($service->getState('40', 4)['basicInfo']['backstory']);
    $this->assertNull($service->getState('41', 4)['basicInfo']['backstory']);
    $this->assertSame('Later canonical history', $service->getState('42', 4)['basicInfo']['backstory']);
    $service->updateHitPoints('41', -1, FALSE, 4, 'npc_41');
    $this->assertNull($service->getState('41', 4)['basicInfo']['backstory']);
    $state = json_decode((string) $db->select('dc_campaign_characters', 'c')
      ->fields('c', ['state_data'])->condition('id', 41)->execute()->fetchField(), TRUE);
    $this->assertSame('guide', $state['source_canonical_actor_id']);
    $this->assertSame('1.0.0', $state['source_canonical_actor_version']);
  }

  public function testInventoryCollectionsReplaceDefaultsInsteadOfMergingItems(): void {
    $db = $this->database();
    $default_inventory = [
      'carried' => [['id' => 'old-one'], ['id' => 'old-two']],
      'worn' => ['weapons' => [['id' => 'old-weapon']], 'armor' => ['id' => 'old-armor', 'bulk' => 3]],
      'currency' => ['gp' => 5],
    ];
    $db->insert('dc_campaign_characters')->fields([
      'id' => 40, 'uuid' => 'campaign-40', 'campaign_id' => 4,
      'instance_id' => 'npc_40', 'name' => 'Guide', 'type' => 'npc',
      'hp_current' => 10, 'hp_max' => 10,
      'default_character_data' => json_encode(['inventory' => $default_inventory]),
      'character_data' => json_encode(['inventory' => [
        'carried' => [['id' => 'new-one']],
        'worn' => ['weapons' => [], 'armor' => ['id' => 'new-armor']],
      ]]),
      'state_data' => '{}',
    ])->execute();
    $service = new class(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $this->createMock(ActiveEffectStoreService::class),
    ) extends CharacterStateService {
      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }

      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };

    $inventory = $service->getState('40', 4)['inventory'];
    $this->assertSame([['id' => 'new-one']], $inventory['carried']);
    $this->assertSame([], $inventory['worn']['weapons']);
    $this->assertSame(['id' => 'new-armor'], $inventory['worn']['armor']);
    $this->assertSame(5, $inventory['currency']['gp']);

    $db->update('dc_campaign_characters')->fields([
      'state_data' => json_encode(['inventory' => [
        'carried' => [], 'worn' => ['armor' => NULL, 'weapons' => []],
      ]]),
    ])->condition('id', 40)->execute();
    $inventory = $service->getState('40', 4)['inventory'];
    $this->assertSame([], $inventory['carried']);
    $this->assertSame([], $inventory['worn']['weapons']);
    $this->assertNull($inventory['worn']['armor']);
    $this->assertSame(5, $inventory['currency']['gp']);

    $db->update('dc_campaign_characters')->fields([
      'state_data' => '{"inventory":[]}',
    ])->condition('id', 40)->execute();
    $inventory = $service->getState('40', 4)['inventory'];
    $this->assertArrayNotHasKey('carried', $inventory);
    $this->assertNull($inventory['worn']['armor']);

    $db->update('dc_campaign_characters')->fields([
      'state_data' => '{"inventory":[{"id":"only-item"}]}',
    ])->condition('id', 40)->execute();
    $inventory = $service->getState('40', 4)['inventory'];
    $this->assertSame(['id' => 'only-item'], $inventory[0]);
    $this->assertArrayNotHasKey('carried', $inventory);

    $db->update('dc_campaign_characters')->fields([
      'character_data' => '{"inventory":[{"id":"legacy"}]}',
      'state_data' => '{"inventory":{"carried":[]}}',
    ])->condition('id', 40)->execute();
    $inventory = $service->getState('40', 4)['inventory'];
    $this->assertSame([], $inventory['carried']);
    $this->assertArrayNotHasKey(0, $inventory);
  }

  public function testGameplayCannotWriteCanonicalActorWithoutCampaignInstance(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Canonical guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'hp_current' => 10, 'hp_max' => 10,
      'character_data' => '{"name":"Canonical guide","canonical_actor_version":"1.0.0"}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 17)->execute()->fetchAssoc();
    $effects = $this->createMock(ActiveEffectStoreService::class);
    $effects->expects($this->never())->method('syncCharacterImpacts');
    $service = new class(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $effects,
    ) extends CharacterStateService {
      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }

      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };
    try {
      $service->updateHitPoints('17', -1);
      $this->fail('Gameplay must not overwrite the canonical actor.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('canonical_actor_state_write_forbidden:17', $exception->getMessage());
    }
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')->condition('id', 17)->execute()->fetchAssoc());
  }

  public function testCampaignWritesUsingSourceIdDoNotChangeCanonicalActorOrOtherCampaign(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Canonical guide', 'type' => 'npc', 'lifecycle_state' => 'canonical_template',
      'character_data' => '{"name":"Canonical guide","canonical_actor_version":"1.0.0"}',
    ])->execute();
    foreach ([4, 5] as $campaign_id) {
      $db->insert('dc_campaign_characters')->fields([
        'id' => $campaign_id * 10, 'uuid' => 'campaign-' . $campaign_id,
        'campaign_id' => $campaign_id, 'source_character_id' => 17, 'instance_id' => 'npc_guide',
        'name' => 'Campaign ' . $campaign_id, 'type' => 'npc', 'hp_current' => 10, 'hp_max' => 10,
        'character_data' => json_encode(['name' => 'Campaign ' . $campaign_id]),
        'state_data' => '{"resources":{"hitPoints":{"current":10,"max":10,"temporary":0}}}',
        'updated' => $campaign_id,
      ])->execute();
    }
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', [17, 50], 'IN')->orderBy('id')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $effects = $this->createMock(ActiveEffectStoreService::class);
    $effects->expects($this->exactly(3))->method('syncCharacterImpacts')->with('40', [], 4, 'npc_guide');
    $service = new class(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(FeatEffectManager::class),
      $this->createMock(GeneratedImageRepository::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ImpactContractService::class),
      $effects,
    ) extends CharacterStateService {
      public function saveWithoutExplicitRow(string $reference, array $state): void {
        $this->saveState($reference, $state);
      }

      protected function applyDispositionAttitudeToDescriptors(array $state): array {
        return $state;
      }

      protected function applyStanceSummaryProjection(array $state): array {
        return $state;
      }
    };

    $state = $service->getState('17', 4, 'npc_guide');
    $this->assertSame('40', $state['characterId']);
    $this->assertSame('Campaign 4', $state['basicInfo']['name']);
    $this->assertSame(7, $service->updateHitPoints('17', -3, FALSE, 4, 'npc_guide')['current']);
    $state = $service->getState('17', 4, 'npc_guide');
    $state['basicInfo']['name'] = 'Played guide';
    $result = $service->setState('17', $state, NULL, 4, 'npc_guide');
    $this->assertSame('40', $result['characterId']);
    $this->assertSame('Played guide', $result['basicInfo']['name']);
    $this->assertSame(7, $result['resources']['hitPoints']['current']);
    $result['basicInfo']['name'] = 'Still campaign-local';
    $service->saveWithoutExplicitRow('17', $result);
    $this->assertSame('Still campaign-local', $service->getState('40', 4)['basicInfo']['name']);
    try {
      $service->setState('17', $state, NULL, 6);
      $this->fail('A missing campaign actor must not write the canonical source.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('Campaign actor not found: 17', $exception->getMessage());
    }
    try {
      $service->updateHitPoints('17', -1, FALSE, 6);
      $this->fail('A missing campaign actor must not write through an action.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertSame('Campaign actor not found: 17', $exception->getMessage());
    }
    foreach ([
      static fn() => $service->getState('50', 4),
      static fn() => $service->setState('50', $state, NULL, 4),
      static fn() => $service->updateHitPoints('50', -1, FALSE, 4),
      static fn() => $service->getState('40', 4, 'different-instance'),
      static fn() => $service->setState('40', $state, NULL, 4, 'different-instance'),
    ] as $wrong_scope) {
      try {
        $wrong_scope();
        $this->fail('A campaign actor must not be accessed in another scope.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringStartsWith('Campaign actor not found:', $exception->getMessage());
      }
    }
    $after = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('id', [17, 50], 'IN')->orderBy('id')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertSame($before, $after);
  }

  #[DataProvider('actorTypes')]
  public function testNewCampaignActorStartsFromCanonicalSheetWithoutRegeneration(string $type): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'uid' => 8, 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => $type, 'role' => 'broker', 'lifecycle_state' => 'canonical_template',
      'status' => 1, 'level' => 8, 'hp_current' => 31, 'hp_max' => 31,
      'armor_class' => 22, 'state_data' => '{"description":"Original history","stats":{"currentHp":31}}',
      'character_data' => '{"name":"Guide","backstory":"Original history","canonical_actor_version":"1.0.0"}',
    ])->execute();
    $sheets = $this->createMock(NpcSheetGenerationService::class);
    $sheets->expects($this->never())->method('enqueueNpcSheetGeneration');
    $service = $this->realizationWithActorAuthority($db, $sheets);
    $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Different storyline'));

    $instance = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->condition('instance_id', 'npc_guide')->execute()->fetchAssoc();
    $this->assertSame($type, $instance['type']);
    $this->assertSame($type === 'pc' ? 'campaign_runtime' : 'campaign_npc', $instance['lifecycle_state']);
    $this->assertSame(8, (int) $instance['uid']);
    $this->assertSame(17, (int) $instance['character_id']);
    $this->assertSame(17, (int) $instance['source_character_id']);
    $this->assertSame(31, (int) $instance['hp_current']);
    $this->assertSame(22, (int) $instance['armor_class']);
    $this->assertSame('Original history', json_decode($instance['state_data'], TRUE)['description']);
    $this->assertSame('guide', json_decode($instance['state_data'], TRUE)['source_canonical_actor_id']);
    $this->assertSame('1.0.0', json_decode($instance['state_data'], TRUE)['source_canonical_actor_version']);
    $this->assertSame('Original history', json_decode($instance['character_data'], TRUE)['backstory']);
    $this->assertSame(8, (int) $instance['level']);
    $this->assertSame(1, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(1, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  public function testInvalidRealizedActorRollsBackCreationAndHistory(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'campaign_id' => 0, 'instance_id' => 'guide',
      'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'canonical_template', 'character_data' => '{}', 'state_data' => '{}',
    ])->execute();
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    $service = new StorylineRealizationService($db, NULL, NULL, $this->storylineDetailsProcessor($db, $authorization, FALSE), $principal);
    try {
      $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'));
      $this->fail('Invalid actor creation must fail.');
    }
    catch (\InvalidArgumentException $exception) {
      $this->assertStringStartsWith('actor_contract_invalid:', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_actor_command_receipts', 'r')->countQuery()->execute()->fetchField());
  }

  public function testPinnedNpcRealizesThroughActorAuthorityWithoutChangingItsPin(): void {
    $db = $this->database();
    $db->schema()->createTable('dc_storyline_actor_source_bindings', dungeoncrawler_content_schema()['dc_storyline_actor_source_bindings']);
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'uid' => 8, 'campaign_id' => 0,
      'instance_id' => 'guide', 'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'canonical_template', 'character_data' => '{"name":"Guide"}', 'state_data' => '{}',
    ])->execute();
    $service = $this->realizationWithActorAuthority($db);
    $transaction = $db->startTransaction();
    $pin = $service->describeStorylineActorSource('guide');
    $this->assertArrayNotHasKey('type', $pin['snapshot']['source']);
    $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'), [], [], ['guide' => $pin]));
    $instance = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->condition('instance_id', 'npc_guide')->execute()->fetchAssoc();
    $this->assertSame('npc', $instance['type']);
    $this->assertSame(8, (int) $instance['uid']);
    $this->assertSame($pin['snapshot_hash'], json_decode($instance['state_data'], TRUE, 512, JSON_THROW_ON_ERROR)['storyline_actor_source_hash']);
    $this->assertSame($pin['snapshot_hash'], $db->select('dc_storyline_actor_source_bindings', 'b')
      ->fields('b', ['source_hash'])->condition('campaign_character_id', $instance['id'])->execute()->fetchField());
    $transaction->rollBack();
    unset($transaction);
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $db->select('dc_storyline_actor_source_bindings', 'b')->countQuery()->execute()->fetchField());
  }

  public function testRoomMaterializationEnforcesActorAuthorityForLegacyRoom(): void {
    $db = $this->database();
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      $db->schema()->createTable($name, $schema);
    }
    $db->schema()->createTable('dc_campaign_storylines', dungeoncrawler_content_schema()['dc_campaign_storylines']);
    $db->query('CREATE TABLE {dc_campaign_rooms} (campaign_id INTEGER, room_id TEXT, source_room_id TEXT)');
    $db->insert('dc_campaign_rooms')->fields(['campaign_id' => 4, 'room_id' => 'room-1', 'source_room_id' => NULL])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'id' => 17, 'uuid' => 'library-actor', 'uid' => 8, 'campaign_id' => 0,
      'instance_id' => 'guide', 'name' => 'Guide', 'type' => 'npc', 'status' => 1,
      'lifecycle_state' => 'canonical_template', 'character_data' => '{"name":"Guide"}', 'state_data' => '{}',
    ])->execute();
    $storyline = $this->storyline('guide', 'Guide');
    $storyline['storyline_data']['contacts'][0]['relationship_state']['runtime_materialization'] = [
      'required_before_activation' => TRUE, 'canonical_location_id' => 'room-1',
    ];
    $encoded = json_encode($storyline['storyline_data'], JSON_THROW_ON_ERROR);
    $db->insert('dc_campaign_storylines')->fields([
      'campaign_id' => 4, 'storyline_id' => 'story', 'name' => 'Story', 'storyline_data' => $encoded,
    ])->execute();
    $allowed = FALSE;
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturnCallback(static function (int $campaign, int $uid) use (&$allowed): bool {
      return $allowed && $campaign === 4 && $uid === 9;
    });
    $principal = $this->createMock(AccountProxyInterface::class);
    $principal->method('id')->willReturn(9);
    $realization = new StorylineRealizationService($db, NULL, NULL, $this->storylineDetailsProcessor($db, $authorization));
    $logger = $this->createMock(\Drupal\Core\Logger\LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(\Drupal\Core\Logger\LoggerChannelInterface::class));
    $manager = new StorylineManagerService(
      $db, $logger, $this->createMock(\Drupal\Component\Uuid\UuidInterface::class),
      $this->createMock(CampaignStateService::class), $this->createMock(StateValidationService::class), $realization
    );
    $container = new ContainerBuilder();
    $container->set('current_user', $principal);
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    try {
      try {
        $manager->ensureRoomRuntimeMaterializationContractsResolved(4, 'room-1');
        $this->fail('A non-member cannot create a campaign actor.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('actor_not_found', $exception->getMessage());
      }
      $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->condition('campaign_id', 4)->countQuery()->execute()->fetchField());
      $this->assertSame($encoded, $db->query('SELECT storyline_data FROM {dc_campaign_storylines}')->fetchField());
      $allowed = TRUE;
      $this->assertSame(['guide'], $manager->ensureRoomRuntimeMaterializationContractsResolved(4, 'room-1'));
      $row = $db->select('dc_campaign_characters', 'c')->fields('c')
        ->condition('campaign_id', 4)->condition('instance_id', 'npc_guide')->execute()->fetchAssoc();
      $this->assertSame('room-1', $row['location_ref']);
      $this->assertSame(8, (int) $row['uid']);
      $this->assertSame(1, (int) $db->select('dc_actor_revisions', 'r')->countQuery()->execute()->fetchField());
      $stored = json_decode($db->query('SELECT storyline_data FROM {dc_campaign_storylines}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame('npc_guide', $stored['contacts'][0]['runtime_entity_id']);
    }
    finally {
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testRolledBackRealizationDoesNotStartSheetWorker(): void {
    $db = $this->database();
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (id INTEGER PRIMARY KEY, content_type TEXT, content_id TEXT)');
    $sheets = $this->createMock(NpcSheetGenerationService::class);
    $sheets->expects($this->once())->method('enqueueNpcSheetGeneration')
      ->with(4, 'new-guide', $this->isType('array'), FALSE, TRUE);
    $sheets->expects($this->never())->method('launchDetachedWorker');
    $service = $this->realizationWithActorAuthority($db, $sheets);
    $transaction = $db->startTransaction();
    $service->realizeStorylineNpcs(4, $this->storyline('new-guide', 'Guide'));
    $transaction->rollBack();
    unset($transaction);
    $this->assertSame(0, (int) $db->select('dc_campaign_characters', 'c')->countQuery()->execute()->fetchField());
  }

  public function testCommittedRealizationStartsSheetWorkerAfterCommit(): void {
    $db = $this->database();
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (id INTEGER PRIMARY KEY, content_type TEXT, content_id TEXT)');
    $sheets = $this->createMock(NpcSheetGenerationService::class);
    $sheets->expects($this->once())->method('enqueueNpcSheetGeneration')
      ->with(4, 'new-guide', $this->isType('array'), FALSE, TRUE);
    $sheets->expects($this->once())->method('launchDetachedWorker');
    $service = $this->realizationWithActorAuthority($db, $sheets);
    $transaction = $db->startTransaction();
    $service->realizeStorylineNpcs(4, $this->storyline('new-guide', 'Guide'));
    unset($transaction);
  }

  public function testLaterStorylinePreservesPlayedActor(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'played-actor', 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'role' => 'broker', 'lifecycle_state' => 'campaign_npc',
      'status' => 1, 'level' => 5, 'hp_current' => 2, 'hp_max' => 28,
      'location_type' => 'room', 'location_ref' => 'other-room',
      'state_data' => '{"content_id":"guide","description":"Lived history","stats":{"currentHp":2}}',
      'character_data' => '{"inventory":["original-key"]}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc();
    $service = new StorylineRealizationService($db);
    $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Conflicting new narrative'));
    $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Conflicting new narrative'));
    $after = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc();
    $this->assertSame($before, $after);
  }

  public function testExistingCampaignActorNeedsNoSourceVersionForReuse(): void {
    $db = $this->database();
    $db->insert('dc_campaign_characters')->fields([
      'uuid' => 'played-actor', 'campaign_id' => 4, 'instance_id' => 'npc_guide',
      'name' => 'Guide', 'type' => 'npc', 'lifecycle_state' => 'campaign_npc',
      'status' => 1, 'hp_current' => 0,
      'state_data' => '{"content_id":"guide","stats":{"currentHp":0}}',
    ])->execute();
    $before = $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc();
    $storyline = $this->storyline('guide', 'Story');
    $storyline['storyline_data']['metadata'] = [
      'actor_capture_contract' => 'published-v1',
      'actor_source_captures' => [],
    ];
    $service = new StorylineRealizationService($db);
    $this->assertSame(['guide'], $service->realizeStorylineNpcs(4, $storyline));
    $this->assertSame($before, $db->select('dc_campaign_characters', 'c')->fields('c')
      ->condition('campaign_id', 4)->execute()->fetchAssoc());

    try {
      $service->realizeStorylineNpcs(5, $storyline);
      $this->fail('A new campaign actor still needs a source to copy.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_version_missing:guide', $exception->getMessage());
    }
  }

  public function testExistingCampaignNpcDefinitionIsNotOverwritten(): void {
    $db = $this->database();
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (id INTEGER PRIMARY KEY, content_type TEXT, content_id TEXT)');
    $db->insert('dc_campaign_content_registry')->fields([
      'id' => 1, 'campaign_id' => 4, 'content_type' => 'npc', 'content_id' => 'guide',
    ])->execute();
    $sheets = $this->createMock(NpcSheetGenerationService::class);
    $sheets->expects($this->never())->method('enqueueNpcSheetGeneration');
    $service = new StorylineRealizationService($db, $sheets);
    $this->expectExceptionMessage('existing campaign NPC definition');
    $service->realizeStorylineNpcs(4, $this->storyline('guide', 'Guide'));
  }

  private function database(): Connection {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    require_once dirname(__DIR__, 4) . '/dungeoncrawler_content.install';
    $schema = dungeoncrawler_content_schema()['dc_campaign_characters'];
    $schema['fields']['uuid']['default'] = 'runtime-test-uuid';
    unset($schema['unique keys']['uuid']);
    $db->schema()->createTable('dc_campaign_characters', $schema);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $db->query('INSERT INTO {dc_campaigns} (id) VALUES (4), (5)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (id INTEGER PRIMARY KEY, campaign_id INTEGER, content_type TEXT, content_id TEXT)');
    return $db;
  }

  private function realizationWithActorAuthority(Connection $db, ?NpcSheetGenerationService $sheets = NULL): StorylineRealizationService {
    foreach (_dungeoncrawler_content_actor_authority_tables() as $name => $schema) {
      if (!$db->schema()->tableExists($name)) {
        $db->schema()->createTable($name, $schema);
      }
    }
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('canManageCampaign')->willReturn(TRUE);
    $principal = $this->createMock(\Drupal\Core\Session\AccountInterface::class);
    $principal->method('id')->willReturn(9);
    return new StorylineRealizationService($db, $sheets, NULL, $this->storylineDetailsProcessor($db, $authorization), $principal);
  }

  private function storyline(string $id, string $notes): array {
    return ['storyline_data' => ['contacts' => [[
      'entity_type' => 'campaign_npc', 'entity_id' => $id,
      'display_name' => 'Guide', 'notes' => $notes,
    ]]]];
  }

}
