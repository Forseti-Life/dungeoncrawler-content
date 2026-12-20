<?php

namespace Drupal\dungeoncrawler_content\Form;

use Drupal\ai_conversation\Service\ProviderStatusService;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Site\Settings;
use Drupal\dungeoncrawler_content\Service\CampaignDiscordService;
use Drupal\dungeoncrawler_content\Service\ImageGenerationIntegrationService;
use Drupal\dungeoncrawler_content\Service\TextToSpeechIntegrationService;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configuration form for Dungeon Crawler Content settings.
 */
class DungeonCrawlerSettingsForm extends ConfigFormBase {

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
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    $instance = parent::create($container);
    $instance->providerStatus = $container->get('ai_conversation.provider_status');
    $instance->imageGeneration = $container->get('dungeoncrawler_content.image_generation_integration');
    $instance->textToSpeech = $container->get('dungeoncrawler_content.text_to_speech_integration');
    $instance->moduleHandler = $container->get('module_handler');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['dungeoncrawler_content.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'dungeoncrawler_content_settings';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('dungeoncrawler_content.settings');

    $provider = $this->providerStatus->getProviderStatus();
    $image_status = $this->imageGeneration->getIntegrationStatus();
    $tts_status = $this->textToSpeech->getIntegrationStatus();
    $langgraph_enabled = $this->moduleHandler->moduleExists('drupal_langgraph');

    $form['llm_integration'] = [
      '#type' => 'details',
      '#title' => $this->t('Required — Text LLM integration'),
      '#open' => FALSE,
      '#id' => 'llm-integration',
    ];
    $form['llm_integration']['provider_summary'] = [
      '#type' => 'item',
      '#title' => $this->t('LLM provider'),
      '#plain_text' => $this->t('@provider — @status', [
        '@provider' => $provider['label'],
        '@status' => $provider['status_label'],
      ]),
    ];
    $form['llm_integration']['provider_credentials'] = [
      '#type' => 'item',
      '#title' => $this->t('Credential source'),
      '#plain_text' => $provider['credential_label'],
    ];
    $form['llm_integration']['ai_conversation_settings'] = [
      '#type' => 'link',
      '#title' => $this->t('Configure LLM provider in AI Conversation'),
      '#url' => Url::fromRoute('ai_conversation.settings', [], ['fragment' => 'llm-integration']),
    ];

    $form['llm_game_features'] = [
      '#type' => 'details',
      '#title' => $this->t('Optional — LLM gameplay features'),
      '#open' => FALSE,
      '#id' => 'llm-game-features',
    ];

    $form['debug_rollout_settings'] = [
      '#type' => 'details',
      '#title' => $this->t('Optional — Debug and rollout'),
      '#open' => FALSE,
      '#id' => 'debug-rollout-settings',
    ];

    $form['image_generation'] = [
      '#type' => 'details',
      '#title' => $this->t('Optional — Image generation'),
      '#open' => FALSE,
      '#id' => 'image-generation',
    ];
    $image_configured = $image_status['configured_provider'] ?: $this->t('none');
    $image_ready = $image_status['effective_provider'] ?: $this->t('none');
    $form['image_generation']['provider_readiness'] = [
      '#type' => 'item',
      '#title' => $this->t('Provider readiness'),
      '#plain_text' => $this->t('Selected: @selected; ready: @ready', [
        '@selected' => $image_configured,
        '@ready' => $image_ready,
      ]),
    ];

    $form['image_generation_gemini'] = [
      '#type' => 'details',
      '#title' => $this->t('Optional — Gemini image generation'),
      '#open' => FALSE,
      '#id' => 'image-generation-gemini',
    ];

    $form['image_generation_vertex'] = [
      '#type' => 'details',
      '#title' => $this->t('Optional — Vertex image generation'),
      '#open' => FALSE,
      '#id' => 'image-generation-vertex',
    ];

    $form['tts_integration'] = [
      '#type' => 'details',
      '#title' => $this->t('Optional — Text-to-speech (TTS)'),
      '#open' => FALSE,
      '#id' => 'tts-integration',
    ];
    $form['tts_integration']['tts_status'] = [
      '#type' => 'item',
      '#title' => $this->t('TTS service'),
      '#plain_text' => $tts_status['message'] ?? ($tts_status['available'] ? $this->t('Available') : $this->t('Unavailable')),
    ];
    if ($this->moduleHandler->moduleExists('forseti_tts')) {
      $form['tts_integration']['forseti_tts_settings'] = [
        '#type' => 'link',
        '#title' => $this->t('Configure Forseti TTS'),
        '#url' => Url::fromRoute('forseti_tts.settings'),
      ];
    }

    $form['agent_harness'] = [
      '#type' => 'details',
      '#title' => $this->t('Optional — Agent harness / LangGraph bridge'),
      '#open' => FALSE,
      '#id' => 'agent-harness',
    ];
    $form['agent_harness']['langgraph_status'] = [
      '#type' => 'item',
      '#title' => $this->t('LangGraph bridge'),
      '#plain_text' => $langgraph_enabled
        ? $this->t('Drupal LangGraph module is enabled.')
        : $this->t('Drupal LangGraph module is not enabled.'),
    ];
    if ($langgraph_enabled) {
      $form['agent_harness']['langgraph_console'] = [
        '#type' => 'link',
        '#title' => $this->t('Open the LangGraph console'),
        '#url' => Url::fromRoute('drupal_langgraph.langgraph_console_home'),
      ];
    }

    $form['game_settings'] = [
      '#type' => 'details',
      '#title' => $this->t('Dungeon settings'),
      '#open' => FALSE,
      '#id' => 'dungeon-settings',
    ];

    $form['display_settings'] = [
      '#type' => 'details',
      '#title' => $this->t('Display settings'),
      '#open' => FALSE,
      '#id' => 'display-settings',
    ];

    $form['discord'] = [
      '#type' => 'details',
      '#title' => $this->t('Discord'),
      '#open' => FALSE,
      '#id' => 'discord-settings',
      '#description' => trim((string) Settings::get(CampaignDiscordService::TOKEN_SETTING, '')) !== ''
        ? $this->t('Bot token: set in settings.php.')
        : $this->t('Bot token: not set. Add $settings[\'@key\'] to settings.php so campaigns can create voice channels.', ['@key' => CampaignDiscordService::TOKEN_SETTING]),
    ];

    $form['discord']['integration_help'] = [
      '#type' => 'item',
      '#title' => $this->t('Status postings and campaign voice channels'),
      '#plain_text' => $this->t('Organization status postings use the existing Discord incoming webhook. A posting webhook cannot create campaign voice channels: that requires a Discord bot token and the Manage Channels permission on the server. Do not enter a webhook URL as a bot token.'),
    ];
    $form['discord']['bot_setup_help'] = [
      '#type' => 'item',
      '#title' => $this->t('Bot credential setup'),
      '#plain_text' => $this->t('Create or select the bot in the Discord Developer Portal, authorize it on your server with Manage Channels, and configure $settings[\'@key\'] in this site\'s settings.php. The token is never displayed here or saved in exported Drupal configuration. Enable Developer Mode in Discord to copy the server and category IDs below.', ['@key' => CampaignDiscordService::TOKEN_SETTING]),
    ];
    $form['discord']['developer_portal'] = [
      '#type' => 'link',
      '#title' => $this->t('Open the Discord Developer Portal'),
      '#url' => Url::fromUri('https://discord.com/developers/applications'),
      '#attributes' => ['target' => '_blank', 'rel' => 'noopener noreferrer'],
    ];
    $form['discord']['discord_invite_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Discord general-channel link'),
      '#default_value' => $config->get('discord_invite_url'),
      '#description' => $this->t('Paste the link copied from your Discord server\'s general channel. Shown in every campaign\'s settings; members create voice channels directly on Discord. This link does not require a bot token.'),
    ];
    $form['discord']['discord_guild_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Server (guild) id'),
      '#default_value' => $config->get('discord_guild_id'),
      '#pattern' => '\d*',
      '#description' => $this->t('The server the bot creates campaign voice channels in.'),
    ];
    $form['discord']['discord_voice_category_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Voice channel category id (optional)'),
      '#default_value' => $config->get('discord_voice_category_id'),
      '#pattern' => '\d*',
      '#description' => $this->t('Campaign voice channels are created under this category.'),
    ];


    $form['game_settings']['max_level'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum Adventurer Level'),
      '#default_value' => $config->get('max_level') ?? 100,
      '#min' => 1,
      '#max' => 999,
      '#description' => $this->t('The maximum level an adventurer can reach in the dungeon.'),
    ];

    $form['game_settings']['difficulty_levels'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Dungeon Depth Tiers'),
      '#default_value' => $config->get('difficulty_levels') ?? "Shallow Halls\nTwisting Corridors\nDeep Caverns\nThe Underdark\nThe Abyss",
      '#description' => $this->t('One dungeon depth tier per line. Deeper tiers have stronger AI-generated monsters and better loot.'),
    ];

    $form['game_settings']['rarity_tiers'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Item Rarity Tiers'),
      '#default_value' => $config->get('rarity_tiers') ?? "Common\nUncommon\nRare\nEpic\nLegendary",
      '#description' => $this->t('One rarity tier per line, from lowest to highest. Determines loot drop colors and AI generation parameters.'),
    ];


    $form['image_generation']['image_generation_help'] = [
      '#type' => 'item',
      '#title' => $this->t('Image provider setup'),
      '#markup' => '<p>' . $this->t('Gemini uses an API key. Vertex now uses OAuth service-account credentials, not API keys. Prefer environment variables for secrets when possible; this form can also store a service-account JSON document or local file path for Vertex.') . '</p>',
    ];

    $form['llm_game_features']['room_persistence'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Rooms are permanent after first generation'),
      '#default_value' => $config->get('room_persistence') ?? TRUE,
      '#description' => $this->t('When enabled, AI-generated rooms become permanent world fixtures after first exploration.'),
    ];

    $form['llm_game_features']['monster_permadeath'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable monster permadeath for mortal creatures'),
      '#default_value' => $config->get('monster_permadeath') ?? TRUE,
      '#description' => $this->t('When enabled, mortal monsters that are slain stay dead permanently. Respawning creatures are unaffected.'),
    ];

    $form['llm_game_features']['encounter_ai_npc_autoplay_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable AI-driven NPC auto-play in encounters'),
      '#default_value' => $config->get('encounter_ai_npc_autoplay_enabled') ?? FALSE,
      '#description' => $this->t('When enabled, non-player turns can use validated AI recommendations and deterministic fallback behavior. Disabled by default.'),
    ];

    $form['llm_game_features']['encounter_ai_narration_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Persist AI narration events in encounter timeline'),
      '#default_value' => $config->get('encounter_ai_narration_enabled') ?? FALSE,
      '#description' => $this->t('When enabled, AI narration snippets are logged as encounter timeline events (`ai_narration`) during NPC auto-play.'),
    ];

    $form['llm_game_features']['encounter_ai_retry_attempts'] = [
      '#type' => 'number',
      '#title' => $this->t('Encounter AI retry attempts'),
      '#default_value' => $config->get('encounter_ai_retry_attempts') ?? 1,
      '#min' => 1,
      '#max' => 3,
      '#description' => $this->t('Maximum Bedrock invocation attempts per encounter recommendation/narration request before deterministic fallback.'),
    ];

    $form['llm_game_features']['encounter_ai_recommendation_max_tokens'] = [
      '#type' => 'number',
      '#title' => $this->t('Encounter AI recommendation max tokens'),
      '#default_value' => $config->get('encounter_ai_recommendation_max_tokens') ?? 350,
      '#min' => 120,
      '#max' => 1200,
      '#description' => $this->t('Token budget passed to Bedrock recommendation calls.'),
    ];

    $form['llm_game_features']['encounter_ai_narration_max_tokens'] = [
      '#type' => 'number',
      '#title' => $this->t('Encounter AI narration max tokens'),
      '#default_value' => $config->get('encounter_ai_narration_max_tokens') ?? 220,
      '#min' => 120,
      '#max' => 1200,
      '#description' => $this->t('Token budget passed to Bedrock narration calls.'),
    ];

    $form['debug_rollout_settings']['chat_timing_debug_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable room chat timing debug trace'),
      '#default_value' => $config->get('chat_timing_debug_enabled') ?? TRUE,
      '#description' => $this->t('Logs per-stage room chat timings, including individual LLM call durations, for every player chat send.'),
    ];

    $form['debug_rollout_settings']['chat_timing_debug_include_prompts'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Expose full room chat prompt bodies in debug trace'),
      '#default_value' => $config->get('chat_timing_debug_include_prompts') ?? TRUE,
      '#description' => $this->t('When enabled, admin room chat API responses include the full prompt and system prompt sent to each LLM call.'),
    ];

    $form['debug_rollout_settings']['action_availability_bypass_active_room_sync'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Bypass active-room sync on action-availability reads'),
      '#default_value' => $config->get('action_availability_bypass_active_room_sync') ?? FALSE,
      '#description' => $this->t('Read-lane optimization: when enabled, actor action-availability skips active-room player/NPC sync in request time.'),
    ];

    $form['debug_rollout_settings']['action_availability_membership_projection_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Use institution-membership projection on action-availability reads'),
      '#default_value' => $config->get('action_availability_membership_projection_enabled') ?? FALSE,
      '#description' => $this->t('When enabled, action-availability and NPC monologue context use read-only institution-membership projections and bypass read-lane membership reconciliation.'),
    ];

    $form['debug_rollout_settings']['action_availability_turn_cache_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable turn-scoped action-availability cache'),
      '#default_value' => $config->get('action_availability_turn_cache_enabled') ?? FALSE,
      '#description' => $this->t('Caches actor-scoped action-availability payloads per campaign/turn signature during request execution to avoid repeat recomputation.'),
    ];

    $form['debug_rollout_settings']['room_entry_warmup_split_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Defer room-entry warmup work from the visible entry path'),
      '#default_value' => $config->get('room_entry_warmup_split_enabled') ?? FALSE,
      '#description' => $this->t('When enabled, room-entry warmup tasks are queued into runtime state metadata instead of running inline on entry requests.'),
    ];

    $form['debug_rollout_settings']['latency_toggle_canary_campaign_ids'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Latency rollout canary campaign IDs'),
      '#default_value' => $config->get('latency_toggle_canary_campaign_ids') ?? '',
      '#rows' => 3,
      '#description' => $this->t('Comma or whitespace-separated campaign IDs that should force-enable latency rollout toggles for canary rollout when env overrides are not set.'),
    ];

    $form['debug_rollout_settings']['latency_toggle_auto_enroll_new_campaigns'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Auto-enroll newly created campaigns in latency canary cohort'),
      '#default_value' => $config->get('latency_toggle_auto_enroll_new_campaigns') ?? FALSE,
      '#description' => $this->t('When enabled, each newly created campaign is appended to the latency canary campaign ID list so rollout focuses on new campaign creation/support.'),
    ];

    $form['image_generation_gemini']['gemini_image_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable Gemini image generation live mode'),
      '#default_value' => $config->get('gemini_image_enabled') ?? FALSE,
      '#description' => $this->t('When enabled, dashboard image requests attempt a live Gemini API call when an API key is available.'),
    ];

    $form['image_generation']['generated_image_provider'] = [
      '#type' => 'select',
      '#title' => $this->t('Default image provider'),
      '#options' => [
        'gemini' => $this->t('Gemini'),
        'vertex' => $this->t('Vertex'),
      ],
      '#default_value' => $config->get('generated_image_provider') ?? 'gemini',
      '#description' => $this->t('Default provider used by dashboard image generation when no provider override is selected.'),
    ];

    $form['image_generation_gemini']['gemini_image_model'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Gemini image model'),
      '#default_value' => $config->get('gemini_image_model') ?? 'gemini-2.0-flash-exp',
      '#maxlength' => 255,
      '#description' => $this->t('Model name used for image generation requests. Example: gemini-2.0-flash-exp.'),
    ];

    $form['image_generation_gemini']['gemini_image_endpoint'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Gemini endpoint template'),
      '#default_value' => $config->get('gemini_image_endpoint') ?? 'https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent',
      '#maxlength' => 512,
      '#description' => $this->t('Endpoint template for Gemini requests. Use {model} as placeholder for the selected model.'),
    ];

    $form['image_generation_gemini']['gemini_image_timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Gemini request timeout (seconds)'),
      '#default_value' => $config->get('gemini_image_timeout') ?? 30,
      '#min' => 5,
      '#max' => 120,
    ];

    $form['image_generation_gemini']['gemini_image_api_key'] = [
      '#type' => 'password',
      '#title' => $this->t('Gemini API key (optional)'),
      '#description' => $this->t('Prefer environment variable GEMINI_API_KEY. If set here, this value is stored in Drupal configuration.'),
      '#maxlength' => 255,
      '#attributes' => [
        'autocomplete' => 'new-password',
      ],
    ];

    $form['image_generation_gemini']['gemini_system_context_prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Gemini system context prompt'),
      '#default_value' => $config->get('gemini_system_context_prompt') ?? '',
      '#rows' => 10,
      '#description' => $this->t('System prompt automatically wrapped around user input for Gemini requests from the Gemini interface.'),
    ];

    $form['image_generation_vertex']['vertex_image_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable Vertex image generation live mode'),
      '#default_value' => $config->get('vertex_image_enabled') ?? FALSE,
      '#description' => $this->t('When enabled, dashboard image requests can use Vertex live API calls when service-account OAuth credentials are available. API keys are no longer supported by this integration.'),
    ];

    $form['image_generation_vertex']['vertex_image_project_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Vertex project ID'),
      '#default_value' => $config->get('vertex_image_project_id') ?? '',
      '#maxlength' => 255,
      '#description' => $this->t('Google Cloud project ID that owns the Vertex AI resources. If left blank, the service-account JSON project_id will be used when available.'),
    ];

    $form['image_generation_vertex']['vertex_image_location'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Vertex location'),
      '#default_value' => $config->get('vertex_image_location') ?? 'us-central1',
      '#maxlength' => 64,
      '#description' => $this->t('Region for Vertex AI image generation. Imagen publisher models require us-central1.'),
    ];

    $form['image_generation_vertex']['vertex_image_model'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Vertex image model'),
      '#default_value' => $config->get('vertex_image_model') ?? 'imagen-3.0-generate-002',
      '#maxlength' => 255,
      '#description' => $this->t('Model name used for Vertex image requests. Example: imagen-3.0-generate-002.'),
    ];

    $form['image_generation_vertex']['vertex_image_endpoint'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Vertex endpoint template'),
      '#default_value' => $config->get('vertex_image_endpoint') ?? 'https://{location}-aiplatform.googleapis.com/v1/projects/{project_id}/locations/{location}/publishers/google/models/{model}:predict',
      '#maxlength' => 512,
      '#description' => $this->t('Advanced setting. Supports placeholders: {project_id}, {location}, {model}. Leave the default unless Google changes the endpoint.'),
    ];

    $form['image_generation_vertex']['vertex_image_timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Vertex request timeout (seconds)'),
      '#default_value' => $config->get('vertex_image_timeout') ?? 30,
      '#min' => 5,
      '#max' => 120,
    ];

    $form['image_generation_vertex']['vertex_service_account_file'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Vertex service-account file path (optional)'),
      '#default_value' => $config->get('vertex_service_account_file') ?? '',
      '#maxlength' => 1024,
      '#description' => $this->t('Absolute path to a Google Cloud service-account JSON file on the server. This matches VERTEX_SERVICE_ACCOUNT_FILE or GOOGLE_APPLICATION_CREDENTIALS when using environment variables.'),
    ];

    $form['image_generation_vertex']['vertex_service_account_json'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Vertex service-account JSON (optional)'),
      '#default_value' => $config->get('vertex_service_account_json') ?? '',
      '#rows' => 12,
      '#description' => $this->t('Paste the full service-account JSON only if you cannot provide a file path or environment variable. The JSON must include client_email and private_key.'),
      '#attributes' => [
        'autocomplete' => 'off',
        'spellcheck' => 'false',
      ],
    ];

    $form['tts_integration']['tts_testing_help'] = [
      '#type' => 'item',
      '#title' => $this->t('Text-to-speech testing'),
      '#markup' => '<p>' . $this->t('Use the dedicated configuration test page to verify that Dungeoncrawler can detect and invoke the standalone Forseti TTS integration without embedding provider-specific logic here.') . '</p><p>' . Link::fromTextAndUrl($this->t('Open the text-to-speech smoke test'), Url::fromRoute('dungeoncrawler_content.text_to_speech_interface'))->toString() . '</p>',
    ];


    $form['display_settings']['items_per_page'] = [
      '#type' => 'number',
      '#title' => $this->t('Items per page'),
      '#default_value' => $config->get('items_per_page') ?? 12,
      '#min' => 4,
      '#max' => 100,
      '#description' => $this->t('Number of dungeon rooms, items, or creatures to display per page in listings.'),
    ];

    $form['display_settings']['show_game_stats'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show adventure statistics on content pages'),
      '#default_value' => $config->get('show_game_stats') ?? TRUE,
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);

    foreach (['discord_guild_id', 'discord_voice_category_id'] as $key) {
      $value = trim((string) $form_state->getValue($key));
      if ($value !== '' && !preg_match('/^[0-9]{1,20}$/D', $value)) {
        $form_state->setErrorByName($key, $this->t('Use a numeric Discord ID of at most 20 digits.'));
      }
    }
    if (trim((string) $form_state->getValue('discord_voice_category_id')) !== ''
      && trim((string) $form_state->getValue('discord_guild_id')) === '') {
      $form_state->setErrorByName('discord_guild_id', $this->t('Set the Discord server ID before choosing a voice channel category.'));
    }

    $service_account_json = trim((string) $form_state->getValue('vertex_service_account_json'));
    if ($service_account_json !== '') {
      $decoded = json_decode($service_account_json, TRUE);
      if (!is_array($decoded)) {
        $form_state->setErrorByName('vertex_service_account_json', $this->t('Vertex service-account JSON must be valid JSON.'));
        return;
      }

      if (trim((string) ($decoded['client_email'] ?? '')) === '' || trim((string) ($decoded['private_key'] ?? '')) === '') {
        $form_state->setErrorByName('vertex_service_account_json', $this->t('Vertex service-account JSON must include client_email and private_key.'));
      }
    }

    $vertex_model = strtolower(trim((string) $form_state->getValue('vertex_image_model')));
    $vertex_location = strtolower(trim((string) $form_state->getValue('vertex_image_location')));
    if (str_starts_with($vertex_model, 'imagen-') && $vertex_location !== 'us-central1') {
      $form_state->setErrorByName('vertex_image_location', $this->t('Imagen publisher models require Vertex location us-central1.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->config('dungeoncrawler_content.settings')
      ->set('max_level', $form_state->getValue('max_level'))
      ->set('discord_invite_url', trim((string) $form_state->getValue('discord_invite_url')))
      ->set('discord_guild_id', trim((string) $form_state->getValue('discord_guild_id')))
      ->set('discord_voice_category_id', trim((string) $form_state->getValue('discord_voice_category_id')))
      ->set('difficulty_levels', $form_state->getValue('difficulty_levels'))
      ->set('rarity_tiers', $form_state->getValue('rarity_tiers'))
      ->set('room_persistence', $form_state->getValue('room_persistence'))
      ->set('monster_permadeath', $form_state->getValue('monster_permadeath'))
      ->set('encounter_ai_npc_autoplay_enabled', $form_state->getValue('encounter_ai_npc_autoplay_enabled'))
      ->set('encounter_ai_narration_enabled', $form_state->getValue('encounter_ai_narration_enabled'))
      ->set('encounter_ai_retry_attempts', (int) $form_state->getValue('encounter_ai_retry_attempts'))
      ->set('encounter_ai_recommendation_max_tokens', (int) $form_state->getValue('encounter_ai_recommendation_max_tokens'))
      ->set('encounter_ai_narration_max_tokens', (int) $form_state->getValue('encounter_ai_narration_max_tokens'))
      ->set('chat_timing_debug_enabled', $form_state->getValue('chat_timing_debug_enabled'))
      ->set('chat_timing_debug_include_prompts', $form_state->getValue('chat_timing_debug_include_prompts'))
      ->set('action_availability_bypass_active_room_sync', $form_state->getValue('action_availability_bypass_active_room_sync'))
      ->set('action_availability_membership_projection_enabled', $form_state->getValue('action_availability_membership_projection_enabled'))
      ->set('action_availability_turn_cache_enabled', $form_state->getValue('action_availability_turn_cache_enabled'))
      ->set('room_entry_warmup_split_enabled', $form_state->getValue('room_entry_warmup_split_enabled'))
      ->set('latency_toggle_canary_campaign_ids', trim((string) $form_state->getValue('latency_toggle_canary_campaign_ids')))
      ->set('latency_toggle_auto_enroll_new_campaigns', $form_state->getValue('latency_toggle_auto_enroll_new_campaigns'))
      ->set('generated_image_provider', (string) $form_state->getValue('generated_image_provider'))
      ->set('gemini_image_enabled', $form_state->getValue('gemini_image_enabled'))
      ->set('gemini_image_model', trim((string) $form_state->getValue('gemini_image_model')))
      ->set('gemini_image_endpoint', trim((string) $form_state->getValue('gemini_image_endpoint')))
      ->set('gemini_image_timeout', (int) $form_state->getValue('gemini_image_timeout'))
      ->set('gemini_system_context_prompt', trim((string) $form_state->getValue('gemini_system_context_prompt')))
      ->set('vertex_image_enabled', $form_state->getValue('vertex_image_enabled'))
      ->set('vertex_image_project_id', trim((string) $form_state->getValue('vertex_image_project_id')))
      ->set('vertex_image_location', trim((string) $form_state->getValue('vertex_image_location')))
      ->set('vertex_image_model', trim((string) $form_state->getValue('vertex_image_model')))
      ->set('vertex_image_endpoint', trim((string) $form_state->getValue('vertex_image_endpoint')))
      ->set('vertex_image_timeout', (int) $form_state->getValue('vertex_image_timeout'))
      ->set('vertex_service_account_file', trim((string) $form_state->getValue('vertex_service_account_file')))
      ->set('vertex_service_account_json', trim((string) $form_state->getValue('vertex_service_account_json')))
      ->set('items_per_page', $form_state->getValue('items_per_page'))
      ->set('show_game_stats', $form_state->getValue('show_game_stats'))
      ->save();

    $submitted_key = trim((string) $form_state->getValue('gemini_image_api_key'));
    if ($submitted_key !== '') {
      $this->config('dungeoncrawler_content.settings')
        ->set('gemini_image_api_key', $submitted_key)
        ->save();
    }

    parent::submitForm($form, $form_state);
  }

}
