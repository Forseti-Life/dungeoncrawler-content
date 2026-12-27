<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\dungeoncrawler_content\Service\ActorContextProjectionService;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CharacterCanonicalizer;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\CharacterRulesCatalog;
use Drupal\dungeoncrawler_content\Service\FollowerSubsystemService;
use Drupal\dungeoncrawler_content\Service\MagusRuntimeService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\StanceRuntimeService;
use Drupal\dungeoncrawler_content\Service\SummonerRuntimeService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * API endpoints for Secrets of Magic mechanics.
 *
 * Covers Magus and Summoner class mechanics:
 *  - Spellstrike: charge, deliver, and recharge flow
 *  - Arcane Cascade stance tracking
 *  - Eidolon: create, update, dismiss, return
 *  - Act Together: shared-action resolution
 *  - SOM subtype selection: Hybrid Study / Eidolon type
 *
 * All mutation endpoints require _character_access: TRUE + CSRF header.
 * SOM state (for example spellstrike_charged and eidolon_dismissed) is
 * server-computed and stored in character_data JSON under 'som_state', while
 * Arcane Cascade stance activity is runtime-authoritative in stance_state.
 * The Eidolon is permanently bound to its owning character_id.
 */
class SomController extends ControllerBase {

  protected CharacterRepository $characterRepository;
  protected CharacterCanonicalizer $characterCanonicalizer;
  protected ActorCommandProcessor $actorCommands;
  protected FollowerSubsystemService $followerSubsystem;
  protected NumberGenerationService $numberGeneration;
  protected StanceRuntimeService $stanceRuntimeService;
  protected ActorContextProjectionService $actorContextProjectionService;
  protected MagusRuntimeService $magusRuntimeService;
  protected SummonerRuntimeService $summonerRuntimeService;

