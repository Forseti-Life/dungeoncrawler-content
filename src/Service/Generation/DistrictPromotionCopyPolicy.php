<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;

/**
 * Pure authority policy for district publication, promotion, and campaign copy.
 *
 * Classifies generation receipt wrappers/documents and published district
 * copy packages into the DG-019 canonical scopes:
 * - shared_authored: authored shared canonical content.
 * - campaign_private: content owned by one campaign.
 * - promoted_generated: generated content promoted to shared canonical content.
 *
 * Copy packages built as campaign-generated are campaign-private until they
 * are promoted and republished through the normal shared package path.
 *
 * This class is stateless and never reads or writes Drupal storage, queues,
 * locks, or artifacts. Callers enforce allowed decisions in their own
 * transactional boundary.
 */
final class DistrictPromotionCopyPolicy {

  public const SCOPE_SHARED_AUTHORED = DistrictGenerationCoordinator::SOURCE_SCOPE_SHARED_AUTHORED;
  public const SCOPE_CAMPAIGN_PRIVATE = DistrictGenerationCoordinator::SOURCE_SCOPE_CAMPAIGN_PRIVATE;
  public const SCOPE_PROMOTED_GENERATED = DistrictGenerationCoordinator::SOURCE_SCOPE_PROMOTED_GENERATED;

  public const SCOPES = [
    self::SCOPE_SHARED_AUTHORED,
    self::SCOPE_CAMPAIGN_PRIVATE,
    self::SCOPE_PROMOTED_GENERATED,
  ];

  public const ORIGIN_RECEIPT = 'receipt';
  public const ORIGIN_PACKAGE = 'package';

  public const REASON_SHARED_CANONICAL_PUBLISHABLE = 'shared_canonical_publishable';
  public const REASON_PROMOTED_GENERATION_PUBLISHABLE = 'promoted_generation_publishable';
  public const REASON_CAMPAIGN_PRIVATE_NOT_PUBLISHABLE = 'campaign_private_not_publishable';
  public const REASON_SHARED_CANONICAL_COPY_ALLOWED = 'shared_canonical_copy_allowed';
  public const REASON_PROMOTED_GENERATION_COPY_ALLOWED = 'promoted_generation_copy_allowed';
  public const REASON_CAMPAIGN_PRIVATE_OWNER_COPY_ALLOWED = 'campaign_private_owner_copy_allowed';
  public const REASON_CAMPAIGN_PRIVATE_CAMPAIGN_MISMATCH = 'campaign_private_campaign_mismatch';
  public const REASON_CAMPAIGN_PRIVATE_OWNER_PROMOTION_ALLOWED = 'campaign_private_owner_promotion_allowed';
  public const REASON_PROMOTED_GENERATION_ALREADY_PROMOTED = 'promoted_generation_already_promoted';
  public const REASON_SHARED_AUTHORED_NOT_PROMOTABLE = 'shared_authored_not_promotable';

  private const GENERATED_DISTRICT_SCOPE_MARKER = 'campaign_generated';
  private const PUBLISHED_PACKAGE_SCOPE_MARKER = 'published';

  /**
   * Classifies a receipt wrapper/document or copy package.
   *
   * Accepted receipt inputs follow DistrictGenerationReceiptAdapter and
   * DistrictGenerationReceiptRepository shapes: either a stored/preview
   * wrapper containing a receipt document, or a receipt document itself.
   * Accepted package inputs follow PublishedDistrictCopyService::buildPackage.
   *
   * @param array<string, mixed> $document
   *   Receipt wrapper, receipt document, or copy package.
   *
   * @return array{scope:string,campaign_id:?int,generated:bool,origin:string}
   *   Canonical scope classification.
   *
   * @throws \InvalidArgumentException
   *   When the document or its scope metadata is invalid.
   * @throws \RuntimeException
   *   When a generated package lacks its generating campaign identity.
   */
  public function classify(array $document): array {
    if ($document === [] || array_is_list($document)) {
      throw new \InvalidArgumentException('district_promotion_document_invalid');
    }

    if (array_key_exists('receipt', $document)) {
      if (!is_array($document['receipt']) || !$this->isReceiptDocument($document['receipt'])) {
        throw new \InvalidArgumentException('district_promotion_document_invalid');
      }
      return $this->classifyReceipt($document['receipt']);
    }
    if ($this->isReceiptDocument($document)) {
      return $this->classifyReceipt($document);
    }
    if ($this->isPackageDocument($document)) {
      return $this->classifyPackage($document);
    }
    throw new \InvalidArgumentException('district_promotion_document_invalid');
  }

  /**
   * Returns the canonical scope for a receipt or copy package.
   */
  public function resolveScope(array $document): string {
    return $this->classify($document)['scope'];
  }

