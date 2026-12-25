<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Completes canonical character data with deterministic runtime defaults.
 */
final class CharacterCompletionService {

  public function __construct(
    private readonly CharacterCanonicalizer $canonicalizer,
    private readonly CharacterQuickPlayBuilder $quickPlayBuilder,
  ) {}

  public function completeCharacterData(array $character_data, array $context = []): array {
    $canonical = $this->canonicalizer->canonicalizeCharacterData($character_data);
    $canonical['name'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['name'] ?? '',
      $context['name'] ?? '',
      'Unnamed Character',
    ], 'Unnamed Character');

    $resolved_ancestry = $this->canonicalizer->firstNonEmptyString([
      $canonical['ancestry'] ?? '',
      $context['ancestry'] ?? '',
      'Human',
    ], 'Human');
    $canonical['ancestry'] = CharacterRulesUtility::resolveAncestryCanonicalName($resolved_ancestry) ?: $resolved_ancestry;

    $class_id = strtolower($this->canonicalizer->firstNonEmptyString([
      $canonical['class'] ?? '',
      $context['class'] ?? '',
      'npc',
    ], 'npc'));
    $canonical['class'] = $class_id;

    $is_supported_class = isset(CharacterRulesCatalog::CLASSES[$class_id]);
    $is_npc = $class_id === 'npc' || !$is_supported_class;
    $background_id = $this->canonicalizer->resolveBackgroundMachineId((string) ($canonical['background'] ?? ''));
    $background_name = $background_id !== ''
      ? (string) (CharacterRulesCatalog::BACKGROUNDS[$background_id]['name'] ?? $this->quickPlayBuilder->humanizeIdentifier($background_id))
      : $this->canonicalizer->firstNonEmptyString([
        $canonical['background'] ?? '',
        $is_npc ? 'Resident' : 'Wanderer',
      ], $is_npc ? 'Resident' : 'Wanderer');
    $canonical['background'] = $background_name;

