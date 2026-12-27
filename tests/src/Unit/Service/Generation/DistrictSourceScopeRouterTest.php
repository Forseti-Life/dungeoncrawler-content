<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPromotionCopyPolicy;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictSourceScopeRouter;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('dungeoncrawler_content')]
final class DistrictSourceScopeRouterTest extends TestCase {

  private DistrictSourceScopeRouter $router;

  protected function setUp(): void {
    $this->router = new DistrictSourceScopeRouter(new DistrictPromotionCopyPolicy());
  }

  public function testSharedCanonicalReceiptAndPackageRouteToSharedExecutor(): void {
    $receipt = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL);

    $publish = $this->router->route($receipt, DistrictSourceScopeRouter::ACTION_PUBLISH);
    $this->assertTrue($publish['valid']);
    $this->assertTrue($publish['allowed']);
    $this->assertSame([], $publish['errors']);
    $this->assertSame(DistrictSourceScopeRouter::EXECUTOR_SHARED_CANONICAL, $publish['executor']);
    $this->assertSame(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, $publish['source_scope']);
    $this->assertFalse($publish['generated']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_SHARED_CANONICAL_PUBLISHABLE, $publish['reason']);
    $this->assertFalse($publish['requires_publication']);
    $this->assertFalse($publish['mutation_performed']);

