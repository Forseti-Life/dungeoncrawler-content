<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Controller\GameCoordinatorController;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\GameCoordinatorService;
use Drupal\dungeoncrawler_content\Service\PlayerAgentHarnessService;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests authorization of player door actions.
 *
 * @group dungeoncrawler_content
 */
class GameCoordinatorDoorAuthorizationTest extends UnitTestCase {

  /**
   * Only a playable principal can submit a door interaction.
   */
  public function testDoorActionRequiresPlayablePrincipal(): void {
    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(7);
    $authorization = $this->createMock(CampaignAuthorizationService::class);
    $authorization->method('buildCampaignAccessContext')->willReturn(['current_mode' => 'player']);
    $authorization->method('listPlayablePrincipals')->willReturn([
      ['instance_id' => 'actor-1', 'character_id' => 17],
    ]);
    $authorization->method('canPlayAsCharacter')->willReturn(TRUE);
    $coordinator = $this->createMock(GameCoordinatorService::class);
    $coordinator->expects($this->once())->method('processAction')
      ->with(42, $this->callback(static fn(array $intent): bool => $intent['actor'] === 'actor-1'))
      ->willReturn(['success' => TRUE]);
    $coordinator->method('getMaterializedFullState')->willReturn(['success' => TRUE]);
    $harness = $this->createMock(PlayerAgentHarnessService::class);
    $harness->expects($this->once())->method('runStep')
      ->with(42, ['actor_id' => 'actor-1'], [])
      ->willReturn(['success' => TRUE]);
    $controller = new class($coordinator, $harness, $account) extends GameCoordinatorController {

      /**
       * Creates the controller with a test account.
       */
      public function __construct(GameCoordinatorService $coordinator, PlayerAgentHarnessService $harness, private AccountInterface $account) {
        parent::__construct($coordinator, $harness);
      }

      /**
       * {@inheritdoc}
       */
      protected function currentUser() {
        return $this->account;
      }

    };
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.campaign_authorization', $authorization);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $container->set('logger.factory', $logger_factory);
    \Drupal::setContainer($container);
    try {
      $intent = ['type' => 'interact', 'actor' => 'actor-1', 'params' => ['interaction_type' => 'open_door']];
      $request = Request::create('/', 'POST', content: json_encode($intent, JSON_THROW_ON_ERROR));
      $this->assertSame(200, $controller->action($request, 42)->getStatusCode());
      $intent['actor'] = 'another-actor';
      $request = Request::create('/', 'POST', content: json_encode($intent, JSON_THROW_ON_ERROR));
      $this->assertSame(403, $controller->action($request, 42)->getStatusCode());
      $request = Request::create('/', 'POST', content: json_encode([
        'profile' => ['actor_id' => 'another-actor'],
      ], JSON_THROW_ON_ERROR));
      $this->assertSame(403, $controller->playerAgentStep($request, 42)->getStatusCode());
      $request = Request::create('/', 'POST', content: json_encode([
        'profile' => ['actor_id' => 'actor-1'],
      ], JSON_THROW_ON_ERROR));
      $this->assertSame(200, $controller->playerAgentStep($request, 42)->getStatusCode());
    }
    finally {
      if ($previous === NULL) {
        \Drupal::unsetContainer();
      }
      else {
        \Drupal::setContainer($previous);
      }
    }
  }

}