  public function __construct(
    CharacterRepository $character_repository,
    CharacterCanonicalizer $character_canonicalizer,
    ActorCommandProcessor $actor_commands,
    FollowerSubsystemService $follower_subsystem,
    NumberGenerationService $number_generation,
    StanceRuntimeService $stance_runtime_service,
    ActorContextProjectionService $actor_context_projection_service,
    MagusRuntimeService $magus_runtime_service,
    SummonerRuntimeService $summoner_runtime_service
  ) {
    $this->characterRepository = $character_repository;
    $this->characterCanonicalizer = $character_canonicalizer;
    $this->actorCommands = $actor_commands;
    $this->followerSubsystem = $follower_subsystem;
    $this->numberGeneration = $number_generation;
    $this->stanceRuntimeService = $stance_runtime_service;
    $this->actorContextProjectionService = $actor_context_projection_service;
    $this->magusRuntimeService = $magus_runtime_service;
    $this->summonerRuntimeService = $summoner_runtime_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('dungeoncrawler_content.character_repository'),
      $container->get('dungeoncrawler_content.character_canonicalizer'),
      $container->get('dungeoncrawler_content.actor_command_processor'),
      $container->get('dungeoncrawler_content.follower_subsystem'),
      $container->get('dungeoncrawler_content.number_generation'),
      $container->get('dungeoncrawler_content.stance_runtime_service'),
      $container->get('dungeoncrawler_content.actor_context_projection_service'),
      $container->get('dungeoncrawler_content.magus_runtime'),
      $container->get('dungeoncrawler_content.summoner_runtime')
    );
  }

  // ── Helpers ──────────────────────────────────────────────────────────────

  private function jsonError(string $message, int $status = 400): JsonResponse {
    return new JsonResponse(['success' => FALSE, 'error' => $message], $status);
  }

  private function jsonOk(array $data = []): JsonResponse {
    return new JsonResponse(['success' => TRUE] + $data);
  }

  /**
   * Load character record + decoded data, or return a 404 JsonResponse.
   *
   * @return array{0: object, 1: array}|JsonResponse
   */
  private function loadCharacterOrError(int $character_id): array|JsonResponse {
    $record = $this->characterRepository->loadCharacter($character_id);
    if (!$record) {
      return $this->jsonError('Character not found.', 404);
    }
    $data = $this->characterRepository->getCharacterData($record);
    return [$record, $data];
  }

  private function saveData(int $character_id, array $data): bool {
    $record = $this->characterRepository->loadCharacter($character_id);
    if (!$record) {
      return FALSE;
    }
    $receipt = $this->actorCommands->commitPrepared(
      (string) $record->uuid,
      (int) ($record->version ?? 0),
      'actor.creation.save',
      ['character_data' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)],
      $this->currentUser()
    );
    return ($receipt['committed'] ?? FALSE) === TRUE;
  }

  /**
   * Decode a JSON request body without masking malformed input.
   *
   * @return array<string, mixed>|JsonResponse
   */
  private function decodeJsonBody(Request $request): array|JsonResponse {
    $content = trim($request->getContent());
    if ($content === '') {
      return [];
    }
    try {
      $body = json_decode($content, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return $this->jsonError('Malformed JSON request body.');
    }
    if (!is_array($body)) {
      return $this->jsonError('JSON request body must be an object.');
    }
    return $body;
  }

  /**
   * @param array<string, mixed> $data
   */
  private function resolveCharacterClass(array $data): string {
    return strtolower(trim((string) (
      $data['class_data']['class']
      ?? $data['class']
      ?? $data['basicInfo']['class']
      ?? ''
    )));
  }

  private function isValidHybridStudy(string $value): bool {
    $valid = array_column(
      CharacterRulesCatalog::CLASSES['magus']['subclass']['options'] ?? [],
      'id'
    );
    return in_array($value, $valid, TRUE);
  }

  private function isValidEidolonType(string $value): bool {
    return isset(SummonerRuntimeService::EIDOLONS['types'][$value]);
  }

  // ── SOM Subtype Selection (Magus / Summoner) ─────────────────────────────

  /**
   * POST /api/character/{character_id}/som/class-subtype
   *
   * Sets Hybrid Study (Magus) or Eidolon type (Summoner).
   * Body: { "subtype_key": "hybrid_study"|"eidolon_type", "value": "<id>" }
   */
  public function selectSomSubtype(Request $request, int $character_id): JsonResponse {
    $result = $this->loadCharacterOrError($character_id);
    if ($result instanceof JsonResponse) {
      return $result;
    }
    [, $data] = $result;

    $body = $this->decodeJsonBody($request);
    if ($body instanceof JsonResponse) {
      return $body;
    }
    $subtypeKey = (string) ($body['subtype_key'] ?? '');
    $value      = strtolower(trim((string) ($body['value'] ?? '')));
    $class      = $this->resolveCharacterClass($data);

    if ($subtypeKey === 'hybrid_study') {
      if ($class !== 'magus') {
        return $this->jsonError('hybrid_study selection is only available to the Magus class.', 403);
      }
      if (!$this->isValidHybridStudy($value)) {
        return $this->jsonError('Invalid hybrid_study value. Valid: inexorable-iron, laughing-shadow, sparkling-targe, starlit-span, twisting-tree.');
      }
      try {
        $data = $this->magusRuntimeService->selectStudy($data, $value);
      }
      catch (\RuntimeException $e) {
        $status = str_contains($e->getMessage(), 'permanent') ? 409 : 400;
        return $this->jsonError($e->getMessage(), $status);
      }
    }
    elseif ($subtypeKey === 'eidolon_type') {
      if ($class !== 'summoner') {
        return $this->jsonError('eidolon_type selection is only available to the Summoner class.', 403);
      }
      if (!$this->isValidEidolonType($value)) {
        return $this->jsonError('Invalid eidolon_type value. Valid: angel, demon, dragon, fey, plant, undead.');
      }
      try {
        $data = $this->summonerRuntimeService->selectEidolon($data, $value);
      }
      catch (\RuntimeException $e) {
        $status = str_contains($e->getMessage(), 'permanent') ? 409 : 400;
        return $this->jsonError($e->getMessage(), $status);
      }
    }
    else {
      return $this->jsonError('subtype_key must be "hybrid_study" or "eidolon_type".');
    }

    $data['class_data'][$subtypeKey] = $value;
    if (!$this->saveData($character_id, $data)) {
      return $this->jsonError('Failed to save character data.', 500);
    }

    return $this->jsonOk([
      'character_id' => $character_id,
      'subtype_key'  => $subtypeKey,
      'value'        => $value,
    ]);
  }

  // ── Spellstrike ──────────────────────────────────────────────────────────

  /**
   * POST /api/character/{character_id}/spellstrike
   *
   * Charge Spellstrike with a prepared/known spell and optionally resolve.
   * Body: {
   *   "spell_id":   "<id>",
   *   "spell_rank": <int 1-10>,
   *   "target_ac":  <int>    // optional — server resolves hit/miss if provided
   * }
   *
   * Costs 2 actions (encoded as a single POST).
   * After delivery, spellstrike_charged = false and the spell slot is consumed.
   * If target_ac is omitted, the charge is staged for later resolution.
   */
  public function spellstrike(Request $request, int $character_id): JsonResponse {
    $result = $this->loadCharacterOrError($character_id);
    if ($result instanceof JsonResponse) {
      return $result;
    }
    [, $data] = $result;

    if ($this->resolveCharacterClass($data) !== 'magus') {
      return $this->jsonError('Spellstrike is only available to the Magus class.', 403);
    }

    $body = $this->decodeJsonBody($request);
    if ($body instanceof JsonResponse) {
      return $body;
    }
    $spellId   = strtolower(trim((string) ($body['spell_id'] ?? '')));
    $spellRank = (int) ($body['spell_rank'] ?? 0);

    if ($spellId === '' || $spellRank < 1 || $spellRank > 10) {
      return $this->jsonError('spell_id and spell_rank (1–10) are required.');
    }

    try {
      $data = $this->magusRuntimeService->initialize($data);
    }
    catch (\RuntimeException $e) {
      return $this->jsonError($e->getMessage());
    }
    if (!empty($data['magus_state']['spellstrike']['charged'])) {
      return $this->jsonError('Spellstrike is already charged.', 409);
    }

    // Validate and consume a spell slot.
    $slots = $data['spell_slots'] ?? [];
    $rankKey = (string) $spellRank;
    $available = (int) ($slots[$rankKey]['remaining'] ?? 0);
    if ($available < 1) {
      return $this->jsonError('No spell slot available at rank ' . $spellRank . '.');
    }
    $data['spell_slots'][$rankKey]['remaining'] = $available - 1;

    try {
      $data = $this->magusRuntimeService->rechargeSpellstrike($data, $spellId, $spellRank);
    }
    catch (\InvalidArgumentException $e) {
      return $this->jsonError($e->getMessage());
    }

    // Optional immediate resolution.
    $resolved = FALSE;
    $resolution = NULL;
    if (isset($body['target_ac'])) {
      $attackBonus = (int) ($data['attack_bonus'] ?? 0);
      $roll        = $this->numberGeneration->rollPathfinderDie(20, $character_id, 'attack');
      $total       = $roll + $attackBonus;
      $targetAc    = (int) $body['target_ac'];
      $hit         = ($total >= $targetAc);
      if ($hit) {
        $data = $this->magusRuntimeService->useSpellstrike($data)['character_data'];
      }
      $resolved   = TRUE;
      $resolution = [
        'roll'         => $roll,
        'attack_total' => $total,
        'hit'          => $hit,
        'critical'     => ($roll === 20 || $total >= $targetAc + 10),
      ];
    }

    if (!$this->saveData($character_id, $data)) {
      return $this->jsonError('Failed to save character data.', 500);
    }

    $response = [
      'character_id'        => $character_id,
      'spellstrike_charged' => !empty($data['magus_state']['spellstrike']['charged']),
      'spell_id'            => $spellId,
      'spell_rank'          => $spellRank,
    ];
    if ($resolved) {
      $response['resolution'] = $resolution;
    }
    return $this->jsonOk($response);
  }

  /**
   * POST /api/character/{character_id}/spellstrike/recharge
   *
   * Recharge Spellstrike after delivery.
   * Body: { "method": "cast_a_spell"|"conflux_spell" }
   */
  public function rechargeSpellstrike(Request $request, int $character_id): JsonResponse {
    $result = $this->loadCharacterOrError($character_id);
    if ($result instanceof JsonResponse) {
      return $result;
    }
    [, $data] = $result;

    if ($this->resolveCharacterClass($data) !== 'magus') {
      return $this->jsonError('Spellstrike recharge is only available to the Magus class.', 403);
    }

    $body = $this->decodeJsonBody($request);
    if ($body instanceof JsonResponse) {
      return $body;
    }
    $method    = (string) ($body['method'] ?? '');
    $spellId   = strtolower(trim((string) ($body['spell_id'] ?? '')));
    $spellRank = (int) ($body['spell_rank'] ?? 0);
    if (!in_array($method, ['cast_a_spell', 'conflux_spell'], TRUE)) {
      return $this->jsonError('method must be "cast_a_spell" or "conflux_spell".');
    }
    if ($spellId === '' || $spellRank < 1 || $spellRank > 10) {
      return $this->jsonError('spell_id and spell_rank (1–10) are required to recharge Spellstrike.');
    }

    try {
      $data = $this->magusRuntimeService->initialize($data);
    }
    catch (\RuntimeException $e) {
      return $this->jsonError($e->getMessage());
    }
    if (!empty($data['magus_state']['spellstrike']['charged'])) {
      return $this->jsonError('Spellstrike is already charged.', 409);
    }

    try {
      $data = $this->magusRuntimeService->rechargeSpellstrike($data, $spellId, $spellRank);
    }
    catch (\InvalidArgumentException $e) {
      return $this->jsonError($e->getMessage());
    }
    if (!$this->saveData($character_id, $data)) {
      return $this->jsonError('Failed to save character data.', 500);
    }

    return $this->jsonOk([
      'character_id'        => $character_id,
      'spellstrike_charged' => TRUE,
      'spell_id'            => $spellId,
      'spell_rank'          => $spellRank,
      'recharge_method'     => $method,
    ]);
  }

  // ── Arcane Cascade ───────────────────────────────────────────────────────

  /**
   * POST /api/character/{character_id}/arcane-cascade
   *
   * Enter or exit Arcane Cascade stance.
   * Body: { "action": "enter"|"exit" }
   */
  public function arcaneCascade(Request $request, int $character_id): JsonResponse {
    $result = $this->loadCharacterOrError($character_id);
    if ($result instanceof JsonResponse) {
      return $result;
    }
    [$record, $data] = $result;
    $campaign_id = (int) ($record->campaign_id ?? 0);
    $entity_ref = trim((string) ($record->instance_id ?? $character_id));

    if ($this->resolveCharacterClass($data) !== 'magus') {
      return $this->jsonError('Arcane Cascade is only available to the Magus class.', 403);
    }

    $body = $this->decodeJsonBody($request);
    if ($body instanceof JsonResponse) {
      return $body;
    }
    $action = (string) ($body['action'] ?? '');
    if (!in_array($action, ['enter', 'exit'], TRUE)) {
      return $this->jsonError('action must be "enter" or "exit".');
    }

    try {
      if ($action === 'enter') {
        $damageType = strtolower(trim((string) ($body['damage_type'] ?? '')));
        if ($damageType === '') {
          return $this->jsonError('damage_type is required to enter Arcane Cascade.');
        }
        $data = $this->magusRuntimeService->enterArcaneCascade($data, $damageType);
      }
      else {
        $data = $this->magusRuntimeService->exitArcaneCascade($data);
      }
    }
    catch (\RuntimeException $e) {
      return $this->jsonError($e->getMessage());
    }

    if ($action === 'enter') {
      $data = $this->stanceRuntimeService->enterStance($data, 'arcane_cascade', 1, [], $campaign_id, $entity_ref);
    }
    else {
      $data = $this->stanceRuntimeService->exitStance($data, 'arcane_cascade', [], $campaign_id, $entity_ref);
    }
    if (!$this->saveData($character_id, $data)) {
      return $this->jsonError('Failed to save character data.', 500);
    }
    $stance_summary = $this->actorContextProjectionService->buildStanceSummary($data, $campaign_id, $entity_ref);

    return $this->jsonOk([
      'character_id'           => $character_id,
      'arcane_cascade_active'  => !empty($stance_summary['arcane_cascade_active']),
      'stance_summary'         => $stance_summary,
    ]);
  }

  // ── Eidolon ──────────────────────────────────────────────────────────────

  /**
   * POST /api/character/{character_id}/eidolon
   *
   * Create or update the Eidolon bound to this Summoner.
   * Body: {
   *   "eidolon_type": "angel"|"demon"|"dragon"|"fey"|"plant"|"undead",
   *   "name": "<string>"   // optional display name
   * }
   *
   * Permanently bound to this character_id. Base stats come from
   * SummonerRuntimeService::EIDOLONS['types'][$eidolon_type].
   */
  public function createOrUpdateEidolon(Request $request, int $character_id): JsonResponse {
    $result = $this->loadCharacterOrError($character_id);
    if ($result instanceof JsonResponse) {
      return $result;
    }
    [, $data] = $result;

    if ($this->resolveCharacterClass($data) !== 'summoner') {
      return $this->jsonError('Eidolons are only available to the Summoner class.', 403);
    }

    $body = $this->decodeJsonBody($request);
    if ($body instanceof JsonResponse) {
      return $body;
    }
    $existingType = SummonerRuntimeService::resolveEidolonType($data);
    $requestedType = strtolower(trim((string) ($body['eidolon_type'] ?? '')));
    $eidolonType = $requestedType !== '' ? $requestedType : $existingType;
    if (!$this->isValidEidolonType($eidolonType)) {
      return $this->jsonError('Invalid eidolon_type. Valid: angel, demon, dragon, fey, plant, undead.');
    }

    $existingName = trim((string) ($data['som_state']['eidolon']['name'] ?? ''));
    $requestedName = trim((string) ($body['name'] ?? ''));
    $template = SummonerRuntimeService::EIDOLONS['types'][$eidolonType];

    try {
      $data = $this->summonerRuntimeService->initialize($data);
      if ($existingType === '' || $requestedType !== '') {
        $data = $this->summonerRuntimeService->selectEidolon($data, $eidolonType);
      }
      $data = $this->summonerRuntimeService->manifest($data, FALSE);
    }
    catch (\RuntimeException $e) {
      $status = str_contains($e->getMessage(), 'permanent') ? 409 : 400;
      return $this->jsonError($e->getMessage(), $status);
    }

    $bond_contract = FollowerSubsystemService::buildCreationBondContract(
      FollowerSubsystemService::FOLLOWER_KIND_EIDOLON,
      $character_id
    );
    $name = $requestedName !== ''
      ? $requestedName
      : ($existingName !== '' ? $existingName : (string) $template['name']);
    $data['som_state']['eidolon']['owner_id'] = $character_id;
    $data['som_state']['eidolon']['name'] = $name;
    $data['som_state']['eidolon']['bond_contract'] = $bond_contract;
    $data['som_state']['eidolon']['loyalty_profile'] = (string) ($bond_contract['loyalty_profile'] ?? '');
    $data['som_state']['eidolon']['motivation_profile'] = (string) ($bond_contract['motivation_profile'] ?? '');
    $data['som_state']['eidolon']['psychology_defaults'] = is_array($bond_contract['psychology_defaults'] ?? NULL) ? $bond_contract['psychology_defaults'] : [];

    $actor_record = $this->followerSubsystem->resolveFollowerActorRecord(
      $this->characterCanonicalizer->canonicalizeCharacterData($data),
      (string) $character_id,
      FollowerSubsystemService::FOLLOWER_KIND_EIDOLON
    );
    $data = $this->followerSubsystem->persistActorRecordOnCharacterData(
      $data,
      FollowerSubsystemService::FOLLOWER_KIND_EIDOLON,
      $actor_record
    );
    if (!$this->saveData($character_id, $data)) {
      return $this->jsonError('Failed to save character data.', 500);
    }

    return $this->jsonOk([
      'character_id'    => $character_id,
      'eidolon'         => $data['som_state']['eidolon'],
      'shared_hp_rule'  => SummonerRuntimeService::EIDOLONS['shared_hp_rule'],
      'actor_record'    => $actor_record,
    ]);
  }

  /**
   * PATCH /api/character/{character_id}/eidolon/dismiss
   *
   * Dismiss or return the Eidolon.
   * Body: { "action": "dismiss"|"return" }
   */
  public function dismissEidolon(Request $request, int $character_id): JsonResponse {
    $result = $this->loadCharacterOrError($character_id);
    if ($result instanceof JsonResponse) {
      return $result;
    }
    [, $data] = $result;

    if ($this->resolveCharacterClass($data) !== 'summoner') {
      return $this->jsonError('Eidolons are only available to the Summoner class.', 403);
    }
    if (empty($data['som_state']['eidolon'])) {
      return $this->jsonError('No eidolon bound to this character.', 404);
    }

    $body = $this->decodeJsonBody($request);
    if ($body instanceof JsonResponse) {
      return $body;
    }
    $action = (string) ($body['action'] ?? '');
    if (!in_array($action, ['dismiss', 'return'], TRUE)) {
      return $this->jsonError('action must be "dismiss" or "return".');
    }

    try {
      $data = $this->summonerRuntimeService->initialize($data);
      if (SummonerRuntimeService::resolveEidolonType($data) === '') {
        return $this->jsonError('Eidolon type is not set for this character.');
      }
      $data = $action === 'dismiss'
        ? $this->summonerRuntimeService->dismiss($data)
        : $this->summonerRuntimeService->manifest($data, FALSE);
    }
    catch (\RuntimeException $e) {
      return $this->jsonError($e->getMessage());
    }

    $actor_record = $this->followerSubsystem->resolveFollowerActorRecord(
      $this->characterCanonicalizer->canonicalizeCharacterData($data),
      (string) $character_id,
      FollowerSubsystemService::FOLLOWER_KIND_EIDOLON
    );
    $data = $this->followerSubsystem->persistActorRecordOnCharacterData(
      $data,
      FollowerSubsystemService::FOLLOWER_KIND_EIDOLON,
      $actor_record
    );
    if (!$this->saveData($character_id, $data)) {
      return $this->jsonError('Failed to save character data.', 500);
    }

    return $this->jsonOk([
      'character_id'      => $character_id,
      'eidolon_dismissed' => !empty($data['som_state']['eidolon']['dismissed']),
      'actor_record'      => $actor_record,
    ]);
  }

  // ── Act Together ─────────────────────────────────────────────────────────

  /**
   * POST /api/character/{character_id}/act-together
   *
   * Costs 1 summoner action; the Summoner and Eidolon each take one action.
   * Body: {
   *   "summoner_action": "<action description>",
   *   "eidolon_action":  "<action description>"
   * }
   *
   * The server records the pair for audit but does not simulate the
   * underlying actions (those are handled by their own endpoints).
   */
  public function actTogether(Request $request, int $character_id): JsonResponse {
    $result = $this->loadCharacterOrError($character_id);
    if ($result instanceof JsonResponse) {
      return $result;
    }
    [, $data] = $result;

    if ($this->resolveCharacterClass($data) !== 'summoner') {
      return $this->jsonError('Act Together is only available to the Summoner class.', 403);
    }

    if (empty($data['som_state']['eidolon'])) {
      return $this->jsonError('No eidolon bound to this character.');
    }
    if (!empty($data['som_state']['eidolon']['dismissed'])) {
      return $this->jsonError('Eidolon is dismissed. Return the eidolon before using Act Together.');
    }

    $body = $this->decodeJsonBody($request);
    if ($body instanceof JsonResponse) {
      return $body;
    }
    $summonerAction = $this->normalizeActTogetherAction($body['summoner_action'] ?? NULL);
    $eidolonAction  = $this->normalizeActTogetherAction($body['eidolon_action'] ?? NULL);
    if ($summonerAction === NULL || $eidolonAction === NULL) {
      return $this->jsonError('summoner_action and eidolon_action are both required.');
    }

    try {
      $data = $this->summonerRuntimeService->initialize($data);
      if (SummonerRuntimeService::resolveEidolonType($data) === '') {
        return $this->jsonError('Eidolon type is not set for this character.');
      }
      $packet = $this->summonerRuntimeService->actTogether($summonerAction, $eidolonAction);
    }
    catch (\RuntimeException $e) {
      return $this->jsonError($e->getMessage());
    }

    $data['som_state']['last_act_together'] = $packet + ['timestamp' => time()];
    if (!$this->saveData($character_id, $data)) {
      return $this->jsonError('Failed to save character data.', 500);
    }

    return $this->jsonOk([
      'character_id' => $character_id,
      'act_together' => $data['som_state']['last_act_together'],
      'rule'         => SummonerRuntimeService::EIDOLONS['act_together_rule'],
    ]);
  }

  /**
   * @return array<string, mixed>|null
   */
  private function normalizeActTogetherAction(mixed $action): ?array {
    if (is_string($action)) {
      $action = trim($action);
      return $action === '' ? NULL : ['description' => $action];
    }
    if (is_array($action) && $action !== []) {
      return $action;
    }
    return NULL;
  }

}