    $package = $this->packageDocument('published', NULL, NULL);
    $copy = $this->router->route($package, DistrictSourceScopeRouter::ACTION_COPY, 42);
    $this->assertTrue($copy['valid']);
    $this->assertTrue($copy['allowed']);
    $this->assertSame(DistrictSourceScopeRouter::EXECUTOR_SHARED_CANONICAL, $copy['executor']);
    $this->assertSame(DistrictPromotionCopyPolicy::ORIGIN_PACKAGE, $copy['origin']);
    $this->assertSame(42, $copy['target_campaign_id']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_SHARED_CANONICAL_COPY_ALLOWED, $copy['reason']);
  }

  public function testCampaignPrivateGeneratedRoutesToPrivateExecutorForOwnerOnly(): void {
    $receipt = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 7);

    $owner_copy = $this->router->route($receipt, DistrictSourceScopeRouter::ACTION_COPY, 7);
    $this->assertTrue($owner_copy['valid']);
    $this->assertTrue($owner_copy['allowed']);
    $this->assertSame(DistrictSourceScopeRouter::EXECUTOR_CAMPAIGN_PRIVATE_GENERATED, $owner_copy['executor']);
    $this->assertSame(7, $owner_copy['campaign_id']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_OWNER_COPY_ALLOWED, $owner_copy['reason']);

    $foreign_copy = $this->router->route($receipt, DistrictSourceScopeRouter::ACTION_COPY, 8);
    $this->assertTrue($foreign_copy['valid']);
    $this->assertFalse($foreign_copy['allowed']);
    $this->assertNull($foreign_copy['executor']);
    $this->assertSame([], $foreign_copy['errors']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_CAMPAIGN_MISMATCH, $foreign_copy['reason']);

    $publish = $this->router->route($receipt, DistrictSourceScopeRouter::ACTION_PUBLISH);
    $this->assertTrue($publish['valid']);
    $this->assertFalse($publish['allowed']);
    $this->assertNull($publish['executor']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_NOT_PUBLISHABLE, $publish['reason']);

    $package = $this->packageDocument('campaign_generated', 'campaign_generated', 7);
    $package_copy = $this->router->route($package, DistrictSourceScopeRouter::ACTION_COPY, 7);
    $this->assertTrue($package_copy['allowed']);
    $this->assertSame(DistrictSourceScopeRouter::EXECUTOR_CAMPAIGN_PRIVATE_GENERATED, $package_copy['executor']);
    $this->assertSame(7, $package_copy['campaign_id']);
  }

  public function testPromotedGeneratedRoutesToPromotedExecutor(): void {
    $receipt = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, 3);

    $publish = $this->router->route($receipt, DistrictSourceScopeRouter::ACTION_PUBLISH);
    $this->assertTrue($publish['allowed']);
    $this->assertSame(DistrictSourceScopeRouter::EXECUTOR_PROMOTED, $publish['executor']);
    $this->assertTrue($publish['generated']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_PROMOTED_GENERATION_PUBLISHABLE, $publish['reason']);

    $package = $this->packageDocument(
      DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED,
      DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED,
      3,
    );
    $copy = $this->router->route($package, DistrictSourceScopeRouter::ACTION_COPY, 99);
    $this->assertTrue($copy['allowed']);
    $this->assertSame(DistrictSourceScopeRouter::EXECUTOR_PROMOTED, $copy['executor']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_PROMOTED_GENERATION_COPY_ALLOWED, $copy['reason']);
  }

  public function testPromotionRoutesToPromotedExecutorAndRequiresPublication(): void {
    $receipt = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 7);

    $promotion = $this->router->route($receipt, DistrictSourceScopeRouter::ACTION_PROMOTE, 7);
    $this->assertTrue($promotion['valid']);
    $this->assertTrue($promotion['allowed']);
    $this->assertSame(DistrictSourceScopeRouter::EXECUTOR_PROMOTED, $promotion['executor']);
    $this->assertSame(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, $promotion['source_scope']);
    $this->assertSame(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, $promotion['resulting_scope']);
    $this->assertSame(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, $promotion['decision']['resulting_scope']);
    $this->assertTrue($promotion['requires_publication']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_OWNER_PROMOTION_ALLOWED, $promotion['reason']);

    $promoted_again = $this->router->route(
      $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, 7),
      DistrictSourceScopeRouter::ACTION_PROMOTE,
      7,
    );
    $this->assertTrue($promoted_again['valid']);
    $this->assertFalse($promoted_again['allowed']);
    $this->assertNull($promoted_again['executor']);
    $this->assertFalse($promoted_again['requires_publication']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_PROMOTED_GENERATION_ALREADY_PROMOTED, $promoted_again['reason']);

    $shared_again = $this->router->route(
      $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL),
      DistrictSourceScopeRouter::ACTION_PROMOTE,
      7,
    );
    $this->assertFalse($shared_again['allowed']);
    $this->assertNull($shared_again['executor']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_SHARED_AUTHORED_NOT_PROMOTABLE, $shared_again['reason']);
  }

  public function testInvalidDocumentsActionsAndCampaignIdsReturnValidationErrors(): void {
    $empty = $this->router->route([], DistrictSourceScopeRouter::ACTION_PUBLISH);
    $this->assertFalse($empty['valid']);
    $this->assertFalse($empty['allowed']);
    $this->assertNull($empty['executor']);
    $this->assertSame(['district_promotion_document_invalid'], $empty['errors']);
    $this->assertFalse($empty['mutation_performed']);

    $missing_scope = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL);
    unset($missing_scope['metadata']['provenance'], $missing_scope['metadata']['tags']);
    $scope_error = $this->router->route($missing_scope, DistrictSourceScopeRouter::ACTION_PUBLISH);
    $this->assertFalse($scope_error['valid']);
    $this->assertSame(['district_generation_source_scope_invalid'], $scope_error['errors']);

    $private_without_owner = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, NULL);
    $private_error = $this->router->route($private_without_owner, DistrictSourceScopeRouter::ACTION_PUBLISH);
    $this->assertFalse($private_error['valid']);
    $this->assertSame(['district_generation_campaign_private_requires_campaign_id'], $private_error['errors']);

    $package_without_owner = $this->packageDocument('campaign_generated', NULL, NULL);
    $package_error = $this->router->route($package_without_owner, DistrictSourceScopeRouter::ACTION_COPY, 7);
    $this->assertFalse($package_error['valid']);
    $this->assertSame(['generated_district_campaign_identity_missing'], $package_error['errors']);

    $invalid_action = $this->router->route(
      $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL),
      'destroy',
    );
    $this->assertFalse($invalid_action['valid']);
    $this->assertNull($invalid_action['executor']);
    $this->assertSame(['district_source_scope_action_invalid'], $invalid_action['errors']);

    $missing_target = $this->router->route(
      $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL),
      DistrictSourceScopeRouter::ACTION_COPY,
    );
    $this->assertFalse($missing_target['valid']);
    $this->assertSame(['district_promotion_target_campaign_invalid'], $missing_target['errors']);

    $zero_target = $this->router->route(
      $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL),
      DistrictSourceScopeRouter::ACTION_PROMOTE,
      0,
    );
    $this->assertFalse($zero_target['valid']);
    $this->assertSame(['district_promotion_target_campaign_invalid'], $zero_target['errors']);
  }

  public function testExecutorForScopeMappingAndPureSourceContract(): void {
    $this->assertSame(
      DistrictSourceScopeRouter::EXECUTOR_SHARED_CANONICAL,
      $this->router->executorForScope(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED),
    );
    $this->assertSame(
      DistrictSourceScopeRouter::EXECUTOR_CAMPAIGN_PRIVATE_GENERATED,
      $this->router->executorForScope(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE),
    );
    $this->assertSame(
      DistrictSourceScopeRouter::EXECUTOR_PROMOTED,
      $this->router->executorForScope(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED),
    );
    $this->assertSame([
      DistrictSourceScopeRouter::EXECUTOR_SHARED_CANONICAL,
      DistrictSourceScopeRouter::EXECUTOR_CAMPAIGN_PRIVATE_GENERATED,
      DistrictSourceScopeRouter::EXECUTOR_PROMOTED,
    ], DistrictSourceScopeRouter::EXECUTORS);

    $reflection = new \ReflectionClass(DistrictSourceScopeRouter::class);
    $source = file_get_contents((string) $reflection->getFileName());
    $this->assertIsString($source);
    $code = '';
    foreach (token_get_all($source) as $token) {
      if (is_array($token)) {
        if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], TRUE)) {
          continue;
        }
        $code .= $token[1];
      }
      else {
        $code .= $token;
      }
    }

    $forbidden = [
      'insert', 'update', 'delete', 'truncate', 'merge', 'upsert', 'select', 'query',
      'store', 'save', 'publish', 'createLocated', 'startTransaction', 'transaction',
      'commit', 'rollBack', 'acquire', 'release', 'load', 'copyIntoCampaign', 'provision',
      'storePublishedPackage',
    ];
    preg_match_all('/->\s*(' . implode('|', $forbidden) . ')\s*\(/i', $code, $matches);
    $this->assertSame([], $matches[0], 'Router must not mutate storage or invoke mutation services.');

    foreach (['PublishedDistrictCopyService', 'ForestCaveDistrictProvisioner', 'DungeonEditorService', 'EntityTypeManagerInterface', 'Connection', 'Drupal::'] as $forbidden_symbol) {
      $this->assertStringNotContainsString($forbidden_symbol, $code);
    }
    $this->assertStringContainsString('DistrictPromotionCopyPolicy', $code);
    $this->assertStringContainsString('->classify(', $code);
    $this->assertStringContainsString('->decidePublication(', $code);
    $this->assertStringContainsString('->decideCopy(', $code);
    $this->assertStringContainsString('->decidePromotion(', $code);
  }

  /**
   * Builds a minimal generation receipt document with scope metadata.
   */
  private function receiptDocument(string $scope, ?int $campaign_id): array {
    $document = [
      'schema_version' => DistrictGenerationCoordinator::RECEIPT_SCHEMA_VERSION,
      'metadata' => [
        'provenance' => [
          'source_scope' => $scope,
        ],
        'tags' => ['scope:' . $scope],
      ],
    ];
    if ($campaign_id !== NULL) {
      $document['campaign_id'] = (string) $campaign_id;
    }
    return $document;
  }

  /**
   * Builds a minimal copy package with PublishedDistrictCopyService markers.
   */
  private function packageDocument(?string $source_scope, ?string $runtime_scope, ?int $generated_campaign_id): array {
    $metadata = [];
    if ($generated_campaign_id !== NULL) {
      $metadata['generated_campaign_id'] = $generated_campaign_id;
    }
    $room_row = [];
    if ($source_scope !== NULL) {
      $room_row['contents_data'] = [
        '_source' => [
          'kind' => 'published_district_copy',
          'canonical_scope' => $source_scope,
        ],
      ];
    }
    if ($runtime_scope !== NULL) {
      $room_row['layout_data'] = [
        'metadata' => [
          'campaign_source' => [
            'canonical_scope' => $runtime_scope,
          ],
        ],
      ];
    }
    return [
      'schema_version' => PublishedDistrictCopyService::PACKAGE_SCHEMA_VERSION,
      'world_id' => 'Forseti',
      'level_id' => 0,
      'published' => [
        'aggregate' => [
          'kind' => 'district',
          'metadata' => $metadata,
        ],
      ],
      'room_row' => $room_row,
    ];
  }

}
