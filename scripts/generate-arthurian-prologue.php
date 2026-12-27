<?php

declare(strict_types=1);

/**
 * Generate the Arthurian Book I, Chapters I-III canonical content slice.
 *
 * Dry run:
 *   drush --user=1 ... php:script scripts/generate-arthurian-prologue.php
 *
 * Apply:
 *   APPLY_ARTHURIAN_PROLOGUE=1 drush --user=1 ... php:script \
 *     scripts/generate-arthurian-prologue.php
 */

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Geometry\RoomPortEdgePolicy;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\user\Entity\User;

$apply = getenv('APPLY_ARTHURIAN_PROLOGUE') === '1';
if ($apply) {
  $admin = User::load(1);
  if (!$admin instanceof User) {
    throw new RuntimeException('Arthurian generation apply mode requires user 1.');
  }
  \Drupal::service('account_switcher')->switchTo($admin);
}
if ($apply && !\Drupal::currentUser()->hasPermission(
  'administer dungeoncrawler content'
)) {
  throw new RuntimeException(
    'Arthurian generation apply mode requires administrator permission.'
  );
}

$definitions = \Drupal::service('dungeoncrawler_content.canonical_definitions');
$rooms = \Drupal::service('dungeoncrawler_content.room_editor');
$dungeons = \Drupal::service('dungeoncrawler_content.dungeon_editor');
$storylines = \Drupal::service('dungeoncrawler_content.storyline_manager');
$quest_catalog = \Drupal::service('dungeoncrawler_content.canonical_quest_template');
$quest_templates = \Drupal::service('dungeoncrawler_content.canonical_template_generation');
$uuid = \Drupal::service('uuid');

$actor_rows = [
  ['uther-pendragon', 'Uther Pendragon', 'npc', 'fighter', 15, 'King of England', 'Royal ruler, seasoned commander, and Arthur father.', 'Volatile in anger, commanding in council, and fiercely attached to Igraine.', 'Source-explicit ruler whose desire begins the prologue.'],
  ['duke-cornwall-tintagil', 'Duke of Cornwall / Tintagil', 'npc', 'champion', 14, 'Duke of Cornwall', 'Cornwall lord, Igraine husband, and Uther rival.', 'Defensive strategist and family protector.', 'Source-explicit ruler of Tintagil and Terrabil.'],
  ['igraine', 'Igraine', 'npc', 'bard', 5, 'Queen and noblewoman', 'Wise, fair, politically perceptive, and protective of her household.', 'Composed, candid, and resistant to coercion.', 'Wife of the Duke, later queen to Uther and mother of Arthur.'],
  ['sir-ulfius', 'Sir Ulfius', 'npc', 'fighter', 10, 'Royal counselor', 'Noble knight who seeks Merlin for Uther.', 'Loyal, observant, and practical in a crisis.', 'Bridges the royal camp and Merlin.'],
  ['merlin', 'Merlin', 'npc', 'wizard', 15, 'Magician and prophet', 'Magician, strategist, and broker of Arthur succession.', 'Certain, enigmatic, and willing to work through disguise.', 'Bears Arthur from Tintagil and guides the succession revelation.'],
  ['sir-brastias', 'Sir Brastias', 'npc', 'fighter', 9, 'Royal knight', 'Knight of the duke whose likeness Ulfius assumes; later fights at St. Albans.', 'Steadfast and martial.', 'Source-explicit Chapter II and III continuity.'],
  ['sir-jordanus', 'Sir Jordanus', 'npc', 'fighter', 8, 'Duke knight', 'Knight of the duke whose likeness Merlin assumes.', 'Reserved and disciplined.', 'Source-explicit disguise reference.'],
  ['king-lot-lothian-orkney', 'King Lot', 'npc', 'champion', 12, 'King of Lothian and Orkney', 'Northern royal ally married to Margawse.', 'Ambitious and politically independent.', 'Chapter II marriage record.'],
  ['margawse', 'Margawse', 'npc', 'bard', 4, 'Royal sister', 'Igraine sister and wife of King Lot.', 'Courtly and politically connected.', 'Identified as Gawaine mother.'],
  ['king-nentres-garlot', 'King Nentres', 'npc', 'champion', 12, 'King of Garlot', 'Regional king married to Elaine.', 'Measured and status-conscious.', 'Chapter II marriage record.'],
  ['elaine-of-garlot', 'Elaine of Garlot', 'npc', 'bard', 4, 'Royal sister', 'Igraine sister and wife of King Nentres.', 'Courtly and diplomatic.', 'Chapter II marriage record.'],
  ['morgan-le-fay', 'Morgan le Fay', 'npc', 'witch', 6, 'Royal sister and scholar', 'Igraine third sister, educated in a nunnery in nigromancy, later wife of King Uriens.', 'Curious, disciplined, and occultly gifted.', 'Limited to the source facts from Chapter II.'],
  ['king-uriens-gore', 'King Uriens', 'npc', 'champion', 11, 'King of Gore', 'Regional king and Morgan le Fay husband.', 'Martial and authoritative.', 'Father of Sir Ewaine in the source.'],
  ['arthur', 'Arthur', 'pc', 'fighter', 1, 'Future king and player character', 'Young foster son of Sir Ector and player character for the Arthurian campaign.', 'Direct, earnest, protective of Kay, and not yet aware of kingship.', 'Born at Tintagil, fostered by Ector, draws the sword in Chapter III.'],
  ['sir-ector', 'Sir Ector', 'npc', 'fighter', 11, 'Foster lord', 'Loyal Uther lord with holdings in England and Wales and Arthur foster father.', 'Trustworthy, observant, and exacting in questions of truth.', 'Recognizes Arthur after the sword is drawn.'],
  ['lady-ector', 'Lady Ector', 'npc', 'bard', 4, 'Foster mother', 'Sir Ector wife and Arthur foster mother.', 'Protective and household-centered.', 'Nourishes Arthur as her own child.'],
  ['sir-kay', 'Sir Kay', 'npc', 'fighter', 1, 'Newly knighted foster brother', 'Ector son and Arthur foster brother.', 'Proud, urgent, and honest after being questioned.', 'Forgets his sword before the tournament.'],
  ['archbishop-canterbury', 'Archbishop of Canterbury', 'npc', 'cleric', 14, 'Archbishop', 'Religious authority who summons the realm and guards the succession sign.', 'Measured, pious, and politically careful.', 'Receives Merlin counsel and organizes the London assembly.'],
  ['arthur-christener', 'Holy Man of Arthur Baptism', 'npc', 'cleric', 5, 'Christener', 'Unnamed holy man who christens Arthur under Merlin arrangement.', 'Quiet and faithful.', 'Chapter III birth/handoff support.'],
  ['arthur-royal-counselor', 'Royal Counselor', 'npc', 'bard', 6, 'Royal councilor', 'Reusable Uther privy-council actor archetype.', 'Cautious and politically pragmatic.', 'Group actor for royal counsel.'],
  ['arthur-royal-messenger', 'Royal Messenger', 'npc', 'fighter', 3, 'Royal messenger', 'Reusable Uther messenger archetype.', 'Fast, formal, and disciplined.', 'Carries summonses and ultimata.'],
  ['arthur-cornwall-retainer', 'Cornish Retainer', 'npc', 'fighter', 4, 'Ducal retainer', 'Reusable servant and guard from the duke household.', 'Loyal to Tintagil and Igraine.', 'Group actor for Cornwall travel and castle.'],
  ['arthur-castle-guard', 'Castle Guard', 'npc', 'fighter', 3, 'Castle guard', 'Reusable Tintagil and Terrabil guard archetype.', 'Alert and defensive.', 'Fortification support actor.'],
  ['arthur-siege-soldier', 'Siege Soldier', 'npc', 'fighter', 2, 'Siege soldier', 'Reusable Uther camp soldier and casualty archetype.', 'Enduring and battle-weary.', 'Terrabil siege population.'],
  ['arthur-birth-attendant', 'Royal Birth Attendant', 'npc', 'cleric', 2, 'Birth attendant', 'Reusable lady or knight support actor in Arthur handoff.', 'Discreet and obedient.', 'Birth chamber and postern handoff.'],
  ['arthur-northern-warrior', 'Northern Warrior', 'npc', 'fighter', 4, 'Northern host warrior', 'Reusable St. Albans enemy combatant archetype.', 'Martial and hostile to Uther.', 'Northern host at St. Albans.'],
  ['arthur-sword-guardian', 'Sword Guardian Knight', 'npc', 'fighter', 8, 'Sword guardian', 'One of ten knights of good fame guarding the sword.', 'Steady and honorable.', 'London churchyard guard.'],
  ['arthur-tournament-rider', 'Tournament Rider', 'npc', 'fighter', 4, 'Tournament rider', 'Reusable New Year joust and tournament participant.', 'Competitive and courtly.', 'London tournament population.'],
];

