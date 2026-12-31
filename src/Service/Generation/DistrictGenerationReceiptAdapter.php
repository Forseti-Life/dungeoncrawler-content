<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Coordinator-facing lifecycle adapter for district generation receipts.
 *
 * Bridges read-only preview generation with receipt persistence so a
 * coordinator can create preview receipts, record child artifacts, advance
 * readiness, and load receipts without creating or publishing districts.
 */
final class DistrictGenerationReceiptAdapter {

  public const PUBLICATION_PENDING = 'publication_pending';

  public function __construct(
    private readonly DistrictGenerationCoordinator $coordinator,
    private readonly DistrictGenerationReceiptRepository $repository,
  ) {}

  /**
   * Generates a preview receipt and persists it idempotently.
   *
   * Existing receipts are resumed without overwriting their mutable state.
   *
   * @param array<string, mixed> $request
   *   Coordinator preview request.
   *
   * @return array<string, mixed>
   *   Stored receipt wrapper.
   */
  public function createPreviewReceipt(array $request): array {
    $preview = $this->coordinator->preview($request);
    return $this->repository->createOrResume($preview['receipt']);
  }

  /**
   * Creates or resumes a receipt that cannot become ready before publication.
   */
  public function createPublicationReceipt(array $request): array {
    $receipt = $this->coordinator->preview($request)['receipt'];
    $receipt['readiness'] = $this->withPublicationPending($receipt['readiness']);
    $stored = $this->repository->createOrResume($receipt);
    if (($stored['receipt']['readiness']['ready'] ?? FALSE) === TRUE) {
      throw new \RuntimeException('district_generation_receipt_ready_before_publication');
    }
    if (!in_array(self::PUBLICATION_PENDING, $stored['receipt']['readiness']['blockers'], TRUE)) {
      return $this->repository->updateState($stored['receipt'], [
        'readiness' => $this->withPublicationPending($stored['receipt']['readiness']),
      ]);
    }
    return $stored;
  }

  /**
   * Clears the publication blocker only after a publication artifact exists.
   */
  public function completePublicationReceipt(array $receipt): array {
    $document = $this->resolveReceiptDocument($receipt);
    $published = FALSE;
    foreach ((array) ($document['child_artifacts'] ?? []) as $artifact) {
      if (is_array($artifact) && ($artifact['artifact_type'] ?? NULL) === 'publication'
        && ($artifact['status'] ?? NULL) === 'ready') {
        $published = TRUE;
        break;
      }
    }
    if (!$published) {
      throw new \RuntimeException('district_generation_publication_artifact_missing');
    }
    $readiness = $document['readiness'];
    if (!in_array(self::PUBLICATION_PENDING, $readiness['blockers'], TRUE)) {
      throw new \RuntimeException('district_generation_publication_blocker_missing');
    }
    $readiness['blockers'] = array_values(array_filter(
      $readiness['blockers'],
      static fn(string $blocker): bool => $blocker !== self::PUBLICATION_PENDING,
    ));
    if ($readiness['blockers'] === []) {
      $readiness = ['status' => 'ready', 'ready' => TRUE, 'blockers' => [], 'completed_at' => gmdate(DATE_RFC3339)];
    }
    return $this->repository->updateState($document, ['readiness' => $readiness]);
  }

  private function withPublicationPending(array $readiness): array {
    if (($readiness['ready'] ?? FALSE) === TRUE) {
      return [
        'status' => 'pending',
        'ready' => FALSE,
        'blockers' => [self::PUBLICATION_PENDING],
        'next_action' => 'publish_district',
      ];
    }
    $readiness['blockers'] = array_values(array_unique([...$readiness['blockers'], self::PUBLICATION_PENDING]));
    return $readiness;
  }

  /**
   * Records or replaces a child artifact on a stored receipt.
   *
   * @param array<string, mixed> $receipt
   *   Stored receipt wrapper, receipt document, or district identity array.
   * @param array<string, mixed> $artifact
   *   Child artifact document including artifact_id.
   *
   * @return array<string, mixed>
   *   Updated receipt wrapper.
   */
  public function recordChildArtifact(array $receipt, array $artifact): array {
    return $this->repository->recordChildArtifact($this->resolveReceiptDocument($receipt), $artifact);
  }

  /**
   * Replaces the readiness state of a stored receipt.
   *
   * @param array<string, mixed> $receipt
   *   Stored receipt wrapper, receipt document, or district identity array.
   * @param array<string, mixed> $readiness
   *   Complete readiness state document.
   *
   * @return array<string, mixed>
   *   Updated receipt wrapper.
   */
  public function updateReadiness(array $receipt, array $readiness): array {
    return $this->repository->updateState($this->resolveReceiptDocument($receipt), ['readiness' => $readiness]);
  }

  /**
   * Loads a receipt by district identity.
   *
   * @return array<string, mixed>|null
   *   Stored receipt wrapper, or NULL when absent.
   */
  public function load(?string $campaign_id, string $world_id, int $level_id, string $h3_r10): ?array {
    return $this->repository->load($campaign_id, $world_id, $level_id, $h3_r10);
  }

  /**
   * Resolves a stored receipt document from a wrapper, document, or identity.
   *
   * @param array<string, mixed> $receipt
   *   Stored receipt wrapper, receipt document, or district identity array.
   *
   * @return array<string, mixed>
   *   Receipt document suitable for repository state mutations.
   */
  private function resolveReceiptDocument(array $receipt): array {
    if (isset($receipt['receipt']) && is_array($receipt['receipt'])) {
      return $receipt['receipt'];
    }
    if (isset($receipt['schema_version']) && is_string($receipt['schema_version'])) {
      return $receipt;
    }

    if (!isset($receipt['world_id'], $receipt['level_id'], $receipt['h3_r10'])
      || !is_string($receipt['world_id'])
      || !is_int($receipt['level_id'])
      || !is_string($receipt['h3_r10'])) {
      throw new \InvalidArgumentException('district_generation_receipt_identity_invalid');
    }

    $campaign_id = NULL;
    if (array_key_exists('campaign_id', $receipt) && $receipt['campaign_id'] !== NULL) {
      $raw_campaign_id = $receipt['campaign_id'];
      if (is_int($raw_campaign_id) && $raw_campaign_id > 0) {
        $campaign_id = (string) $raw_campaign_id;
      }
      elseif (is_string($raw_campaign_id) && $raw_campaign_id !== '') {
        $campaign_id = $raw_campaign_id;
      }
      else {
        throw new \InvalidArgumentException('district_generation_receipt_identity_invalid');
      }
    }

    $loaded = $this->repository->load(
      $campaign_id,
      $receipt['world_id'],
      $receipt['level_id'],
      strtolower(trim($receipt['h3_r10'])),
    );
    if ($loaded === NULL) {
      throw new \RuntimeException('district_generation_receipt_not_found');
    }
    return $loaded['receipt'];
  }

}
