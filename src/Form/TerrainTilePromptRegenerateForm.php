<?php

namespace Drupal\dungeoncrawler_content\Form;

use Drupal\Component\Utility\Html;
use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\ObjectImageService;
use Drupal\dungeoncrawler_content\Service\TerrainImagePromptBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Edit full terrain prompt and generate a new tile image.
 */
class TerrainTilePromptRegenerateForm extends FormBase {

  public function __construct(
    protected Connection $database,
    protected ObjectImageService $objectImageService,
    protected TerrainImagePromptBuilder $terrainImagePromptBuilder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('dungeoncrawler_content.object_image'),
      $container->get('dungeoncrawler_content.terrain_image_prompt_builder'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'dungeoncrawler_content_terrain_tile_prompt_regenerate_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $terrain_id = ''): array {
    $terrain_id = trim($terrain_id);
    if ($terrain_id === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,190}$/', $terrain_id)) {
      throw new \InvalidArgumentException('terrain_id_invalid');
    }

    $form_state->set('terrain_id', $terrain_id);
    $default_prompt = $this->loadCurrentFullPrompt($terrain_id);

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Edit the full prompt for <strong>@terrain</strong>, then generate a new tile image.', [
        '@terrain' => $terrain_id,
      ]) . '</p>',
    ];
    $form['#attached']['library'][] = 'dungeoncrawler_content/terrain-tile-review';

    $form['prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Full prompt'),
      '#default_value' => $default_prompt,
      '#rows' => 12,
      '#description' => $this->t('This exact prompt text is sent to image generation.'),
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['generate'] = [
      '#type' => 'submit',
      '#value' => $this->t('Generate New'),
      '#button_type' => 'primary',
      '#name' => 'generate_new',
    ];
    $versions = $this->objectImageService->versions('terrain', $terrain_id);
    if ($versions !== []) {
      $latest_five = array_slice($versions, 0, 5);
      $older_versions = array_slice($versions, 5);

      $thumbs = '';
      foreach ($latest_five as $version) {
        $image_uuid = trim((string) ($version['image_uuid'] ?? ''));
        $url = trim((string) ($version['url'] ?? ''));
        if ($image_uuid === '' || $url === '') {
          continue;
        }
        $promote_url = Url::fromRoute('dungeoncrawler_content.terrain_tile_promote_version', [
          'terrain_id' => $terrain_id,
          'image_uuid' => $image_uuid,
        ])->toString();
        $label = 'v' . (int) ($version['version_number'] ?? 0);
        $thumbs .= '<a class="dc-terrain-version-thumb-link" href="' . Html::escape($promote_url) . '" title="Select ' . Html::escape($label) . '">'
          . '<img class="dc-terrain-version-thumb-img" src="' . Html::escape($url) . '" alt="' . Html::escape($terrain_id . ' ' . $label) . '" width="56" height="56" />'
          . '<span class="dc-terrain-version-thumb-label">' . Html::escape($label) . '</span>'
          . '</a>';
      }

      $form['versions'] = [
        '#type' => 'details',
        '#title' => $this->t('Select Existing Version'),
        '#open' => TRUE,
      ];
      $form['versions']['latest_label'] = [
        '#markup' => '<p><strong>' . $this->t('Latest 5 versions') . '</strong> — ' . $this->t('click a thumbnail to select it') . '.</p>',
      ];
      $form['versions']['latest_thumbs'] = [
        '#markup' => '<div class="dc-terrain-version-thumb-row">' . $thumbs . '</div>',
      ];

      if ($older_versions !== []) {
        $options = [];
        foreach ($older_versions as $version) {
          $image_uuid = trim((string) ($version['image_uuid'] ?? ''));
          if ($image_uuid === '') {
            continue;
          }
          $created = isset($version['created']) ? (int) $version['created'] : 0;
          $label = 'v' . (int) ($version['version_number'] ?? 0)
            . ' - '
            . $image_uuid
            . ($created > 0 ? ' - ' . date('Y-m-d H:i', $created) : '');
          $options[$image_uuid] = $label;
        }
        if ($options !== []) {
          $form['versions']['older_uuid'] = [
            '#type' => 'select',
            '#title' => $this->t('Older versions'),
            '#options' => $options,
            '#empty_option' => $this->t('- Select an older version -'),
          ];
          $form['versions']['promote'] = [
            '#type' => 'submit',
            '#value' => $this->t('Select From Dropdown'),
            '#name' => 'promote_selected',
            '#limit_validation_errors' => [],
            '#submit' => ['::submitPromoteSelected'],
          ];
        }
      }
    }

    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Back to Terrain Tile Review'),
      '#url' => \Drupal\Core\Url::fromRoute('dungeoncrawler_content.terrain_tile_review'),
      '#attributes' => ['class' => ['button']],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $terrain_id = (string) $form_state->get('terrain_id');
    $prompt = trim((string) $form_state->getValue('prompt'));

    try {
      $stored = $this->objectImageService->generate('terrain', $terrain_id, $prompt, (int) $this->currentUser()->id());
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

    $form_state->setRedirect('dungeoncrawler_content.terrain_tile_review');
  }

  /**
   * Promotes selected older version from dropdown.
   */
  public function submitPromoteSelected(array &$form, FormStateInterface $form_state): void {
    $terrain_id = (string) $form_state->get('terrain_id');
    $image_uuid = trim((string) $form_state->getValue('older_uuid'));
    if ($image_uuid === '') {
      $this->messenger()->addError($this->t('Select an older version first.'));
      $form_state->setRedirect('dungeoncrawler_content.terrain_tile_prompt_form', ['terrain_id' => $terrain_id]);
      return;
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
    $form_state->setRedirect('dungeoncrawler_content.terrain_tile_prompt_form', ['terrain_id' => $terrain_id]);
  }

  /**
   * Loads full prompt from current primary terrain image prompt text.
   */
  protected function loadCurrentFullPrompt(string $terrain_id): string {
    $row = $this->database->query(
      'SELECT i.prompt_text
       FROM {dc_generated_image_links} l
       INNER JOIN {dc_generated_images} i ON i.id = l.image_id
       WHERE l.table_name = :table
         AND l.object_id = :object_id
         AND l.slot = :slot
         AND l.variant = :variant
         AND l.is_primary = 1
         AND i.deleted = 0
         AND i.status = :status
       ORDER BY i.created DESC
       LIMIT 1',
      [
        ':table' => 'dungeoncrawler_content_terrain_images',
        ':object_id' => $terrain_id,
        ':slot' => 'tile',
        ':variant' => 'original',
        ':status' => 'ready',
      ]
    )->fetchAssoc();

    $prompt_text = trim((string) ($row['prompt_text'] ?? ''));
    if ($prompt_text !== '') {
      return $prompt_text;
    }
    return $this->terrainImagePromptBuilder->buildTerrainPrompt([
      'entity_type' => 'floortile',
      'terrain_type' => $terrain_id,
      'tile_id' => $terrain_id,
      'tileable' => TRUE,
    ]);
  }

}