$item_rows = [
  ['uthers-first-summons', 'Uther First Summons', 'quest_item', 0, 'uncommon', 'Royal document commanding the duke and Igraine to attend Uther.', ['document', 'royal']],
  ['uthers-second-summons', 'Uther Second Summons', 'quest_item', 0, 'uncommon', 'Renewed royal command delivered to the duke and refused.', ['document', 'royal']],
  ['uthers-forty-day-warning', 'Uther Forty-Day War Warning', 'quest_item', 0, 'rare', 'Royal ultimatum warning the duke that Uther will come within forty days.', ['document', 'war']],
  ['four-evangelists-oath-book', 'Four Evangelists Oath Book', 'relic', 1, 'rare', 'Gospel object used for Uther sworn undertaking.', ['religious', 'oath']],
  ['uther-duke-likeness-set', 'Uther Duke-Likeness Presentation', 'relic', 1, 'legendary', 'Magic presentation that gives Uther the duke likeness and voice.', ['magical', 'disguise']],
  ['brastias-likeness-set', 'Brastias Likeness Presentation', 'relic', 1, 'rare', 'Magic likeness used by Ulfius in the Tintagil approach.', ['magical', 'disguise']],
  ['jordanus-likeness-set', 'Jordanus Likeness Presentation', 'relic', 1, 'rare', 'Magic likeness used by Merlin in the Tintagil approach.', ['magical', 'disguise']],
  ['merlin-beggar-array', 'Merlin Beggar Array', 'worn_item', 0, 'common', 'Travel garments that let Merlin appear as a beggar.', ['disguise', 'worn']],
  ['royal-messenger-kit', 'Royal Messenger Kit', 'adventuring_gear', 0, 'common', 'Map case, satchel, seal wrap, and travel essentials for royal messengers.', ['travel', 'document']],
  ['ulfius-travel-kit', 'Ulfius Travel Kit', 'adventuring_gear', 0, 'common', 'Saddle, bridle, water, and road essentials used while seeking Merlin.', ['travel', 'knight']],
  ['terrabil-siege-pavilion-set', 'Terrabil Siege Pavilion Set', 'adventuring_gear', 0, 'rare', 'Royal pavilion, council furniture, and sick area furnishings.', ['siege', 'setting_prop']],
  ['tintagil-fortification-stores', 'Tintagil Fortification Stores', 'material', 0, 'common', 'Food, water, shields, arrows, and repair material for Tintagil.', ['siege', 'supply']],
  ['terrabil-fortification-stores', 'Terrabil Fortification Stores', 'material', 0, 'common', 'Food, water, weapons, and repair material for Terrabil.', ['siege', 'supply']],
  ['arthur-cloth-of-gold', 'Arthur Cloth of Gold', 'material', 0, 'rare', 'Cloth of gold wrapping the newborn Arthur for the postern handoff.', ['birth', 'royal']],
  ['arthur-handoff-bundle', 'Arthur Handoff Bundle', 'quest_item', 0, 'legendary', 'Swaddled child, attendant escort, and postern handoff package.', ['birth', 'story']],
  ['arthur-christening-set', 'Arthur Christening Set', 'held_item', 0, 'rare', 'Water vessel and blessing implements used by the holy man.', ['religious', 'ritual']],
  ['ector-nourishment-cradle', 'Ector Nourishment Cradle', 'adventuring_gear', 0, 'common', 'Cradle and infant household support used in Sir Ector estate.', ['household']],
  ['ector-foster-household-set', 'Ector Foster Household Set', 'adventuring_gear', 0, 'common', 'Nursery, clothing, stable, and training props for Arthur and Kay.', ['household', 'training']],
  ['uther-horse-litter', 'Uther Horse Litter', 'vehicle', 0, 'rare', 'Horse-drawn litter carrying the ill king to St. Albans.', ['royal', 'transport']],
  ['st-albans-battle-standards', 'St. Albans Battle Standards', 'held_item', 0, 'rare', 'Royal battle standards for the northern-host field action.', ['battle', 'royal']],
  ['uther-final-succession-declaration', 'Uther Succession Declaration', 'quest_item', 0, 'legendary', 'Uther final blessing naming Arthur as heir.', ['royal', 'succession']],
  ['archbishop-london-summons', 'Archbishop London Summons', 'quest_item', 0, 'rare', 'Call for the lords and gentlemen of arms to gather in London at Christmas.', ['document', 'succession']],
  ['sword-in-the-stone', 'Sword in the Stone', 'artifact', 10, 'legendary', 'Fair sword fixed by its point in a steel anvil and four-square stone, carrying the kingship inscription.', ['sword', 'succession', 'Arthur']],
  ['four-square-marble-stone', 'Four-Square Marble Stone', 'adventuring_gear', 0, 'rare', 'Four-square stone supporting the steel anvil and sword.', ['stone', 'succession']],
  ['steel-anvil', 'Steel Anvil', 'adventuring_gear', 0, 'rare', 'Steel anvil fixed into the four-square stone.', ['stone', 'succession']],
  ['gold-sword-inscription', 'Gold Sword Inscription', 'quest_item', 0, 'legendary', 'Whoso pulleth out this sword of this stone and anvil is rightwise king born of all England.', ['inscription', 'succession']],
  ['sword-stone-tent', 'Sword Stone Tent', 'adventuring_gear', 0, 'common', 'Tent enclosing the guarded stone and sword in the churchyard.', ['setting_prop']],
  ['new-year-tournament-kit', 'New Year Tournament Kit', 'adventuring_gear', 0, 'common', 'Lances, saddles, tournament furnishings, and field support.', ['tournament', 'setting_prop']],
  ['sir-kay-forgotten-sword', 'Sir Kay Forgotten Sword', 'quest_item', 0, 'uncommon', 'Kay sword left behind at Sir Ector lodging.', ['sword', 'quest']],
  ['church-oath-book', 'Church Oath Book', 'held_item', 0, 'rare', 'Book on which Kay swears how he obtained the stone sword.', ['religious', 'oath']],
];

