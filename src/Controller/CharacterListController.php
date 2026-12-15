<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Controller for the /characters page — lists all characters for the user.
 */
class CharacterListController extends ControllerBase {

  protected CharacterRepository $characterRepository;
  protected Connection $database;
  protected GeneratedImageRepository $imageRepository;

  public function __construct(CharacterRepository $character_repository, Connection $database, GeneratedImageRepository $image_repository) {
    $this->characterRepository = $character_repository;
    $this->database = $database;
    $this->imageRepository = $image_repository;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('dungeoncrawler_content.character_repository'),
      $container->get('database'),
      $container->get('dungeoncrawler_content.generated_image_repository'),
    );
  }

  /**
   * Renders the character list page.
   */
  public function listCharacters(?int $campaign_id = NULL) {
    $campaign_name = NULL;
    if ($campaign_id !== NULL) {
      $campaign = $this->database->select('dc_campaigns', 'c')
        ->fields('c', ['id', 'name', 'uid'])
        ->condition('id', $campaign_id)
        ->execute()
        ->fetchObject();

      if (!$campaign || !\Drupal::service('dungeoncrawler_content.campaign_membership')->isMember((int) $campaign->id, (int) $this->currentUser()->id())) {
        throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException();
      }

      $campaign_name = $campaign->name;
    }

    // Campaign selection should operate on canonical library characters.
    $characters = $this->characterRepository->getUserCharacters(NULL, $campaign_id !== NULL ? 0 : NULL);

    $character_cards = [];
    foreach ($characters as $record) {
      $data = $this->characterRepository->getCharacterData($record);
      $char = $data['character'] ?? [];
      $hot = $this->characterRepository->resolveHotColumnsForRecord($record, $data);

      $view_url = Url::fromRoute('dungeoncrawler_content.character_view', ['character_id' => $record->id]);
      if ($campaign_id !== NULL) {
        $view_url->setOption('query', ['campaign_id' => $campaign_id]);
      }

      $select_url = NULL;
      $continue_url = NULL;
      $archive_url = NULL;
      $status = (int) $record->status;
      $step = (int) ($char['step'] ?? 8);

      // Campaign selection only allows completed characters.
      if ($campaign_id !== NULL && $status === 1 && $step >= 8) {
        $select_url = Url::fromRoute('dungeoncrawler_content.campaign_select_character', [
          'campaign_id' => $campaign_id,
          'character_id' => $record->id,
        ])->toString();
      }
      // Incomplete characters can continue creation.
      elseif ($status === 0 || $step < 8) {
        $continue_query = [
          'character_id' => (int) $record->id,
          'step' => $step,
        ];
        if ((int) ($record->campaign_id ?? 0) > 0) {
          $continue_query['campaign_id'] = (int) $record->campaign_id;
        }
        $continue_url = Url::fromRoute('dungeoncrawler_content.character_setup', [], [
          'query' => $continue_query,
        ])->toString();
      }

      // Non-archived characters can be archived from the roster.
      if ($status !== 2) {
        $destination = $campaign_id !== NULL
          ? Url::fromRoute('dungeoncrawler_content.characters', [
            'campaign_id' => $campaign_id,
          ])->toString()
          : Url::fromRoute('dungeoncrawler_content.characters_roster')->toString();
        $archive_url = Url::fromRoute('dungeoncrawler_content.character_archive', [
          'character_id' => (int) $record->id,
        ], [
          'query' => ['destination' => $destination],
        ])->toString();
      }

      $portrait_url = $this->resolveCharacterCardPortraitUrl($record);

      $subtitle_parts = [];
      $level = (int) ($record->level ?? 0);
      if ($level > 0) {
        $subtitle_parts[] = 'Level ' . $level;
      }
      if (!empty($record->ancestry)) {
        $subtitle_parts[] = $this->formatCharacterCardLabel((string) $record->ancestry);
      }
      if (!empty($record->class)) {
        $subtitle_parts[] = $this->formatCharacterCardLabel((string) $record->class);
      }
      $subtitle = implode(' • ', $subtitle_parts);
      if ($subtitle === '') {
        $subtitle = $step < 8
          ? 'Draft character • Step ' . $step . ' of 8'
          : 'Character record';
      }

      $meta_bits = [];
      if (!empty($char['personality']['alignment'])) {
        $meta_bits[] = (string) $char['personality']['alignment'];
      }
      $meta_bits[] = 'Created ' . date('M j, Y', (int) $record->created);

      $primary_action_label = 'Open Character Sheet';
      if ($campaign_id !== NULL) {
        if ($select_url) {
          $primary_action_label = 'Select for Campaign';
        }
        elseif ($continue_url) {
          $primary_action_label = 'Complete Creation (Step ' . $step . '/8)';
        }
        else {
          $primary_action_label = 'Not Available';
        }
      }
      elseif ($continue_url) {
        $primary_action_label = 'Continue Creation (Step ' . $step . '/8)';
      }

      $character_cards[] = [
        'id' => $record->id,
        'uuid' => $record->uuid,
        'name' => $record->name,
        'level' => $record->level,
        'ancestry' => $record->ancestry,
        'class' => $record->class,
        'subtitle' => $subtitle,
        'hp_current' => $hot['hp_current'],
        'hp_max' => $hot['hp_max'],
        'ac' => $hot['armor_class'],
        'status' => $this->getCharacterStatusClass($record, $char),
        'portrait' => $portrait_url,
        'heritage' => $char['ancestry']['heritage'] ?? '',
        'alignment' => $char['personality']['alignment'] ?? '',
        'meta_bits' => $meta_bits,
        'url' => $view_url->toString(),
        'select_url' => $select_url,
        'step' => $step,
        'continue_url' => $continue_url,
        'archive_url' => $archive_url,
        'created' => date('M j, Y', $record->created),
        'primary_action_label' => $primary_action_label,
      ];
    }

    $create_url = Url::fromRoute('dungeoncrawler_content.character_setup');
    if ($campaign_id !== NULL) {
      $create_url->setOption('query', ['campaign_id' => $campaign_id]);
    }

    $build = [
      '#theme' => 'character_list',
      '#characters' => $character_cards,
      '#create_url' => $create_url->toString(),
      '#archived_url' => $campaign_id === NULL
        ? Url::fromRoute('dungeoncrawler_content.characters_archived')->toString()
        : NULL,
      '#campaigns_url' => Url::fromRoute('dungeoncrawler_content.campaigns')->toString(),
      '#campaign_id' => $campaign_id,
      '#campaign_name' => $campaign_name,
      '#attached' => [
        'library' => ['dungeoncrawler_content/character-sheet'],
      ],
      '#cache' => [
        'contexts' => ['user', 'url.path'],
        'tags' => ['dc_campaign_characters', 'dc_generated_images', 'dc_generated_image_links'],
        'max-age' => 0,
      ],
    ];

    return $build;
  }

  /**
   * Lists archived characters with unarchive and delete actions.
   */
  public function listArchivedCharacters() {
    $uid = (int) $this->currentUser()->id();
    $records = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('uid', $uid)
      ->condition('status', 2)
      ->condition('lifecycle_state', 'canonical_template', '<>')
      ->orderBy('changed', 'DESC')
      ->execute()
      ->fetchAll();

    $archived_destination = Url::fromRoute('dungeoncrawler_content.characters_archived')->toString();
    $character_cards = [];

    foreach ($records as $record) {
      $character_data = json_decode((string) ($record->character_data ?? '{}'), TRUE);
      if (!is_array($character_data)) {
        $character_data = [];
      }

      $portraits = $this->imageRepository->loadImagesForObject(
        'dc_campaign_characters',
        (string) $record->id,
        NULL,
        'portrait',
        'original'
      );
      $portrait_url = !empty($portraits)
        ? $this->imageRepository->resolveClientUrl($portraits[0])
        : NULL;

      $archived_at = '';
      if (!empty($character_data['_archive_meta']['archived_at'])) {
        $archived_at = date('M j, Y', (int) $character_data['_archive_meta']['archived_at']);
      }

      $character_cards[] = [
        'id' => (int) $record->id,
        'name' => (string) $record->name,
        'level' => (int) ($record->level ?? 1),
        'ancestry' => (string) ($record->ancestry ?? ''),
        'class' => (string) ($record->class ?? ''),
        'portrait' => $portrait_url,
        'created' => date('M j, Y', (int) $record->created),
        'archived_at' => $archived_at ?: date('M j, Y', (int) $record->changed),
        'unarchive_url' => Url::fromRoute('dungeoncrawler_content.character_unarchive', [
          'character_id' => (int) $record->id,
        ], [
          'query' => ['destination' => $archived_destination],
        ])->toString(),
        'delete_url' => Url::fromRoute('dungeoncrawler_content.character_delete', [
          'character_id' => (int) $record->id,
        ], [
          'query' => ['destination' => $archived_destination],
        ])->toString(),
      ];
    }

    return [
      '#theme' => 'character_archived_list',
      '#characters' => $character_cards,
      '#back_url' => Url::fromRoute('dungeoncrawler_content.characters_roster')->toString(),
      '#attached' => [
        'library' => ['dungeoncrawler_content/character-sheet'],
      ],
      '#cache' => [
        'contexts' => ['user'],
        'tags' => ['dc_campaign_characters'],
        'max-age' => 0,
      ],
    ];
  }

  /**
   * Determine character status class for consistent UI state.
   * 
   * @param object $record
   *   Character database record.
   * @param array $char
   *   Decoded character_data JSON.
   * 
   * @return string
   *   Status class: 'active', 'incomplete', or 'archived'.
   */
  private function getCharacterStatusClass(object $record, array $char): string {
    $status = (int) $record->status;
    $step = (int) ($char['step'] ?? 8);
    
    // Status values:
    // 0 = incomplete/draft
    // 1 = complete/active
    // 2 = archived
    if ($status === 2) {
      return 'archived';
    }
    elseif ($status === 1 && $step >= 8) {
      return 'active';
    }
    else {
      return 'incomplete';
    }
  }

  /**
   * Formats stored ancestry/class labels for roster-card display.
   */
  private function formatCharacterCardLabel(string $value): string {
    $normalized = trim(str_replace(['_', '-'], ' ', strtolower($value)));
    return $normalized === '' ? '' : ucwords($normalized);
  }

  /**
   * Resolve portrait URL for character cards from authoritative stored fields.
   */
  private function resolveCharacterCardPortraitUrl(object $record): ?string {
    $record_id = (int) ($record->id ?? 0);
    if ($record_id > 0) {
      $campaign_id = (int) ($record->campaign_id ?? 0);
      if ($campaign_id > 0) {
        $campaign_rows = $this->imageRepository->loadImagesForObject(
          'dc_campaign_characters',
          (string) $record_id,
          $campaign_id,
          'portrait',
          'original'
        );
        if (!empty($campaign_rows)) {
          $resolved = $this->imageRepository->resolveClientUrl($campaign_rows[0]);
          if (is_string($resolved) && $resolved !== '') {
            return $resolved;
          }
        }
      }

      $rows = $this->imageRepository->loadImagesForObject(
        'dc_campaign_characters',
        (string) $record_id,
        NULL,
        'portrait',
        'original'
      );
      if (!empty($rows)) {
        $resolved = $this->imageRepository->resolveClientUrl($rows[0]);
        if (is_string($resolved) && $resolved !== '') {
          return $resolved;
        }
      }
    }

    $direct_portrait = trim((string) ($record->portrait ?? ''));
    if ($direct_portrait !== '') {
      return $direct_portrait;
    }

    $character_data = json_decode((string) ($record->character_data ?? '{}'), TRUE);
    if (is_array($character_data)) {
      $inline_portrait = trim((string) ($character_data['portrait_url'] ?? $character_data['portrait'] ?? ''));
      if ($inline_portrait !== '') {
        return $inline_portrait;
      }
      $basic_info = is_array($character_data['basicInfo'] ?? NULL) ? $character_data['basicInfo'] : [];
      $basic_info_portrait = trim((string) ($basic_info['portrait_url'] ?? $basic_info['portrait'] ?? ''));
      if ($basic_info_portrait !== '') {
        return $basic_info_portrait;
      }
    }

    $source_character_id = (int) ($record->source_character_id ?? 0);
    if ($source_character_id > 0 && $source_character_id !== $record_id) {
      $source_row = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['portrait'])
        ->condition('id', $source_character_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      $source_portrait = trim((string) ($source_row['portrait'] ?? ''));
      if ($source_portrait !== '') {
        return $source_portrait;
      }
    }

    return NULL;
  }

}