    $stable_index = ((int) sprintf('%u', crc32(strtolower(implode('|', [
      $canonical['name'],
      $canonical['ancestry'],
      $class_id,
      $background_name,
    ]))))) % max(1, count(CharacterRulesCatalog::CLASSES));
    $canonical['alignment'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['alignment'] ?? '',
      'Neutral',
    ], 'Neutral');
    $canonical['roleplay_style'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['roleplay_style'] ?? '',
      'balanced',
    ], 'balanced');
    $canonical['age'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['age'] ?? '',
      $is_npc ? 'adult' : (string) (24 + ($stable_index % 9)),
    ], $is_npc ? 'adult' : (string) (24 + ($stable_index % 9)));
    $canonical['gender'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['gender'] ?? '',
      $this->quickPlayBuilder->selectQuickPlayGenderPresentation($stable_index),
    ], $this->quickPlayBuilder->selectQuickPlayGenderPresentation($stable_index));
    $canonical['appearance'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['appearance'] ?? '',
      $this->canonicalizer->buildCompletionAppearance((string) $canonical['ancestry'], $class_id, $stable_index, $is_npc),
    ]);
    $canonical['personality'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['personality'] ?? '',
      $this->canonicalizer->buildCompletionPersonality($class_id, $is_npc),
    ]);
    $canonical['concept'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['concept'] ?? '',
      $this->canonicalizer->buildCompletionConcept((string) $canonical['ancestry'], $class_id, $is_npc),
    ]);
    $canonical['backstory'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['backstory'] ?? '',
      $this->canonicalizer->buildCompletionBackstory($canonical['name'], $class_id, $background_name, $is_npc),
    ]);
    $canonical['goals'] = CharacterDocumentNormalizer::normalizeActorGoals(
      $canonical['goals'] ?? [],
      (string) ($canonical['motivations'] ?? '')
    );
    $canonical['deity'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['deity'] ?? '',
      !$is_npc ? $this->quickPlayBuilder->selectQuickPlayDeity($class_id, (string) $canonical['alignment']) : 'None',
    ], $is_npc ? 'None' : '');
    $canonical['portrait_generate'] = !empty($canonical['portrait_generate']) ? 1 : 1;
    $canonical['portrait_prompt'] = $this->canonicalizer->firstNonEmptyString([
      $canonical['portrait_prompt'] ?? '',
      sprintf(
        '%s %s, %s background, %s, %s, fantasy portrait, Pathfinder 2E %s',
        (string) $canonical['ancestry'],
        $this->quickPlayBuilder->humanizeIdentifier($class_id),
        $background_name,
        (string) $canonical['appearance'],
        (string) $canonical['personality'],
        $is_npc ? 'NPC' : 'adventurer'
      ),
    ]);

    if ($is_supported_class) {
      $ancestry_machine_id = strtolower(str_replace(' ', '-', (string) $canonical['ancestry']));
      $canonical['heritage'] = $this->canonicalizer->firstNonEmptyString([
        $canonical['heritage'] ?? '',
        $this->quickPlayBuilder->selectQuickPlayHeritage((string) $canonical['ancestry']),
      ]);
      $canonical['class_key_ability'] = $this->canonicalizer->firstNonEmptyString([
        $canonical['class_key_ability'] ?? '',
        $this->quickPlayBuilder->selectQuickPlayClassKeyAbility($class_id),
      ]);
      $canonical['class_skill_choice'] = $this->canonicalizer->firstNonEmptyString([
        $canonical['class_skill_choice'] ?? '',
        $this->quickPlayBuilder->selectQuickPlayClassSkill(
          $class_id,
          (string) $canonical['class_key_ability']
        ),
      ]);
      $stored_proficiencies = is_array($canonical['class_proficiencies'] ?? NULL)
        ? $canonical['class_proficiencies']
        : [];
      $canonical['class_proficiencies'] = CharacterRulesCatalog::mergeInitialClassProficiencies(
        $class_id,
        $stored_proficiencies
      );
      $canonical['subclass'] = $this->canonicalizer->firstNonEmptyString([
        $canonical['subclass'] ?? '',
        $this->quickPlayBuilder->selectQuickPlaySubclass($class_id),
      ]);
      if ($class_id === 'wizard') {
        $canonical['arcane_thesis'] = $this->canonicalizer->firstNonEmptyString([
          $canonical['arcane_thesis'] ?? '',
          $this->quickPlayBuilder->selectQuickPlayArcaneThesis(),
        ]);
      }
      $canonical['general_feat'] = $this->canonicalizer->firstNonEmptyString([
        $canonical['general_feat'] ?? '',
        $this->quickPlayBuilder->selectQuickPlayGeneralFeat($class_id),
      ]);
      $canonical['class_feat'] = $this->canonicalizer->firstNonEmptyString([
        $canonical['class_feat'] ?? '',
        $this->quickPlayBuilder->selectQuickPlayClassFeat($class_id),
      ]);

      if (!is_array($canonical['ancestry_boosts'] ?? NULL) || $canonical['ancestry_boosts'] === []) {
        $canonical['ancestry_boosts'] = $this->quickPlayBuilder->selectQuickPlayAncestryBoosts($ancestry_machine_id, (string) $canonical['heritage'], $class_id);
      }
      if (!is_array($canonical['background_boosts'] ?? NULL) || $canonical['background_boosts'] === []) {
        $canonical['background_boosts'] = $background_id !== ''
          ? $this->quickPlayBuilder->selectQuickPlayBackgroundBoosts($background_id, $class_id)
          : [];
      }
      if (!is_array($canonical['free_boosts'] ?? NULL) || $canonical['free_boosts'] === []) {
        $canonical['free_boosts'] = $this->quickPlayBuilder->selectQuickPlayFreeBoosts($class_id, (string) $canonical['class_key_ability']);
      }

      $ability_tracker = new AbilityScoreTracker();
      $ability_calculation = $ability_tracker->calculateAbilityScores([
        'ancestry' => $ancestry_machine_id,
        'heritage' => (string) $canonical['heritage'],
        'ancestry_boosts' => is_array($canonical['ancestry_boosts'] ?? NULL) ? $canonical['ancestry_boosts'] : [],
        'background' => $background_id,
        'background_boosts' => is_array($canonical['background_boosts'] ?? NULL) ? $canonical['background_boosts'] : [],
        'class' => $class_id,
        'class_key_ability' => (string) $canonical['class_key_ability'],
        'free_boosts' => is_array($canonical['free_boosts'] ?? NULL) ? $canonical['free_boosts'] : [],
      ]);

      if (!is_array($canonical['trained_skills'] ?? NULL) || $canonical['trained_skills'] === []) {
        $canonical['trained_skills'] = $this->quickPlayBuilder->selectQuickPlaySkills(
          $class_id,
          $background_id,
          (array) ($ability_calculation['modifiers'] ?? [])
        );
      }

      $background_data = CharacterRulesCatalog::BACKGROUNDS[$background_id] ?? [];
      $canonical['background_skill_training'] = $this->canonicalizer->firstNonEmptyString([
        $canonical['background_skill_training'] ?? '',
        (string) ($background_data['skill'] ?? ''),
      ]);
      $canonical['background_lore_skill'] = $this->canonicalizer->firstNonEmptyString([
        $canonical['background_lore_skill'] ?? '',
        (string) ($background_data['lore'] ?? ''),
      ]);
      $canonical['background_skill_feat'] = $this->canonicalizer->firstNonEmptyString([
        $canonical['background_skill_feat'] ?? '',
        (string) ($background_data['feat'] ?? ''),
      ]);

      if (empty($canonical['inventory']['carried'])) {
        $equipment_data = EquipmentCatalogService::buildQuickPlayEquipmentData(
          $class_id,
          (int) (($ability_calculation['scores']['strength'] ?? $canonical['abilities']['str'] ?? 10))
        );
        $canonical['inventory'] = $equipment_data['inventory'];
        $canonical['gm_equipment_ids'] = $equipment_data['ids'];
        $canonical['gold'] = (float) $equipment_data['gold'];
      }

      if (SpellCatalogService::resolveClassTradition($class_id, $canonical) !== NULL && empty($canonical['spells'])) {
        $spell_data = $this->quickPlayBuilder->buildQuickPlaySpellData($class_id, (string) ($canonical['subclass'] ?? ''));
        $canonical['spells'] = $spell_data['spells'];
      }

      if (!is_array($canonical['feat_selections'] ?? NULL)) {
        $canonical['feat_selections'] = [];
      }
      if (!is_array($canonical['feats'] ?? NULL) || $canonical['feats'] === []) {
        $canonical['feats'] = $this->quickPlayBuilder->buildQuickPlayFeatList(
          $class_id,
          (string) $canonical['class_feat'],
          (string) $canonical['general_feat'],
          (string) ($background_data['feat'] ?? '')
        );
      }
    }
    else {
      $canonical['general_feat'] = $this->canonicalizer->firstNonEmptyString([
        $canonical['general_feat'] ?? '',
        'N/A',
      ], 'N/A');
      if (empty($canonical['inventory']['carried'])) {
        $canonical['inventory'] = [
          'worn' => ['weapons' => [], 'accessories' => []],
          'carried' => [
            [
              'id' => 'personal-effects',
              'name' => 'Personal Effects',
              'type' => 'misc',
              'quantity' => 1,
            ],
          ],
          'currency' => ['cp' => 0, 'sp' => 0, 'gp' => 0, 'pp' => 0],
          'totalBulk' => 0,
          'encumbrance' => 'unencumbered',
        ];
      }
      if (!is_array($canonical['feats'] ?? NULL) || $canonical['feats'] === []) {
        $canonical['feats'] = [
          [
            'id' => 'na',
            'name' => 'N/A',
            'source' => 'character-backfill',
          ],
        ];
      }
    }

    $wizard = is_array($canonical['wizard'] ?? NULL) ? $canonical['wizard'] : [];
    $wizard['step'] = max(1, (int) ($wizard['step'] ?? $canonical['step'] ?? 8));
    $wizard['name'] = $canonical['name'];
    $wizard['concept'] = $canonical['concept'];
    $wizard['level'] = (int) ($canonical['level'] ?? 1);
    $wizard['experience_points'] = (int) ($canonical['experience_points'] ?? 0);
    $wizard['ancestry'] = strtolower(str_replace(' ', '-', (string) $canonical['ancestry']));
    $wizard['heritage'] = (string) ($canonical['heritage'] ?? '');
    $wizard['background'] = $background_id !== '' ? $background_id : strtolower(str_replace(' ', '-', $background_name));
    $wizard['class'] = $class_id;
    $wizard['class_key_ability'] = (string) ($canonical['class_key_ability'] ?? '');
    $wizard['class_skill_choice'] = (string) ($canonical['class_skill_choice'] ?? '');
    $wizard['class_feat'] = (string) ($canonical['class_feat'] ?? '');
    $wizard['subclass'] = (string) ($canonical['subclass'] ?? '');
    $wizard['cantrips'] = SpellCatalogService::getSelectedCantripIds($canonical);
    $wizard['spells_first'] = SpellCatalogService::getSelectedFirstLevelSpellIds($canonical);
    $wizard['free_boosts'] = is_array($canonical['free_boosts'] ?? NULL) ? $canonical['free_boosts'] : [];
    $wizard['trained_skills'] = is_array($canonical['trained_skills'] ?? NULL) ? $canonical['trained_skills'] : [];
    $wizard['alignment'] = $this->quickPlayBuilder->normalizeAlignmentCode((string) $canonical['alignment']);
    $wizard['deity'] = (string) ($canonical['deity'] ?? '');
    $wizard['general_feat'] = (string) ($canonical['general_feat'] ?? '');
    $wizard['age'] = (string) ($canonical['age'] ?? '');
    $wizard['gender'] = (string) ($canonical['gender'] ?? '');
    $wizard['appearance'] = (string) ($canonical['appearance'] ?? '');
    $wizard['personality'] = (string) ($canonical['personality'] ?? '');
    $wizard['goals'] = is_array($canonical['goals'] ?? NULL) ? $canonical['goals'] : [];
    $wizard['motivations'] = (string) ($canonical['motivations'] ?? '');
    $wizard['roleplay_style'] = (string) ($canonical['roleplay_style'] ?? 'balanced');
    $wizard['backstory'] = (string) ($canonical['backstory'] ?? '');
    $wizard['portrait_generate'] = !empty($canonical['portrait_generate']) ? 1 : 0;
    $wizard['portrait_prompt'] = (string) ($canonical['portrait_prompt'] ?? '');
    $wizard['gold'] = (float) ($canonical['gold'] ?? 0);
    $wizard['hero_points'] = (int) ($canonical['hero_points'] ?? 1);
    $wizard['gm_equipment_ids'] = is_array($canonical['gm_equipment_ids'] ?? NULL) ? $canonical['gm_equipment_ids'] : [];
    $wizard['gm_chat'] = is_array($wizard['gm_chat'] ?? NULL) ? $wizard['gm_chat'] : ['messages' => []];
    if (!empty($canonical['arcane_thesis'])) {
      $wizard['arcane_thesis'] = (string) $canonical['arcane_thesis'];
    }
    $canonical['wizard'] = $wizard;
    $canonical['step'] = max(1, (int) ($canonical['step'] ?? $wizard['step'] ?? 8));
    if (!$canonical['wizard_complete'] && $canonical['step'] >= 8) {
      $canonical['wizard_complete'] = TRUE;
    }

    return $this->canonicalizer->synchronizeLegacyCharacterMirrors($canonical);
  }
}
