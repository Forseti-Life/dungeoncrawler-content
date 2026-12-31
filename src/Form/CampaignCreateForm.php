<?php

namespace Drupal\dungeoncrawler_content\Form;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CampaignClockService;
use Drupal\dungeoncrawler_content\Service\SchemaLoader;
use Drupal\dungeoncrawler_content\Service\CampaignInitializationService;
use Drupal\dungeoncrawler_content\Service\CampaignNameGeneratorService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineRealizationService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Campaign creation form.
 */
class CampaignCreateForm extends FormBase {

  private const PICKUP_ROCKS_STORYLINE_TEMPLATE_ID = 'storyline';

  protected Connection $database;
  protected UuidInterface $uuid;
  protected TimeInterface $time;
  protected AccountProxyInterface $currentUser;
  protected CampaignClockService $campaignClockService;
  protected SchemaLoader $schemaLoader;
  protected CampaignInitializationService $campaignInitialization;
  protected CampaignNameGeneratorService $campaignNameGenerator;
  protected StorylineManagerService $storylineManager;

  public function __construct(
    Connection $database,
    UuidInterface $uuid,
    TimeInterface $time,
    AccountProxyInterface $current_user,
    CampaignClockService $campaign_clock_service,
    SchemaLoader $schema_loader,
    CampaignInitializationService $campaign_initialization,
    CampaignNameGeneratorService $campaign_name_generator,
    StorylineManagerService $storyline_manager,
  ) {
    $this->database = $database;
    $this->uuid = $uuid;
    $this->time = $time;
    $this->currentUser = $current_user;
    $this->campaignClockService = $campaign_clock_service;
    $this->schemaLoader = $schema_loader;
    $this->campaignInitialization = $campaign_initialization;
    $this->campaignNameGenerator = $campaign_name_generator;
    $this->storylineManager = $storyline_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('database'),
      $container->get('uuid'),
      $container->get('datetime.time'),
      $container->get('current_user'),
      $container->get('dungeoncrawler_content.campaign_clock'),
      $container->get('dungeoncrawler_content.schema_loader'),
      $container->get('dungeoncrawler_content.campaign_initialization'),
      $container->get('dungeoncrawler_content.campaign_name_generator'),
      $container->get('dungeoncrawler_content.storyline_manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'dungeoncrawler_campaign_create_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['#attributes']['class'][] = 'dc-character-form';
    $form['#attributes']['class'][] = 'dc-storyline-form';
    $form['#attributes']['data-dc-storyline-filter-form'] = '';
    $start_locations = $this->availableStartLocations();
    $requested_theme = (string) ($form_state->getValue('theme') ?: '');
    $selected_theme = array_key_exists($requested_theme, $start_locations)
      ? $requested_theme
      : $this->defaultStartLocationKey($start_locations);
    $suggested_name = (string) ($form_state->getValue('name') ?: $this->campaignNameGenerator->generate($selected_theme));
    $form['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Campaign Name (Editable)'),
      '#required' => FALSE,
      '#maxlength' => 255,
      '#default_value' => $suggested_name,
      '#attributes' => ['placeholder' => $this->t('Leave blank to auto-generate a campaign name.')],
    ];

    $form['storyline_filter'] = [
      '#type' => 'search',
      '#title' => $this->t('Filter storylines by title'),
      '#wrapper_attributes' => ['class' => ['dc-character-list__filter-bar']],
      '#attributes' => [
        'id' => 'dc-storyline-filter',
        'class' => ['dc-character-list__filter-input'],
        'placeholder' => $this->t('Type a storyline title'),
        'autocomplete' => 'off',
        'spellcheck' => 'false',
        'data-dc-storyline-filter-input' => '',
      ],
    ];
    $form['storyline_filter_empty'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#value' => $this->t('No storylines match that title filter.'),
      '#attributes' => [
        'class' => ['dc-character-list__filter-empty'],
        'data-dc-storyline-filter-empty' => '',
        'hidden' => 'hidden',
      ],
    ];

    $options = [];
    foreach ($start_locations as $key => $location) {
      $options[$key] = $location['label'];
    }
    $form['theme'] = [
      '#type' => 'radios',
      '#title' => $this->t('Start Storyline'),
      '#required' => TRUE,
      '#options' => $options,
      '#default_value' => $selected_theme,
    ];
    foreach ($start_locations as $key => $location) {
      $form['theme'][$key] = [
        '#title' => $location['label'],
        '#disabled' => !$location['enabled'],
        '#attributes' => [
          'class' => ['dc-storyline-option-input'],
          'data-dc-storyline-option-input' => '',
        ],
        '#wrapper_attributes' => [
          'class' => ['dc-storyline-option'],
          'data-dc-storyline-option' => '',
          'data-dc-storyline-name' => strtolower($location['search_name']),
        ],
      ];
    }
    $form['storyline_template_id'] = [
      '#type' => 'hidden',
      '#value' => $selected_theme === '' ? '' : $start_locations[$selected_theme]['template_id'],
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Create Campaign'),
      '#attributes' => ['class' => ['dc-btn', 'dc-btn-primary']],
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('dungeoncrawler_content.campaigns'),
      '#attributes' => ['class' => ['dc-btn', 'dc-btn-secondary']],
    ];

    $form['#attached']['library'][] = 'dungeoncrawler_content/character-sheet';

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $theme = (string) $form_state->getValue('theme');
    $start_locations = $this->availableStartLocations();
    if (!array_key_exists($theme, $start_locations)) {
      $form_state->setErrorByName('theme', $this->t('Select a valid start location.'));
    }
    elseif (!$start_locations[$theme]['enabled']) {
      $form_state->setErrorByName('theme', $this->t('The selected storyline cannot be started yet because its entry location is not published.'));
    }
    if ($form_state->getErrors() === []) {
      $storyline_template_id = $start_locations[$theme]['template_id'];
      $template = $this->storylineManager->getTemplate($storyline_template_id);
      if (!is_array($template) || $this->storylineManager->isTemplateArchived($template)) {
        $form_state->setErrorByName('', $this->t('The selected storyline is unavailable.'));
      }
      else {
        $form_state->setValue('storyline_template_id', $storyline_template_id);
      }
    }

    $payload = $this->buildCampaignPayload();
    $validation = $this->schemaLoader->validateCampaignData($payload);

    if (!$validation['valid']) {
      $form_state->setErrorByName('name', $this->t('Campaign schema validation failed: @errors', [
        '@errors' => implode(' ', $validation['errors']),
      ]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $theme = (string) $form_state->getValue('theme');
    try {
      $source = $this->campaignSourceForTheme($theme);
      $campaign_id = $this->campaignInitialization->initializeCampaign(
        (int) $this->currentUser->id(),
        (string) $form_state->getValue('name'),
        $theme,
        'normal',
        $source
      );
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Campaign creation failed: @code', [
        '@code' => $e->getMessage(),
      ]));
      return;
    }

    if (!$campaign_id) {
      $this->logger('dungeoncrawler_content')->error('CampaignCreateForm submit failed: initializeCampaign returned 0 (uid={uid}, theme={theme}, difficulty={difficulty}, submitted_name={submitted_name}).', [
        'uid' => (int) $this->currentUser->id(),
        'theme' => $theme,
        'difficulty' => 'normal',
        'submitted_name' => (string) $form_state->getValue('name'),
      ]);
      $this->messenger()->addError($this->t('Failed to create campaign. Please try again.'));
      return;
    }

    if ($theme === 'forest') {
      $this->messenger()->addStatus($this->t('Campaign created. Your starting district is being prepared; refresh the campaign page shortly.'));
    }
    else {
      $this->messenger()->addStatus($this->t('Campaign created! Your adventure awaits at @start_location.', [
        '@start_location' => $this->resolveStarterLaunchLocationLabel($theme),
      ]));
    }

    $form_state->setRedirect('dungeoncrawler_content.campaign_tavernentrance', [
      'campaign_id' => $campaign_id,
    ]);
  }