$room_rows = [
  ['arthur-uther-court', 'Uther Royal Court', 'throne_room', 'wooden_floor', 'royal-court', 'Royal hall for Uther summons, the duke and Igraine visit, feast, counsel, and later marriage accord.', 'uthers-first-summons'],
  ['arthur-cornwall-road', 'Cornwall Royal Road', 'crossroads', 'dirt', 'cornwall', 'Guarded road connecting the royal court, Cornwall, Tintagil, Terrabil, and the siege approach.', 'royal-messenger-kit'],
  ['arthur-terrabil-castle', 'Terrabil Castle', 'hall', 'rough_stone', 'terrabil', 'Cornish command keep with walls, posterns, garrison stores, and defensive chambers.', 'terrabil-fortification-stores'],
  ['arthur-terrabil-siege', 'Terrabil Siege Camp', 'marketplace', 'dirt', 'terrabil', 'Uther pavilion camp surrounding Terrabil, including council, sick area, horses, and camp perimeter.', 'terrabil-siege-pavilion-set'],
  ['arthur-tintagil-castle', 'Tintagil Castle', 'hall', 'rough_stone', 'tintagil', 'Fortified refuge for Igraine with inner court, ducal hall, chambers, rampart, and postern.', 'tintagil-fortification-stores'],
  ['arthur-tintagil-birth-postern', 'Tintagil Birth Postern', 'entrance', 'rough_stone', 'tintagil', 'Privy postern where Arthur is delivered to Merlin in a cloth of gold.', 'arthur-handoff-bundle'],
  ['arthur-royal-household', 'Uther and Igraine Royal Household', 'hall', 'wooden_floor', 'royal-household', 'Marriage, queen household, birth, royal council, and Igraine chambers.', 'four-evangelists-oath-book'],
  ['arthur-ector-estate', 'Sir Ector Estate', 'hall', 'wooden_floor', 'ector', 'Foster household with nursery, family quarters, stable, chapel, and Arthur and Kay rooms.', 'ector-foster-household-set'],
  ['arthur-st-albans', 'St. Albans Battle', 'arena', 'grass', 'st-albans', 'Northern-host battlefield where Uther leads from a horse-litter.', 'st-albans-battle-standards'],
  ['arthur-london-royal', 'London Royal Chamber', 'throne_room', 'stone_floor', 'london', 'Uther death chamber, baron gathering, succession declaration, and mourning space.', 'uther-final-succession-declaration'],
  ['arthur-london-church', 'Great Church of London', 'shrine', 'stone_floor', 'london', 'Great London church where the realm prays and the archbishop controls the succession sign.', 'archbishop-london-summons'],
  ['arthur-sword-churchyard', 'Sword Stone Churchyard', 'garden', 'grass', 'london', 'Churchyard tent containing the four-square stone, steel anvil, sword, inscription, and guard position.', 'sword-in-the-stone'],
  ['arthur-new-year-tournament', 'New Year Tournament Field', 'arena', 'grass', 'london', 'Joust and tournament field where Kay discovers his missing sword.', 'new-year-tournament-kit'],
  ['arthur-ector-lodging', 'Sir Ector London Lodging', 'chamber', 'wooden_floor', 'london', 'Ector London lodging; Kay sword remains here while the household attends the tournament.', 'sir-kay-forgotten-sword'],
];

$region_rows = [
  ['uther-court-district', 'Uther Royal Court District', ['arthur-uther-court']],
  ['cornwall-road-district', 'Cornwall Royal Road District', ['arthur-cornwall-road']],
  ['terrabil-district', 'Terrabil District', ['arthur-terrabil-castle', 'arthur-terrabil-siege']],
  ['tintagil-district', 'Tintagil District', ['arthur-tintagil-castle', 'arthur-tintagil-birth-postern']],
  ['royal-household-district', 'Royal Household District', ['arthur-royal-household']],
  ['ector-estate-district', 'Sir Ector Estate District', ['arthur-ector-estate']],
  ['st-albans-district', 'St. Albans District', ['arthur-st-albans']],
  ['london-succession-district', 'London Succession District', ['arthur-london-royal', 'arthur-london-church', 'arthur-sword-churchyard', 'arthur-new-year-tournament', 'arthur-ector-lodging']],
];

$quest_id = 'arthur-missing-sword';
$storyline_id = 'arthurian-book-i-chapters-i-iii';
$dungeon_id = 'arthurian-prologue-i-iii';

$actorCounts = ['planned' => count($actor_rows), 'created' => 0, 'updated' => 0, 'unchanged' => 0];
$itemCounts = ['planned' => count($item_rows), 'created' => 0, 'updated' => 0, 'unchanged' => 0];
$roomCounts = ['planned' => count($room_rows), 'created' => 0, 'updated' => 0, 'published' => 0, 'unchanged' => 0];
$receipts = [];

$summarizeDefinition = static function (array $payload): array {
  $copy = $payload;
  unset($copy['version']);
  return $copy;
};

