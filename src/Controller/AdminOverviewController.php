<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\ai_conversation\Service\ProviderStatusService;
use Drupal\Core\Access\AccessManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\ImageGenerationIntegrationService;
use Drupal\dungeoncrawler_content\Service\TextToSpeechIntegrationService;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Builds the Dungeon Crawler Content admin configuration overview.
 */
class AdminOverviewController extends ControllerBase {

  /**
   * The AI Conversation provider status service.
   *
   * @var \Drupal\ai_conversation\Service\ProviderStatusService
   */
  protected $providerStatus;

  /**
   * The image generation integration service.
   *
   * @var \Drupal\dungeoncrawler_content\Service\ImageGenerationIntegrationService
   */
  protected $imageGeneration;

  /**
   * The text-to-speech integration service.
   *
   * @var \Drupal\dungeoncrawler_content\Service\TextToSpeechIntegrationService
   */
  protected $textToSpeech;

  /**
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $currentUser;

  /**
   * The access manager.
   *
   * @var \Drupal\Core\Access\AccessManagerInterface
   */
  protected $accessManager;

  /**
   * Constructs an AdminOverviewController object.
   */
  public function __construct(ConfigFactoryInterface $config_factory, ProviderStatusService $provider_status, ImageGenerationIntegrationService $image_generation, TextToSpeechIntegrationService $text_to_speech, ModuleHandlerInterface $module_handler, AccountProxyInterface $current_user, AccessManagerInterface $access_manager) {
    $this->configFactory = $config_factory;
    $this->providerStatus = $provider_status;
    $this->imageGeneration = $image_generation;
    $this->textToSpeech = $text_to_speech;
    $this->moduleHandler = $module_handler;
    $this->currentUser = $current_user;
    $this->accessManager = $access_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('ai_conversation.provider_status'),
      $container->get('dungeoncrawler_content.image_generation_integration'),
      $container->get('dungeoncrawler_content.text_to_speech_integration'),
      $container->get('module_handler'),
      $container->get('current_user'),
      $container->get('access_manager')
    );
  }

  /**
   * Returns the overview page.
   */
  public function overview(): array {
    $config = $this->configFactory->get('dungeoncrawler_content.settings');
    $provider = $this->providerStatus->getProviderStatus();
    $image_status = $this->imageGeneration->getIntegrationStatus();
    $tts_status = $this->textToSpeech->getIntegrationStatus();
    $langgraph_enabled = $this->moduleHandler->moduleExists('drupal_langgraph');
    $tts_module_enabled = $this->moduleHandler->moduleExists('forseti_tts');

    $gemini = $image_status['providers']['gemini'] ?? [];
    $vertex = $image_status['providers']['vertex'] ?? [];
    $configured_provider = (string) ($image_status['configured_provider'] ?? 'gemini');
    $effective_provider = $image_status['effective_provider'] ?? NULL;

    $llm_rows = [
      [
        'label' => $this->t('Default provider'),
        'value' => $provider['label'],
      ],
      [
        'label' => $this->t('Credentials'),
        'value' => $provider['credential_available']
          ? $this->t('Present (@source)', ['@source' => $provider['credential_label']])
          : $this->t('Missing (@source)', ['@source' => $provider['credential_label']]),
      ],
      [
        'label' => $this->t('Model'),
        'value' => $provider['model'],
      ],
      [
        'label' => $provider['provider'] === 'deepseek' ? $this->t('Base URL') : $this->t('Region'),
        'value' => $provider['provider'] === 'deepseek' ? $provider['endpoint'] : $provider['region'],
      ],
      [
        'label' => $this->t('NPC auto-play'),
        'value' => $config->get('encounter_ai_npc_autoplay_enabled')
          ? (string) $this->t('Enabled')
          : (string) $this->t('Disabled'),
      ],
      [
        'label' => $this->t('Encounter narration'),
        'value' => $config->get('encounter_ai_narration_enabled')
          ? (string) $this->t('Enabled')
          : (string) $this->t('Disabled'),
      ],
      [
        'label' => $this->t('Retry attempts'),
        'value' => (string) ($config->get('encounter_ai_retry_attempts') ?? 1),
      ],
    ];

    $image_rows = [
      [
        'label' => $this->t('Configured provider'),
        'value' => $configured_provider === 'vertex' ? (string) $this->t('Vertex') : (string) $this->t('Gemini'),
      ],
      [
        'label' => $this->t('Ready provider'),
        'value' => $effective_provider === NULL
          ? (string) $this->t('None ready')
          : ($effective_provider === 'vertex' ? (string) $this->t('Vertex') : (string) $this->t('Gemini')),
      ],
      [
        'label' => $this->t('Gemini'),
        'value' => $this->describeGeminiStatus($gemini),
      ],
      [
        'label' => $this->t('Vertex'),
        'value' => $this->describeVertexStatus($vertex),
      ],
    ];

    $tts_rows = [
      [
        'label' => $this->t('Service'),
        'value' => (string) ($tts_status['service_id'] ?? ''),
      ],
      [
        'label' => $this->t('Availability'),
        'value' => !empty($tts_status['available'])
          ? (string) $this->t('Available')
          : (string) $this->t('Unavailable'),
      ],
    ];
    if (!empty($tts_status['available']) && is_array($tts_status['provider_status'] ?? NULL)) {
      $tts_provider = $tts_status['provider_status'];
      $tts_rows[] = [
        'label' => $this->t('Provider status'),
        'value' => !empty($tts_provider['enabled'])
          ? (string) $this->t('Enabled')
          : (string) $this->t('Disabled'),
      ];
      $tts_rows[] = [
        'label' => $this->t('Credentials'),
        'value' => !empty($tts_provider['has_credentials'])
          ? (string) $this->t('Present')
          : (string) $this->t('Missing'),
      ];
      if (!empty($tts_provider['default_voice_name'])) {
        $tts_rows[] = [
          'label' => $this->t('Default voice'),
          'value' => (string) $tts_provider['default_voice_name'],
        ];
      }
    }

    $harness_rows = [
      [
        'label' => $this->t('LangGraph bridge'),
        'value' => $langgraph_enabled
          ? (string) $this->t('Enabled')
          : (string) $this->t('Not enabled'),
      ],
      [
        'label' => $this->t('Module'),
        'value' => $langgraph_enabled
          ? (string) $this->t('drupal_langgraph')
          : (string) $this->t('Not installed or enabled'),
      ],
    ];

    $general_rows = [
      [
        'label' => $this->t('Maximum level'),
        'value' => (string) ($config->get('max_level') ?? 100),
      ],
      [
        'label' => $this->t('Items per page'),
        'value' => (string) ($config->get('items_per_page') ?? 12),
      ],
      [
        'label' => $this->t('Discord invite link'),
        'value' => trim((string) $config->get('discord_invite_url')) !== ''
          ? (string) $this->t('Set')
          : (string) $this->t('Not set'),
      ],
    ];

    $sections = [
      [
        'id' => 'llm-integration-section',
        'title' => $this->t('Text LLM integration'),
        'requirement' => 'required',
        'status' => $provider['status_label'],
        'description' => $this->t('Text LLM provider settings are owned by AI Conversation. Dungeon Crawler Content stores only gameplay toggles that control how LLM results are used. Configured means required values are present; no live connection test is run on this page.'),
        'rows' => $llm_rows,
        'links' => $this->filterLinks([
          [
            'label' => $this->t('Configure LLM provider in AI Conversation'),
            'route' => 'ai_conversation.settings',
            'fragment' => 'llm-integration',
          ],
          [
            'label' => $this->t('Configure LLM gameplay features'),
            'route' => 'dungeoncrawler_content.settings',
            'fragment' => 'llm-game-features',
          ],
        ]),
      ],
      [
        'id' => 'image-generation-section',
        'title' => $this->t('Image generation'),
        'requirement' => 'optional',
        'status' => $this->describeImageSummaryStatus($configured_provider, $effective_provider),
        'description' => $this->t('Gemini API-key mode and Vertex service-account OAuth mode. Image generation is optional and falls back to stub responses when no provider is live-ready.'),
        'rows' => $image_rows,
        'links' => $this->filterLinks([
          [
            'label' => $this->t('Configure image generation'),
            'route' => 'dungeoncrawler_content.settings',
            'fragment' => 'image-generation',
          ],
          [
            'label' => $this->t('Configure Gemini image settings'),
            'route' => 'dungeoncrawler_content.settings',
            'fragment' => 'image-generation-gemini',
          ],
          [
            'label' => $this->t('Configure Vertex image settings'),
            'route' => 'dungeoncrawler_content.settings',
            'fragment' => 'image-generation-vertex',
          ],
          [
            'label' => $this->t('Open image generation interface'),
            'route' => 'dungeoncrawler_content.image_generation_interface',
          ],
        ]),
      ],
      [
        'id' => 'tts-integration-section',
        'title' => $this->t('Text-to-speech (TTS)'),
        'requirement' => 'optional',
        'status' => !empty($tts_status['available'])
          ? (string) $this->t('Service available')
          : (string) $this->t('Not enabled'),
        'description' => $this->t('Dungeon Crawler Content bridges to the optional Forseti TTS module and stores no TTS provider settings of its own.'),
        'rows' => $tts_rows,
        'links' => $this->filterLinks(array_values(array_filter([
          [
            'label' => $this->t('Open TTS smoke test'),
            'route' => 'dungeoncrawler_content.text_to_speech_interface',
          ],
          $tts_module_enabled ? [
            'label' => $this->t('Configure Forseti TTS'),
            'route' => 'forseti_tts.settings',
          ] : NULL,
        ]))),
      ],
      [
        'id' => 'agent-harness-section',
        'title' => $this->t('Agent harness / LangGraph bridge'),
        'requirement' => 'optional',
        'status' => $langgraph_enabled
          ? (string) $this->t('Bridge available')
          : (string) $this->t('Not enabled'),
        'description' => $this->t('Read-only status of the optional Drupal LangGraph console integration. Dungeon Crawler Content does not store LangGraph settings.'),
        'rows' => $harness_rows,
        'links' => $this->filterLinks(array_values(array_filter([
          $langgraph_enabled ? [
            'label' => $this->t('Open LangGraph console'),
            'route' => 'drupal_langgraph.langgraph_console_home',
          ] : NULL,
          [
            'label' => $this->t('View agent harness status in settings'),
            'route' => 'dungeoncrawler_content.settings',
            'fragment' => 'agent-harness',
          ],
        ]))),
      ],
      [
        'id' => 'general-settings-section',
        'title' => $this->t('General module settings'),
        'requirement' => 'optional',
        'status' => (string) $this->t('Defaults available'),
        'description' => $this->t('Non-integration settings for dungeon content, display behavior, and Discord links.'),
        'rows' => $general_rows,
        'links' => $this->filterLinks([
          [
            'label' => $this->t('Configure dungeon settings'),
            'route' => 'dungeoncrawler_content.settings',
            'fragment' => 'dungeon-settings',
          ],
          [
            'label' => $this->t('Configure display settings'),
            'route' => 'dungeoncrawler_content.settings',
            'fragment' => 'display-settings',
          ],
          [
            'label' => $this->t('Configure Discord settings'),
            'route' => 'dungeoncrawler_content.settings',
            'fragment' => 'discord-settings',
          ],
        ]),
      ],
    ];

    return [
      '#theme' => 'dungeoncrawler_content_admin_overview',
      '#sections' => $sections,
      '#cache' => [
        'max-age' => 0,
      ],
      '#attached' => [
        'library' => ['dungeoncrawler_content/admin-overview'],
      ],
    ];
  }

  /**
   * Describes Gemini provider status without exposing credentials.
   */
  protected function describeGeminiStatus(array $status): string {
    if (empty($status['enabled'])) {
      return (string) $this->t('Disabled');
    }
    if (empty($status['has_api_key'])) {
      return (string) $this->t('Enabled, missing API key');
    }
    return (string) $this->t('Ready (@model)', ['@model' => (string) ($status['model'] ?? '')]);
  }

  /**
   * Describes Vertex provider status without exposing credentials.
   */
  protected function describeVertexStatus(array $status): string {
    if (empty($status['enabled'])) {
      return (string) $this->t('Disabled');
    }
    if (empty($status['has_credentials'])) {
      return (string) $this->t('Enabled, missing credentials');
    }
    return (string) $this->t('Ready (@model in @location)', [
      '@model' => (string) ($status['model'] ?? ''),
      '@location' => (string) ($status['location'] ?? ''),
    ]);
  }

  /**
   * Summarizes image provider readiness for the section header.
   */
  protected function describeImageSummaryStatus(string $configured_provider, ?string $effective_provider): string {
    if ($effective_provider === NULL) {
      return (string) $this->t('No provider ready');
    }
    return $configured_provider === $effective_provider
      ? (string) $this->t('Ready')
      : (string) $this->t('Fallback provider ready');
  }

  /**
   * Converts accessible route links to URL arrays.
   */
  protected function filterLinks(array $definitions): array {
    $links = [];
    foreach ($definitions as $definition) {
      if (!$this->accessManager->checkNamedRoute($definition['route'], [], $this->currentUser)) {
        continue;
      }
      $options = [];
      if (!empty($definition['fragment'])) {
        $options['fragment'] = $definition['fragment'];
      }
      $links[] = [
        'label' => $definition['label'],
        'url' => Url::fromRoute($definition['route'], [], $options)->toString(),
      ];
    }
    return $links;
  }

}
