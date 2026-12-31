<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Component\Utility\Html;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\dungeoncrawler_content\Service\ObjectImageService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Terrain tile review page with single-tile and 3x3 tiled previews.
 */
class TerrainTileReviewController extends ControllerBase {

  /**
   * Constructs the controller.
   */
  public function __construct(
    protected Connection $database,
    protected GeneratedImageRepository $generatedImageRepository,
    protected ObjectImageService $objectImageService,
    protected CsrfTokenGenerator $csrfToken,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('dungeoncrawler_content.generated_image_repository'),
      $container->get('dungeoncrawler_content.object_image'),
      $container->get('csrf_token'),
      $container->get('date.formatter'),
    );
  }

  /**
   * Builds the terrain tile review page.
   */
  public function content(): array {
    if (!$this->database->schema()->tableExists('dc_generated_image_links')
      || !$this->database->schema()->tableExists('dc_generated_images')) {
      return [
        '#type' => 'container',
        '#attributes' => ['class' => ['container', 'py-4']],
        'empty' => [
          '#markup' => '<p>' . $this->t('Generated image tables are not available yet.') . '</p>',
        ],
      ];
    }

    $query = $this->database->select('dc_generated_image_links', 'l');
    $query->join('dc_generated_images', 'i', 'i.id = l.image_id');
    $rows = $query
      ->fields('l', ['object_id', 'image_id', 'updated'])
      ->fields('i', ['image_uuid', 'prompt_text', 'created', 'status', 'file_uri', 'public_url'])
      ->condition('l.table_name', 'dungeoncrawler_content_terrain_images')
      ->condition('l.slot', 'tile')
      ->condition('l.variant', 'original')
      ->condition('l.is_primary', 1)
      ->condition('i.deleted', 0)
      ->condition('i.status', 'ready')
      ->orderBy('l.object_id', 'ASC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $cards = [];
    foreach ($rows as $row) {
      $url = trim((string) $this->generatedImageRepository->resolveClientUrl($row));
      $terrain_id = trim((string) ($row['object_id'] ?? ''));
      $image_uuid = trim((string) ($row['image_uuid'] ?? ''));
      $prompt = trim((string) ($row['prompt_text'] ?? ''));
      $created = isset($row['created']) ? (int) $row['created'] : 0;
      $cards[] = [
        '#type' => 'container',
        '#attributes' => [
          'id' => $this->buildTerrainAnchorId($terrain_id),
          'style' => 'border:1px solid #d1d5db;border-radius:8px;padding:12px;background:#fff;',
        ],
        'header' => [
          '#markup' => '<div style="margin-bottom:10px;">'
            . '<div style="font-weight:700;">' . Html::escape($terrain_id) . '</div>'
            . '<div style="font-size:12px;color:#374151;">UUID: ' . Html::escape($image_uuid) . '</div>'
            . '<div style="font-size:12px;color:#374151;">Created: ' . Html::escape($created > 0 ? $this->dateFormatter->format($created, 'custom', 'Y-m-d H:i:s') : 'n/a') . '</div>'
            . '</div>',
        ],
        'previews' => [
          '#markup' => $this->buildPreviewMarkup($terrain_id, $url),
        ],
        'actions' => $this->buildActionLinks($terrain_id),
        'prompt' => [
          '#markup' => '<details style="margin-top:10px;"><summary style="cursor:pointer;">Prompt</summary>'
            . '<pre style="white-space:pre-wrap;overflow:auto;max-height:180px;background:#f8fafc;padding:8px;border:1px solid #e5e7eb;">'
            . Html::escape($prompt)
            . '</pre></details>',
        ],
      ];
    }

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['container', 'py-4']],
      'intro' => [
        '#markup' => '<h2 style="margin-bottom:6px;">' . $this->t('Terrain Tile Review') . '</h2>'
          . '<p style="margin-top:0;color:#374151;">' . $this->t('Each terrain shows one source tile and a 3x3 tiled preview for seam/artifact review.') . '</p>',
      ],
      'grid_open' => ['#markup' => '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(360px,1fr));gap:12px;">'],
      'cards' => $cards,
      'grid_close' => ['#markup' => '</div>'],
      '#attached' => [
        'library' => [
          'dungeoncrawler_content/terrain-tile-review',
        ],
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Handles terrain regeneration requests from the review page.
   */
  public function regenerate(string $terrain_id): RedirectResponse {
    $terrain_id = trim($terrain_id);
    $token = trim((string) \Drupal::request()->query->get('token', ''));
    $fragment = trim((string) \Drupal::request()->query->get('fragment', ''));
    if ($fragment !== '' && !preg_match('/^[A-Za-z0-9._-]{1,190}$/', $fragment)) {
      $fragment = '';
    }

    if ($token === '' || !$this->csrfToken->validate($token, 'terrain_tile_review_regenerate')) {
      $this->messenger()->addError($this->t('Invalid request token. Please try again.'));
      return new RedirectResponse(Url::fromRoute('dungeoncrawler_content.terrain_tile_review', [], $fragment !== '' ? ['fragment' => $fragment] : [])->toString());
    }

    if ($terrain_id === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/', $terrain_id)) {
      $this->messenger()->addError($this->t('Invalid terrain type.'));
      return new RedirectResponse(Url::fromRoute('dungeoncrawler_content.terrain_tile_review', [], $fragment !== '' ? ['fragment' => $fragment] : [])->toString());
    }

    try {
      $stored = $this->objectImageService->generate('terrain', $terrain_id, '', (int) $this->currentUser()->id());
      if (!empty($stored['stored'])) {
        $this->messenger()->addStatus($this->t('Generated a new @terrain terrain tile.', ['@terrain' => $terrain_id]));
      }
      else {
        $this->messenger()->addError($this->t('Generation failed for @terrain (@reason).', [
          '@terrain' => $terrain_id,
          '@reason' => (string) ($stored['reason'] ?? 'unknown_error'),
        ]));
      }
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('Generation failed for @terrain (@message).', [
        '@terrain' => $terrain_id,
        '@message' => $exception->getMessage(),
      ]));
    }
    return new RedirectResponse(Url::fromRoute('dungeoncrawler_content.terrain_tile_review', [], $fragment !== '' ? ['fragment' => $fragment] : [])->toString());
  }

  /**
   * Promotes a selected terrain image version as primary.
   */
  public function promoteVersion(string $terrain_id, string $image_uuid): RedirectResponse {
    $terrain_id = trim($terrain_id);
    $image_uuid = trim($image_uuid);
    if ($terrain_id === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/', $terrain_id)) {
      $this->messenger()->addError($this->t('Invalid terrain type.'));
      return new RedirectResponse(Url::fromRoute('dungeoncrawler_content.terrain_tile_review')->toString());
    }
    if ($image_uuid === '' || !preg_match('/^[0-9a-fA-F-]{36}$/', $image_uuid)) {
      $this->messenger()->addError($this->t('Invalid image version id.'));
      return new RedirectResponse(Url::fromRoute('dungeoncrawler_content.terrain_tile_prompt_form', [
        'terrain_id' => $terrain_id,
      ])->toString());
    }

    try {
      $stored = $this->objectImageService->promote('terrain', $terrain_id, $image_uuid);
      if (!empty($stored['stored'])) {
        $this->messenger()->addStatus($this->t('Selected version is now primary for @terrain.', ['@terrain' => $terrain_id]));
      }
      else {
        $this->messenger()->addError($this->t('Could not select that version for @terrain.', ['@terrain' => $terrain_id]));
      }
    }
    catch (\Throwable $exception) {
      $this->messenger()->addError($this->t('Version selection failed for @terrain (@message).', [
        '@terrain' => $terrain_id,
        '@message' => $exception->getMessage(),
      ]));
    }

    return new RedirectResponse(Url::fromRoute('dungeoncrawler_content.terrain_tile_prompt_form', [
      'terrain_id' => $terrain_id,
    ])->toString());
  }

  /**
   * Builds per-terrain generate action link.
   */
  protected function buildActionLinks(string $terrain_id): array {
    return [
      '#type' => 'container',
      '#attributes' => ['style' => 'margin-top:10px;'],
      'edit' => [
        '#type' => 'link',
        '#title' => $this->t('Edit Prompt'),
        '#url' => Url::fromRoute('dungeoncrawler_content.terrain_tile_prompt_form', [
          'terrain_id' => $terrain_id,
        ]),
        '#attributes' => [
          'class' => ['button'],
        ],
      ],
    ];
  }

  /**
   * Builds a stable anchor id for a terrain tile card.
   */
  protected function buildTerrainAnchorId(string $terrain_id): string {
    $normalized = preg_replace('/[^A-Za-z0-9._-]/', '-', $terrain_id) ?? '';
    return 'terrain-tile-' . trim($normalized, '-');
  }

  /**
   * Builds single-tile and nine-tile preview markup.
   */
  protected function buildPreviewMarkup(string $terrain_id, string $url): string {
    if ($url === '') {
      return '<div style="color:#b91c1c;">Missing primary image URL for ' . Html::escape($terrain_id) . '.</div>';
    }
    $safe_url = Html::escape($url);
    $single = '<img src="' . $safe_url . '" alt="' . Html::escape($terrain_id) . ' single tile" '
      . 'width="96" height="96" class="dc-terrain-single-tile" />';

    $rows = '';
    for ($r = 0; $r < 3; $r++) {
      $rows .= '<tr>';
      for ($c = 0; $c < 3; $c++) {
        $rows .= '<td class="dc-terrain-tile-cell">'
          . '<img src="' . $safe_url . '" alt="' . Html::escape($terrain_id) . ' tiled preview" width="64" height="64" class="dc-terrain-tile-img" />'
          . '</td>';
      }
      $rows .= '</tr>';
    }
    $grid = '<table aria-label="' . Html::escape($terrain_id) . ' tiled preview" cellspacing="0" cellpadding="0" class="dc-terrain-tile-grid">'
      . '<tbody>' . $rows . '</tbody></table>';

    return '<div class="dc-terrain-preview-row">'
      . '<div class="dc-terrain-preview-block"><div class="dc-terrain-preview-label">Single tile</div>' . $single . '</div>'
      . '<div class="dc-terrain-preview-block"><div class="dc-terrain-preview-label">Tiled preview (3x3)</div>' . $grid . '</div>'
      . '</div>';
  }

}

