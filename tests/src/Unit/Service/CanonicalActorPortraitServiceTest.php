<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CanonicalActorPortraitService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

final class CanonicalActorPortraitServiceTest extends UnitTestCase {

  public function testResolvesCanonicalTemplatePortraitWithoutCampaignFanout(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, lifecycle_state TEXT)');
    $database->query('CREATE TABLE {dc_canonical_actors} (actor_id TEXT, actor_type TEXT)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 9,
      'campaign_id' => 0,
      'instance_id' => 'forest-creature',
      'lifecycle_state' => 'canonical_template',
    ])->execute();
    $images = $this->createMock(GeneratedImageRepository::class);
    $images->expects($this->once())
      ->method('loadImagesForObject')
      ->with('dc_campaign_characters', '9', NULL, 'portrait', 'original')
      ->willReturn([['public_url' => '/canonical/forest-creature.png']]);
    $images->method('resolveClientUrl')->willReturn('/canonical/forest-creature.png');

    $service = new CanonicalActorPortraitService($database, $images);

    $this->assertSame('/canonical/forest-creature.png', $service->resolve('forest-creature'));
    $this->assertNull($service->resolve('missing'));
  }

}
