<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Pure DG-026a source-scope router for district generation documents.
 *
 * Routes shared canonical, campaign-private generated, and promoted generated
 * districts by consuming the DG-019 DistrictPromotionCopyPolicy. It returns an
 * executor enum value plus validation errors and never mutates storage or
 * delegates to copy, provisioning, publishing, or promotion services.
 */
final class DistrictSourceScopeRouter {

  public const SCHEMA_VERSION = 'district-source-scope-route-v1';
  public const BASIS = 'district_source_scope_router_v1';

  public const ACTION_PUBLISH = 'publish';
  public const ACTION_COPY = 'copy';
  public const ACTION_PROMOTE = 'promote';

  public const ACTIONS = [
    self::ACTION_PUBLISH,
    self::ACTION_COPY,
    self::ACTION_PROMOTE,
  ];

  public const EXECUTOR_SHARED_CANONICAL = 'shared_canonical';
  public const EXECUTOR_CAMPAIGN_PRIVATE_GENERATED = 'campaign_private_generated';
  public const EXECUTOR_PROMOTED = 'promoted';

  public const EXECUTORS = [
    self::EXECUTOR_SHARED_CANONICAL,
    self::EXECUTOR_CAMPAIGN_PRIVATE_GENERATED,
    self::EXECUTOR_PROMOTED,
  ];

  public function __construct(
    private readonly DistrictPromotionCopyPolicy $policy,
  ) {}

  /**
   * Routes a district document to an executor without performing mutations.
   *
   * Validation failures from the DG-019 policy are returned in errors; policy
   * denials are returned as valid routes with allowed=false and no executor.
   *
   * @param array<string, mixed> $document
   *   Receipt wrapper/document or copy package classified by DG-019 policy.
   * @param string $action
   *   One of publish, copy, or promote.
   * @param int|null $campaign_id
   *   Target campaign for copy/promote actions.
   *
   * @return array<string, mixed>
   *   Route document with valid, errors, allowed, executor, source_scope,
   *   resulting_scope, reason, requires_publication, and policy decision.
   */
  public function route(array $document, string $action = self::ACTION_PUBLISH, ?int $campaign_id = NULL): array {
    if (!in_array($action, self::ACTIONS, TRUE)) {
      return $this->errorRoute($action, ['district_source_scope_action_invalid'], $campaign_id);
    }
    if (($action === self::ACTION_COPY || $action === self::ACTION_PROMOTE)
      && ($campaign_id === NULL || $campaign_id <= 0)) {
      return $this->errorRoute($action, ['district_promotion_target_campaign_invalid'], $campaign_id);
    }

    try {
      $classification = $this->policy->classify($document);
      $decision = match ($action) {
        self::ACTION_PUBLISH => $this->policy->decidePublication($document),
        self::ACTION_COPY => $this->policy->decideCopy($document, (int) $campaign_id),
        self::ACTION_PROMOTE => $this->policy->decidePromotion($document, (int) $campaign_id),
      };
    }
    catch (\InvalidArgumentException | \RuntimeException $exception) {
      return $this->errorRoute($action, [$exception->getMessage()], $campaign_id);
    }

    $allowed = (bool) $decision['allowed'];
    $source_scope = (string) $decision['scope'];
    $resulting_scope = is_string($decision['resulting_scope'] ?? NULL)
      ? $decision['resulting_scope']
      : $source_scope;
    $executor = NULL;
    if ($allowed) {
      if ($action === self::ACTION_PROMOTE) {
        $executor = self::EXECUTOR_PROMOTED;
      }
      else {
        $executor = $this->executorForScope($source_scope);
      }
    }

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'valid' => TRUE,
      'errors' => [],
      'allowed' => $allowed,
      'action' => $action,
      'executor' => $executor,
      'source_scope' => $source_scope,
      'resulting_scope' => $resulting_scope,
      'generated' => (bool) $classification['generated'],
      'campaign_id' => $classification['campaign_id'],
      'target_campaign_id' => $decision['target_campaign_id'],
      'origin' => $classification['origin'],
      'reason' => $decision['reason'],
      'requires_publication' => $allowed && $action === self::ACTION_PROMOTE,
      'decision' => $decision,
      'mutation_performed' => FALSE,
    ];
  }

  /**
   * Maps a DG-019 canonical scope to its executor enum value.
   */
  public function executorForScope(string $source_scope): string {
    return match ($source_scope) {
      DistrictPromotionCopyPolicy::SCOPE_SHARED_AUTHORED => self::EXECUTOR_SHARED_CANONICAL,
      DistrictPromotionCopyPolicy::SCOPE_CAMPAIGN_PRIVATE => self::EXECUTOR_CAMPAIGN_PRIVATE_GENERATED,
      DistrictPromotionCopyPolicy::SCOPE_PROMOTED_GENERATED => self::EXECUTOR_PROMOTED,
      default => throw new \InvalidArgumentException('district_source_scope_invalid'),
    };
  }

  /**
   * Builds a validation-error route document.
   *
   * @param array<int, string> $errors
   *   Validation error codes.
   *
   * @return array<string, mixed>
   *   Invalid route document.
   */
  private function errorRoute(string $action, array $errors, ?int $campaign_id): array {
    return [
      'schema_version' => self::SCHEMA_VERSION,
      'basis' => self::BASIS,
      'valid' => FALSE,
      'errors' => array_values($errors),
      'allowed' => FALSE,
      'action' => $action,
      'executor' => NULL,
      'source_scope' => NULL,
      'resulting_scope' => NULL,
      'generated' => NULL,
      'campaign_id' => NULL,
      'target_campaign_id' => $campaign_id,
      'origin' => NULL,
      'reason' => NULL,
      'requires_publication' => FALSE,
      'decision' => NULL,
      'mutation_performed' => FALSE,
    ];
  }

}
