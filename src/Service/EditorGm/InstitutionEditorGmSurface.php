<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\CreateCanonicalDefinitionTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\DescribeCanonicalDefinitionSchemaTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\ExplainValidationFindingsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\InspectCatalogEntryTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\ListCatalogDefinitionsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\LoadCanonicalDefinitionTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\PlanCanonicalDefinitionPatchTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Suite\ListDungeonsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Suite\ListRoomsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Suite\RouteToEditorTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\UpdateCanonicalDefinitionTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\ValidateCanonicalDefinitionTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\ValidateDraftTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\ApplyStorylineDraftOperationsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\DescribeStorylineAuthoringContractTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\FindExistingInstitutionsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\GetStorylineDraftStatusTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\LoadStorylineDraftSnapshotTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineDraftOperationsTool;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PreviewStorylineDefinitionTool;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\EditorSuite\EditorSuiteService;

/**
 * Institution Editor GM surface scoped to one institution in a storyline draft.
 */
final class InstitutionEditorGmSurface implements EditorGmSurfaceInterface {

  public const ID = 'institution_editor';

  public const VALIDATION_PROFILES = ['editing'];

  private readonly EditorGmToolRegistry $registry;
  private readonly InstitutionEditorGmContextAssembler $assembler;

  public function __construct(
    private readonly StorylineAuthoringDraftService $drafts,
    private readonly CanonicalDefinitionService $definitions,
    private readonly EditorSuiteService $suite,
    EditorGmIntentParser $intentParser,
  ) {
    $this->registry = new EditorGmToolRegistry([
      new DescribeStorylineAuthoringContractTool(),
      new LoadStorylineDraftSnapshotTool(),
      new GetStorylineDraftStatusTool(),
      new FindExistingInstitutionsTool(new InstitutionLibraryService(\Drupal::database())),
      new PreviewStorylineDefinitionTool(),
      new ListCatalogDefinitionsTool(),
      new InspectCatalogEntryTool(),
      new DescribeCanonicalDefinitionSchemaTool(),
      new LoadCanonicalDefinitionTool(),
      new ValidateCanonicalDefinitionTool(),
      new PlanCanonicalDefinitionPatchTool(),
      // Institution members are characters created by the sheet build only.
      new CreateCanonicalDefinitionTool(['actor']),
      new UpdateCanonicalDefinitionTool(),
      new ListRoomsTool($this->suite),
      new ListDungeonsTool($this->suite),
      new RouteToEditorTool($this->suite),
      new PlanStorylineDraftOperationsTool(),
      new ValidateDraftTool(),
      new ExplainValidationFindingsTool(),
      new ApplyStorylineDraftOperationsTool(),
    ], [], NULL);
    $this->assembler = new InstitutionEditorGmContextAssembler($this->registry, $intentParser);
  }

  public function id(): string {
    return self::ID;
  }

  public function label(): string {
    return 'Institution Editor';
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
    return self::VALIDATION_PROFILES;
  }

  public function scope(): string {
    return self::SCOPE_DRAFT;
  }

  public function createContext(?string $draft_id, string $profile, array $scope = []): EditorGmToolContext {
    $scoped_draft = $draft_id ?? $scope['draft_id'] ?? NULL;
    if ($scoped_draft === NULL || trim((string) $scoped_draft) === '') {
      throw new \LogicException('editor_gm_draft_required:institution_editor');
    }
    $institution_id = trim((string) ($scope['institution_id'] ?? ''));
    return new InstitutionEditorGmToolContext(
      (string) $scoped_draft,
      $profile,
      $this->drafts,
      $this->definitions,
      $institution_id,
    );
  }

}
