<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\Component\Utility\Html;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Controller for the World/Lore page.
 */
class WorldController extends ControllerBase {

  /**
   * Generated-image table namespace for world page assets.
   */
  private const WORLD_PAGE_ASSET_TABLE = 'dc_world_page_assets';

  /**
   * Generated image repository.
   */
  protected GeneratedImageRepository $imageRepository;

  /**
   * Constructs the world controller.
   */
  public function __construct(GeneratedImageRepository $image_repository) {
    $this->imageRepository = $image_repository;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dungeoncrawler_content.generated_image_repository'),
    );
  }

  /**
   * Display the world and lore information.
   *
   * @return array
   *   A render array for the world page.
   */
  public function index() {
    $build = [];

    $build['intro'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['world-intro', 'mb-5']],
      'content' => [
        '#markup' => '<div class="card bg-dark text-light border-warning">
          <div class="card-body">
            <h2 class="card-title">The Living Multiverse</h2>
            <p class="lead">Montinuity is an <a href="https://github.com/Forseti-Life/dungeoncrawler-content">open-source</a> virtual tabletop and an alternative to Foundry Virtual Tabletop, with a vision of a multiverse built and sustained by the people who inhabit it. Anyone, anywhere, could host a world, a campaign, a character, or any other object, and share it with others running the system.</p>
            <p>Software comes and goes. Players come and go. Ideas are forever.</p>
            <p>This page describes the future we are working toward, not a promise that every capability is available today.</p>
          </div>
        </div>',
      ],
    ];

    $build['lore'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['world-lore', 'row', 'g-4']],
    ];

    $sections = [
      [
        'slug' => 'shard-campaigns',
        'title' => 'Worlds Hosted by Anyone',
        'content' => 'Imagine a world or campaign hosted by its creator, wherever they are. Each community can nurture its own setting, history, and adventures without depending on a single central host.',
      ],
      [
        'slug' => 'continuity-anchors',
        'title' => 'A Network of Peers',
        'content' => 'The vision is a network of independent hosts sharing data objects with one another: actors, settings, storylines, and whatever else their communities create. Each host can contribute to a larger multiverse while remaining its own place.',
      ],
      [
        'slug' => 'forked-agents',
        'title' => 'Actors Without Borders',
        'content' => 'Anyone could build an actor representing whatever they imagine: a character, a creature, or something entirely new. Those actors could be free to roam among participating worlds, encounter new stories, and grow beyond their place of origin.',
      ],
      [
        'slug' => 'cross-world-transit',
        'title' => 'Ideas That Travel',
        'content' => 'A setting, storyline, or object need not end with one campaign or one server. By sharing and building on creations across hosts, communities could carry ideas into new worlds and give them new life.',
      ],
      [
        'slug' => 'setting-drift',
        'title' => 'Open Source, Open Possibilities',
        'content' => 'Open source invites anyone to run, study, and improve the system. Different communities can imagine different kinds of worlds, from fantasy to science fiction to places no one has dreamed up yet.',
      ],
      [
        'slug' => 'living-histories',
        'title' => 'A Living Multiverse',
        'content' => 'The hope is a mesh of self-sustaining universes in the virtual digital realm, connected by the people and ideas they share. If the network grows large enough to take on a life of its own, who knows what it could become?',
      ],
    ];

    $backgrounds = $this->imageRepository->loadImagesForObjects(
      self::WORLD_PAGE_ASSET_TABLE,
      array_column($sections, 'slug'),
      NULL,
      'background',
      'original'
    );

    foreach ($sections as $section) {
      $image_row = $backgrounds[$section['slug']] ?? NULL;
      $image_url = is_array($image_row) ? $this->imageRepository->resolveClientUrl($image_row) : NULL;

      $card_attributes = [
        'class' => [
          'card',
          'h-100',
          'text-light',
          'border-secondary',
          'world-lore-card',
          'world-lore-card--' . $section['slug'],
        ],
      ];
      if ($image_url !== NULL) {
        $card_attributes['class'][] = 'world-lore-card--has-image';
        $card_attributes['style'] = '--world-card-image: url(\'' . Html::escape($image_url) . '\');';
      }

      $build['lore'][] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['col-md-6', 'col-lg-4']],
        'card' => [
          '#type' => 'container',
          '#attributes' => $card_attributes,
          'body' => [
            '#type' => 'container',
            '#attributes' => ['class' => ['card-body', 'world-lore-card__body']],
            'title' => [
              '#type' => 'html_tag',
              '#tag' => 'h3',
              '#attributes' => ['class' => ['card-title']],
              '#value' => $section['title'],
            ],
            'content' => [
              '#type' => 'html_tag',
              '#tag' => 'p',
              '#attributes' => ['class' => ['card-text']],
              '#value' => $section['content'],
            ],
          ],
        ],
      ];
    }

    $build['call_to_action'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['cta', 'mt-5', 'text-center']],
      'content' => [
        '#markup' => '<div class="card bg-warning text-dark">
          <div class="card-body">
            <h3 class="card-title">Start exploring</h3>
            <p class="card-text">Explore the campaigns and game flow available today, and imagine the worlds we can build together.</p>
            <div class="d-grid gap-3 d-sm-flex justify-content-center">
              <a href="' . Url::fromRoute('dungeoncrawler_content.campaigns')->toString() . '" class="btn btn-dark btn-lg">View Campaigns</a>
              <a href="' . Url::fromRoute('dungeoncrawler_content.world_game_flow')->toString() . '" class="btn btn-outline-dark btn-lg">View Game Flow</a>
            </div>
          </div>
        </div>',
      ],
    ];

    $build['#attached']['library'][] = 'dungeoncrawler_content/game-cards';

    return $build;
  }

}