  /**
   * Decides whether a receipt or package may be published as shared canonical.
   *
   * @return array<string, mixed>
   *   Decision document with allowed, action, reason, scope, campaign_id,
   *   generated, target_campaign_id, and resulting_scope keys.
   */
  public function decidePublication(array $document): array {
    $classification = $this->classify($document);
    if ($classification['scope'] === self::SCOPE_SHARED_AUTHORED) {
      return $this->decision(
        'publish',
        $classification,
        NULL,
        TRUE,
        self::REASON_SHARED_CANONICAL_PUBLISHABLE,
      );
    }
    if ($classification['scope'] === self::SCOPE_PROMOTED_GENERATED) {
      return $this->decision(
        'publish',
        $classification,
        NULL,
        TRUE,
        self::REASON_PROMOTED_GENERATION_PUBLISHABLE,
      );
    }
    return $this->decision(
      'publish',
      $classification,
      NULL,
      FALSE,
      self::REASON_CAMPAIGN_PRIVATE_NOT_PUBLISHABLE,
    );
  }

  /**
   * Decides whether a receipt or package may be copied into a campaign.
   *
   * Shared canonical and promoted generated content may be copied into any
   * campaign. Campaign-private content, including campaign-generated copy
   * packages, may only be copied into its owning/generating campaign.
   *
   * @return array<string, mixed>
   *   Decision document.
   */
  public function decideCopy(array $document, int $target_campaign_id): array {
    $this->assertTargetCampaign($target_campaign_id);
    $classification = $this->classify($document);
    return match ($classification['scope']) {
      self::SCOPE_SHARED_AUTHORED => $this->decision(
        'copy',
        $classification,
        $target_campaign_id,
        TRUE,
        self::REASON_SHARED_CANONICAL_COPY_ALLOWED,
      ),
      self::SCOPE_PROMOTED_GENERATED => $this->decision(
        'copy',
        $classification,
        $target_campaign_id,
        TRUE,
        self::REASON_PROMOTED_GENERATION_COPY_ALLOWED,
      ),
      default => $classification['campaign_id'] === $target_campaign_id
        ? $this->decision(
          'copy',
          $classification,
          $target_campaign_id,
          TRUE,
          self::REASON_CAMPAIGN_PRIVATE_OWNER_COPY_ALLOWED,
        )
        : $this->decision(
          'copy',
          $classification,
          $target_campaign_id,
          FALSE,
          self::REASON_CAMPAIGN_PRIVATE_CAMPAIGN_MISMATCH,
        ),
    };
  }

  /**
   * Decides whether campaign-private content may be promoted to shared.
   *
   * Only the owning/generating campaign may promote its private content, and
   * successful promotion results in the promoted_generated scope. Shared
   * authored content is already canonical and promoted generation is already
   * promoted, so neither can be promoted again.
   *
   * @return array<string, mixed>
   *   Decision document. Allowed promotions set resulting_scope to
   *   promoted_generated.
   */
  public function decidePromotion(array $document, int $promoting_campaign_id): array {
    $this->assertTargetCampaign($promoting_campaign_id);
    $classification = $this->classify($document);
    if ($classification['scope'] === self::SCOPE_SHARED_AUTHORED) {
      return $this->decision(
        'promote',
        $classification,
        $promoting_campaign_id,
        FALSE,
        self::REASON_SHARED_AUTHORED_NOT_PROMOTABLE,
      );
    }
    if ($classification['scope'] === self::SCOPE_PROMOTED_GENERATED) {
      return $this->decision(
        'promote',
        $classification,
        $promoting_campaign_id,
        FALSE,
        self::REASON_PROMOTED_GENERATION_ALREADY_PROMOTED,
      );
    }
    if ($classification['campaign_id'] !== $promoting_campaign_id) {
      return $this->decision(
        'promote',
        $classification,
        $promoting_campaign_id,
        FALSE,
        self::REASON_CAMPAIGN_PRIVATE_CAMPAIGN_MISMATCH,
      );
    }
    return $this->decision(
      'promote',
      $classification,
      $promoting_campaign_id,
      TRUE,
      self::REASON_CAMPAIGN_PRIVATE_OWNER_PROMOTION_ALLOWED,
      self::SCOPE_PROMOTED_GENERATED,
    );
  }

  /**
   * Convenience boolean wrapper for decidePublication().
   */
  public function canPublish(array $document): bool {
    return $this->decidePublication($document)['allowed'];
  }

  /**
   * Convenience boolean wrapper for decideCopy().
   */
  public function canCopyIntoCampaign(array $document, int $target_campaign_id): bool {
    return $this->decideCopy($document, $target_campaign_id)['allowed'];
  }

  /**
   * Convenience boolean wrapper for decidePromotion().
   */
  public function canPromote(array $document, int $promoting_campaign_id): bool {
    return $this->decidePromotion($document, $promoting_campaign_id)['allowed'];
  }

