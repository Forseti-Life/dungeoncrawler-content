<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\dungeoncrawler_content\Service\CharacterRulesCatalog;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CharacterCanonicalizer;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\CharacterRulesUtility;
use Drupal\dungeoncrawler_content\Service\NameGeneratorService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * API endpoints for character management.
 */
class CharacterApiController extends ControllerBase {

  protected CharacterRepository $characterRepository;
  protected CharacterCanonicalizer $characterCanonicalizer;
  protected ActorCommandProcessor $actorCommands;
  protected NameGeneratorService $nameGenerator;
  protected CharacterCreationGmService $characterCreationGm;
  protected CampaignCharacterRuntimeResolverService $runtimeResolver;
  protected CsrfTokenGenerator $csrfToken;

  public function __construct(CharacterRepository $character_repository, CharacterCanonicalizer $character_canonicalizer, ActorCommandProcessor $actor_commands, NameGeneratorService $name_generator, CharacterCreationGmService $character_creation_gm, CampaignCharacterRuntimeResolverService $runtime_resolver, CsrfTokenGenerator $csrf_token) {
    $this->characterRepository = $character_repository;
    $this->characterCanonicalizer = $character_canonicalizer;
    $this->actorCommands = $actor_commands;
    $this->nameGenerator = $name_generator;
    $this->characterCreationGm = $character_creation_gm;
    $this->runtimeResolver = $runtime_resolver;
    $this->csrfToken = $csrf_token;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('dungeoncrawler_content.character_repository'),
      $container->get('dungeoncrawler_content.character_canonicalizer'),
      $container->get('dungeoncrawler_content.actor_command_processor'),
      $container->get('dungeoncrawler_content.name_generator'),
      $container->get('dungeoncrawler_content.character_creation_gm'),
      $container->get('dungeoncrawler_content.campaign_character_runtime_resolver'),
      $container->get('csrf_token'),
    );
  }

  /**
   * Save character progress during wizard creation.
   * 
   * POST /api/character/save
   * 
   * Accepts JSON body:
   * {
   *   "character_id": 123 (optional, for updates),
   *   "step": 2,
   *   "name": "Grok",
   *   "ancestry": "dwarf",
   *   "heritage": "forge",
   *   "background": "miner",
   *   "class": "fighter",
   *   "abilities": {...},
   *   "alignment": "LG",
   *   "inventory": {...},
   *   ...
   * }
   * 
   * Requires X-CSRF-Token header for security.
   */
  public function saveCharacter(Request $request): JsonResponse {
    // Ensure user is logged in
    if (!$this->currentUser()->isAuthenticated()) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Authentication required',
      ], 401);
    }

    // Validate CSRF token
    $token = $request->headers->get('X-CSRF-Token');
    if (!$token || !$this->csrfToken->validate($token, 'rest')) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Invalid or missing CSRF token',
      ], 403);
    }

    // Parse JSON body
    $data = json_decode($request->getContent(), TRUE);
    if (json_last_error() !== JSON_ERROR_NONE) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Invalid JSON',
      ], 400);
    }

    try {
      $character_id = $data['character_id'] ?? NULL;

      // Validate ancestry ID if provided.
      $ancestry_val = $data['ancestry'] ?? NULL;
      if ($ancestry_val !== NULL && $ancestry_val !== '') {
        $canonical = CharacterRulesUtility::resolveAncestryCanonicalName($ancestry_val);
        if ($canonical === '') {
          return new JsonResponse([
            'success' => FALSE,
            'error' => 'Invalid ancestry: ' . $ancestry_val,
          ], 400);
        }
      }

      // Validate heritage matches ancestry if both are provided.
      $heritage_val = $data['heritage'] ?? NULL;
      if ($heritage_val !== NULL && $heritage_val !== '' && $ancestry_val !== NULL && $ancestry_val !== '') {
        $canonical_for_heritage = CharacterRulesUtility::resolveAncestryCanonicalName($ancestry_val);
        if ($canonical_for_heritage !== '' && !CharacterRulesCatalog::isValidHeritageForAncestry($canonical_for_heritage, $heritage_val)) {
          return new JsonResponse([
            'success' => FALSE,
            'error' => 'Invalid heritage for selected ancestry.',
          ], 400);
        }
      }

      // Validate class ID if provided.
      $class_val = $data['class'] ?? NULL;
      if ($class_val !== NULL && $class_val !== '') {
        if (!isset(\Drupal\dungeoncrawler_content\Service\CharacterRulesCatalog::CLASSES[$class_val])) {
          return new JsonResponse([
            'success' => FALSE,
            'error' => 'Invalid class: ' . $class_val,
          ], 400);
        }
      }

      // Prepare character data for storage
      $character_data = [
        'step' => $data['step'] ?? 1,
        'name' => $data['name'] ?? '',
        'concept' => $data['concept'] ?? '',
        'ancestry' => $data['ancestry'] ?? NULL,
        'heritage' => $data['heritage'] ?? NULL,
        'background' => $data['background'] ?? NULL,
        'class' => $data['class'] ?? NULL,
        'abilities' => $data['abilities'] ?? [
          'str' => 10, 'dex' => 10, 'con' => 10,
          'int' => 10, 'wis' => 10, 'cha' => 10,
        ],
        'alignment' => $data['alignment'] ?? '',
        'deity' => $data['deity'] ?? '',
        'age' => $data['age'] ?? NULL,
        'gender' => $data['gender'] ?? '',
        'appearance' => $data['appearance'] ?? '',
        'personality' => $data['personality'] ?? '',
        'roleplay_style' => $data['roleplay_style'] ?? 'balanced',
        'backstory' => $data['backstory'] ?? '',
        'inventory' => $data['inventory'] ?? [],
        'gold' => $data['gold'] ?? 15,
        'wizard_complete' => $data['wizard_complete'] ?? FALSE,
      ];
      $character_data = $this->characterCanonicalizer->canonicalizeCharacterData($character_data);
      $hot = $this->characterRepository->extractHotColumnsFromData($character_data);

      // Update existing character or create new one
      if ($character_id) {
        // Update existing draft
        $existing = $this->characterRepository->loadCharacter($character_id);
        if (!$existing || $existing->uid != $this->currentUser()->id()) {
          return new JsonResponse([
            'success' => FALSE,
            'error' => 'Character not found or access denied',
          ], 403);
        }

        $fields = [
          'name' => $character_data['name'] ?: 'Unnamed Character',
          'ancestry' => $character_data['ancestry'] ?? $existing->ancestry,
          'class' => $character_data['class'] ?? $existing->class,
          'level' => (int) ($character_data['level'] ?? $existing->level ?? 1),
          'hp_current' => (int) ($hot['hp_current'] ?: ($existing->hp_current ?? 0)),
          'hp_max' => (int) ($hot['hp_max'] ?: ($existing->hp_max ?? 0)),
          'armor_class' => (int) ($hot['armor_class'] ?: ($existing->armor_class ?? 10)),
          'experience_points' => (int) ($hot['experience_points'] ?: ($existing->experience_points ?? 0)),
          'character_data' => json_encode($character_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        ];

        // Mark as complete if wizard is finished
        if ($character_data['wizard_complete']) {
          $fields['status'] = 1;
        }

        $transaction = \Drupal::database()->startTransaction();
        try {
          $receipt = $this->actorCommands->commitPrepared(
            (string) $existing->uuid,
            (int) ($existing->version ?? 0),
            'actor.creation.save',
            $fields,
            $this->currentUser()
          );
          if (($receipt['committed'] ?? FALSE) !== TRUE) {
            throw new \RuntimeException('character_save_rejected');
          }
          $this->runtimeResolver->ensureCanonicalLibraryFollowerDataset((int) $character_id);
        }
        catch (\Throwable $e) {
          $transaction->rollBack();
          throw $e;
        }
        
        return new JsonResponse([
          'success' => TRUE,
          'character_id' => $character_id,
          'action' => 'updated',
          'step' => $character_data['step'],
        ]);
      }
      else {
        // Create new draft character
        $db = \Drupal::database();
        $transaction = $db->startTransaction();
        try {
          $receipt = $this->actorCommands->createPrepared('actor.draft.create', [
            'campaign_id' => 0,
            'source_character_id' => NULL,
            'type' => 'pc',
            'role' => 'player',
            'name' => $character_data['name'] ?: 'Unnamed Character',
            'level' => 1,
            'ancestry' => $character_data['ancestry'] ?? '',
            'class' => $character_data['class'] ?? '',
            'hp_current' => $hot['hp_current'],
            'hp_max' => $hot['hp_max'],
            'armor_class' => $hot['armor_class'],
            'experience_points' => $hot['experience_points'],
            'position_h3' => '',
            'position_world_id' => '',
            'position_level_id' => 0,
            'character_data' => json_encode($character_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            'default_locations' => NULL,
            'portrait' => NULL,
            'status' => 0,
            'lifecycle_state' => 'draft_library',
          ], $this->currentUser());
          $character_id = (int) ($receipt['actor_row_id'] ?? 0);
          if ($character_id <= 0) {
            throw new \UnexpectedValueException('character_save_actor_receipt_invalid');
          }
          $this->runtimeResolver->ensureCanonicalLibraryFollowerDataset((int) $character_id);
        }
        catch (\Throwable $e) {
          $transaction->rollBack();
          throw $e;
        }

        return new JsonResponse([
          'success' => TRUE,
          'character_id' => $character_id,
          'action' => 'created',
          'step' => $character_data['step'],
        ]);
      }
    }
    catch (\Exception $e) {
      \Drupal::logger('dungeoncrawler_content')->error('Character save error: @message', [
        '@message' => $e->getMessage(),
      ]);
      
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Failed to save character',
      ], 500);
    }
  }

  /**
   * Returns the referential Pathfinder lookup file for character creation.
   */
  public function getCharacterCreationReference(Request $request): JsonResponse {
    if (!$this->currentUser()->isAuthenticated()) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Authentication required',
      ], 401);
    }

    return new JsonResponse([
      'success' => TRUE,
      'reference_file' => $this->characterCreationGm->getPathfinderCharacterCreationReference(
        $request->query->get('campaign_id') !== NULL ? (int) $request->query->get('campaign_id') : NULL
      ),
    ]);
  }

  /**
   * Generate a non-LLM suggested character name for the requested ancestry.
   *
   * GET /api/character/generate-name?ancestry=Elf&seed=123
   */
  public function generateName(Request $request): JsonResponse {
    if (!$this->currentUser()->isAuthenticated()) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Authentication required',
      ], 401);
    }

    $ancestry = (string) $request->query->get('ancestry', 'Human');
    $seed_param = $request->query->get('seed');
    $seed = is_numeric($seed_param) ? (int) $seed_param : NULL;

    $result = $this->nameGenerator->generateWithSeed($ancestry, $seed, TRUE);

    return new JsonResponse([
      'success' => TRUE,
      'name' => $result['name'],
      'seed' => $result['seed'],
      'ancestry' => $result['ancestry'],
    ]);
  }

  /**
   * Load character draft for editing.
   * 
   * GET /api/character/load/{character_id}
   */
  public function loadCharacter(int $character_id): JsonResponse {
    if (!$this->currentUser()->isAuthenticated()) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Authentication required',
      ], 401);
    }

    $character = $this->characterRepository->loadCharacter($character_id);
    
    if (!$character) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Character not found',
      ], 404);
    }

    // Check ownership
    if ($character->uid != $this->currentUser()->id()) {
      return new JsonResponse([
        'success' => FALSE,
        'error' => 'Access denied',
      ], 403);
    }

    // Decode character data
    $character_data = json_decode($character->character_data, TRUE);

    return new JsonResponse([
      'success' => TRUE,
      'character' => [
        'id' => $character->id,
        'uuid' => $character->uuid,
        'name' => $character->name,
        'level' => $character->level,
        'ancestry' => $character->ancestry,
        'class' => $character->class,
        'status' => $character->status,
        'data' => $character_data,
      ],
    ]);
  }

  /**
   * GET /character/{character_id}/skills
   *
   * Returns the character's skill list with proficiency rank and current bonus.
   * Anonymous access allowed (character skill data readable in active game session).
   */
  public function getCharacterSkills(Request $request, int $character_id): JsonResponse {
    $character = $this->characterRepository->loadCharacter($character_id);
    if (!$character) {
      return new JsonResponse(['success' => FALSE, 'error' => 'Character not found'], 404);
    }

    $skills = $this->characterRepository->getCharacterSkills($character_id);
    if (isset($skills['error'])) {
      return new JsonResponse(['success' => FALSE, 'error' => $skills['error']], 404);
    }

    return new JsonResponse([
      'success'      => TRUE,
      'character_id' => $character_id,
      'skills'       => $skills,
    ]);
  }

}