  /**
   * Builds the selectable start locations from all published, non-archived storylines.
   *
   * @return array<string, array{label:string,search_name:string,display_name:string,template_id:string,enabled:bool}>
   *   Options keyed by submitted theme value.
   */
  private function availableStartLocations(): array {
    $locations = [];

    foreach ($this->loadStorylineTemplates() as $template_id => $template) {
      $name = trim((string) ($template['name'] ?? ''));
      if ($name === '') {
        $name = $template_id;
      }
      $data = $template['template_data'] ?? NULL;
      $dungeon_id = is_array($data) ? StorylineRealizationService::primaryEntryDungeonId($data) : '';
      $launch_source = is_array($data) && is_array($data['metadata']['launch_source'] ?? NULL)
        ? $data['metadata']['launch_source']
        : [];
      $launchable = ($launch_source['kind'] ?? NULL) === 'forest_cave'
        || $dungeon_id === ''
        || $this->isPublishedDungeon($dungeon_id);
      $key = $template_id === self::PICKUP_ROCKS_STORYLINE_TEMPLATE_ID ? 'pickup_rocks' : $template_id;
      $locations[$key] = [
        'label' => $launchable
          ? $name
          : $this->t('@name (entry location not published yet)', ['@name' => $name]),
        'search_name' => $name,
        'display_name' => $name,
        'template_id' => $template_id,
        'enabled' => $launchable,
      ];
    }

    return $locations;
  }

