<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\ExitConnectorAuthorityService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group campaign_initialization
 */
class CampaignInitializationStarterConnectorTest extends UnitTestCase {

  public function testPublishedCityStreetAliasResolvesForStarterTemplate(): void {
    $reflection = new \ReflectionClass(CampaignInitializationService::class);
    $service = $reflection->newInstanceWithoutConstructor();
    $connectors = $this->createMock(ExitConnectorAuthorityService::class);
    $connectors->method('loadCanonicalConnectorsForDungeon')->willReturn([[
      'connection_id' => 'district-entry',
      'from_room_id' => 'absalom-city-district-streets',
      'to_room_id' => 'tavern_entrance',
      'direction' => 'bidirectional',
      'kind' => 'door',
      'default_state' => 'open',
    ]]);
    $property = $reflection->getProperty('connectorDefinitionService');
    $property->setValue($service, $connectors);

    $resolve = $reflection->getMethod(
      'resolveCanonicalStarterConnectorForRuntimePair'
    );
    $result = $resolve->invoke(
      $service,
      'tavern_entrance',
      'tpl_room_absalom_streets',
      'tavern_entrance',
      'tpl_room_absalom_streets'
    );

    $this->assertSame('tavern_entrance', $result['from_room_id']);
    $this->assertSame(
      'tpl_room_absalom_streets',
      $result['to_room_id']
    );
    $this->assertSame(
      'absalom-city-district-streets',
      $result['canonical_to_room_id']
    );
  }

}