  /**
   * Classifies a receipt document from coordinator provenance and tags.
   *
   * @return array{scope:string,campaign_id:?int,generated:bool,origin:string}
   *   Canonical scope classification.
   */
  private function classifyReceipt(array $receipt): array {
    $metadata = $receipt['metadata'] ?? NULL;
    if (!is_array($metadata)) {
      throw new \InvalidArgumentException('district_generation_receipt_metadata_invalid');
    }

    $provenance_scope = NULL;
    if (array_key_exists('provenance', $metadata)) {
      if (!is_array($metadata['provenance'])) {
        throw new \InvalidArgumentException('district_generation_receipt_metadata_invalid');
      }
      if (array_key_exists('source_scope', $metadata['provenance'])
        && $metadata['provenance']['source_scope'] !== NULL) {
        $provenance_scope = $metadata['provenance']['source_scope'];
        if (!is_string($provenance_scope)) {
          throw new \InvalidArgumentException('district_generation_source_scope_invalid');
        }
      }
    }

    $tag_scope = NULL;
    if (array_key_exists('tags', $metadata)) {
      if (!is_array($metadata['tags'])) {
        throw new \InvalidArgumentException('district_generation_receipt_metadata_invalid');
      }
      foreach ($metadata['tags'] as $tag) {
        if (!is_string($tag) || !str_starts_with($tag, 'scope:')) {
          continue;
        }
        $candidate = substr($tag, 6);
        if ($tag_scope !== NULL && $tag_scope !== $candidate) {
          throw new \InvalidArgumentException('district_promotion_scope_invalid');
        }
        $tag_scope = $candidate;
      }
    }

    if ($provenance_scope !== NULL && !in_array($provenance_scope, self::SCOPES, TRUE)) {
      throw new \InvalidArgumentException('district_generation_source_scope_invalid');
    }
    if ($tag_scope !== NULL && !in_array($tag_scope, self::SCOPES, TRUE)) {
      throw new \InvalidArgumentException('district_generation_source_scope_invalid');
    }
    if ($provenance_scope !== NULL && $tag_scope !== NULL && $provenance_scope !== $tag_scope) {
      throw new \InvalidArgumentException('district_promotion_scope_invalid');
    }
    $scope = $provenance_scope ?? $tag_scope;
    if ($scope === NULL) {
      throw new \InvalidArgumentException('district_generation_source_scope_invalid');
    }

    $campaign_id = $this->receiptCampaignId($receipt);
    if ($scope === self::SCOPE_CAMPAIGN_PRIVATE && $campaign_id === NULL) {
      throw new \InvalidArgumentException('district_generation_campaign_private_requires_campaign_id');
    }

    return [
      'scope' => $scope,
      'campaign_id' => $campaign_id,
      'generated' => $scope === self::SCOPE_PROMOTED_GENERATED,
      'origin' => self::ORIGIN_RECEIPT,
    ];
  }

  /**
   * Classifies a copy package from its copy-source scope markers.
   *
   * @return array{scope:string,campaign_id:?int,generated:bool,origin:string}
   *   Canonical scope classification.
   */
  private function classifyPackage(array $package): array {
    if (($package['schema_version'] ?? NULL) !== PublishedDistrictCopyService::PACKAGE_SCHEMA_VERSION) {
      throw new \InvalidArgumentException('district_promotion_package_invalid');
    }
    $published = $package['published'] ?? NULL;
    if (!is_array($published) || !is_array($published['aggregate'] ?? NULL)
      || ($published['aggregate']['kind'] ?? NULL) !== 'district') {
      throw new \InvalidArgumentException('district_promotion_package_invalid');
    }
    $aggregate = $published['aggregate'];
    $metadata = is_array($aggregate['metadata'] ?? NULL) ? $aggregate['metadata'] : [];
    $room = is_array($package['room_row'] ?? NULL) ? $package['room_row'] : [];

    $markers = [];
    $source_scope = $room['contents_data']['_source']['canonical_scope'] ?? NULL;
    if ($source_scope !== NULL) {
      if (!is_string($source_scope)) {
        throw new \InvalidArgumentException('district_promotion_scope_invalid');
      }
      $markers[] = $this->packageMarker($source_scope);
    }
    $runtime_scope = $room['layout_data']['metadata']['campaign_source']['canonical_scope'] ?? NULL;
    if ($runtime_scope !== NULL) {
      if (!is_string($runtime_scope)) {
        throw new \InvalidArgumentException('district_promotion_scope_invalid');
      }
      $markers[] = $this->packageMarker($runtime_scope);
    }
    $unique_markers = [];
    foreach ($markers as $marker) {
      $unique_markers[$marker['scope'] . ':' . ($marker['generated'] ? '1' : '0')] = $marker;
    }
    if (count($unique_markers) > 1) {
      throw new \InvalidArgumentException('district_promotion_scope_invalid');
    }

    $generated_campaign_id = $metadata['generated_campaign_id'] ?? NULL;
    if ($unique_markers !== []) {
      $marker = reset($unique_markers);
      $scope = $marker['scope'];
      $generated = $marker['generated'];
    }
    elseif ($generated_campaign_id !== NULL) {
      $scope = self::SCOPE_CAMPAIGN_PRIVATE;
      $generated = TRUE;
    }
    else {
      $scope = self::SCOPE_SHARED_AUTHORED;
      $generated = FALSE;
    }

    $campaign_id = NULL;
    if ($scope === self::SCOPE_CAMPAIGN_PRIVATE) {
      if ($generated) {
        if (!is_int($generated_campaign_id) || $generated_campaign_id <= 0) {
          throw new \RuntimeException('generated_district_campaign_identity_missing');
        }
        $campaign_id = $generated_campaign_id;
      }
      else {
        $raw_campaign_id = $generated_campaign_id ?? ($metadata['campaign_id'] ?? NULL);
        if (is_int($raw_campaign_id) && $raw_campaign_id > 0) {
          $campaign_id = $raw_campaign_id;
        }
        elseif (is_string($raw_campaign_id) && preg_match('/^[1-9][0-9]{0,17}$/D', $raw_campaign_id) === 1) {
          $campaign_id = (int) $raw_campaign_id;
        }
        else {
          throw new \InvalidArgumentException('district_generation_campaign_private_requires_campaign_id');
        }
      }
    }

    return [
      'scope' => $scope,
      'campaign_id' => $campaign_id,
      'generated' => $generated,
      'origin' => self::ORIGIN_PACKAGE,
    ];
  }