  /**
   * Loads published, non-archived storyline templates keyed by template ID.
   *
   * @return array<string, array<string, mixed>>
   *   Storyline template rows.
   */
  private function loadStorylineTemplates(): array {
    $templates = [];
    $listed = $this->storylineManager->listTemplates();
    if (is_array($listed)) {
      foreach ($listed as $template) {
        if (!is_array($template)) {
          continue;
        }
        $template_id = trim((string) ($template['template_id'] ?? ''));
        if ($template_id === '' || $this->storylineManager->isTemplateArchived($template)) {
          continue;
        }
        $templates[$template_id] = $template;
      }
    }

    return $templates;
  }

  /**
   * Returns the first enabled start location key, or the first key when none are enabled.
   *
   * @param array<string, array{enabled:bool}> $start_locations
   */
  private function defaultStartLocationKey(array $start_locations): string {
    foreach ($start_locations as $key => $location) {
      if ($location['enabled']) {
        return $key;
      }
    }
    $key = array_key_first($start_locations);
    return $key === NULL ? '' : (string) $key;
  }

  private function isPublishedDungeon(string $dungeon_id): bool {
    if ($dungeon_id === '') {
      return FALSE;
    }
    $rows = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'published_version_id'])
      ->condition('dungeon_id', $dungeon_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(FetchAs::Associative);
    return is_array($rows)
      && count($rows) === 1
      && ($rows[0]['dungeon_id'] ?? NULL) === $dungeon_id
      && trim((string) ($rows[0]['published_version_id'] ?? '')) !== '';
  }

  /**
   * Resolves the campaign source for the selected start location.
   *
   * @return array<string, string>
   *   Published dungeon source for the selected storyline.
   */
  private function campaignSourceForTheme(string $theme): array {
    $start_locations = $this->availableStartLocations();
    if (!array_key_exists($theme, $start_locations)) {
      throw new \RuntimeException(sprintf('Unknown start location %s.', $theme));
    }
    $location = $start_locations[$theme];
    $template_id = $location['template_id'];
    $template = $this->storylineManager->getTemplate($template_id);
    if (!is_array($template) || $this->storylineManager->isTemplateArchived($template)) {
      throw new \RuntimeException(sprintf('Storyline %s is unavailable.', $template_id));
    }
    $data = $template['template_data'] ?? NULL;
    $launch_source = is_array($data) && is_array($data['metadata']['launch_source'] ?? NULL)
      ? $data['metadata']['launch_source']
      : [];
    if (($launch_source['kind'] ?? NULL) === 'forest_cave') {
      return $launch_source + [
        'storyline_template_id' => $template_id,
      ];
    }
    $dungeon_id = is_array($data) ? StorylineRealizationService::primaryEntryDungeonId($data) : '';
    if ($dungeon_id === '' || !$this->isPublishedDungeon($dungeon_id)) {
      throw new \RuntimeException(sprintf('Storyline %s has no published entry location.', $template_id));
    }
    return [
      'kind' => 'published_dungeon',
      'dungeon_id' => $dungeon_id,
      'storyline_template_id' => $template_id,
    ];
  }

  /**
   * Resolve launch copy for the campaign starter location.
   */
  private function resolveStarterLaunchLocationLabel(string $theme): string {
    $start_locations = $this->availableStartLocations();
    if (!isset($start_locations[$theme]['display_name'])) {
      throw new \RuntimeException(sprintf('Unknown start location %s.', $theme));
    }
    return $start_locations[$theme]['display_name'];
  }

  /**
   * Build canonical campaign payload for campaign_data.
   */
  private function buildCampaignPayload(): array {
    $now = $this->time->getRequestTime();
    $payload = [
      'schema_version' => '1.0.0',
      'created_by' => (int) $this->currentUser->id(),
      'started' => FALSE,
      'progress' => [],
      'created_at' => gmdate('c', $now),
      'updated_at' => gmdate('c', $now),
      CampaignClockService::STATE_KEY => $this->campaignClockService->createClockFromTimestamp($now),
    ];
    $this->campaignClockService->syncLegacyGameTime($payload);

    return $payload;
  }

}
