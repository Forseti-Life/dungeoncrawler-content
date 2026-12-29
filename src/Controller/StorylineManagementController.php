<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\ObjectImageService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Storyline management hub mirroring campaign/character management pages.
 */
class StorylineManagementController extends ControllerBase {

  public function __construct(
    protected Connection $database,
    protected StorylineManagerService $storylineManager,
    protected StorylineAuthoringDraftService $drafts,
    protected ?ObjectImageService $objectImages = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('database'),
      $container->get('dungeoncrawler_content.storyline_manager'),
      $container->get('dungeoncrawler_content.storyline_authoring_drafts'),
      $container->get('dungeoncrawler_content.object_image'),
    );
  }

  /**
   * Render storyline management page.
   */
  public function listStorylines(): array {
    $uid = (int) $this->currentUser()->id();
    $storylines = [];
    $standalone_draft_storylines = [];
    $draft_records = [];
    $listed_draft_ids = [];
    $template_names = [];
    $can_edit_storylines = $this->currentUser()->hasPermission('edit canonical dungeoncrawler storylines');
    $can_admin_storylines = $this->currentUser()->hasPermission('administer dungeoncrawler content')
      || $this->currentUser()->hasPermission('publish canonical dungeoncrawler storylines');
    $storylines_destination = Url::fromRoute('dungeoncrawler_content.storyline_management')->toString();
    try {
      $templates = $this->storylineManager->listTemplates();
    }
    catch (\Throwable $e) {
      $templates = [];
      $this->messenger()->addError($this->t('Unable to load canonical storylines: %error', [
        '%error' => $e->getMessage(),
      ]));
    }
    $template_names = array_column($templates, 'name', 'template_id');
    foreach ($templates as $template) {
      $template_id = trim((string) ($template['template_id'] ?? ''));
      if ($template_id === '') {
        continue;
      }
      try {
        $latest_draft = $can_edit_storylines
          ? $this->drafts->findLatestDraftForTemplate($template_id, TRUE, FALSE)
          : NULL;
        $latest_status_draft = $can_edit_storylines
          ? $this->drafts->findLatestDraftForTemplate($template_id, FALSE, FALSE)
          : NULL;
        $completeness = NULL;
        $status_unavailable = FALSE;
        $cover_url = '';
        if ($can_edit_storylines && $latest_status_draft !== NULL && !empty($latest_status_draft['draft_id'])) {
          try {
            $snapshot = $this->drafts->lastPersistedDraftStatus(
              (string) $latest_status_draft['draft_id'],
            );
            $completeness = is_array($snapshot)
              ? $this->completenessFromDraftStatus($snapshot)
              : NULL;
          }
          catch (\Throwable $e) {
            $status_unavailable = TRUE;
            $this->messenger()->addWarning($this->t('Authoring status unavailable for %name: %error', [
              '%name' => (string) ($template['name'] ?? $template_id),
              '%error' => $e->getMessage(),
            ]));
          }
        }
        $cover_draft_id = (string) (($latest_draft['draft_id'] ?? $latest_status_draft['draft_id'] ?? ''));
        if ($cover_draft_id !== '') {
          $cover_versions = $this->objectImages?->versions('storyline', $cover_draft_id) ?? [];
          $cover_url = (string) ($cover_versions[0]['url'] ?? '');
        }
        $is_mine = $this->isTemplateAuthoredByCurrentUser($template, $uid);
        $can_manage_template = $is_mine || $can_admin_storylines;
        $has_working_draft = $latest_draft !== NULL
          && ($latest_draft['payload']['storyline_id'] ?? '') === $template_id;
        if ($has_working_draft) {
          $listed_draft_ids[$latest_draft['draft_id']] = TRUE;
        }
        $history_draft_id = (string) ($template['template_data']['metadata']['storyline_consolidation']['history_draft_id'] ?? '');
        $counts = $this->storylineCardCounts(is_array($template['template_data'] ?? NULL) ? $template['template_data'] : []);
        $record = [
          'template_id' => $template_id,
          'name' => (string) ($template['name'] ?? $template_id),
          'status' => 'canonical',
          'has_working_draft' => $has_working_draft,
          'updated_by_name' => (string) ($latest_draft['updated_by_name'] ?? ''),
          'source' => (string) ($template['source'] ?? ''),
          'based_on' => (string) ($template_names[$template['template_data']['metadata']['source_template_id'] ?? ''] ?? ''),
          'goal' => (string) ($template['synopsis'] ?? ''),
          'actor_count' => $counts['actor_count'],
          'district_count' => $counts['district_count'],
          'cover_url' => $cover_url,
          'updated' => !empty($latest_draft['updated_at'])
            ? date('M j, Y g:i a', (int) $latest_draft['updated_at'])
            : (!empty($template['updated_at']) ? date('M j, Y', (int) $template['updated_at']) : ''),
          'latest_revision' => (int) ($latest_draft['revision'] ?? 0),
          'narrative_completeness' => is_array($completeness) ? (int) $completeness['narrative'] : NULL,
          'structure_object_completeness' => is_array($completeness) ? (int) $completeness['structure_object'] : NULL,
          'overall_completeness' => is_array($completeness) ? (int) $completeness['overall'] : NULL,
          'view_url' => Url::fromRoute('dungeoncrawler_content.storyline_explorer', [], [
            'query' => ['template_id' => $template_id],
          ])->toString(),
          'edit_url' => Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], [
            'query' => $latest_draft !== NULL
              ? ['draft_id' => (string) $latest_draft['draft_id']]
              : ['template_id' => $template_id],
          ])->toString(),
          'archive_url' => $can_manage_template
            ? Url::fromRoute('dungeoncrawler_content.storyline_template_archive', [
              'template_id' => $template_id,
            ], [
              'query' => ['destination' => $storylines_destination],
            ])->toString()
            : '',
          'action_label' => 'View Published',
          'draft_action_label' => $can_edit_storylines ? ($latest_draft !== NULL ? 'Continue Draft' : 'Create Draft') : '',
          'history_url' => $can_edit_storylines && $history_draft_id !== ''
            ? Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], [
              'query' => ['draft_id' => $history_draft_id],
            ])->toString()
            : '',
          'status_unavailable' => $status_unavailable,
        ];

        $storylines[] = $record;
      }
      catch (\Throwable $e) {
        $this->messenger()->addError($this->t('Unable to load storyline %name: %error', [
          '%name' => (string) ($template['name'] ?? $template_id),
          '%error' => $e->getMessage(),
        ]));
      }
    }
    $canonical_total = count($storylines);
    try {
      $visible_drafts = $can_edit_storylines
        ? $this->drafts->listDrafts(FALSE, TRUE)
        : [];
      $latest_visible_drafts = [];
      foreach ($visible_drafts as $draft) {
        if (($draft['status'] ?? '') !== 'editing') {
          continue;
        }
        $storyline_key = trim((string) ($draft['storyline_id'] ?? ''));
        $source_key = trim((string) ($draft['source_template_id'] ?? ''));
        $key = $storyline_key !== '' ? $storyline_key : $source_key;
        if ($key === '' || isset($latest_visible_drafts[$key])) {
          continue;
        }
        $latest_visible_drafts[$key] = $draft;
      }
      foreach ($latest_visible_drafts as $draft) {
        $draft_id = (string) ($draft['draft_id'] ?? '');
        if ($draft_id === '') {
          continue;
        }
        $draft_payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
        $counts = $this->storylineCardCounts($draft_payload);
        $record = [
          'draft_id' => $draft_id,
          'title' => (string) ($draft['title'] ?? 'Untitled storyline'),
          'based_on' => ($draft['storyline_id'] ?? '') !== ($draft['source_template_id'] ?? '')
            ? (string) ($template_names[$draft['source_template_id'] ?? ''] ?? '')
            : '',
          'owner_name' => (string) ($draft['owner_name'] ?? ''),
          'updated_by_name' => (string) ($draft['updated_by_name'] ?? ''),
          'revision' => (int) ($draft['revision'] ?? 0),
          'revision_count' => (int) ($draft['revision_count'] ?? 1),
          'status' => (string) ($draft['status'] ?? 'editing'),
          'payload' => is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [],
          'actor_count' => $counts['actor_count'],
          'district_count' => $counts['district_count'],
          'updated' => !empty($draft['updated_at']) ? date('M j, Y g:i a', (int) $draft['updated_at']) : '',
          'cover_url' => (string) (($this->objectImages?->versions('storyline', $draft_id)[0]['url'] ?? '') ?: ''),
          'current_state' => is_array($draft['current_state'] ?? NULL) ? $draft['current_state'] : NULL,
          'edit_url' => Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], [
            'query' => ['draft_id' => $draft_id],
          ])->toString(),
          'archive_url' => !empty($draft['is_owner'])
            ? Url::fromRoute('dungeoncrawler_content.storyline_draft_archive', [
              'draft_id' => $draft_id,
            ], [
              'query' => ['destination' => $storylines_destination],
            ])->toString()
            : '',
          'delete_url' => !empty($draft['is_owner'])
            ? Url::fromRoute('dungeoncrawler_content.api.storyline_builder_draft_delete', ['draft_id' => $draft_id])->toString()
            : '',
        ];
        $draft_records[] = $record;
      }
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Unable to load storyline draft metrics: %error', [
        '%error' => $e->getMessage(),
      ]));
    }
    $metrics = [
      'canonical_total' => $canonical_total,
      'active_drafts' => count($draft_records),
      'saved_versions' => $canonical_total,
    ];

    foreach ($draft_records as $draft) {
      if (isset($listed_draft_ids[$draft['draft_id']])) {
        continue;
      }
      $completeness = is_array($draft['current_state'] ?? NULL)
        ? $this->completenessFromDraftStatus($draft['current_state'])
        : NULL;
      $counts = $this->storylineCardCounts(
        is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [],
      );
      $standalone_draft_storylines[] = [
        'name' => $draft['title'],
        'status' => 'draft',
        'draft_status' => $draft['status'],
        'template_id' => '',
        'goal' => '',
        'actor_count' => $counts['actor_count'],
        'district_count' => $counts['district_count'],
        'cover_url' => $draft['cover_url'],
        'source' => '',
        'based_on' => $draft['based_on'],
        'updated_by_name' => $draft['updated_by_name'],
        'updated' => $draft['updated'],
        'latest_revision' => $draft['revision'],
        'narrative_completeness' => is_array($completeness) ? $completeness['narrative'] : NULL,
        'structure_object_completeness' => is_array($completeness) ? $completeness['structure_object'] : NULL,
        'overall_completeness' => is_array($completeness) ? $completeness['overall'] : NULL,
        'edit_url' => $draft['edit_url'],
        'archive_url' => $draft['archive_url'],
        'action_label' => 'Continue Draft',
      ];
    }

    return [
      '#theme' => 'storyline_management_list',
      '#storylines' => $storylines,
      '#standalone_draft_storylines' => $standalone_draft_storylines,
      '#metrics' => $metrics,
      '#builder_url' => Url::fromRoute('dungeoncrawler_content.gm_storyline_builder')->toString(),
      '#storyline_explorer_url' => Url::fromRoute('dungeoncrawler_content.storyline_explorer')->toString(),
      '#campaigns_url' => Url::fromRoute('dungeoncrawler_content.campaigns')->toString(),
      '#archived_url' => Url::fromRoute('dungeoncrawler_content.storylines_archived')->toString(),
      '#attached' => [
        'library' => [
          'dungeoncrawler_content/character-sheet',
          'dungeoncrawler_content/storyline-management',
        ],
      ],
      '#cache' => [
        'contexts' => ['user'],
        'tags' => ['dc_canonical_storylines'],
        'max-age' => 0,
      ],
    ];
  }

  /**
   * Lists archived canonical storylines and archived storyline drafts.
   */
  public function listArchivedStorylines(): array {
    $uid = (int) $this->currentUser()->id();
    $can_edit_storylines = $this->currentUser()->hasPermission('edit canonical dungeoncrawler storylines');
    $can_admin_storylines = $this->currentUser()->hasPermission('administer dungeoncrawler content')
      || $this->currentUser()->hasPermission('publish canonical dungeoncrawler storylines');
    $can_delete_archived = $uid > 0 && $this->currentUser()->hasPermission('administer dungeoncrawler content');
    $archived_destination = Url::fromRoute('dungeoncrawler_content.storylines_archived')->toString();

    $archived_storylines = [];
    try {
      foreach ($this->storylineManager->listArchivedTemplates() as $template) {
        $template_id = trim((string) ($template['template_id'] ?? ''));
        if ($template_id === '') {
          continue;
        }
        $is_mine = $this->isTemplateAuthoredByCurrentUser($template, $uid);
        if (!$is_mine && !$can_admin_storylines) {
          continue;
        }
        $template_data = is_array($template['template_data'] ?? NULL) ? $template['template_data'] : [];
        $archived_ts = (int) ($template_data['_archive_meta']['archived_at'] ?? $template['updated_at'] ?? 0);
        $archived_storylines[] = [
          'template_id' => $template_id,
          'name' => (string) ($template['name'] ?? $template_id),
          'source' => (string) ($template['source'] ?? ''),
          'goal' => (string) ($template['synopsis'] ?? ''),
          'created' => !empty($template['created_at']) ? date('M j, Y', (int) $template['created_at']) : '',
          'archived_at' => $archived_ts > 0 ? date('M j, Y', $archived_ts) : '',
          'unarchive_url' => Url::fromRoute('dungeoncrawler_content.storyline_template_unarchive', [
            'template_id' => $template_id,
          ], [
            'query' => ['destination' => $archived_destination],
          ])->toString(),
          'delete_url' => $can_delete_archived ? Url::fromRoute('dungeoncrawler_content.storyline_template_delete', [
            'template_id' => $template_id,
          ], [
            'query' => ['destination' => $archived_destination],
          ])->toString() : NULL,
        ];
      }
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Unable to load archived storylines: %error', [
        '%error' => $e->getMessage(),
      ]));
    }

    $archived_drafts = [];
    if ($can_edit_storylines || $can_delete_archived) {
      try {
        foreach ($this->drafts->listArchivedDrafts($can_delete_archived) as $draft) {
          $draft_id = (string) ($draft['draft_id'] ?? '');
          if ($draft_id === '') {
            continue;
          }
          $archived_ts = (int) ($draft['archived_at'] ?? $draft['updated_at'] ?? 0);
          $archived_drafts[] = [
            'draft_id' => $draft_id,
            'title' => (string) ($draft['title'] ?? 'Untitled storyline'),
            'revision' => (int) ($draft['revision'] ?? 1),
            'revision_count' => (int) ($draft['revision_count'] ?? 1),
            'created' => !empty($draft['created_at']) ? date('M j, Y', (int) $draft['created_at']) : '',
            'archived_at' => $archived_ts > 0 ? date('M j, Y', $archived_ts) : '',
            'unarchive_url' => !empty($draft['is_owner']) ? Url::fromRoute('dungeoncrawler_content.storyline_draft_unarchive', [
              'draft_id' => $draft_id,
            ], [
              'query' => ['destination' => $archived_destination],
            ])->toString() : NULL,
            'delete_url' => $can_delete_archived ? Url::fromRoute('dungeoncrawler_content.storyline_draft_delete', [
              'draft_id' => $draft_id,
            ], [
              'query' => ['destination' => $archived_destination],
            ])->toString() : NULL,
          ];
        }
      }
      catch (\Throwable $e) {
        $this->messenger()->addError($this->t('Unable to load archived storyline drafts: %error', [
          '%error' => $e->getMessage(),
        ]));
      }
    }

    return [
      '#theme' => 'storyline_archived_list',
      '#storylines' => $archived_storylines,
      '#drafts' => $archived_drafts,
      '#back_url' => Url::fromRoute('dungeoncrawler_content.storyline_management')->toString(),
      '#delete_all_url' => $can_delete_archived ? Url::fromRoute('dungeoncrawler_content.storylines_archived_delete_all', [], [
        'query' => ['destination' => $archived_destination],
      ])->toString() : NULL,
      '#can_delete_archived' => $can_delete_archived,
      '#attached' => [
        'library' => [
          'dungeoncrawler_content/character-sheet',
          'dungeoncrawler_content/storyline-management',
        ],
      ],
      '#cache' => [
        'contexts' => ['user'],
        'tags' => ['dc_canonical_storylines'],
        'max-age' => 0,
      ],
    ];
  }

  /**
   * Archive a canonical storyline template.
   */
  public function archiveTemplate(string $template_id): RedirectResponse {
    $template = $this->storylineManager->getTemplate($template_id);
    if ($template === NULL) {
      throw new NotFoundHttpException();
    }
    $this->assertCanManageTemplate($template);

    $result = $this->storylineManager->archiveTemplate($template_id, (int) $this->currentUser()->id());
    $name = (string) ($template['name'] ?? $template_id);
    if ($result['status'] === 'already_archived') {
      $this->messenger()->addStatus($this->t('%name is already archived.', ['%name' => $name]));
    }
    else {
      $this->messenger()->addStatus($this->t('%name archived. It is now hidden from your active storylines list.', ['%name' => $name]));
    }

    return $this->redirectToDestinationOrRoute('dungeoncrawler_content.storyline_management');
  }

  /**
   * Unarchive a canonical storyline template.
   */
  public function unarchiveTemplate(string $template_id): RedirectResponse {
    $template = $this->storylineManager->getTemplate($template_id);
    if ($template === NULL) {
      throw new NotFoundHttpException();
    }
    $this->assertCanManageTemplate($template);

    $result = $this->storylineManager->unarchiveTemplate($template_id);
    $name = (string) ($template['name'] ?? $template_id);
    if ($result['status'] === 'not_archived') {
      $this->messenger()->addStatus($this->t('%name is not archived.', ['%name' => $name]));
    }
    else {
      $this->messenger()->addStatus($this->t('%name restored to active storylines.', ['%name' => $name]));
    }

    return $this->redirectToDestinationOrRoute('dungeoncrawler_content.storylines_archived');
  }

  /**
   * Permanently delete a canonical storyline template.
   */
  public function deleteTemplate(string $template_id): RedirectResponse {
    $this->assertCanDeleteArchived();
    $template = $this->storylineManager->getTemplate($template_id);
    if ($template === NULL) {
      throw new NotFoundHttpException();
    }
    if (!$this->storylineManager->isTemplateArchived($template)) {
      throw new AccessDeniedHttpException('Only archived storylines can be permanently deleted.');
    }

    $name = (string) ($template['name'] ?? $template_id);
    if (!$this->storylineManager->deleteTemplate($template_id)) {
      throw new \RuntimeException('storyline_archived_template_delete_failed:' . $template_id);
    }
    $this->messenger()->addStatus($this->t('%name has been permanently deleted.', ['%name' => $name]));

    return $this->redirectToDestinationOrRoute('dungeoncrawler_content.storylines_archived');
  }

  /**
   * Archive an owner-bound storyline draft.
   */
  public function archiveDraft(string $draft_id): RedirectResponse {
    try {
      $result = $this->drafts->archiveDraft($draft_id);
      $title = (string) ($result['draft']['payload']['title'] ?? $draft_id);
      if ($result['status'] === 'already_archived') {
        $this->messenger()->addStatus($this->t('Draft %title is already archived.', ['%title' => $title]));
      }
      else {
        $this->messenger()->addStatus($this->t('Draft %title archived.', ['%title' => $title]));
      }
    }
    catch (\OutOfBoundsException) {
      throw new NotFoundHttpException();
    }
    catch (\UnexpectedValueException) {
      throw new AccessDeniedHttpException();
    }

    return $this->redirectToDestinationOrRoute('dungeoncrawler_content.storyline_management');
  }

  /**
   * Unarchive an owner-bound storyline draft.
   */
  public function unarchiveDraft(string $draft_id): RedirectResponse {
    try {
      $result = $this->drafts->unarchiveDraft($draft_id);
      $title = (string) ($result['draft']['payload']['title'] ?? $draft_id);
      if ($result['status'] === 'existing_draft') {
        $this->messenger()->addStatus($this->t('Opened the draft already in progress. The other draft remains archived.'));
        return $this->redirect('dungeoncrawler_content.gm_storyline_builder', [], [
          'query' => ['draft_id' => (string) $result['draft']['draft_id']],
        ]);
      }
      elseif ($result['status'] === 'not_archived') {
        $this->messenger()->addStatus($this->t('Draft %title is not archived.', ['%title' => $title]));
      }
      else {
        $this->messenger()->addStatus($this->t('Draft %title restored to active drafts.', ['%title' => $title]));
      }
    }
    catch (\OutOfBoundsException) {
      throw new NotFoundHttpException();
    }
    catch (\UnexpectedValueException) {
      throw new AccessDeniedHttpException();
    }
    return $this->redirectToDestinationOrRoute('dungeoncrawler_content.storylines_archived');
  }

  /**
   * Permanently delete an owner-bound storyline draft from a page action.
   */
  public function deleteDraftPage(string $draft_id): RedirectResponse {
    $this->assertCanDeleteArchived();
    try {
      $draft = $this->drafts->getDraft($draft_id);
      if ((string) ($draft['status'] ?? '') !== 'archived') {
        throw new AccessDeniedHttpException('Only archived drafts can be permanently deleted.');
      }
      $result = $this->drafts->deleteDraft($draft_id);
      $title = (string) ($result['title'] ?? $draft_id);
      $this->messenger()->addStatus($this->t('Draft %title has been permanently deleted.', ['%title' => $title]));
    }
    catch (\OutOfBoundsException) {
      throw new NotFoundHttpException();
    }
    catch (\UnexpectedValueException) {
      throw new AccessDeniedHttpException();
    }

    return $this->redirectToDestinationOrRoute('dungeoncrawler_content.storylines_archived');
  }

  /**
   * Permanently deletes every archived storyline and archived draft.
   */
  public function deleteAllArchivedStorylines(): RedirectResponse {
    $this->assertCanDeleteArchived();

    $deleted_templates = 0;
    foreach ($this->storylineManager->listArchivedTemplates() as $template) {
      $template_id = trim((string) ($template['template_id'] ?? ''));
      if ($template_id === '') {
        continue;
      }
      if (!$this->storylineManager->deleteTemplate($template_id)) {
        throw new \RuntimeException('storyline_archived_template_delete_failed:' . $template_id);
      }
      $deleted_templates++;
    }

    $deleted_drafts = 0;
    foreach ($this->drafts->listArchivedDrafts(TRUE) as $draft) {
      $draft_id = (string) ($draft['draft_id'] ?? '');
      if ($draft_id === '') {
        continue;
      }
      $this->drafts->deleteDraft($draft_id);
      $deleted_drafts++;
    }

    if ($deleted_templates === 0 && $deleted_drafts === 0) {
      $this->messenger()->addStatus($this->t('No archived storylines or drafts to delete.'));
    }
    else {
      $this->messenger()->addStatus($this->t('Permanently deleted @templates archived storyline(s) and @drafts archived draft(s).', [
        '@templates' => $deleted_templates,
        '@drafts' => $deleted_drafts,
      ]));
    }

    return $this->redirectToDestinationOrRoute('dungeoncrawler_content.storylines_archived');
  }

  /**
   * Only content administrators may permanently delete archived content.
   */
  private function assertCanDeleteArchived(): void {
    if ((int) $this->currentUser()->id() <= 0
      || !$this->currentUser()->hasPermission('administer dungeoncrawler content')) {
      throw new AccessDeniedHttpException('Only administrators can permanently delete archived storylines.');
    }
  }

  /**
   * Enforces ownership or administrative permission for template lifecycle actions.
   */
  private function assertCanManageTemplate(array $template): void {
    $uid = (int) $this->currentUser()->id();
    $can_admin = $this->currentUser()->hasPermission('administer dungeoncrawler content')
      || $this->currentUser()->hasPermission('publish canonical dungeoncrawler storylines');
    if (!$can_admin && !$this->isTemplateAuthoredByCurrentUser($template, $uid)) {
      throw new AccessDeniedHttpException();
    }
  }

  /**
   * Redirects to a valid local destination query parameter or fallback route.
   */
  private function redirectToDestinationOrRoute(string $route_name): RedirectResponse {
    $destination = trim((string) \Drupal::request()->query->get('destination', ''));
    if ($destination !== '' && str_starts_with($destination, '/')) {
      return new RedirectResponse(Url::fromUserInput($destination)->toString());
    }
    return new RedirectResponse(Url::fromRoute($route_name)->toString());
  }

  /**
   * Determine authorship bucket for canonical templates.
   */
  private function isTemplateAuthoredByCurrentUser(array $template, int $uid): bool {
    if ($uid <= 0) {
      return FALSE;
    }

    $template_data = is_array($template['template_data'] ?? NULL) ? $template['template_data'] : [];
    $metadata = is_array($template_data['metadata'] ?? NULL) ? $template_data['metadata'] : [];
    $author_uid_candidates = [
      $metadata['authorship']['author_uid'] ?? NULL,
      $metadata['author_uid'] ?? NULL,
      $metadata['created_by_uid'] ?? NULL,
      $metadata['authored_by_uid'] ?? NULL,
      $template_data['author_uid'] ?? NULL,
    ];
    foreach ($author_uid_candidates as $candidate) {
      if ($candidate !== NULL && (int) $candidate === $uid) {
        return TRUE;
      }
    }

    // Runtime-generated canonical templates are authored in-system by the
    // current user flow when explicit author metadata is absent.
    return strtolower(trim((string) ($template['source'] ?? ''))) === 'runtime_generated';
  }

  /**
   * Count unique actors and districts represented by a storyline payload.
   */
  private function storylineCardCounts(array $payload): array {
    $actors = [];
    $districts = [];

    foreach ((array) ($payload['contacts'] ?? []) as $contact) {
      if (!is_array($contact)) {
        continue;
      }
      $entity_type = strtolower(trim((string) ($contact['entity_type'] ?? '')));
      if (!in_array($entity_type, ['campaign_npc', 'npc_template', 'npc'], TRUE)) {
        continue;
      }
      $id = trim((string) (
        $contact['entity_id']
        ?? $contact['canonical_actor_id']
        ?? $contact['actor_id']
        ?? ''
      ));
      if ($id !== '') {
        $actors[$id] = TRUE;
      }
    }

    $objects = is_array($payload['objects'] ?? NULL) ? $payload['objects'] : [];
    $actor_rows = is_array($objects['actors']['generation_specs'] ?? NULL)
      ? $objects['actors']['generation_specs']
      : (is_array($objects['actors'] ?? NULL) ? $objects['actors'] : []);
    foreach ($actor_rows as $key => $row) {
      $id = is_array($row)
        ? trim((string) ($row['entity_ref'] ?? $row['actor_id'] ?? $row['canonical_actor_id'] ?? $key))
        : trim((string) $row);
      if ($id !== '' && !is_int($key)) {
        $actors[$id] = TRUE;
      }
      elseif ($id !== '') {
        $actors[$id] = TRUE;
      }
    }

    $district_rows = is_array($objects['dungeons']['generation_specs'] ?? NULL)
      ? $objects['dungeons']['generation_specs']
      : (is_array($objects['dungeons'] ?? NULL) ? $objects['dungeons'] : []);
    foreach ($district_rows as $key => $row) {
      $id = is_array($row)
        ? trim((string) ($row['dungeon_id'] ?? $row['district_id'] ?? $key))
        : trim((string) $row);
      if ($id !== '') {
        $districts[$id] = TRUE;
      }
    }

    $walk_references = function (mixed $node) use (&$walk_references, &$actors, &$districts): void {
      if (!is_array($node)) {
        return;
      }
      $asset_type = strtolower(trim((string) ($node['asset_type'] ?? '')));
      $asset_id = trim((string) ($node['asset_id'] ?? ''));
      if ($asset_id !== '' && in_array($asset_type, ['campaign_npc', 'npc_template', 'npc', 'actor'], TRUE)) {
        $actors[$asset_id] = TRUE;
      }
      if ($asset_id !== '' && in_array($asset_type, ['dungeon', 'district'], TRUE)) {
        $districts[$asset_id] = TRUE;
      }
      foreach ($node as $child) {
        $walk_references($child);
      }
    };
    $walk_references($payload['asset_references'] ?? []);

    return [
      'actor_count' => count($actors),
      'district_count' => count($districts),
    ];
  }

  /**
   * Split draft completion into narrative and structure/object dimensions.
   */
  private function completenessFromDraftStatus(array $status): array {
    $stages = [];
    foreach ((array) ($status['stages'] ?? []) as $stage) {
      $index = isset($stage['stage']) ? (int) $stage['stage'] : 0;
      if ($index > 0) {
        $stages[$index] = (int) ($stage['completion_percent'] ?? 0);
      }
    }

    $narrative = $this->averagePercent([$stages[1] ?? 0, $stages[2] ?? 0]);
    $structure_object = $this->averagePercent([$stages[3] ?? 0, $stages[4] ?? 0, $stages[5] ?? 0, $stages[6] ?? 0]);

    return [
      'narrative' => $narrative,
      'structure_object' => $structure_object,
      'overall' => (int) ($status['completion_percent'] ?? 0),
    ];
  }

  /**
   * Rounded percent average from one or more already-normalized values.
   *
   * @param int[] $values
   */
  private function averagePercent(array $values): int {
    if ($values === []) {
      return 0;
    }
    return (int) round(array_sum($values) / count($values));
  }

  /**
   * Create a campaign storyline from a canonical template.
   */
  public function createFromTemplate(int $campaign_id, string $template_id): RedirectResponse {
    $campaign = $this->loadOwnedCampaign($campaign_id);
    if ($campaign === NULL) {
      throw new AccessDeniedHttpException();
    }

    $this->messenger()->addStatus($this->t('Review the attachment plan before adding %template to %campaign.', [
      '%template' => $template_id,
      '%campaign' => (string) $campaign->name,
    ]));
    return new RedirectResponse(Url::fromRoute('dungeoncrawler_content.campaign_tavernentrance', [
      'campaign_id' => $campaign_id,
    ], [
      'query' => [
        'open_settings' => 'storylines',
        'storyline_template_id' => $template_id,
      ],
    ])->toString());
  }

  /**
   * Set selected storyline active and primary for a campaign.
   */
  public function activateStoryline(int $campaign_id, string $storyline_id): RedirectResponse {
    $campaign = $this->loadOwnedCampaign($campaign_id);
    if ($campaign === NULL) {
      throw new AccessDeniedHttpException();
    }

    try {
      $storyline = $this->storylineManager->activateCampaignStoryline($campaign_id, $storyline_id, TRUE);
      if ($storyline === NULL) {
        throw new NotFoundHttpException();
      }
      $this->messenger()->addStatus($this->t('Storyline %storyline is now active for %campaign.', [
        '%storyline' => (string) ($storyline['name'] ?? $storyline_id),
        '%campaign' => (string) $campaign->name,
      ]));
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Unable to activate storyline %storyline: %error', [
        '%storyline' => $storyline_id,
        '%error' => $e->getMessage(),
      ]));
    }

    return $this->redirectToDestinationOrManagement($campaign_id);
  }

  /**
   * Load campaign owned by current user.
   */
  private function loadOwnedCampaign(int $campaign_id): ?object {
    $campaign = $this->database->select('dc_campaigns', 'c')
      ->fields('c', ['id', 'name', 'uid'])
      ->condition('id', $campaign_id)
      ->execute()
      ->fetchObject();

    if (!$campaign) {
      return NULL;
    }

    if (!\Drupal::service('dungeoncrawler_content.campaign_membership')->isMember((int) $campaign->id, (int) $this->currentUser()->id())) {
      return NULL;
    }

    return $campaign;
  }

  /**
   * Redirect to provided destination or selected campaign management page.
   */
  private function redirectToDestinationOrManagement(int $campaign_id): RedirectResponse {
    $destination = trim((string) \Drupal::request()->query->get('destination', ''));
    if ($destination !== '' && str_starts_with($destination, '/')) {
      return new RedirectResponse($destination);
    }

    $url = Url::fromRoute('dungeoncrawler_content.storyline_management')
      ->toString();
    return new RedirectResponse($url);
  }

}