  /**
   * Resolves a PublishedDistrictCopyService copy-source marker to a scope.
   *
   * @return array{scope:string,generated:bool}
   *   Resolved canonical scope marker.
   */
  private function packageMarker(string $marker): array {
    if ($marker === self::GENERATED_DISTRICT_SCOPE_MARKER) {
      return ['scope' => self::SCOPE_CAMPAIGN_PRIVATE, 'generated' => TRUE];
    }
    if ($marker === self::PUBLISHED_PACKAGE_SCOPE_MARKER) {
      return ['scope' => self::SCOPE_SHARED_AUTHORED, 'generated' => FALSE];
    }
    if (in_array($marker, self::SCOPES, TRUE)) {
      return [
        'scope' => $marker,
        'generated' => $marker === self::SCOPE_PROMOTED_GENERATED,
      ];
    }
    throw new \InvalidArgumentException('district_promotion_scope_invalid');
  }

  /**
   * Validates and normalizes the campaign_id field of a receipt document.
   */
  private function receiptCampaignId(array $receipt): ?int {
    if (!array_key_exists('campaign_id', $receipt) || $receipt['campaign_id'] === NULL) {
      return NULL;
    }
    $raw = $receipt['campaign_id'];
    if (is_int($raw) && $raw > 0) {
      return $raw;
    }
    if (is_string($raw) && preg_match('/^[1-9][0-9]{0,17}$/D', $raw) === 1) {
      return (int) $raw;
    }
    throw new \InvalidArgumentException('district_generation_campaign_id_invalid');
  }

  private function isReceiptDocument(array $document): bool {
    return ($document['schema_version'] ?? NULL) === DistrictGenerationCoordinator::RECEIPT_SCHEMA_VERSION;
  }

  private function isPackageDocument(array $document): bool {
    if (($document['schema_version'] ?? NULL) === PublishedDistrictCopyService::PACKAGE_SCHEMA_VERSION) {
      return TRUE;
    }
    if (isset($document['published']) && is_array($document['published'])) {
      if (array_key_exists('schema_version', $document)) {
        throw new \InvalidArgumentException('district_promotion_package_invalid');
      }
      return is_array($document['published']['aggregate'] ?? NULL);
    }
    return FALSE;
  }

  private function assertTargetCampaign(int $campaign_id): void {
    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('district_promotion_target_campaign_invalid');
    }
  }

  /**
   * Builds a deterministic policy decision document.
   *
   * @param array{scope:string,campaign_id:?int,generated:bool,origin:string} $classification
   *   Scope classification of the source document.
   *
   * @return array<string, mixed>
   *   Decision document.
   */
  private function decision(
    string $action,
    array $classification,
    ?int $target_campaign_id,
    bool $allowed,
    string $reason,
    ?string $resulting_scope = NULL,
  ): array {
    return [
      'action' => $action,
      'allowed' => $allowed,
      'reason' => $reason,
      'scope' => $classification['scope'],
      'campaign_id' => $classification['campaign_id'],
      'generated' => $classification['generated'],
      'target_campaign_id' => $target_campaign_id,
      'resulting_scope' => $resulting_scope,
    ];
  }

}
