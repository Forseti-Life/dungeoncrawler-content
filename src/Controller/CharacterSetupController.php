<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\InvokeCommand;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Ajax\SettingsCommand;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\SchemaLoader;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Provides the tabbed character setup shell.
 */
class CharacterSetupController extends ControllerBase {

  public function __construct(
    protected CharacterRepository $characterRepository,
    protected SchemaLoader $schemaLoader,
    protected CharacterCreationGmService $characterCreationGm,
    protected CsrfTokenGenerator $csrfToken,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dungeoncrawler_content.character_repository'),
      $container->get('dungeoncrawler_content.schema_loader'),
      $container->get('dungeoncrawler_content.character_creation_gm'),
      $container->get('csrf_token'),
    );
  }

  /**
   * Builds the tabbed character setup page.
   */
  public function page(Request $request): array {
    $campaign_id = $request->query->get('campaign_id');
    $requested_character_id = $request->query->get('character_id');
    $request_method = strtoupper((string) $request->getMethod());
    $query_keys = array_keys($request->query->all());
    $post_keys = array_keys($request->request->all());

    $character = $requested_character_id !== NULL && $requested_character_id !== ''
      ? $this->loadOwnedCharacter((int) $requested_character_id)
      : NULL;

    if ($requested_character_id !== NULL && $requested_character_id !== '' && !$character) {
      throw new AccessDeniedHttpException('Access denied.');
    }

    if ($character && !empty($character->campaign_id)) {
      $campaign_id = (int) $character->campaign_id;
    }

    $character_id = $character ? (int) $character->id : NULL;
    $character_data = $character ? json_decode((string) $character->character_data, TRUE) : [];
    if (!is_array($character_data)) {
      $character_data = [];
    }

    $max_accessible_step = $character_id ? max(1, min(8, (int) ($character_data['step'] ?? 1))) : 1;
    $requested_step = max(1, min(8, (int) $request->query->get('step', $max_accessible_step)));
    $active_step = $character_id ? min($requested_step, $max_accessible_step) : 1;
    if ($character_id && \Drupal\dungeoncrawler_content\Service\CharacterCreationValidationService::isCreatureCharacter($character_data)) {
      $active_step = 8;
    }
    $show_quick_play = $campaign_id !== NULL
      && $campaign_id !== ''
      && $active_step === 1
      && $character_id === NULL;

    $this->getLogger('dungeoncrawler_content')->notice('Character setup page load: method=@method requested_character_id=@requested_character_id resolved_character_id=@character_id campaign_id=@campaign_id requested_step=@requested_step active_step=@active_step max_accessible_step=@max_accessible_step character_status=@status show_quick_play=@show_quick_play query_keys=@query_keys post_keys=@post_keys', [
      '@method' => $request_method,
      '@requested_character_id' => (string) ($requested_character_id ?? ''),
      '@character_id' => (string) ($character_id ?? ''),
      '@campaign_id' => (string) ($campaign_id ?? ''),
      '@requested_step' => $requested_step,
      '@active_step' => $active_step,
      '@max_accessible_step' => $max_accessible_step,
      '@status' => $character ? (int) ($character->status ?? -1) : -1,
      '@show_quick_play' => $show_quick_play ? '1' : '0',
      '@query_keys' => implode(',', $query_keys),
      '@post_keys' => implode(',', $post_keys),
    ]);

    $steps = [];
    for ($step = 1; $step <= 8; $step++) {
      $schema = $this->schemaLoader->loadStepSchema($step) ?? [];
      $steps[] = [
        'number' => $step,
        'name' => $schema['properties']['step_name']['const']
          ?? $schema['properties']['step_name']['default']
          ?? $this->t('Step @step', ['@step' => $step]),
        'description' => $schema['properties']['step_description']['const']
          ?? $schema['properties']['step_description']['default']
          ?? '',
        'enabled' => $step <= $max_accessible_step,
        'url' => $this->buildSetupUrl($step, $character_id, $campaign_id),
      ];
    }

    $back_url = $campaign_id !== NULL && $campaign_id !== ''
      ? Url::fromRoute('dungeoncrawler_content.characters', ['campaign_id' => (int) $campaign_id])->toString()
      : Url::fromRoute('dungeoncrawler_content.characters_roster')->toString();

    $gm_settings = [
      'endpointTemplate' => Url::fromRoute('dungeoncrawler_content.api.character_creation_gm', ['draft_id' => '0'])->toString(),
      'createEndpoint' => Url::fromRoute('dungeoncrawler_content.api.character_creation_draft')->toString(),
      'referenceEndpoint' => Url::fromRoute('dungeoncrawler_content.api.character_creation_reference')->toString(),
      'characterId' => $character_id,
      'campaignId' => $campaign_id !== NULL && $campaign_id !== '' ? (int) $campaign_id : NULL,
      'step' => $active_step,
      'csrfToken' => $this->csrfToken->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
      'history' => $this->characterCreationGm->getChatHistory($character_data),
      'summary' => $this->characterCreationGm->buildSummary($character_data),
      'shellMode' => 'character_setup',
    ];

    return [
      '#theme' => 'character_setup_page',
      '#steps' => $steps,
      '#active_step' => $active_step,
      '#back_url' => $back_url,
      '#character_id' => $character_id,
      '#campaign_id' => $campaign_id !== NULL && $campaign_id !== '' ? (int) $campaign_id : NULL,
      '#summary' => $gm_settings['summary'],
      '#history' => $gm_settings['history'],
      '#step_form' => $this->formBuilder()->getForm(
        'Drupal\dungeoncrawler_content\Form\CharacterCreationStepForm',
        $active_step,
        $character_id,
        $campaign_id
      ),
      '#attached' => [
        'library' => [
          'dungeoncrawler_content/character-setup-tabs',
          'dungeoncrawler_content/character-creation-gm-chat',
        ],
        'drupalSettings' => [
          'dungeoncrawlerCharacterSetup' => [
            'shellUrl' => Url::fromRoute('dungeoncrawler_content.character_setup')->toString(),
            'characterId' => $character_id,
            'campaignId' => $campaign_id !== NULL && $campaign_id !== '' ? (int) $campaign_id : NULL,
            'activeStep' => $active_step,
            'maxAccessibleStep' => $max_accessible_step,
            'showQuickPlay' => $show_quick_play,
            'refreshUrl' => Url::fromRoute('dungeoncrawler_content.character_setup_refresh')->toString(),
            'steps' => $steps,
          ],
          'dungeoncrawlerCharacterGm' => $gm_settings,
        ],
      ],
      '#cache' => [
        'contexts' => ['user', 'url.query_args:character_id', 'url.query_args:campaign_id', 'url.query_args:step'],
        'tags' => ['dc_campaign_characters'],
        'max-age' => 0,
      ],
    ];
  }

  /**
   * Create a canonical library draft before the first shared GM conversation.
   */
  public function createDraft(Request $request): JsonResponse {
    $token = (string) $request->headers->get('X-CSRF-Token');
    if (!$this->currentUser()->isAuthenticated() || !$this->csrfToken->validate($token, CsrfRequestHeaderAccessCheck::TOKEN_KEY)) {
      return new JsonResponse(['error' => 'Invalid or missing CSRF token.'], 403);
    }
    return new JsonResponse(['draft' => $this->characterCreationGm->createDraft()], 201);
  }

  /**
   * Refresh only the editor, preserving the conversation and the page shell.
   */
  public function refresh(Request $request): AjaxResponse {
    $query = $request->query->all();
    unset($query['_wrapper_format'], $query['ajax_page_state']);
    $url = Url::fromRoute('dungeoncrawler_content.character_setup', [], ['query' => $query])->toString();
    $get = Request::create($request->getSchemeAndHttpHost() . $url, 'GET');
    $get->setSession($request->getSession());
    $get->attributes->add($request->attributes->all());
    $stack = \Drupal::service('request_stack');
    $stack->push($get);
    try {
      $page = $this->page($get);
    }
    finally {
      $stack->pop();
    }
    $region = $this->stepRegion($page);
    $response = new AjaxResponse();
    $response->setAttachments($page['#attached']);
    $response->addCommand(new SettingsCommand($page['#attached']['drupalSettings'], TRUE));
    $response->addCommand(new ReplaceCommand('[data-character-step-region]', $region));
    $response->addCommand(new InvokeCommand('[data-character-setup-root]', 'trigger', [
      'characterWorkspaceRefreshed', $page['#attached']['drupalSettings']['dungeoncrawlerCharacterSetup'],
    ]));
    return $response;
  }

  private function stepRegion(array $page): array {
    $step_name = '';
    foreach ($page['#steps'] as $step) {
      if ($step['number'] === $page['#active_step']) {
        $step_name = $step['name'];
      }
    }
    return [
      '#theme' => 'character_setup_step',
      '#step_form' => $page['#step_form'],
      '#active_step' => $page['#active_step'],
      '#step_name' => $step_name,
      '#messages' => ['#type' => 'status_messages'],
    ];
  }

  /**
   * Loads a character owned by the current user or by an administrator.
   */
  private function loadOwnedCharacter(int $character_id): ?object {
    $character = $this->characterRepository->loadCharacter($character_id);
    if (!$character) {
      return NULL;
    }

    $is_admin = $this->currentUser()->hasPermission('administer dungeoncrawler content');
    if ((int) $character->uid !== (int) $this->currentUser()->id() && !$is_admin) {
      return NULL;
    }

    return $character;
  }

  /**
   * Builds a setup-shell URL for a specific step.
   */
  private function buildSetupUrl(int $step, ?int $character_id, int|string|null $campaign_id): string {
    $query = [];
    $query['step'] = $step;
    if ($character_id) {
      $query['character_id'] = $character_id;
    }
    if ($campaign_id !== NULL && $campaign_id !== '') {
      $query['campaign_id'] = (int) $campaign_id;
    }
    return Url::fromRoute('dungeoncrawler_content.character_setup')
      ->setOption('query', $query)
      ->toString();
  }

}
