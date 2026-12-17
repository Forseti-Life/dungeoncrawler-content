<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Actor\ActorTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Character\CharacterDraftTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Character\CompleteDelegatedActorTool;
use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;
use Drupal\dungeoncrawler_content\Service\CharacterPortraitGenerationService;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Character\CharacterCatalogTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Character\CharacterProgressionTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\ExplainValidationFindingsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\ValidateDraftTool;
use Drupal\dungeoncrawler_content\Service\CharacterLevelingService;

/**
 * Character-specific tools on the shared, revision-safe editor GM harness.
 */
final class CharacterCreationGmSurface implements EditorGmSurfaceInterface {

  public const ID = 'character_creation';

  private readonly EditorGmToolRegistry $registry;
  private readonly CharacterCreationGmContextAssembler $assembler;

  public function __construct(
    private readonly CharacterCreationGmService $drafts,
    private readonly CanonicalDefinitionService $definitions,
    EditorGmIntentParser $intentParser,
    private readonly CharacterLevelingService $leveling,
    ?CharacterPortraitGenerationService $portraitGeneration = NULL,
    ?ActorDefinitionMirror $actorDefinitions = NULL,
    ?AccountProxyInterface $currentUser = NULL,
  ) {
    $this->registry = new EditorGmToolRegistry([
      new CharacterDraftTool('get_character_draft'),
      new CharacterDraftTool('get_character_creation_reference'),
      new CharacterCatalogTool(TRUE),
      new CharacterCatalogTool(FALSE),
      new CharacterDraftTool('plan_character_draft_updates'),
      new CharacterDraftTool('apply_character_draft_updates'),
      new CharacterDraftTool('autofill_character_draft'),
      ...($portraitGeneration !== NULL && $actorDefinitions !== NULL && $currentUser !== NULL
        ? [new CompleteDelegatedActorTool($portraitGeneration, $actorDefinitions, $currentUser)]
        : []),
      new CharacterProgressionTool(
        $this->leveling,
        'get_character_progression_status'
      ),
      new CharacterProgressionTool(
        $this->leveling,
        'begin_character_level_up'
      ),
      new ValidateDraftTool(),
      new ExplainValidationFindingsTool(),
      new ActorTool('inspect_actor'),
      new ActorTool('plan_actor_changes'),
      new ActorTool('apply_actor_changes'),
    ], [], NULL);
    $this->assembler = new CharacterCreationGmContextAssembler($this->registry, $intentParser);
  }

  public function id(): string {
    return self::ID;
  }

  public function label(): string {
    return 'Character Creation';
  }

  public function registry(): EditorGmToolRegistry {
    return $this->registry;
  }

  public function assembler(): EditorGmContextAssemblerInterface {
    return $this->assembler;
  }

  public function supportedCommandTypes(): array {
    return [];
  }

  public function validationProfiles(): array {
    return ['editing', 'preview', 'publication'];
  }

  public function scope(): string {
    return self::SCOPE_DRAFT;
  }

  public function createContext(?string $draft_id, string $profile, array $scope = []): EditorGmToolContext {
    if ($draft_id === NULL || !ctype_digit($draft_id) || (int) $draft_id <= 0) {
      throw new \InvalidArgumentException('A character draft ID is required.');
    }
    return new CharacterCreationGmToolContext($draft_id, $profile, $this->definitions, $this->drafts, $scope);
  }

}
