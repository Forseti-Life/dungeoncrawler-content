<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\Map\MapAssetCatalog;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class MapAssetController extends ControllerBase {

  private const CONTEXTS = ['room', 'dungeon', 'district', 'world'];

  public function __construct(
    private readonly MapAssetCatalog $catalog,
    private readonly AccountProxyInterface $account,
  ) {}

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('dungeoncrawler_content.map_asset_catalog'),
      $container->get('current_user'),
    );
  }

  public function assets(Request $request): JsonResponse {
    $context = trim((string) $request->query->get('context', ''));
    if (!in_array($context, self::CONTEXTS, TRUE)) {
      return $this->error('map_asset_context_invalid', 'The map asset context is invalid.', 400);
    }
    $allowed = $this->account->hasPermission('administer dungeoncrawler content') || match ($context) {
      'room' => $this->account->hasPermission('edit canonical dungeoncrawler rooms'),
      'dungeon', 'district' => $this->account->hasPermission('edit canonical dungeoncrawler dungeons'),
      default => $this->account->hasPermission('edit canonical dungeoncrawler definitions'),
    };
    try {
      $query = [
        'terrain_types' => $this->queryList($request, 'terrain_types'),
        'object_refs' => $this->queryList($request, 'object_refs'),
      ];
      $source_map = $request->query->all()['source_map'] ?? NULL;
      if ($source_map !== NULL && !is_string($source_map)) {
        return $this->error('map_asset_source_map_invalid', 'The source_map query parameter must be a string.', 400);
      }
      if (is_string($source_map) && trim($source_map) !== '') {
        $query['source_map'] = trim($source_map);
      }
      $records = $this->catalog->resolveQuery($query, $allowed);
    }
    catch (\InvalidArgumentException $exception) {
      return $this->error($exception->getMessage(), str_replace('_', ' ', $exception->getMessage()), 400);
    }
    return new JsonResponse(['assets' => array_values($records)]);
  }

  private function queryList(Request $request, string $key): array {
    $raw = $request->query->all()[$key] ?? NULL;
    if ($raw === NULL || $raw === '') {
      return [];
    }
    if (!is_string($raw)) {
      throw new \InvalidArgumentException('map_asset_query_invalid:' . $key);
    }
    $values = [];
    foreach (explode(',', $raw) as $value) {
      $value = trim($value);
      if ($value !== '') {
        $values[$value] = TRUE;
      }
    }
    return array_keys($values);
  }

  private function error(string $code, string $message, int $status): JsonResponse {
    return new JsonResponse(['error' => [
      'code' => $code,
      'message' => $message,
    ]], $status);
  }

}
