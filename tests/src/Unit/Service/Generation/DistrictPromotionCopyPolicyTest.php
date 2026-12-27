<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\DistrictGenerationCoordinator;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictPromotionCopyPolicy;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the DG-019 promotion and campaign-copy authority policy.
 */
#[Group('dungeoncrawler_content')]
final class DistrictPromotionCopyPolicyTest extends UnitTestCase {

  private DistrictPromotionCopyPolicy $policy;

  protected function setUp(): void {
    parent::setUp();
    $this->policy = new DistrictPromotionCopyPolicy();
  }

  public function testReceiptScopeClassificationUsesProvenanceAndTags(): void {
    $shared = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL);
    $private = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 7);
    $promoted = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, NULL);

    $this->assertSame([
      'scope' => DistrictGenerationCoordinator::SOURCE_SCOPE_SHARED_AUTHORED,
      'campaign_id' => NULL,
      'generated' => FALSE,
      'origin' => DistrictPromotionCopyPolicy::ORIGIN_RECEIPT,
    ], $this->policy->classify($shared));
    $this->assertSame([
      'scope' => DistrictGenerationCoordinator::SOURCE_SCOPE_CAMPAIGN_PRIVATE,
      'campaign_id' => 7,
      'generated' => FALSE,
      'origin' => DistrictPromotionCopyPolicy::ORIGIN_RECEIPT,
    ], $this->policy->classify(['receipt' => $private, 'request_hash' => 'hash']));
    $this->assertSame([
      'scope' => DistrictGenerationCoordinator::SOURCE_SCOPE_PROMOTED_GENERATED,
      'campaign_id' => NULL,
      'generated' => TRUE,
      'origin' => DistrictPromotionCopyPolicy::ORIGIN_RECEIPT,
    ], $this->policy->classify($promoted));
    $this->assertSame(
      DistrictGenerationCoordinator::SOURCE_SCOPE_CAMPAIGN_PRIVATE,
      $this->policy->resolveScope($private),
    );

    $normalized = $private;
    $normalized['campaign_id'] = '7';
    $this->assertSame(7, $this->policy->classify($normalized)['campaign_id']);
  }

  public function testReceiptScopeFallsBackToSingleSignal(): void {
    $provenance_only = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, NULL);
    unset($provenance_only['metadata']['tags']);
    $this->assertSame(
      DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED,
      $this->policy->resolveScope($provenance_only),
    );

    $tag_only = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 3);
    unset($tag_only['metadata']['provenance']['source_scope']);
    $this->assertSame(
      DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE,
      $this->policy->resolveScope($tag_only),
    );
  }

  public function testPublicationAuthority(): void {
    $shared = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL);
    $private = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 7);
    $promoted = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, NULL);

    $allowed_shared = $this->policy->decidePublication($shared);
    $this->assertTrue($allowed_shared['allowed']);
    $this->assertSame('publish', $allowed_shared['action']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_SHARED_CANONICAL_PUBLISHABLE, $allowed_shared['reason']);
    $this->assertNull($allowed_shared['target_campaign_id']);
    $this->assertTrue($this->policy->canPublish($shared));

    $allowed_promoted = $this->policy->decidePublication($promoted);
    $this->assertTrue($allowed_promoted['allowed']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_PROMOTED_GENERATION_PUBLISHABLE, $allowed_promoted['reason']);
    $this->assertTrue($this->policy->canPublish($promoted));

    $denied_private = $this->policy->decidePublication($private);
    $this->assertFalse($denied_private['allowed']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_NOT_PUBLISHABLE, $denied_private['reason']);
    $this->assertSame(7, $denied_private['campaign_id']);
    $this->assertFalse($this->policy->canPublish($private));
  }

  public function testCopyAuthorityAcrossScopesAndCampaigns(): void {
    $shared = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL);
    $private = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 7);
    $promoted = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, NULL);

    $shared_copy = $this->policy->decideCopy($shared, 9);
    $this->assertTrue($shared_copy['allowed']);
    $this->assertSame('copy', $shared_copy['action']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_SHARED_CANONICAL_COPY_ALLOWED, $shared_copy['reason']);
    $this->assertSame(9, $shared_copy['target_campaign_id']);
    $this->assertTrue($this->policy->canCopyIntoCampaign($shared, 9));

    $promoted_copy = $this->policy->decideCopy($promoted, 9);
    $this->assertTrue($promoted_copy['allowed']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_PROMOTED_GENERATION_COPY_ALLOWED, $promoted_copy['reason']);
    $this->assertTrue($this->policy->canCopyIntoCampaign($promoted, 9));

    $owner_copy = $this->policy->decideCopy($private, 7);
    $this->assertTrue($owner_copy['allowed']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_OWNER_COPY_ALLOWED, $owner_copy['reason']);
    $this->assertTrue($this->policy->canCopyIntoCampaign($private, 7));

    $foreign_copy = $this->policy->decideCopy($private, 8);
    $this->assertFalse($foreign_copy['allowed']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_CAMPAIGN_MISMATCH, $foreign_copy['reason']);
    $this->assertFalse($this->policy->canCopyIntoCampaign($private, 8));
  }

  public function testPromotionAuthorityOnlyAllowsOwnerOfPrivateContent(): void {
    $shared = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL);
    $private = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 7);
    $promoted = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, NULL);

    $allowed = $this->policy->decidePromotion($private, 7);
    $this->assertTrue($allowed['allowed']);
    $this->assertSame('promote', $allowed['action']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_OWNER_PROMOTION_ALLOWED, $allowed['reason']);
    $this->assertSame(DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED, $allowed['resulting_scope']);
    $this->assertTrue($this->policy->canPromote($private, 7));

    $foreign = $this->policy->decidePromotion($private, 8);
    $this->assertFalse($foreign['allowed']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_CAMPAIGN_PRIVATE_CAMPAIGN_MISMATCH, $foreign['reason']);
    $this->assertNull($foreign['resulting_scope']);
    $this->assertFalse($this->policy->canPromote($private, 8));

    $from_shared = $this->policy->decidePromotion($shared, 7);
    $this->assertFalse($from_shared['allowed']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_SHARED_AUTHORED_NOT_PROMOTABLE, $from_shared['reason']);

    $from_promoted = $this->policy->decidePromotion($promoted, 7);
    $this->assertFalse($from_promoted['allowed']);
    $this->assertSame(DistrictPromotionCopyPolicy::REASON_PROMOTED_GENERATION_ALREADY_PROMOTED, $from_promoted['reason']);
  }

  public function testGeneratedCopyPackageIsPrivateUntilRepublishedAsShared(): void {
    $generated = $this->packageDocument([
      'source_scope' => 'campaign_generated',
      'runtime_scope' => 'campaign_generated',
      'generated_campaign_id' => 7,
    ]);
    $this->assertSame([
      'scope' => DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE,
      'campaign_id' => 7,
      'generated' => TRUE,
      'origin' => DistrictPromotionCopyPolicy::ORIGIN_PACKAGE,
    ], $this->policy->classify($generated));
    $this->assertTrue($this->policy->canCopyIntoCampaign($generated, 7));
    $this->assertFalse($this->policy->canCopyIntoCampaign($generated, 8));
    $this->assertFalse($this->policy->canPublish($generated));
    $this->assertTrue($this->policy->canPromote($generated, 7));
    $this->assertFalse($this->policy->canPromote($generated, 8));

    $published = $this->packageDocument([
      'source_scope' => 'published',
      'runtime_scope' => NULL,
      'generated_campaign_id' => NULL,
    ]);
    $this->assertSame(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, $this->policy->resolveScope($published));
    $this->assertTrue($this->policy->canPublish($published));
    $this->assertTrue($this->policy->canCopyIntoCampaign($published, 8));

    $promoted_republish = $this->packageDocument([
      'source_scope' => 'published',
      'runtime_scope' => NULL,
      'generated_campaign_id' => 7,
    ]);
    $this->assertSame(
      DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED,
      $this->policy->resolveScope($promoted_republish),
    );
    $this->assertTrue($this->policy->canCopyIntoCampaign($promoted_republish, 8));
    $this->assertFalse($this->policy->canPromote($promoted_republish, 7));
  }

  public function testPackageScopeFallbackAndExplicitPromotedMarker(): void {
    $inferred_generated = $this->packageDocument([
      'source_scope' => NULL,
      'runtime_scope' => NULL,
      'generated_campaign_id' => 5,
    ]);
    $classified = $this->policy->classify($inferred_generated);
    $this->assertSame(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, $classified['scope']);
    $this->assertSame(5, $classified['campaign_id']);
    $this->assertTrue($classified['generated']);

    $promoted_package = $this->packageDocument([
      'source_scope' => DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED,
      'runtime_scope' => NULL,
      'generated_campaign_id' => NULL,
    ]);
    $this->assertSame(
      DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED,
      $this->policy->resolveScope($promoted_package),
    );
    $this->assertTrue($this->policy->canPublish($promoted_package));
    $this->assertTrue($this->policy->canCopyIntoCampaign($promoted_package, 11));
  }

  public function testInvalidReceiptSignalsAreRejected(): void {
    $this->assertThrows(
      fn() => $this->policy->classify([]),
      \InvalidArgumentException::class,
      'district_promotion_document_invalid',
    );
    $this->assertThrows(
      fn() => $this->policy->classify(['schema_version' => 'other-v1']),
      \InvalidArgumentException::class,
      'district_promotion_document_invalid',
    );

    $missing = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL);
    unset($missing['metadata']['provenance']['source_scope'], $missing['metadata']['tags']);
    $this->assertThrows(
      fn() => $this->policy->classify($missing),
      \InvalidArgumentException::class,
      'district_generation_source_scope_invalid',
    );

    $unknown = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL);
    $unknown['metadata']['provenance']['source_scope'] = 'public';
    unset($unknown['metadata']['tags']);
    $this->assertThrows(
      fn() => $this->policy->classify($unknown),
      \InvalidArgumentException::class,
      'district_generation_source_scope_invalid',
    );

    $conflict = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL);
    $conflict['metadata']['tags'] = ['scope:promoted_generated'];
    $this->assertThrows(
      fn() => $this->policy->classify($conflict),
      \InvalidArgumentException::class,
      'district_promotion_scope_invalid',
    );

    $multiple_tags = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL);
    $multiple_tags['metadata']['tags'] = ['scope:shared_authored', 'scope:campaign_private'];
    $this->assertThrows(
      fn() => $this->policy->classify($multiple_tags),
      \InvalidArgumentException::class,
      'district_promotion_scope_invalid',
    );

    $private_without_owner = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, NULL);
    $this->assertThrows(
      fn() => $this->policy->classify($private_without_owner),
      \InvalidArgumentException::class,
      'district_generation_campaign_private_requires_campaign_id',
    );

    $malformed_owner = $this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 7);
    $malformed_owner['campaign_id'] = 'abc';
    $this->assertThrows(
      fn() => $this->policy->classify($malformed_owner),
      \InvalidArgumentException::class,
      'district_generation_campaign_id_invalid',
    );

    $this->assertThrows(
      fn() => $this->policy->decideCopy($this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED, NULL), 0),
      \InvalidArgumentException::class,
      'district_promotion_target_campaign_invalid',
    );
    $this->assertThrows(
      fn() => $this->policy->decidePromotion($this->receiptDocument(DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE, 7), -1),
      \InvalidArgumentException::class,
      'district_promotion_target_campaign_invalid',
    );
  }

  public function testInvalidPackageSignalsAreRejected(): void {
    $wrong_version = $this->packageDocument([
      'source_scope' => 'published',
      'runtime_scope' => NULL,
      'generated_campaign_id' => NULL,
    ]);
    $wrong_version['schema_version'] = 'published-district-copy-package-v2';
    $this->assertThrows(
      fn() => $this->policy->classify($wrong_version),
      \InvalidArgumentException::class,
      'district_promotion_package_invalid',
    );

    $missing_aggregate = $this->packageDocument([
      'source_scope' => 'published',
      'runtime_scope' => NULL,
      'generated_campaign_id' => NULL,
    ]);
    $missing_aggregate['published']['aggregate']['kind'] = 'room';
    $this->assertThrows(
      fn() => $this->policy->classify($missing_aggregate),
      \InvalidArgumentException::class,
      'district_promotion_package_invalid',
    );

    $conflicting_markers = $this->packageDocument([
      'source_scope' => 'campaign_generated',
      'runtime_scope' => 'campaign_generated',
      'generated_campaign_id' => 7,
    ]);
    $conflicting_markers['room_row']['layout_data']['metadata']['campaign_source']['canonical_scope'] = 'published';
    $this->assertThrows(
      fn() => $this->policy->classify($conflicting_markers),
      \InvalidArgumentException::class,
      'district_promotion_scope_invalid',
    );

    $unknown_marker = $this->packageDocument([
      'source_scope' => 'duplicated',
      'runtime_scope' => NULL,
      'generated_campaign_id' => NULL,
    ]);
    $this->assertThrows(
      fn() => $this->policy->classify($unknown_marker),
      \InvalidArgumentException::class,
      'district_promotion_scope_invalid',
    );

    $missing_generated_owner = $this->packageDocument([
      'source_scope' => 'campaign_generated',
      'runtime_scope' => 'campaign_generated',
      'generated_campaign_id' => NULL,
    ]);
    $this->assertThrows(
      fn() => $this->policy->classify($missing_generated_owner),
      \RuntimeException::class,
      'generated_district_campaign_identity_missing',
    );

    $string_generated_owner = $this->packageDocument([
      'source_scope' => 'campaign_generated',
      'runtime_scope' => 'campaign_generated',
      'generated_campaign_id' => '7',
    ]);
    $this->assertThrows(
      fn() => $this->policy->classify($string_generated_owner),
      \RuntimeException::class,
      'generated_district_campaign_identity_missing',
    );

    $private_package_without_owner = $this->packageDocument([
      'source_scope' => DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE,
      'runtime_scope' => NULL,
      'generated_campaign_id' => NULL,
    ]);
    $this->assertThrows(
      fn() => $this->policy->classify($private_package_without_owner),
      \InvalidArgumentException::class,
      'district_generation_campaign_private_requires_campaign_id',
    );
  }

  public function testPolicySourceContainsNoStorageOrMutationCalls(): void {
    $reflection = new \ReflectionClass(DistrictPromotionCopyPolicy::class);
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
      'commit', 'rollBack', 'acquire', 'release', 'load',
    ];
    $pattern = '/->\s*(' . implode('|', $forbidden) . ')\s*\(/i';
    preg_match_all($pattern, $code, $matches);
    $this->assertSame([], $matches[0], 'Policy must not read or mutate storage, publish districts, or call services.');

    $this->assertStringNotContainsString('DungeonEditorService', $code);
    $this->assertStringNotContainsString('EntityTypeManagerInterface', $code);
    $this->assertStringNotContainsString('Connection', $code);
    $this->assertStringNotContainsString('Drupal::', $code);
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
      'district_id' => 'district-0001',
      'world_id' => 'Forseti',
      'level_id' => 0,
      'profile_id' => 'city',
      'h3_r8' => '882a134d45fffff',
      'h3_r10' => '8a2a134d4477fff',
      'seed_domains' => [],
      'source_versions' => [],
      'elevation_state' => ['status' => 'ready'],
      'child_artifacts' => [],
      'validation' => [
        'status' => 'valid',
        'valid' => TRUE,
        'errors' => [],
        'warnings' => [],
        'validator_version' => 'district-generation-validator-v1',
      ],
      'readiness' => [
        'status' => 'ready',
        'ready' => TRUE,
        'blockers' => [],
      ],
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
  private function packageDocument(array $options): array {
    $metadata = [];
    if ($options['generated_campaign_id'] !== NULL) {
      $metadata['generated_campaign_id'] = $options['generated_campaign_id'];
    }
    $room_row = [];
    if ($options['source_scope'] !== NULL) {
      $room_row['contents_data'] = [
        '_source' => [
          'kind' => 'published_district_copy',
          'canonical_scope' => $options['source_scope'],
        ],
      ];
    }
    if ($options['runtime_scope'] !== NULL) {
      $room_row['layout_data'] = [
        'metadata' => [
          'campaign_source' => [
            'canonical_scope' => $options['runtime_scope'],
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

  /**
   * Asserts that a callable throws a specific exception and message.
   */
  private function assertThrows(callable $callback, string $class, string $message): void {
    $thrown = NULL;
    try {
      $callback();
    }
    catch (\Throwable $exception) {
      $thrown = $exception;
    }
    $this->assertInstanceOf($class, $thrown);
    $this->assertSame($message, $thrown->getMessage());
  }

}
