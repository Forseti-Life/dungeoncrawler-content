<?php

namespace Drupal\dungeoncrawler_content\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Utility\Error;
use Drupal\dungeoncrawler_content\Service\StorylineActorSheetService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Creates a planned storyline actor through the native sheet builder.
 */
class StorylineActorCreateForm extends FormBase {

  public function __construct(
    private readonly StorylineAuthoringDraftService $drafts,
    private readonly StorylineActorSheetService $sheets,
  ) {}

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('dungeoncrawler_content.storyline_authoring_drafts'),
      $container->get('dungeoncrawler_content.storyline_actor_sheets'),
    );
  }

  public function getFormId(): string {
    return 'dungeoncrawler_storyline_actor_create_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, string $draft_id = '', string $actor_id = ''): array {
    $draft = $this->drafts->getDraft($draft_id);
    if (!$draft['can_edit']) {
      throw new AccessDeniedHttpException();
    }
    $form_state->set('draft_id', $draft_id);
    $form_state->set('actor_id', $actor_id);
    $form['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Create Actor'),
      '#attributes' => ['class' => ['dc-btn', 'dc-btn-primary']],
    ];
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $draft_id = (string) $form_state->get('draft_id');
    $actor_id = (string) $form_state->get('actor_id');
    try {
      $draft = $this->drafts->getDraft($draft_id);
      if (!$draft['can_edit']) {
        throw new AccessDeniedHttpException();
      }
      $this->sheets->build($draft_id, (int) $draft['revision'], [$actor_id]);
      $this->messenger()->addStatus($this->t('Actor character sheet created.'));
    }
    catch (AccessDeniedHttpException $exception) {
      throw $exception;
    }
    catch (\Throwable $exception) {
      Error::logException(\Drupal::logger('dungeoncrawler_content'), $exception);
      $this->messenger()->addError($this->t('Actor creation failed: @reason', ['@reason' => $exception->getMessage()]));
    }
    $form_state->setRedirect('dungeoncrawler_content.actor_view', ['actor_id' => $actor_id], ['query' => ['draft_id' => $draft_id]]);
  }

}