$saveDefinition = static function (string $family, array $payload) use ($definitions, $apply, $summarizeDefinition): array {
  $id = (string) ($payload[$family === 'actor' ? 'actor_id' : 'item_id'] ?? '');
  $current = $definitions->currentVersion($family, $id);
  if (!$apply) {
    $findings = $definitions->validateDefinition($family, $payload);
    if ($findings !== []) {
      throw new RuntimeException(
        "definition_validation_failed:{$family}:{$id}:" .
        json_encode($findings, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
      );
    }
    return ['id' => $id, 'status' => $current === NULL ? 'would_create' : 'would_reuse'];
  }
  if ($family === 'actor' && $current !== NULL) {
    return ['id' => $id, 'status' => 'unchanged', 'version' => $current];
  }
  if ($current !== NULL) {
    $existing = $definitions->definitionPayload($family, $id);
    $compare_payload = $payload;
    if ($family === 'actor') {
      $compare_payload['version'] = $current;
    }
    if ($summarizeDefinition($existing) == $summarizeDefinition($compare_payload)) {
      return ['id' => $id, 'status' => 'unchanged', 'version' => $current];
    }
    if ($family === 'actor') {
      $payload['version'] = $current;
    }
    $receipt = $definitions->saveDefinition($family, $id, $payload, $current);
    return ['id' => $id, 'status' => 'updated'] + $receipt;
  }
  $receipt = $definitions->saveDefinition($family, NULL, $payload);
  return ['id' => $id, 'status' => 'created'] + $receipt;
};

foreach ($actor_rows as $index => $row) {
  [$id, $name, $actor_type, $class, $level, $role, $description, $personality, $backstory] = $row;
  $max_hp = max(8, 8 + ($level * 4));
  $actor = [
    'actor_id' => $id,
    'version' => '1.0.0',
    'actor_type' => $actor_type,
    'display_name' => $name,
    'source_module' => 'arthurian_prologue',
    'state_data' => [
      'name' => $name,
      'class' => $class,
      'level' => $level,
      'hp_current' => $max_hp,
      'max_hp' => $max_hp,
      'ac' => 10 + max(2, (int) floor($level / 2)),
      'ancestry' => 'human',
      'background' => 'noble',
      'occupation' => $role,
      'role' => $role,
      'alignment' => 'N',
      'size' => 'Medium',
      'speed' => 25,
      'description' => $description,
      'personality' => $personality,
      'backstory' => $backstory,
      'conditions' => [],
      'traits' => ['arthurian', 'book-i'],
      'rarity' => $id === 'arthur' ? 'unique' : 'common',
      'storyline_binding' => [
        'chapter_id' => $id === 'arthur' ? 'arthur-chapter-iii' : '',
        'location_id' => '',
        'knowledge' => 'Source: Malory Le Morte Darthur, Book I, Chapters I-III.',
      ],
    ],
  ];
  $result = $saveDefinition('actor', $actor);
  $actorCounts[$result['status']] = ($actorCounts[$result['status']] ?? 0) + 1;
  $receipts[] = ['family' => 'actor'] + $result;
}

foreach ($item_rows as $row) {
  [$id, $name, $item_type, $level, $rarity, $description, $tags] = $row;
  $item = [
    'schema_version' => '1.0.0',
    'item_id' => $id,
    'content_id' => $id,
    'name' => $name,
    'item_type' => $item_type,
    'level' => $level,
    'rarity' => $rarity,
    'traits' => array_values(array_unique($tags)),
    'description' => $description,
    'storyline_id' => $storyline_id,
    'bulk' => '-',
  ];
  if ($id === 'sword-in-the-stone') {
    $item['quest_association'] = $quest_id;
  }
  $result = $saveDefinition('item', $item);
  $itemCounts[$result['status']] = ($itemCounts[$result['status']] ?? 0) + 1;
  $receipts[] = ['family' => 'item'] + $result;
}

$applyCommand = static function (
  RoomEditorService $editor,
  array &$draft,
  string $type,
  array $payload
) use ($uuid): array {
  $result = $editor->applyCommand((string) $draft['draft_id'], [
    'command_id' => $uuid->generate(),
    'expected_revision' => (int) $draft['revision'],
    'type' => $type,
    'payload' => $payload,
    'issued_at' => gmdate(DATE_RFC3339),
  ]);
  $draft = $result['draft'];
  return $result;
};

$publishedRooms = [];
foreach ($room_rows as $index => $row) {
  [$room_id, $name, $room_type, $terrain, $district, $description, $item_id] = $row;
  if (!$apply) {
    $roomCounts['would_create'] = ($roomCounts['would_create'] ?? 0) + 1;
    $publishedRooms[$room_id] = ['version_id' => 'dry-run-version', 'room_id' => $room_id];
    continue;
  }
  $existing = $rooms->publishedRoom($room_id);
  $entry_hex = is_array($existing) ? ($existing['entry_ports'][0]['hex'] ?? NULL) : NULL;
  $exit_count = $index < count($room_rows) - 1 ? 1 : 0;
  $placements_at_entry = is_array($existing) && is_array($entry_hex)
    ? array_filter(
      (array) ($existing['placements'] ?? []),
      static fn(array $placement): bool => (
        $placement['anchor_hex']['q'] ?? NULL
      ) === ($entry_hex['q'] ?? NULL)
        && ($placement['anchor_hex']['r'] ?? NULL) === ($entry_hex['r'] ?? NULL),
    )
    : [];
  $is_compact_room = is_array($existing)
    && count((array) ($existing['hexes'] ?? [])) <= 8
    && count($placements_at_entry) === 1
    && count((array) ($existing['exit_ports'] ?? [])) === $exit_count;
  if ($is_compact_room) {
    $version_id = $rooms->publishedRoomVersionId($room_id);
    if ($version_id === NULL) {
      throw new RuntimeException("published_room_version_missing:{$room_id}");
    }
    $publishedRooms[$room_id] = ['version_id' => $version_id, 'room_id' => $room_id];
    $roomCounts['unchanged']++;
    continue;
  }

  $existing_version_id = is_array($existing)
    ? $rooms->publishedRoomVersionId($room_id)
    : NULL;
  if (is_array($existing) && $existing_version_id === NULL) {
    throw new RuntimeException("published_room_version_missing:{$room_id}");
  }
  $draft = is_array($existing)
    ? $rooms->createDraft($room_id, NULL, TRUE)
    : $rooms->createDraft($room_id, $name);
  if (!is_array($existing) && (int) $draft['revision'] > 0) {
    $rooms->abandonDraft((string) $draft['draft_id'], (int) $draft['revision']);
    $draft = $rooms->createDraft($room_id, $name);
  }
  if (is_array($existing)) {
    $entry_hex = $draft['room']['entry_ports'][0]['hex'];
    $placements = array_values(array_filter(
      (array) ($draft['room']['placements'] ?? []),
      static fn(array $placement): bool => (
        $placement['definition_ref']['definition_id'] ?? NULL
      ) === $item_id,
    ));
    if (count($placements) !== 1) {
      throw new RuntimeException("arthurian_room_placement_invalid:{$room_id}:{$item_id}");
    }
    if ((array) ($draft['room']['exit_ports'] ?? []) !== []) {
      $applyCommand($rooms, $draft, 'remove_exit_port', [
        'port_id' => 'exit-1',
      ]);
    }
    $applyCommand($rooms, $draft, 'move_object', [
      'instance_id' => (string) $placements[0]['instance_id'],
      'anchor_hex' => $entry_hex,
    ]);
  }
  else {
    $applyCommand($rooms, $draft, 'set_room_metadata', [
      'changes' => [
        'room_id' => $room_id,
        'name' => $name,
        'description' => $description,
        'room_type' => $room_type,
        'size_category' => 'small',
        'terrain' => ['type' => $terrain],
        'lighting' => ['level' => 'bright_light', 'light_sources' => []],
        'gameplay_defaults' => ['safe_for_rest' => TRUE, 'visibility' => 'visible'],
        'metadata' => [
          'tags' => ['arthurian', 'book-i', "district:{$district}"],
          'provenance' => [
            'source' => 'Gutenberg Le Morte Darthur Book I Chapters I-III',
            'generator' => 'generate-arthurian-prologue',
            'chapter_scope' => '1-3',
          ],
        ],
      ],
    ]);
    $item_version = $definitions->currentVersion('item', $item_id);
    if ($item_version === NULL) {
      throw new RuntimeException("arthurian_item_missing:{$item_id}");
    }
    $entry_hex = $draft['room']['entry_ports'][0]['hex'];
    $applyCommand($rooms, $draft, 'place_object', [
      'definition_ref' => [
        'family' => 'item',
        'definition_id' => $item_id,
        'version' => $item_version,
      ],
      'anchor_hex' => $entry_hex,
    ]);
  }
  $applyCommand($rooms, $draft, 'trim_to_room', []);
  $draft = $rooms->getDraft((string) $draft['draft_id']);
  if ($index < count($room_rows) - 1) {
    $exit_edges = RoomPortEdgePolicy::openEdges($draft['room'], $entry_hex);
    $entry_edge = (int) $draft['room']['entry_ports'][0]['edge'];
    $exit_edges = array_values(array_filter(
      $exit_edges,
      static fn(int $edge): bool => $edge !== $entry_edge
    ));
    if ($exit_edges === []) {
      throw new RuntimeException("arthurian_room_exit_edge_missing:{$room_id}");
    }
    $applyCommand($rooms, $draft, 'add_exit_port', [
      'port' => [
        'port_id' => 'exit-1',
        'hex' => $entry_hex,
        'edge' => min($exit_edges),
        'label' => 'Continue',
        'kind' => 'archway',
        'direction' => 'bidirectional',
        'default_state' => 'open',
        'destination_hint' => NULL,
        'linked_placement_id' => NULL,
        'requirements' => [],
        'tags' => ['arthurian'],
      ],
    ]);
  }
  $draft = $rooms->getDraft((string) $draft['draft_id']);
  $published = $rooms->publish((string) $draft['draft_id'], [
    'expected_revision' => (int) $draft['revision'],
    'expected_base_version_id' => $existing_version_id,
    'version' => is_array($existing) ? '1.0.1' : '1.0.0',
  ]);
  $publishedRooms[$room_id] = [
    'room_id' => $room_id,
    'version_id' => (string) $published['version_id'],
  ];
  $roomCounts[is_array($existing) ? 'updated' : 'created']++;
  $roomCounts['published']++;
  $receipts[] = ['family' => 'room', 'id' => $room_id] + $published;
}

$dungeonResult = NULL;
if (!$apply) {
  $dungeonResult = [
    'dungeon_id' => $dungeon_id,
    'status' => 'would_create',
    'room_placements' => count($room_rows),
    'regions' => count($region_rows),
  ];
}
else {
  $published_dungeon = NULL;
  try {
    $published_dungeon = $dungeons->openDungeon($dungeon_id, TRUE);
  }
  catch (OutOfBoundsException) {
    $published_dungeon = NULL;
  }
  $compiled_hexes = (array) (
    $published_dungeon['dungeon']['metadata']['compiled_surface']['hexes']
    ?? []
  );
  $has_blocked_base_hexes = count(array_filter(
    $compiled_hexes,
    static fn(array $hex): bool => !isset($hex['group_id'])
      && ($hex['terrain_type'] ?? NULL) === 'wall',
  )) > 0;
  $placement_by_room = [];
  foreach ((array) ($published_dungeon['dungeon']['room_placements'] ?? []) as $placement) {
    $placement_by_room[(string) ($placement['room_id'] ?? '')] = (string) ($placement['placement_id'] ?? '');
  }
  $actual_regions = [];
  foreach ((array) ($published_dungeon['dungeon']['regions'] ?? []) as $region) {
    $actual_regions[(string) ($region['region_id'] ?? '')] = array_values(array_map(
      'strval',
      (array) ($region['placement_ids'] ?? [])
    ));
  }
  $regions_match = is_array($published_dungeon);
  foreach ($region_rows as $region) {
    [$region_id, $name, $room_ids] = $region;
    $expected = array_values(array_map(
      static fn(string $room_id): string => $placement_by_room[$room_id] ?? '',
      $room_ids
    ));
    $actual = $actual_regions[$region_id] ?? [];
    sort($expected);
    sort($actual);
    if (in_array('', $expected, TRUE) || $expected !== $actual) {
      $regions_match = FALSE;
      break;
    }
  }
  $is_published_district = is_array($published_dungeon)
    && ($published_dungeon['dungeon']['kind'] ?? NULL) === 'district'
    && ($published_dungeon['dungeon']['metadata']['base_terrain_type'] ?? NULL) === 'dirt'
    && !$has_blocked_base_hexes
    && $regions_match;
  if ($is_published_district) {
    $dungeonResult = [
      'dungeon_id' => $dungeon_id,
      'status' => 'unchanged',
      'published_version_id' => (string) $published_dungeon['published_version_id'],
    ];
  }
  else {
    $draft = $dungeons->createDraft($dungeon_id);
    $revision = (int) $draft['revision'];
    $command = static function (string $type, array $payload) use (
      $dungeons,
      $uuid,
      &$draft,
      &$revision
    ): array {
      $result = $dungeons->applyCommand((string) $draft['draft_id'], [
        'command_id' => $uuid->generate(),
        'expected_revision' => $revision,
        'type' => $type,
        'payload' => $payload,
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
      $revision = (int) $result['result_revision'];
      $draft = $result['draft'] ?? $dungeons->getDraft((string) $draft['draft_id']);
      return $result;
    };
    if (is_array($published_dungeon)) {
      $command('set_dungeon_metadata', [
        'changes' => [
          'kind' => 'district',
          'metadata' => [
            'world_id' => 'Forseti',
            'level_id' => 0,
            'h3_origin' => ['latitude' => 51.5074, 'longitude' => -0.1278],
            'base_terrain_type' => 'dirt',
          ],
        ],
      ]);
      $moves = [];
      foreach ((array) ($draft['dungeon']['room_placements'] ?? []) as $index => $placement) {
        $moves[] = [
          'placement_id' => (string) $placement['placement_id'],
          'origin' => [
            'q' => ($index % 7) * 3,
            'r' => (int) floor($index / 7) * 3,
          ],
          'version_id' => (string) $placement['version_id'],
        ];
      }
      if ($moves === []) {
        throw new RuntimeException('arthurian_dungeon_placements_missing');
      }
      $command('move_room_placements', ['moves' => $moves]);
      $draft_placement_by_room = [];
      foreach ((array) ($draft['dungeon']['room_placements'] ?? []) as $placement) {
        $draft_placement_by_room[(string) $placement['room_id']] = (string) $placement['placement_id'];
      }
      foreach ($region_rows as $region) {
        [$region_id, $name, $room_ids] = $region;
        $command('update_region', [
          'region_id' => $region_id,
          'changes' => [
            'placement_ids' => array_values(array_map(
              static fn(string $room_id): string => $draft_placement_by_room[$room_id]
                ?? throw new RuntimeException("arthurian_region_room_missing:{$room_id}"),
              $room_ids
            )),
          ],
        ]);
      }
    }
    else {
      $command('set_dungeon_metadata', [
        'changes' => [
          'name' => 'Arthurian Prologue: Book I, Chapters I-III',
          'description' => 'Canonical world content for Uther, Igraine, Merlin, Arthur fostering, St. Albans, and the London sword-in-the-stone district.',
          'depth' => 1,
          'theme' => 'arthurian-origin',
          'kind' => 'district',
          'metadata' => [
            'world_id' => 'Forseti',
            'level_id' => 0,
            'h3_origin' => ['latitude' => 51.5074, 'longitude' => -0.1278],
            'base_terrain_type' => 'dirt',
            'tags' => ['arthurian', 'book-i', 'chapters-1-3', 'origin'],
            'provenance' => [
              'source' => 'Gutenberg Le Morte Darthur, Book I, Chapters I-III',
              'generator' => 'generate-arthurian-prologue',
            ],
            'catalog_version' => $definitions->catalogVersion(),
          ],
        ],
      ]);

      $placement_ids = [];
      foreach ($room_rows as $index => $row) {
        [$room_id] = $row;
        $placement_id = $uuid->generate();
        $placement_ids[$room_id] = $placement_id;
        $command('place_room', [
          'placement_id' => $placement_id,
          'room_id' => $room_id,
          'version_id' => $publishedRooms[$room_id]['version_id'],
          'origin' => [
            'q' => ($index % 7) * 3,
            'r' => (int) floor($index / 7) * 3,
          ],
          'rotation_steps' => 0,
          'label' => $row[1],
        ]);
        if ($index === 0) {
          $command('set_placement_metadata', [
            'placement_id' => $placement_id,
            'changes' => ['is_level_entrance' => TRUE],
          ]);
        }
      }
      for ($index = 0; $index < count($room_rows) - 1; $index++) {
        $from_room = $room_rows[$index][0];
        $to_room = $room_rows[$index + 1][0];
        $command('link_ports', [
          'from' => [
            'placement_id' => $placement_ids[$from_room],
            'port_id' => 'exit-1',
          ],
          'to' => [
            'placement_id' => $placement_ids[$to_room],
            'port_id' => 'entry-1',
          ],
          'kind' => 'hallway',
          'direction' => 'bidirectional',
          'default_state' => 'open',
          'travel_cost' => 1,
          'requirements' => [],
          'description' => sprintf('%s to %s', $room_rows[$index][1], $room_rows[$index + 1][1]),
          'tags' => ['arthurian', 'story-progress'],
        ]);
      }
      foreach ($region_rows as $region) {
        [$region_id, $name, $room_ids] = $region;
        $command('add_region', [
          'region_id' => $region_id,
          'name' => $name,
          'placement_ids' => array_values(array_map(
            static fn(string $room_id): string => $placement_ids[$room_id],
            $room_ids
          )),
          'description' => sprintf('%s content across Book I, Chapters I-III.', $name),
          'environmental_effects' => [],
          'ambient_hazard_level' => 0,
        ]);
      }
    }
    $entry_placement = array_values(array_filter(
      (array) ($draft['dungeon']['room_placements'] ?? []),
      static fn(array $placement): bool => $placement['room_id'] === 'arthur-uther-court'
    ));
    $entry_room = $rooms->publishedRoom('arthur-uther-court');
    if (count($entry_placement) !== 1 || !is_array($entry_room)) {
      throw new RuntimeException('arthurian_dungeon_entry_missing');
    }
    $entry_hex = $entry_room['entry_ports'][0]['hex'] ?? NULL;
    if (!is_array($entry_hex)) {
      throw new RuntimeException('arthurian_dungeon_entry_hex_missing');
    }
    $command('set_storyline_start_location', [
      'placement_id' => (string) $entry_placement[0]['placement_id'],
      'q' => (int) $entry_hex['q'],
      'r' => (int) $entry_hex['r'],
    ]);
    $draft = $dungeons->getDraft((string) $draft['draft_id']);
    $published = $dungeons->publish(
      (string) $draft['draft_id'],
      (int) $draft['revision'],
      1,
      [
        'version' => is_array($published_dungeon)
          ? (($published_dungeon['dungeon']['kind'] ?? NULL) === 'district' ? '1.0.4' : '1.0.1')
          : '1.0.0',
        'expected_base_version_id' => is_array($published_dungeon)
          ? (string) $published_dungeon['published_version_id']
          : NULL,
      ]
    );
    $dungeonResult = [
      'dungeon_id' => $dungeon_id,
      'status' => is_array($published_dungeon) ? 'updated' : 'created',
      'version_id' => (string) $published['published_version_id'],
      'room_placements' => count($room_rows),
      'regions' => count($region_rows),
    ];
    $receipts[] = ['family' => 'dungeon'] + $dungeonResult;
  }
}

$quest_objectives = [
  [
    'objective_id' => 'retrieve_kays_sword',
    'type' => 'explore',
    'description' => 'Travel to Sir Ector lodging and look for Kay sword.',
    'next_step' => 'Find an available sword for Kay.',
    'location_id' => 'arthur-ector-lodging',
    'wayfinding_hint' => 'From the New Year tournament field, follow the London lodging lane back to Sir Ector household.',
    'completion_criteria' => [
      'kind' => 'flag',
      'metric' => 'kays_lodging_checked',
      'description' => 'Arthur has checked Sir Ector lodging.',
      'required_value' => TRUE,
    ],
  ],
  [
    'objective_id' => 'find_a_sword_for_kay',
    'type' => 'investigate',
    'description' => 'Find the guarded sword in the London churchyard.',
    'next_step' => 'Withdraw the sword from the stone.',
    'target' => 'sword-in-the-stone',
    'target_label' => 'Sword in the Stone',
    'target_aliases' => ['stone sword', 'churchyard sword'],
    'location_id' => 'arthur-sword-churchyard',
    'wayfinding_hint' => 'From Sir Ector lodging, follow the London church lane to the guarded tent in the great churchyard.',
    'depends_on' => ['retrieve_kays_sword'],
    'completion_criteria' => [
      'kind' => 'flag',
      'metric' => 'stone_sword_discovered',
      'description' => 'Arthur has discovered the sword, stone, anvil, inscription, and tent.',
      'required_value' => TRUE,
    ],
  ],
  [
    'objective_id' => 'draw_the_stone_sword',
    'type' => 'interact',
    'description' => 'Withdraw the sword from the stone.',
    'next_step' => 'Bring the sword to Kay.',
    'target' => 'sword-in-the-stone',
    'item' => 'sword-in-the-stone',
    'location_id' => 'arthur-sword-churchyard',
    'depends_on' => ['find_a_sword_for_kay'],
    'completion_criteria' => [
      'kind' => 'flag',
      'metric' => 'stone_sword_drawn',
      'description' => 'Arthur has the sword-in-the-stone.',
      'required_value' => TRUE,
    ],
  ],
  [
    'objective_id' => 'deliver_the_sword_to_kay',
    'type' => 'interact',
    'description' => 'Return to Kay and deliver the sword.',
    'next_step' => 'Explain the sword origin to Sir Ector.',
    'target' => 'sir-kay',
    'target_label' => 'Sir Kay',
    'item' => 'sword-in-the-stone',
    'location_id' => 'arthur-new-year-tournament',
    'depends_on' => ['draw_the_stone_sword'],
    'completion_criteria' => [
      'kind' => 'flag',
      'metric' => 'kay_received_stone_sword',
      'description' => 'Kay has the stone sword from Arthur.',
      'required_value' => TRUE,
    ],
  ],
  [
    'objective_id' => 'give_ector_a_true_account',
    'type' => 'interact',
    'description' => 'Tell Sir Ector exactly how the sword was obtained.',
    'next_step' => 'Return the sword to the stone.',
    'target' => 'sir-ector',
    'target_label' => 'Sir Ector',
    'location_id' => 'arthur-sword-churchyard',
    'depends_on' => ['deliver_the_sword_to_kay'],
    'completion_criteria' => [
      'kind' => 'flag',
      'metric' => 'ector_received_truthful_account',
      'description' => 'Arthur told Ector the source of the sword.',
      'required_value' => TRUE,
    ],
  ],
  [
    'objective_id' => 'replace_the_stone_sword',
    'type' => 'interact',
    'description' => 'Put the sword back into the stone for Sir Ector test.',
    'next_step' => 'Chapter III ends; the repeat proof remains in Chapter IV.',
    'target' => 'sword-in-the-stone',
    'item' => 'sword-in-the-stone',
    'location_id' => 'arthur-sword-churchyard',
    'depends_on' => ['give_ector_a_true_account'],
    'completion_criteria' => [
      'kind' => 'flag',
      'metric' => 'stone_sword_replaced',
      'description' => 'The sword is restored and Ector cannot draw it.',
      'required_value' => TRUE,
    ],
  ],
];

$storyline = [
  'schema_version' => 'storyline-definition-v1',
  'template_id' => $storyline_id,
  'name' => 'Arthurian Prologue: Book I, Chapters I-III',
  'synopsis' => 'The Arthurian origin sequence: Cornwall conflict, Merlin bargain, Arthur birth and fostering, Uther succession, and the first sword-in-stone proof.',
  'level_range' => '1',
  'source' => 'Project adaptation of public-domain Malory Le Morte Darthur, Book I Chapters I-III',
  'tags' => ['arthurian', 'book-i', 'origin', 'malory', 'chapters-1-3'],
  'storyline_type' => 'questline',
  'metadata' => [
    'goal' => 'Establish Arthur as the Chapter III player actor and complete A Sword for Kay.',
    'quest_source_captures' => [[
      'quest_id' => $quest_id,
      'version' => '1.0.2',
    ]],
    'generated_outline' => [
      'generation_phase' => 'expanded',
      'goal' => 'Preserve the source origin chain through Arthur first drawing the stone sword.',
      'campaign_entry' => [
        'controlled_actor_id' => 'uther-pendragon',
        'chapter_id' => 'arthur-chapter-i',
        'scene_id' => 'uther-court',
        'location_id' => 'arthur-uther-court',
      ],
      'player_perspectives' => [
        [
          'perspective_id' => 'uther-prologue',
          'controlled_actor_id' => 'uther-pendragon',
          'start_chapter_id' => 'arthur-chapter-i',
          'end_chapter_id' => 'arthur-chapter-ii',
          'entry_location_id' => 'arthur-uther-court',
          'canonical_tasks' => FALSE,
        ],
        [
          'perspective_id' => 'arthur-activation',
          'controlled_actor_id' => 'arthur',
          'start_chapter_id' => 'arthur-chapter-iii',
          'entry_location_id' => 'arthur-ector-estate',
          'canonical_tasks' => TRUE,
        ],
      ],
      'perspective_handoff' => [
        'from_actor_id' => 'uther-pendragon',
        'to_actor_id' => 'arthur',
        'trigger' => 'Uther death and Arthur succession activation',
        'to_chapter_id' => 'arthur-chapter-iii',
        'to_location_id' => 'arthur-ector-estate',
        'canonical' => TRUE,
      ],
      'entry_point' => [
        'primary_quest_giver_id' => 'sir-kay',
        'primary_quest_giver_name' => 'Sir Kay',
        'primary_district_id' => $dungeon_id,
        'primary_chapter_id' => 'arthur-chapter-iii',
        'primary_scene_id' => 'arthur-kay-missing-sword',
        'primary_location_id' => 'arthur-new-year-tournament',
        'broker_id' => 'sir-ector',
        'broker_name' => 'Sir Ector',
        'introduction_path' => 'direct',
        'detail_summary' => 'Arthur is introduced in Sir Ector household and begins the Chapter III quest when Kay lacks a sword.',
      ],
      'entry_dungeon' => [
        'district_id' => $dungeon_id,
        'name' => 'Arthurian Prologue: Chapters I-III',
        'style' => 'arthurian',
        'location_targets' => array_values(array_column($room_rows, 0)),
      ],
    ],
    'author' => 'DungeonCrawler original adaptation',
  ],
  'chapters' => [
    [
      'chapter_id' => 'arthur-chapter-i',
      'controlled_actor_id' => 'uther-pendragon',
      'name' => 'Uther, Igraine, and Cornwall',
      'summary' => 'Uther summons Igraine and the duke; their departure causes the Cornwall war.',
      'order' => 1,
      'quest_ids' => [],
      'asset_references' => [
        ['asset_type' => 'district', 'asset_id' => $dungeon_id, 'asset_role' => 'world-content', 'scene_id' => '', 'source_scope' => 'source_setting'],
        ['asset_type' => 'actor', 'asset_id' => 'uther-pendragon', 'asset_role' => 'primary', 'scene_id' => '', 'source_scope' => 'source_actor'],
        ['asset_type' => 'actor', 'asset_id' => 'igraine', 'asset_role' => 'primary', 'scene_id' => '', 'source_scope' => 'source_actor'],
      ],
      'gates' => [],
      'scenes' => [
        [
          'scene_id' => 'uther-court',
          'name' => 'Uther Court',
          'summary' => 'Royal summons, Igraine refusal, and her secret departure for Cornwall.',
          'order' => 1,
          'quest_ids' => [],
          'asset_references' => [],
          'gates' => [],
        ],
        [
          'scene_id' => 'terrabil-siege',
          'name' => 'Terrabil Siege',
          'summary' => 'Uther besieges Terrabil, becomes ill, and Ulfius seeks Merlin.',
          'order' => 2,
          'quest_ids' => [],
          'asset_references' => [],
          'gates' => [],
        ],
      ],
    ],
    [
      'chapter_id' => 'arthur-chapter-ii',
      'controlled_actor_id' => 'uther-pendragon',
      'name' => 'Merlin Bargain and Royal Marriage',
      'summary' => 'Merlin bargains with Uther; the duke dies; Uther marries Igraine.',
      'order' => 2,
      'quest_ids' => [],
      'asset_references' => [
        ['asset_type' => 'actor', 'asset_id' => 'merlin', 'asset_role' => 'broker', 'scene_id' => '', 'source_scope' => 'source_actor'],
      ],
      'gates' => [],
      'scenes' => [
        [
          'scene_id' => 'tintagil-bargain',
          'name' => 'Tintagil Bargain',
          'summary' => 'Merlin secures Arthur handoff while Uther reaches Tintagil in disguise.',
          'order' => 1,
          'quest_ids' => [],
          'asset_references' => [],
          'gates' => [],
        ],
        [
          'scene_id' => 'royal-marriage',
          'name' => 'Royal Marriage',
          'summary' => 'Uther and Igraine marry and her sisters enter their stated marriages and schooling.',
          'order' => 2,
          'quest_ids' => [],
          'asset_references' => [],
          'gates' => [],
        ],
      ],
    ],
    [
      'chapter_id' => 'arthur-chapter-iii',
      'controlled_actor_id' => 'arthur',
      'name' => 'Arthur and the Sword in the Stone',
      'summary' => 'Arthur birth, fostering, Uther death, London succession sign, and Arthur first proof.',
      'order' => 3,
      'quest_ids' => [$quest_id],
      'asset_references' => [
        ['asset_type' => 'actor', 'asset_id' => 'arthur', 'asset_role' => 'player', 'scene_id' => 'arthur-kay-missing-sword', 'source_scope' => 'source_actor'],
        ['asset_type' => 'room', 'asset_id' => 'arthur-sword-churchyard', 'asset_role' => 'scene-room', 'scene_id' => 'arthur-kay-missing-sword', 'source_scope' => 'source_location'],
        ['asset_type' => 'item', 'asset_id' => 'sword-in-the-stone', 'asset_role' => 'objective-item', 'scene_id' => 'arthur-kay-missing-sword', 'source_scope' => 'source_item'],
      ],
      'gates' => [],
      'scenes' => [
        [
          'scene_id' => 'arthur-kay-missing-sword',
          'name' => 'A Sword for Kay',
          'summary' => 'Arthur seeks Kay missing sword, draws the stone sword, and returns it for Ector review.',
          'order' => 1,
          'quest_ids' => [$quest_id],
          'asset_references' => [],
          'gates' => [],
        ],
      ],
    ],
  ],
  'linked_quests' => [
    $quest_id => [
      'quest_id' => $quest_id,
      'chapter_id' => 'arthur-chapter-iii',
      'scene_id' => 'arthur-kay-missing-sword',
      'status' => 'available',
    ],
  ],
  'questline' => [
    'primary_quest_id' => $quest_id,
    'ordered_quest_ids' => [$quest_id],
    'quest_nodes' => [[
      'quest_id' => $quest_id,
      'name' => 'A Sword for Kay',
      'chapter_id' => 'arthur-chapter-iii',
      'scene_id' => 'arthur-kay-missing-sword',
      'status' => 'available',
      'assignment' => ['mode' => 'auto_at_attachment'],
      'unlocks_after' => [],
      'unlocks_to' => [],
      'unlock_condition' => 'Arthur is active in Chapter III.',
      'prerequisite_mode' => 'all',
      'goal' => [
        'goal_text' => 'Provide Kay with a sword during the New Year tournament.',
        'gm_notes' => 'Arthur naturally discovers the stone sword because Kay sword is unavailable.',
        'open_resolution' => FALSE,
      ],
      'choices' => [[
        'decision_id' => 'arthur-source-route',
        'choice_id' => 'draw-and-return',
        'label' => 'Draw the churchyard sword and return it for Ector review.',
        'trigger' => [
          'type' => 'objective_result',
          'condition' => 'replace_the_stone_sword:completed',
          'source_id' => 'replace_the_stone_sword',
        ],
        'effects' => [
          'summary' => 'Arthur completes the first public proof and ends this Chapter III slice without claiming the kingdom.',
        ],
        'target_quest_id' => '',
        'target_scene_id' => '',
        'terminal' => TRUE,
        'approach' => [
          'visibility' => 'known',
          'objective_ids' => array_column($quest_objectives, 'objective_id'),
          'outcome_label' => 'Arthur supplies Kay the sword and establishes the truthful chain of possession.',
        ],
      ]],
    ]],
  ],
  'asset_references' => array_merge(
    [['asset_type' => 'dungeon', 'asset_id' => $dungeon_id, 'asset_role' => 'prologue-districts', 'chapter_id' => '', 'scene_id' => '', 'source_scope' => 'canonical_dungeon', 'notes' => '', 'link_data' => []]],
    array_map(
      static fn(array $row): array => [
        'asset_type' => 'room',
        'asset_id' => $row[0],
        'asset_role' => 'location',
        'chapter_id' => '',
        'scene_id' => '',
        'source_scope' => 'canonical_room',
        'notes' => '',
        'link_data' => [],
      ],
      $room_rows
    )
  ),
  'contacts' => array_map(
    static function (array $contact): array {
      $runtime_contacts = [
        'uther-pendragon' => 'arthur-uther-court',
        'sir-ector' => 'arthur-sword-churchyard',
        'sir-kay' => 'arthur-new-year-tournament',
      ];
      $runtime_location = $runtime_contacts[$contact[0]] ?? NULL;
      return [
        'contact_id' => $contact[0] . '-contact',
        'entity_type' => 'npc_template',
        'entity_id' => $contact[0],
        'role' => $contact[1],
        'display_name' => $contact[2],
        'attitude' => $contact[3],
        'availability' => 'chapter-specific',
        'notes' => $contact[4],
        'relationship_state' => $runtime_location === NULL ? [] : [
          'runtime_materialization' => [
            'required_before_activation' => TRUE,
            'registry_entity_type' => 'campaign_npc',
            'canonical_actor_id' => $contact[0],
            'canonical_location_id' => $runtime_location,
          ],
        ],
        'introduces_to' => [],
      ];
    },
    [
      ['uther-pendragon', 'prologue_player', 'Uther Pendragon', 'helpful', 'Controlled perspective for Chapters I-II.'],
      ['sir-ector', 'broker', 'Sir Ector', 'helpful', 'Arthur foster guardian and source guide.'],
      ['sir-kay', 'quest_giver', 'Sir Kay', 'friendly', 'Arthur foster brother and source of the missing-sword quest.'],
      ['merlin', 'advisor', 'Merlin', 'helpful', 'Arthur hidden custodian and succession strategist.'],
      ['igraine', 'mother', 'Igraine', 'indifferent', 'Arthur mother and source of parentage continuity.'],
    ]
  ),
];

$quest = [
  'schema_version' => 'quest-template-v1',
  'template_id' => $quest_id,
  'version' => '1.0.2',
  'storyline_template_id' => $storyline_id,
  'name' => 'A Sword for Kay',
  'description' => 'Arthur secures a sword for Kay, draws the sword from the churchyard stone, tells Ector the truth, and returns it for Ector test.',
  'quest_type' => 'story',
  'level_min' => 1,
  'level_max' => 1,
  'tags' => ['arthurian', 'chapter-iii', 'arthur', 'sword-in-stone'],
  'prerequisites' => (object) [],
  'estimated_duration_minutes' => 30,
  'entry_point_actor_id' => 'sir-kay',
  'entry_point_district_id' => $dungeon_id,
  'objectives_schema' => [[
    'phase' => 1,
    'objectives' => $quest_objectives,
  ]],
  'rewards_schema' => [
    'experience' => 0,
    'currency' => [],
    'items' => [],
  ],
  'story_impact' => [
    'storyline_id' => $storyline_id,
    'chapter_id' => 'arthur-chapter-iii',
    'identity' => 'first_proof',
    'gm_notes' => 'No reward and no public succession until Chapter IV.',
  ],
  'metadata' => [
    'rights_status' => 'project_original',
    'reviewed_by' => 1,
    'source_release_id' => 'arthurian-book-i-chapters-i-iii',
  ],
];

if (!$apply) {
  echo json_encode([
    'mode' => 'dry_run',
    'actors' => $actorCounts,
    'items' => $itemCounts,
    'rooms' => $roomCounts,
    'dungeon' => $dungeonResult,
    'quest' => [
      'template_id' => $quest_id,
      'objective_count' => count($quest_objectives),
    ],
    'storyline' => [
      'template_id' => $storyline_id,
      'chapters' => 3,
      'scene_count' => 5,
    ],
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}
else {
  try {
    $published_quest = $quest_catalog->requirePublishedQuestTemplateRow(
      $quest_id,
      (string) $quest['version']
    );
  }
  catch (OutOfBoundsException) {
    $published_quest = NULL;
  }
  if (is_array($published_quest)) {
    $expected_contract_hash = hash('sha256', json_encode(
      $quest,
      JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    ));
    if (($published_quest['contract_hash'] ?? '') !== $expected_contract_hash) {
      throw new RuntimeException(
        "arthurian_quest_published_version_conflict:{$quest_id}:{$quest['version']}"
      );
    }
    $quest_publication = [
      'template_id' => $quest_id,
      'version' => (string) $quest['version'],
      'name' => (string) $quest['name'],
      'published_replay' => TRUE,
    ];
  }
  else {
    $quest_publication = $quest_templates->publishQuestTemplate($quest);
  }
  $storyline_receipt = $storylines->saveTemplate($storyline);

  echo json_encode([
    'mode' => 'apply',
    'actors' => $actorCounts,
    'items' => $itemCounts,
    'rooms' => $roomCounts,
    'dungeon' => $dungeonResult,
    'storyline' => [
      'template_id' => $storyline_id,
      'receipt' => $storyline_receipt,
    ],
    'quest' => [
      'publication' => $quest_publication,
    ],
    'receipts' => $receipts,
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}
