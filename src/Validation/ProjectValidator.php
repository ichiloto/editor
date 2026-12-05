<?php

namespace Ichiloto\Editor\Validation;

use Ichiloto\Editor\Cutscenes\CutsceneType;
use Ichiloto\Editor\Database\TroopEventPageContract;
use Ichiloto\Engine\Entities\Enemies\EnemyHabitat;
use Ichiloto\Engine\Battle\Presentation\BattleFooting;
use Ichiloto\Editor\ProjectConfig;
use Ichiloto\Engine\Messaging\Dialogue\ConditionalDialogue;
use Ichiloto\Engine\Quests\QuestWaymark;
use Ichiloto\Editor\Database\BattleEntryActorResolver;
use Ichiloto\Editor\Database\BattleEntryRuleContract;
use Ichiloto\Editor\Database\InventoryCatalog;
use Ichiloto\Editor\Database\InventoryClaimant;
use Ichiloto\Editor\Database\KnowledgeCommandShape;
use Ichiloto\Editor\Database\PhpDataFile;
use Ichiloto\Editor\Database\ProjectRecord;
use Ichiloto\Editor\Database\ProjectRecordDatabase;
use Ichiloto\Editor\Database\SkitPlaybackFields;
use Ichiloto\Editor\Database\StorybookPlaybackFields;
use Ichiloto\Editor\Database\ReferenceCatalog;
use Ichiloto\Editor\Maps\MapDoors;
use Ichiloto\Editor\Maps\SaveRelocationPlan;
use Ichiloto\Engine\Field\MapDoorReference;
use Ichiloto\Editor\Database\SummonAssignmentDiagnostics;
use Ichiloto\Editor\Database\SuperMoveFields;
use Ichiloto\Editor\Events\CommandMapContext;
use Ichiloto\Editor\Events\ScriptReferenceScope;
use Ichiloto\Editor\Events\ScriptReferenceSource;
use Ichiloto\Editor\Field\MapAreaAuthoring;
use Ichiloto\Editor\Field\MapAreaRefusal;
use Ichiloto\Editor\Field\MapEncounters;
use Ichiloto\Editor\Field\NpcPlacementLifecycle;
use Ichiloto\Editor\Field\ProjectNpc;
use Ichiloto\Editor\ActorStatPreview;
use Ichiloto\Editor\Database\ProjectCatalogs;
use Ichiloto\Editor\EquipmentOptimizationPolicy;
use Ichiloto\Editor\PermanentGrowthCatalog;
use Ichiloto\Editor\Progression\ProjectWorldAbilities;
use Ichiloto\Editor\ProjectActor;
use Ichiloto\Editor\ProjectDirectoryContext;
use Ichiloto\Editor\ProjectQuest;
use Ichiloto\Editor\ProjectMap;
use Ichiloto\Editor\ProjectWorkspace;
use Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog;
use Ichiloto\Engine\Field\EncounterArenaCoverage;
use Ichiloto\Engine\Field\EncounterEntry;
use Ichiloto\Engine\Field\EncounterTable;
use Ichiloto\Engine\Rendering\Tilesets\Tileset;
use Ichiloto\Engine\Core\WorldConditionType;
use Ichiloto\Engine\Core\WorldConditionEvaluator;
use Ichiloto\Engine\Field\DashSettings;
use Ichiloto\Engine\Field\NpcPlacementSet;
use Ichiloto\Engine\Cutscenes\Cinematics\CinematicFramingDefinition;
use Ichiloto\Engine\Cutscenes\Cinematics\CinematicScriptValidator;
use Ichiloto\Engine\Cutscenes\Cinematics\CinematicStageManager;
use Ichiloto\Engine\Field\SkitSpeaker;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandDefinition;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandCatalog;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandField;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandFieldKind;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandReference;
use Ichiloto\Engine\Events\Interpreter\Commands\ScriptCommandRegistry;
use Ichiloto\Engine\Events\Interpreter\EventCommandRequirements;
use Ichiloto\Engine\Events\Interpreter\EventInterpreter;
use Ichiloto\Engine\Events\Interpreter\EventScriptContext;
use Ichiloto\Engine\Events\Interpreter\MovementRouteRunner;
use Ichiloto\Engine\Events\MapEventDefinition;
use Ichiloto\Engine\Events\Triggers\EventCueKind;
use Ichiloto\Engine\Events\Triggers\ScriptEventTrigger;
use Ichiloto\Engine\Events\Triggers\EventCue;
use Ichiloto\Engine\IO\Console\TerminalText;
use Ichiloto\Engine\Progress\Knowledge\KnowledgeRecordType;
use InvalidArgumentException;
use Throwable;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;

/**
 * Checks a project's content for the mistakes that are otherwise found by
 * playing the game.
 *
 * The mistakes worth catching are the quiet ones. A map that declares
 * encounters in a shape the engine cannot read never rolls a fight and never
 * says why; a door that leads to a map that does not exist crashes only when
 * a player walks through it. Both look exactly like a design decision until
 * someone goes looking.
 *
 * @package Ichiloto\Editor\Validation
 */
class ProjectValidator
{
  use CutsceneValidation;

  /** @return Issue[] */
  private function checkPartySize(ProjectWorkspace $workspace): array
  {
    $size = $workspace->getSystemField('battle.partySize');
    if ($size === null) { return []; }
    return is_int($size) && $size >= 1 && $size <= \Ichiloto\Engine\Entities\Party::MAX_BATTLE_SIZE
      ? [] : [Issue::error('assets/Data/system.php', 'Battle party size must be an integer between 1 and 8.', 'Choose a supported battle party size.')];
  }

  /**
   * The trigger classes whose data this knows how to check.
   */
  /**
   * @var InventoryCatalog|null What an inventory reference means in this
   * project, read once per validation run.
   */
  protected ?InventoryCatalog $inventoryCatalog = null;

  /** @var MapDoors|null The doors scripts leave through, read from this run's maps. */
  protected ?MapDoors $doors = null;

  /**
   * @var array<string, mixed>|null The project's knowledge catalogue, read
   * once per validation run so every command check shares one reading.
   */
  protected ?array $knowledgeCatalogData = null;

  /** @var array<string, array<int, mixed>> Common Event payloads for this validation run. */
  protected array $commonEventScripts = [];

  /** Where each NPC can stand at rest, read once per validation run from every authored run. */
  protected ?NpcPlacementLifecycle $placementLifecycle = null;

  /** @var array<string, true> Common Events reached from a first-class cinematic. */
  protected array $cinematicCommonEventIds = [];

  /** @var array<string, true> Common Events reached from a legacy event entry point. */
  protected array $legacyCommonEventIds = [];

  /**
   * @var ProjectWorkspace|null The project being validated, for the catalogues a command names.
   */
  protected ?ProjectWorkspace $validatedWorkspace = null;

  protected function getScriptCommandCatalog(): ScriptCommandCatalog
  {
    return $this->validatedWorkspace?->getScriptCommandCatalog() ?? ScriptCommandRegistry::getCatalog();
  }


  /**
   * The arena keys the project's battle presentation declares, read once per
   * validation; null when it declares no battle presentation, or one that
   * cannot be read ({@see $arenaCatalogProblem}).
   *
   * @var list<string>|null
   */
  protected ?array $arenaKeys = null;

  /** Why the battle presentation cannot be read, or null. */
  protected ?string $arenaCatalogProblem = null;

  /**
   * Each arena's footing and the arena a battle naming none is fought on,
   * read with the arena keys.
   *
   * @var array<string, BattleFooting>
   */
  protected array $arenaFootings = [];
  protected ?string $defaultArena = null;
  /** The battle presentation itself, read with the arena keys, for the terrain variants it draws. */
  protected ?BattlePresentationCatalog $arenaCatalog = null;

  /**
   * Each troop's members with where they live, read once per validation.
   *
   * @var array<string, list<array{enemy: string, habitat: EnemyHabitat}>>
   */
  protected array $troopHabitats = [];

  /** @var array<string, list<string>> The allowed maps by Skit ID, read once per validation. */
  protected array $skitMaps = [];

  /** The project's storybooks as the Engine reads them, read once per validation. */
  protected StorybookValidator $storybooks;

  protected const string TRANSFER_TRIGGER = 'TransferPlayerTrigger';
  protected const string SCRIPT_TRIGGER = 'ScriptEventTrigger';
  /** A project holding both the current and the earlier Super Move catalogue. */
  public const string SUPER_MOVE_CATALOGUES_AMBIGUOUS = 'super_move.catalogues.ambiguous';
  /** An actor whose current and earlier Super Move keys name different Super Moves. */
  public const string ACTOR_SUPER_MOVE_KEYS_DISAGREE = 'actor.super_move.keys_disagree';

  /**
   * Checks a whole project.
   *
   * @param ProjectWorkspace $workspace The project to check.
   * @return Issue[] Everything wrong with it, worst first.
   */
  public function validate(ProjectWorkspace $workspace, ?SaveRelocationPlan $relocation = null): array
  {
    $this->validatedWorkspace = $workspace;
    $this->readArenaKeys($workspace);
    $this->troopHabitats = $this->readTroopHabitats($workspace);
    $this->knowledgeCatalogData = null;
    $this->commonEventScripts = $this->eventScriptsById($workspace);
    $this->placementLifecycle = null;
    $this->skitMaps = $this->readSkitMaps($workspace);
    $this->storybooks = new StorybookValidator($workspace);
    $this->cinematicCommonEventIds = [];
    $this->legacyCommonEventIds = [];

    $this->doors = new MapDoors($workspace);

    try {
      $this->inventoryCatalog = InventoryCatalog::fromWorkspace($workspace);
    } catch (Throwable $throwable) {
      return [Issue::error(
        'assets/Data/Items, Weapons and Armors',
        sprintf('The inventory could not be read: %s', $throwable->getMessage()),
        'Until this is fixed the project has no items, weapons or armors at all.'
      )];
    }

    $issues = [
      ...$this->checkScriptCommandDeclarations($workspace),
      ...$this->checkWorldAbilitySource($workspace),
      ...$this->checkMaps($workspace),
      ...$this->checkQuests($workspace),
      ...$this->checkTroops($workspace),
      ...$this->checkBattleEntryRules($workspace),
      ...$this->checkSkillCatalog($workspace),
      ...$this->checkSuperMoves($workspace),
      ...$this->checkTutorialFollowOns($workspace),
      ...$this->checkItemCatalog($workspace),
      ...$this->checkSummons($workspace),
      ...$this->checkCutscenes($workspace),
      ...$this->checkReferences($workspace),
      ...new AnimationReferenceValidator()->validate($workspace),
      ...new CounterAttackValidator()->validate($workspace),
      ...new ResponseWindowValidator()->validate($workspace),
      ...new InitialEquipmentValidator()->validate($workspace),
      ...new TroopFormationValidator()->validate($workspace),
      ...new BattleTestValidator()->validate($workspace),
      ...$this->checkPartySize($workspace),
      ...new ProgressionValidator()->validate($workspace),
      ...new DashValidator()->validate($workspace),
      ...new MasteryValidator()->validate($workspace),
      ...new IncomeValidator()->validate($workspace),
      ...new WordFormValidator()->validate($workspace),
      ...$this->checkDefinitionIdentities($workspace),
      ...$this->checkActorDefinitions($workspace),
      ...new ActorReferenceValidator()->validate($workspace),
      ...new DialoguePresentationValidator()->validate($workspace),
      ...new SkitBackdropValidator()->validate($workspace),
      ...$this->storybooks->validate(),
      ...new RecordReferenceValidator()->validate($workspace),
      ...$this->checkKnowledgeCatalog($workspace),
      ...$this->checkSpecialProperties($workspace),
      ...$this->checkElements($workspace),
      ...$this->checkTilesets($workspace),
      ...$this->checkPermanentGrowth($workspace),
      ...$this->checkOptimizationPolicy($workspace),
      ...new SaveCompatibilityValidator()->validate($workspace, $relocation),
      ...new ScreenTransitionValidator()->validate($workspace),
      ...new ReachabilityValidator()->validate($workspace),
      ...new EdgeTransferAgreementCheck()->validate($workspace),
      ...new StoryGuidanceValidator()->validate($workspace),
      ...new EffectValidator()->validate($workspace),
    ];

    usort(
      $issues,
      static fn(Issue $a, Issue $b): int => [$a->severity->value, $a->where] <=> [$b->severity->value, $b->where]
    );

    return $issues;
  }

  /**
   * Checks that every inventory definition can be resolved to exactly one
   * thing, and that its policy numbers are ones the runtime accepts.
   *
   * The catalogue records what it could not resolve rather than throwing,
   * so an author can open a project that is already broken; this is where
   * that record becomes something they can read.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues found.
   */
  protected function checkDefinitionIdentities(ProjectWorkspace $workspace): array
  {
    $issues = [];
    $contested = $this->inventoryCatalog->contestedClaimants();

    // An id more than one definition claims: every claimant is named, with
    // the category it was authored in, the aliases it brought, and where it
    // sits in the source, because two definitions under one id are told
    // apart by nothing else.
    foreach ($contested as $id => $claimants) {
      $issues[] = Issue::error(
        'assets/Data/items.php',
        sprintf(
          'The id "%s" is claimed by %d definitions: %s.',
          $id,
          count($claimants),
          implode(' and ', array_map(
            static fn(InventoryClaimant $claimant): string => $claimant->describe(),
            $claimants,
          )),
        ),
        'A stable id must belong to one definition. The runtime refuses the whole catalogue until it does; nothing under any claimant resolves in the editor.'
      );
    }

    foreach ($this->inventoryCatalog->conflicts() as $reference => $claimants) {
      if (isset($contested[$reference])) {
        // Reported above, claimant by claimant.
        continue;
      }

      $issues[] = Issue::error(
        'assets/Data/items.php',
        sprintf('"%s" is claimed by %s.', $reference, implode(' and ', $claimants)),
        'A name or alias must resolve to one definition. Rename one, or drop the duplicate alias.'
      );
    }

    foreach (['items', 'weapons', 'armors'] as $category) {
      $database = $workspace->getRecordDatabase($category);

      if (! $database instanceof ProjectRecordDatabase) {
        continue;
      }

      // Every bound a definition has -- the sell rate, the accuracy and
      // critical modifiers, the affinity factors -- is enforced by the
      // engine's own constructors, which refuse to build a definition that
      // breaks one. Re-checking them here would be a second opinion about
      // the same rule; what the editor adds is that a name must resolve to
      // one definition, which nothing else checks.
      unset($database);
    }

    return $issues;
  }

  /**
   * Checks the identities and natures a project's actors declare.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues found.
   */
  protected function checkActorDefinitions(ProjectWorkspace $workspace): array
  {
    $issues = [];
    $seen = [];
    $statKeys = ActorStatPreview::statKeys();

    // What an actor's Attack command may use, by the rule its picker offers.
    $attackSkills = new ReferenceCatalog($workspace)->valuesFor('attack_skills');
    $superMoves = new ReferenceCatalog($workspace)->valuesFor(SuperMoveFields::CATEGORY);

    foreach ($workspace->actorDatabase->getActors() as $actor) {
      $where = sprintf('actor %s', $actor->getName());
      $id = $actor->getDefinitionId();

      $identityKey = strtolower($id);
      if ($id !== '' && isset($seen[$identityKey])) {
        $issues[] = Issue::error(
          $where,
          sprintf('Two actors resolve to the identity "%s".', $id),
          'A save restores an actor by this identity. Give each one its own.'
        );
      }

      if ($id !== '') { $seen[$identityKey] = true; }

      if (! $actor->hasDefinitionId()) {
        $issues[] = Issue::error($where, 'Actor has no explicit stable id.',
          'For an absent id, use Freeze current name as ID in the actor editor or the CLI validation migration before renaming. Malformed explicit ids require manual correction; no file is repaired automatically.');
      }

      if ($actor->getAttackStyle() !== '' && ProjectActor::findAttackStyleType($actor->getAttackStyle()) === null) {
        $issues[] = Issue::error(
          $where,
          sprintf('Its attack style "%s" is not a weapon type the Engine knows.', $actor->getAttackStyle()),
          'Choose one on the Attack Style row, or remove it to fight unarmed.'
        );
      }

      if ($actor->getAttackSkill() !== '' && ! in_array($actor->getAttackSkill(), $attackSkills, true)) {
        $issues[] = Issue::error(
          $where,
          sprintf('Its attack skill "%s" is not a basic skill usable in battle.', $actor->getAttackSkill()),
          'Choose one on the Attack Skill row, or clear it for the built-in attack.'
        );
      }

      $variants = $actor->getNaturalVariants();
      $issues = [...$issues, ...$this->checkActorSuperMove($actor, $where, $superMoves)];
      $default = $actor->getDefaultNaturalVariantId();

      if ($variants !== [] && ($default === null || ! isset($variants[$default]))) {
        $issues[] = Issue::error(
          $where,
          $default === null
            ? 'It declares natural variants but no default.'
            : sprintf('Its default natural variant "%s" is not one it declares.', $default),
          'The runtime refuses to build an actor whose default variant it cannot find.'
        );
      }

      if ($variants === [] && $default !== null) {
        $issues[] = Issue::error(
          $where,
          sprintf('It names the default natural variant "%s" but declares no variants.', $default),
          'Declare the variant, or remove the default.'
        );
      }

      $sets = ['actorNaturalAdjustments' => $actor->getActorNaturalAdjustments()];

      foreach ($variants as $variantId => $adjustments) {
        $sets[sprintf('variant %s', $variantId)] = $adjustments;
      }

      foreach ($sets as $label => $adjustments) {
        foreach (array_keys($adjustments) as $key) {
          if (! in_array($key, $statKeys, true)) {
            $issues[] = Issue::error(
              $where,
              sprintf('Its %s adjusts "%s", which is not a stat the runtime resolves.', $label, $key),
              sprintf('Use one of: %s.', implode(', ', $statKeys))
            );
          }
        }
      }
    }

    return $issues;
  }

  /**
   * Checks that a knowledge catalogue points only at things it declares.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues found.
   */
  /**
   * Checks every tileset as the Engine reads it, unsaved edits included:
   * one the Engine refuses leaves every map that names it without its
   * pieces and graphics, used by a map yet or not. Terrain kinds still
   * awaiting their art are listed.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues found.
   */
  protected function checkTilesets(ProjectWorkspace $workspace): array
  {
    $issues = [];

    foreach ($workspace->getRecordDatabase('tilesets')?->getRecords() ?? [] as $record) {
      try {
        $tileset = Tileset::fromArray($record->recordId, (array) $record->toArray());
        // A kind whose art is still to be drawn paints its glyph alone, by an authored state, until its autotile is bound.
        $awaiting = array_filter($tileset->kinds, static fn(\Ichiloto\Engine\Rendering\Tilesets\TerrainKind $kind): bool => $kind->awaitingArt);
        if ($awaiting !== []) {
          $issues[] = Issue::warning(
            sprintf('assets/%s/%s.php', Tileset::DIRECTORY, $record->recordId),
            sprintf('%d terrain %s awaiting art: %s. Maps show %s glyph graphically.', count($awaiting), count($awaiting) === 1 ? 'kind is' : 'kinds are',
              implode(', ', array_map(static fn($kind): string => $kind->name, $awaiting)), count($awaiting) === 1 ? 'its' : 'their'),
            'Bind each kind\'s autotile in Database > Tilesets once its art is drawn.',
          );
        }
      } catch (InvalidArgumentException $refused) {
        $issues[] = Issue::error(
          sprintf('assets/%s/%s.php', Tileset::DIRECTORY, $record->recordId),
          $refused->getMessage(),
          'Correct it in Database > Tilesets.',
        );
      }
    }

    return $issues;
  }

  /**
   * Checks the project's elements as the game reads them at start: a name
   * twice, or an empty one, stops the game from starting at all.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues found.
   */
  protected function checkElements(ProjectWorkspace $workspace): array
  {
    try {
      $workspace->getElementIdentities();
    } catch (InvalidArgumentException $refused) {
      return [Issue::error('assets/Data/system.php elements', $refused->getMessage(), 'Give each element one distinct name in Types.')];
    }

    return [];
  }

  /**
   * Checks the special properties a project's equipment declares.
   *
   * The runtime carries a special property as a shape it does not interpret,
   * and Optimize weighs it by the `type` inside it. A property with no type
   * is therefore weighed by nothing and read by nothing, and one that is not
   * a set of keys and values is not the shape at all.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] What is wrong with them.
   */
  protected function checkSpecialProperties(ProjectWorkspace $workspace): array
  {
    $issues = [];

    foreach (InventoryCatalog::CATEGORIES as $category) {
      $database = $workspace->getRecordDatabase($category);

      if (! $database instanceof ProjectRecordDatabase) {
        continue;
      }

      foreach ($database->getRecords() as $record) {
        $property = $record->get('specialProperty');

        if ($property === null) {
          continue;
        }

        $name = trim(strval($record->get('name') ?? '')) ?: 'an unnamed definition';

        if (! is_array($property)) {
          $issues[] = Issue::error(
            'assets/Data/items.php',
            sprintf('The special property on %s is not a set of keys and values.', $name)
          );

          continue;
        }

        if (trim(strval($property['type'] ?? '')) === '') {
          $issues[] = Issue::error(
            'assets/Data/items.php',
            sprintf('The special property on %s names no type.', $name),
            'Optimize weighs a special property by its type; one without is weighed by nothing.'
          );
        }

        if (array_key_exists('parameters', $property) && ! is_array($property['parameters'])) {
          $issues[] = Issue::error(
            'assets/Data/items.php',
            sprintf('The special property parameters on %s are not a set of keys and values.', $name)
          );
        }
      }
    }

    return $issues;
  }

  /**
   * Checks the permanent growth a project defines.
   *
   * Every rule is the engine's own, run rather than restated: a definition
   * is built through `PermanentStatModifier` and granted into a real
   * `PermanentGrowthLedger`, so an empty identity, a stat the runtime does
   * not have, an amount that is not an integer, missing provenance, and an
   * id two definitions disagree over all fail here exactly where they would
   * fail in the game, and are reported in the engine's words.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] What is wrong with it.
   */
  protected function checkPermanentGrowth(ProjectWorkspace $workspace): array
  {
    $where = PermanentGrowthCatalog::RELATIVE_PATH;

    try {
      $file = $workspace->catalogs->readData(PermanentGrowthCatalog::ASSET_PATH);
    } catch (Throwable $throwable) {
      return [Issue::error($where, 'The definitions could not be loaded: ' . $throwable->getMessage())];
    }

    if (! $file['exists']) {
      return [];
    }

    $payload = $file['payload'];

    if (! is_array($payload)) {
      return [Issue::error($where, 'The file must return a list of definitions.')];
    }

    $issues = [];

    foreach (array_values($payload) as $index => $entry) {
      if (is_array($entry) && ! is_array($entry['metadata'] ?? [])) {
        $issues[] = Issue::error(
          $where,
          sprintf('Definition %d carries metadata that is not a set of keys and values.', $index),
          'Project-owned metadata rides along with a grant; anything else the runtime will not carry.'
        );
      }
    }

    foreach (array_values($payload) as $index => $entry) {
      foreach (is_array($entry) && is_array($entry['metadata'] ?? null) ? $entry['metadata'] : [] as $key => $value) {
        if (! is_string($key) || trim($key) === '') {
          $issues[] = Issue::error(
            $where,
            sprintf('Definition %d has metadata under a key that is not a name.', $index)
          );
        }
      }
    }

    $catalog = PermanentGrowthCatalog::fromPayload($payload);

    foreach ($catalog->faults() as $fault) {
      $issues[] = Issue::error(
        $where,
        sprintf(
          '%s: %s',
          $fault['id'] === '' ? sprintf('Definition %d', $fault['index']) : $fault['id'],
          $fault['message']
        ),
        'The runtime raises this itself the moment the grant is made.'
      );
    }

    foreach ($catalog->repeats() as $id) {
      $issues[] = Issue::warning(
        $where,
        sprintf('"%s" is defined more than once with identical content.', $id),
        'The runtime grants it once and treats the repeat as already done, so the second definition does nothing.'
      );
    }

    return $issues;
  }

  /**
   * Checks the Optimize policy a project declares.
   *
   * The scoring rules are the engine's, so the policy is handed to the
   * engine's own constructor and whatever it refuses is reported in its own
   * words. What is checked here instead is the part the engine cannot know:
   * whether a weight, an exclusion or an outcome names something this
   * project actually has, because one that does not is silently never looked
   * up and reads exactly like a policy that is working.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] What is wrong with it.
   */
  protected function checkOptimizationPolicy(ProjectWorkspace $workspace): array
  {
    $where = EquipmentOptimizationPolicy::RELATIVE_PATH;

    try {
      $file = $workspace->catalogs->readData(EquipmentOptimizationPolicy::ASSET_PATH);
    } catch (Throwable $throwable) {
      return [Issue::error($where, 'The policy could not be loaded: ' . $throwable->getMessage())];
    }

    if (! $file['exists']) {
      return [];
    }

    $policy = $file['payload'];

    if (! is_array($policy)) {
      return [Issue::error($where, 'The file must return the policy as an array.')];
    }

    $issues = [];

    foreach (array_keys($policy) as $key) {
      if (! in_array(strval($key), EquipmentOptimizationPolicy::KEYS, true)) {
        $issues[] = Issue::warning(
          $where,
          sprintf('"%s" is not part of the policy the runtime reads.', strval($key)),
          'Nothing reads it, so whatever it says has no effect on what Optimize chooses.'
        );
      }
    }

    if (EquipmentOptimizationPolicy::isAvailable() && EquipmentOptimizationPolicy::enginePolicyFor($workspace) === null) {
      // The engine refuses a weight key it does not have and a weight that
      // is not an integer, by throwing rather than by ignoring them.
      $issues[] = Issue::error(
        $where,
        $this->describePolicyRefusal($workspace),
        'Until this is fixed the game falls back to the legacy equal-weight policy.'
      );
    }

    $references = new ReferenceCatalog($workspace);
    $roles = array_map(mb_strtolower(...), $references->valuesFor('classes'));
    $slots = EquipmentOptimizationPolicy::slotKeys();

    foreach (['roleStatWeights' => $roles, 'slotStatWeights' => $slots] as $key => $known) {
      foreach (array_keys(is_array($policy[$key] ?? null) ? $policy[$key] : []) as $scope) {
        if (! in_array(mb_strtolower(strval($scope)), $known, true)) {
          $issues[] = Issue::warning(
            $where,
            sprintf('%s narrows to "%s", which this project does not have.', $key, strval($scope)),
            'No character or slot ever matches it, so those weights are never applied.'
          );
        }
      }
    }

    foreach (is_array($policy['roleSlotStatWeights'] ?? null) ? $policy['roleSlotStatWeights'] : [] as $role => $scoped) {
      if (! in_array(mb_strtolower(strval($role)), $roles, true)) {
        $issues[] = Issue::warning(
          $where,
          sprintf('roleSlotStatWeights narrows to the role "%s", which this project does not have.', strval($role)),
          'No character ever matches it, so those weights are never applied.'
        );
      }

      foreach (array_keys(is_array($scoped) ? $scoped : []) as $slot) {
        if (! in_array(mb_strtolower(strval($slot)), $slots, true)) {
          $issues[] = Issue::warning(
            $where,
            sprintf('roleSlotStatWeights narrows to the slot "%s", which is not a kind of slot.', strval($slot)),
            'No slot ever matches it, so those weights are never applied.'
          );
        }
      }
    }

    $elements = array_map(mb_strtolower(...), $references->valuesFor('elements'));

    foreach (array_keys(is_array($policy['elementOutcomeWeights'] ?? null) ? $policy['elementOutcomeWeights'] : []) as $name) {
      $complaint = $this->describeOutcomeName(strval($name), $elements);

      if ($complaint !== null) {
        $issues[] = Issue::warning($where, $complaint, 'The runtime never composes that name, so the weight is never looked up.');
      }
    }

    $properties = array_map(mb_strtolower(...), $references->valuesFor('equipment_special_properties'));

    foreach (array_keys(is_array($policy['specialPropertyWeights'] ?? null) ? $policy['specialPropertyWeights'] : []) as $property) {
      if (! in_array(mb_strtolower(strval($property)), $properties, true)) {
        $issues[] = Issue::warning(
          $where,
          sprintf('No equipment carries the special property "%s".', strval($property)),
          'Nothing scores it, so the weight has no effect on what Optimize chooses.'
        );
      }
    }

    return [...$issues, ...$this->checkOptimizationExclusions($workspace, $policy, $references)];
  }

  /**
   * Checks that each exclusion names something automatic selection could
   * otherwise have taken.
   *
   * @param ProjectWorkspace $workspace The project.
   * @param array<string, mixed> $policy The authored policy.
   * @param ReferenceCatalog $references What the project has.
   * @return Issue[] What is wrong with it.
   */
  protected function checkOptimizationExclusions(
    ProjectWorkspace $workspace,
    array $policy,
    ReferenceCatalog $references
  ): array
  {
    $where = EquipmentOptimizationPolicy::RELATIVE_PATH;
    $vocabularies = [
      'excludedDefinitionIds' => ['an item', $references->valuesFor('inventory')],
      'excludedAvailabilities' => ['an availability', $references->valuesFor('equipment_availabilities')],
      'excludedAcquisitionPolicies' => ['an acquisition policy', $references->valuesFor('equipment_acquisition_policies')],
    ];
    $issues = [];

    foreach ($vocabularies as $key => [$noun, $known]) {
      $known = array_map(mb_strtolower(...), $known);

      foreach (is_array($policy[$key] ?? null) ? $policy[$key] : [] as $value) {
        $value = is_scalar($value) ? trim(strval($value)) : '';

        if ($value === '') {
          $issues[] = Issue::warning(
            $where,
            sprintf('%s holds an exclusion that names nothing.', $key),
            'It excludes nothing; finish naming it or remove it.'
          );

          continue;
        }

        if (! in_array(mb_strtolower($value), $known, true)) {
          $issues[] = Issue::warning(
            $where,
            sprintf('"%s" is excluded, but this project has no such %s.', $value, $noun),
            'Nothing matches it, so the exclusion has no effect.'
          );
        }
      }
    }

    return $issues;
  }

  /**
   * Returns why the engine refused to build the declared policy, in its own
   * words.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return string The message.
   */
  protected function describePolicyRefusal(ProjectWorkspace $workspace): string
  {
    $declared = EquipmentOptimizationPolicy::declaredIn($workspace) ?? [];

    try {
      new \Ichiloto\Engine\Entities\EquipmentOptimization\DeclaredEquipmentOptimizationPolicy(
        statWeights: is_array($declared['statWeights'] ?? null) ? $declared['statWeights'] : [],
        roleStatWeights: is_array($declared['roleStatWeights'] ?? null) ? $declared['roleStatWeights'] : [],
        slotStatWeights: is_array($declared['slotStatWeights'] ?? null) ? $declared['slotStatWeights'] : [],
        roleSlotStatWeights: is_array($declared['roleSlotStatWeights'] ?? null) ? $declared['roleSlotStatWeights'] : [],
        elementOutcomeWeights: is_array($declared['elementOutcomeWeights'] ?? null) ? $declared['elementOutcomeWeights'] : [],
        specialPropertyWeights: is_array($declared['specialPropertyWeights'] ?? null) ? $declared['specialPropertyWeights'] : [],
      );
    } catch (Throwable $throwable) {
      return sprintf('The runtime refuses this policy: %s', $throwable->getMessage());
    }

    return 'The runtime refuses this policy.';
  }

  /**
   * Returns why a composed outcome name will never be looked up, or null
   * when it will be.
   *
   * @param string $name The authored name.
   * @param string[] $elements The project's elements, lowercased.
   * @return string|null The complaint.
   */
  protected function describeOutcomeName(string $name, array $elements): ?string
  {
    $parts = explode(':', mb_strtolower($name));
    $element = $parts[1] ?? '';
    $namesAnElement = $element === EquipmentOptimizationPolicy::ANY_ELEMENT
      || $elements === []
      || in_array($element, $elements, true);

    if (count($parts) === 2 && $parts[0] === 'offence') {
      return $namesAnElement
        ? null
        : sprintf('"%s" weighs dealing "%s", which this project does not have as an element.', $name, $element);
    }

    if (count($parts) === 3 && $parts[0] === 'defence') {
      if (! in_array($parts[2], EquipmentOptimizationPolicy::OUTCOMES, true)) {
        return sprintf(
          '"%s" weighs the outcome "%s", which is not one an affinity comes to (%s).',
          $name,
          $parts[2],
          implode(', ', EquipmentOptimizationPolicy::OUTCOMES)
        );
      }

      return $namesAnElement
        ? null
        : sprintf('"%s" weighs "%s", which this project does not have as an element.', $name, $element);
    }

    return sprintf(
      '"%s" is not a name the runtime composes (offence:<element> or defence:<element>:<outcome>).',
      $name
    );
  }

  protected function checkKnowledgeCatalog(ProjectWorkspace $workspace): array
  {
    try {
      $file = $workspace->catalogs->readData(ProjectCatalogs::KNOWLEDGE_FILE);
    } catch (Throwable $throwable) {
      return [Issue::error('assets/Data/knowledge.php', 'The catalogue could not be loaded: ' . $throwable->getMessage())];
    }

    if (! $file['exists']) {
      return [];
    }

    $catalog = $file['payload'];

    if (! is_array($catalog)) {
      return [Issue::error('assets/Data/knowledge.php', 'The catalogue must return an array.')];
    }

    $where = 'assets/Data/knowledge.php';
    $issues = [];

    // Author truth is for the private repository, not for a file the
    // runtime ships and a player's save can read.
    foreach (['private', 'privateTruth', 'authorTruth', 'spoilerTruth'] as $forbidden) {
      if (array_key_exists($forbidden, $catalog)) {
        $issues[] = Issue::error(
          $where,
          sprintf('It carries a "%s" section.', $forbidden),
          'The runtime refuses to load it, and it would ship what only the author should know.'
        );
      }
    }

    $summons = $workspace->cutscenes?->ids(CutsceneType::SUMMON) ?? [];
    $recordTypes = [];
    foreach ((array) ($catalog['recordTypes'] ?? []) as $entry) {
      try {
        $recordTypes[] = KnowledgeRecordType::fromEntry($entry)->id;
      } catch (InvalidArgumentException) {
        // checkKnowledgeIdentities() reports an entry the runtime cannot read.
      }
    }
    $subjectIds = [];

    foreach ((array) ($catalog['subjects'] ?? []) as $index => $subject) {
      if (! is_array($subject)) {
        $issues[] = Issue::error($where, sprintf('Subject %s is not a structured record.', strval($index)));
        continue;
      }

      $id = trim(strval($subject['id'] ?? ''));
      $label = $id === '' ? sprintf('subject %s', strval($index)) : $id;

      if ($id === '') {
        $issues[] = Issue::error($where, sprintf('Subject %s has no id.', strval($index)), 'Every subject is resolved by a stable id.');
      } elseif (isset($subjectIds[$id])) {
        $issues[] = Issue::error($where, sprintf('Subject id "%s" is declared more than once.', $id));
      } else {
        $subjectIds[$id] = true;
      }

      $type = trim(strval($subject['recordType'] ?? ''));

      if ($type === '' || ! in_array($type, $recordTypes, true)) {
        $issues[] = Issue::error(
          $where,
          sprintf('%s has the record type "%s", which the catalogue does not declare.', $label, $type),
          'Add it to recordTypes, or choose one that is there.'
        );
      }

      if (trim(strval($subject['quickCard'] ?? '')) === '') {
        $issues[] = Issue::warning($where, sprintf('%s has no quick card yet.', $label),
          'Its record lists and counts without one; write it when its wording is ready.');
      }

      $summon = trim(strval($subject['summon'] ?? ''));
      if ($summon !== '' && ! in_array($summon, $summons, true)) {
        $issues[] = Issue::warning($where, sprintf('%s is a record of the summon "%s", which the project does not have.', $label, $summon),
          'Its record shows no Summon Info until it names a summon the project has.');
      }
    }

    foreach ((array) ($catalog['subjects'] ?? []) as $subject) {
      if (! is_array($subject)) {
        continue;
      }

      $label = trim(strval($subject['id'] ?? '(unnamed)'));

      foreach ((array) ($subject['relationships'] ?? []) as $relationship) {
        $related = is_array($relationship) ? trim(strval($relationship['subject'] ?? '')) : '';

        if ($related === '' || ! isset($subjectIds[$related])) {
          $issues[] = Issue::error(
            $where,
            sprintf('%s is related to "%s", which the catalogue does not declare.', $label, $related),
            'The runtime refuses a relationship it cannot resolve.'
          );
        }
      }
    }

    foreach ((array) ($catalog['enemyMappings'] ?? []) as $enemy => $subjectId) {
      if (! isset($subjectIds[trim(strval($subjectId))])) {
        $issues[] = Issue::error(
          $where,
          sprintf('The enemy "%s" maps to the subject "%s", which the catalogue does not declare.', strval($enemy), strval($subjectId)),
          'Defeating it would record knowledge of nothing.'
        );
      }
    }

    $reportIds = [];

    foreach ((array) ($catalog['reports'] ?? []) as $index => $report) {
      if (! is_array($report)) {
        $issues[] = Issue::error($where, sprintf('Report %s is not a structured record.', strval($index)));
        continue;
      }

      $id = trim(strval($report['id'] ?? ''));
      $label = $id === '' ? sprintf('report %s', strval($index)) : $id;

      if ($id === '') {
        $issues[] = Issue::error($where, sprintf('Report %s has no id.', strval($index)));
      } elseif (isset($reportIds[$id])) {
        $issues[] = Issue::error($where, sprintf('Report id "%s" is declared more than once.', $id));
      } else {
        $reportIds[$id] = true;
      }

      $subjectId = trim(strval($report['subject'] ?? ''));

      if (! isset($subjectIds[$subjectId])) {
        $issues[] = Issue::error(
          $where,
          sprintf('%s concerns the subject "%s", which the catalogue does not declare.', $label, $subjectId),
          'A report is unlocked against a subject the party can know.'
        );
      }
    }

    foreach ((array) ($catalog['reports'] ?? []) as $report) {
      foreach (is_array($report) ? (array) ($report['disagreesWith'] ?? []) : [] as $other) {
        if (! isset($reportIds[trim(strval($other))])) {
          $issues[] = Issue::warning(
            $where,
            sprintf('Report "%s" disagrees with "%s", which the catalogue does not declare.', trim(strval($report['id'] ?? '')), strval($other)),
            'The disagreement will never be shown.'
          );
        }
      }
    }

    return [...$issues, ...$this->checkKnowledgeIdentities($catalog, $where)];
  }

  /**
   * Checks one knowledge command against what the runtime does with it.
   *
   * `KnowledgeProgressService::apply()` reads a different set of the command
   * for each operation and raises on what it cannot use: an unknown
   * operation, an id that is not stable, a confidence outside zero to one, a
   * report that is not the subject's, an observation the subject does not
   * author, or a report superseded by itself. Each of those is a crash in
   * play, so each is reported here instead.
   *
   * @param array<string, mixed> $command The authored command.
   * @param string $where The file being checked.
   * @return Issue[] What is wrong with it.
   */
  protected function checkKnowledgeCommand(array $command, string $where): array
  {
    $operation = trim(strval($command['operation'] ?? ''));

    if (! in_array($operation, KnowledgeCommandShape::operations(), true)) {
      return [Issue::error(
        $where,
        sprintf('Its knowledge operation "%s" is not one the runtime performs.', $operation !== '' ? $operation : '(empty)'),
        sprintf('The runtime performs: %s.', implode(', ', KnowledgeCommandShape::operations()))
      )];
    }

    $issues = [];
    $catalog = $this->knowledgeCatalogData();
    $fields = KnowledgeCommandShape::fieldNamesFor($operation);
    $subjectId = trim(strval($command['subject'] ?? ''));

    foreach ($fields as $field) {
      // Source and confidence both have runtime defaults, so an absent one
      // is authored, not missing.
      if (in_array($field, ['source', 'confidence'], true)) {
        continue;
      }

      if (trim(strval($command[$field] ?? '')) === '') {
        $issues[] = Issue::error(
          $where,
          sprintf('Its knowledge %s command names no %s.', $operation, $field),
          sprintf('%s reads %s.', $operation, implode(', ', $fields))
        );
      }
    }

    if (isset($command['confidence']) && in_array('confidence', $fields, true)) {
      $confidence = $command['confidence'];

      if (! is_numeric($confidence) || floatval($confidence) < 0.0 || floatval($confidence) > 1.0) {
        $issues[] = Issue::error(
          $where,
          sprintf('Its knowledge confidence "%s" is not between 0 and 1.', strval(is_scalar($confidence) ? $confidence : '')),
          'The runtime raises on anything else.'
        );
      }
    }

    if ($catalog === []) {
      // Nothing to check references against; the catalogue's own checks
      // report why it could not be read.
      return $issues;
    }

    $subjects = $this->knowledgeIdsIn($catalog, 'subjects');
    $reports = $this->knowledgeReportSubjects($catalog);

    if ($subjectId !== '' && ! isset($subjects[$subjectId])) {
      $issues[] = Issue::error(
        $where,
        sprintf('Its knowledge command names the subject "%s", which the catalogue does not declare.', $subjectId)
      );
    }

    foreach (['report', 'replacement'] as $field) {
      $reportId = in_array($field, $fields, true) ? trim(strval($command[$field] ?? '')) : '';

      if ($reportId === '') {
        continue;
      }

      if (! array_key_exists($reportId, $reports)) {
        $issues[] = Issue::error(
          $where,
          sprintf('Its knowledge command names the report "%s", which the catalogue does not declare.', $reportId)
        );

        continue;
      }

      if ($subjectId !== '' && $reports[$reportId] !== $subjectId) {
        $issues[] = Issue::error(
          $where,
          sprintf('The report "%s" belongs to "%s", not to "%s".', $reportId, $reports[$reportId], $subjectId),
          'The runtime refuses a report that is not the subject\'s.'
        );
      }
    }

    if ($operation === 'supersede_report'
      && trim(strval($command['report'] ?? '')) !== ''
      && trim(strval($command['report'] ?? '')) === trim(strval($command['replacement'] ?? ''))) {
      $issues[] = Issue::error(
        $where,
        'Its knowledge command supersedes a report with itself.',
        'The runtime requires a different report.'
      );
    }

    if ($operation === 'observe' && $subjectId !== '') {
      $observation = trim(strval($command['observation'] ?? ''));
      $authored = $subjects[$subjectId] ?? [];

      if ($observation !== '' && $authored !== [] && ! in_array($observation, $authored, true)) {
        $issues[] = Issue::error(
          $where,
          sprintf('The observation "%s" is not authored for "%s".', $observation, $subjectId),
          'The runtime refuses an observation the subject does not declare.'
        );
      }
    }

    return $issues;
  }

  /**
   * Returns the project's knowledge catalogue, read once per validation run.
   *
   * @return array<string, mixed> The catalogue.
   */
  protected function knowledgeCatalogData(): array
  {
    if ($this->knowledgeCatalogData !== null) {
      return $this->knowledgeCatalogData;
    }

    try {
      return $this->knowledgeCatalogData = $this->validatedWorkspace?->catalogs->readKnowledgeData() ?? [];
    } catch (Throwable) {
      return $this->knowledgeCatalogData = [];
    }
  }

  /**
   * Returns a catalogue section's ids, each with the observations it
   * authors.
   *
   * @param array<string, mixed> $catalog The catalogue.
   * @param string $section The section.
   * @return array<string, string[]> Observations by id.
   */
  protected function knowledgeIdsIn(array $catalog, string $section): array
  {
    $ids = [];

    foreach ((array) ($catalog[$section] ?? []) as $entry) {
      if (! is_array($entry)) {
        continue;
      }

      $id = trim(strval($entry['id'] ?? ''));

      if ($id !== '') {
        $ids[$id] = array_values(array_filter(array_map(
          static fn(mixed $observation): string => is_scalar($observation) ? trim(strval($observation)) : '',
          is_array($entry['observations'] ?? null) ? $entry['observations'] : [],
        ), static fn(string $observation): bool => $observation !== ''));
      }
    }

    return $ids;
  }

  /**
   * Returns which subject each report concerns.
   *
   * @param array<string, mixed> $catalog The catalogue.
   * @return array<string, string> Subject id by report id.
   */
  protected function knowledgeReportSubjects(array $catalog): array
  {
    $reports = [];

    foreach ((array) ($catalog['reports'] ?? []) as $entry) {
      $id = is_array($entry) ? trim(strval($entry['id'] ?? '')) : '';

      if ($id !== '') {
        $reports[$id] = trim(strval($entry['subject'] ?? ''));
      }
    }

    return $reports;
  }

  /**
   * Checks the identities and vocabularies a knowledge catalogue declares.
   *
   * The runtime holds every knowledge id to one shape through
   * `KnowledgeIdentity::require()`, and refuses the whole catalogue when one
   * does not match -- so an id that is merely unusual here is a project that
   * will not load there.
   *
   * @param array<string, mixed> $catalog The catalogue.
   * @param string $where The file being checked.
   * @return Issue[] What is wrong with it.
   */
  protected function checkKnowledgeIdentities(array $catalog, string $where): array
  {
    $issues = [];
    $recordTypes = [];

    foreach ((array) ($catalog['recordTypes'] ?? []) as $index => $entry) {
      $type = is_scalar($entry) ? trim(strval($entry)) : (is_array($entry) && is_scalar($entry['id'] ?? null) ? trim(strval($entry['id'])) : '');

      if ($type === '') {
        $issues[] = Issue::error($where, sprintf('Record type %s is empty.', strval($index)));

        continue;
      }

      if (is_array($entry) && array_diff(array_keys($entry), ['id', 'label']) !== []) {
        $issues[] = Issue::error($where, sprintf('Record type "%s" holds more than its id and label.', $type),
          'The runtime refuses the catalogue until it is only an id, or an id with a label.');
      }

      if (isset($recordTypes[$type])) {
        $issues[] = Issue::warning(
          $where,
          sprintf('Record type "%s" is declared more than once.', $type),
          'The runtime keeps one of them; the repeat does nothing.'
        );
      }

      $recordTypes[$type] = true;
    }

    foreach ([
      'subjects' => 'subject id',
      'reports' => 'report id',
    ] as $section => $label) {
      foreach ((array) ($catalog[$section] ?? []) as $entry) {
        $id = is_array($entry) ? trim(strval($entry['id'] ?? '')) : '';
        $complaint = $this->describeKnowledgeIdentity($id, $label);

        if ($complaint !== null) {
          $issues[] = Issue::error($where, $complaint, 'The runtime refuses the whole catalogue over one.');
        }

        foreach (is_array($entry) && is_array($entry['observations'] ?? null) ? $entry['observations'] : [] as $observation) {
          $complaint = $this->describeKnowledgeIdentity(
            is_scalar($observation) ? trim(strval($observation)) : '',
            sprintf('observation id on %s', $id === '' ? 'a subject' : $id),
          );

          if ($complaint !== null) {
            $issues[] = Issue::error($where, $complaint);
          }
        }
      }
    }

    foreach ((array) ($catalog['enemyMappings'] ?? []) as $enemy => $subjectId) {
      if (trim(strval($enemy)) === '') {
        $issues[] = Issue::error($where, 'An enemy mapping names no enemy.', 'It can never match a battler.');
      }

      $complaint = $this->describeKnowledgeIdentity(
        is_scalar($subjectId) ? trim(strval($subjectId)) : '',
        sprintf('mapped subject id for "%s"', strval($enemy)),
      );

      if ($complaint !== null) {
        $issues[] = Issue::error($where, $complaint, 'The runtime refuses the whole catalogue over one.');
      }
    }

    return $issues;
  }

  /**
   * Returns why a knowledge id is not one the runtime accepts, or null when
   * it is.
   *
   * @param string $id The authored id.
   * @param string $label What the id is for.
   * @return string|null The complaint.
   */
  protected function describeKnowledgeIdentity(string $id, string $label): ?string
  {
    if ($id === '') {
      return sprintf('A %s is missing.', $label);
    }

    // The runtime's own shape: lowercase segments of letters and numbers,
    // joined by a dot, an underscore or a hyphen.
    if (preg_match('/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/', $id) !== 1) {
      return sprintf(
        'The %s "%s" is not a stable id: lowercase letters and numbers, joined by dots, underscores or hyphens.',
        $label,
        $id,
      );
    }

    return null;
  }

  /**
   * Checks optional troop-level battle policy without requiring older data
   * sets to declare it. The runtime defaults an omitted policy to allowed.
   *
   * @return Issue[]
   */
  protected function checkTroops(ProjectWorkspace $workspace): array
  {
    $database = $workspace->getRecordDatabase('troops');

    if (! $database instanceof ProjectRecordDatabase) {
      return [];
    }

    $issues = [];

    foreach ($database->getRecords() as $record) {
      $policy = $record->get('escapePolicy');

      if ($policy === null || $policy === '') {
        continue;
      }

      if (! is_string($policy) || ! in_array($policy, ['allowed', 'forbidden'], true)) {
        $name = trim(strval($record->get('name') ?? '')) ?: '(unnamed)';
        $issues[] = Issue::error(
          'troop ' . $name,
          sprintf('It has invalid escapePolicy "%s".', is_scalar($policy) ? strval($policy) : get_debug_type($policy)),
          'Use allowed or forbidden, or omit the field to use the allowed default.',
        );
      }
    }

    foreach ($database->getRecords() as $record) {
      $problem = is_array($record->toArray())
        ? TroopEventPageContract::findProblem((array) $record->toArray(), $this->getScriptCommandCatalog()) : null;

      if ($problem !== null) {
        // The Engine refuses the troop when its battle starts, with this message.
        $issues[] = Issue::error(
          'troop ' . (trim(strval($record->get('name') ?? '')) ?: '(unnamed)'),
          $problem,
          'Fix the event page or member in the troop, as the message says.',
        );
      }
    }

    foreach ($database->getRecords() as $record) {
      $name = trim(strval($record->get('name') ?? '')) ?: '(unnamed)';
      $problem = BattleEntryRuleContract::classificationProblem(
        $record->get('classification'),
        sprintf('Data/troops.php troop "%s"', $name),
      );

      if ($problem !== null) {
        // The engine refuses to load the troop at all, so the message is
        // the one the runtime would give.
        $issues[] = Issue::error(
          'troop ' . $name,
          $problem,
          'Use ordinary or boss, or omit the field to keep the ordinary default.',
        );
      }
    }

    return $issues;
  }

  /**
   * Checks authored battle-entry rules against the engine's hydration
   * contract, with the engine's own diagnostic wording.
   *
   * A missing file means no rules and no finding, exactly as the runtime
   * treats it. Actor identities resolve the way the engine's store resolves
   * them; a duplicate or ambiguous identity is reported rather than
   * silently substituted, and the rules are then checked shape-only, since
   * the runtime would never reach them.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues.
   */
  protected function checkBattleEntryRules(ProjectWorkspace $workspace): array
  {
    $database = $workspace->getRecordDatabase('battle_entry_rules');

    if (! $database instanceof ProjectRecordDatabase) {
      return [];
    }

    $where = 'assets/Data/battle-entry-rules.php';
    $path = $database->backingFilePath();
    $fileExists = is_file($path);
    $freshPayload = null;

    if ($fileExists) {
      try {
        $freshPayload = PhpDataFile::evaluateIsolated($path, $workspace->projectRoot);
      } catch (Throwable $throwable) {
        return [Issue::error(
          $where,
          sprintf('The file could not be evaluated: %s.', $throwable->getMessage()),
          'Battle startup fails closed until the file loads.',
        )];
      }
    }

    if (! $fileExists && ! $database->isDirty()) {
      return [];
    }

    $records = $database->getRecords();

    $issues = [];
    $resolver = BattleEntryActorResolver::fromActors($workspace->actorDatabase->getActors());

    foreach ($resolver->problems() as $problem) {
      $issues[] = Issue::error(
        $where,
        $problem,
        'Battle-entry rules resolve actors by durable identity; give each actor one unambiguous id.',
      );
    }

    // Dirty records represent actual unsaved Editor work, but only while the
    // freshly re-read file still has a shape the projection can preserve. If
    // an external edit made the current file lossy, validate that raw payload
    // instead of trusting stale records loaded before the edit.
    $validateCurrentRecords = $database->isDirty()
      && (! $fileExists || $database->projectionPreservationIssue($freshPayload) === null);
    $data = $validateCurrentRecords
      ? ['rules' => array_map(
        static fn(ProjectRecord $record): array => $record->toArray(),
        $records,
      )]
      : $freshPayload;

    foreach (BattleEntryRuleContract::problems($data, $where, $resolver->problems() === [] ? $resolver : null) as $problem) {
      $issues[] = Issue::error(
        $where,
        $problem,
        'Battle startup fails closed until this rule is corrected.',
      );
    }

    return $issues;
  }

  /**
   * Reports what the Engine's skill catalogue cannot identify: a record the
   * runtime cannot read, or a skill whose name another skill already uses.
   *
   * @return Issue[]
   */
  protected function checkSkillCatalog(ProjectWorkspace $workspace): array
  {
    return array_map(
      static fn(string $problem): Issue => Issue::error(
        'assets/Data/Skills',
        $problem,
        'Each skill is one record file; correct the file named, and give each skill a name no other skill uses.',
      ),
      $workspace->loadSkillCatalog()->getProblems(),
    );
  }

  /**
   * One concept per tutorial, started when it comes into play: a tutorial's follow-on cinematic carries the story
   * on, so one that starts another tutorial chains lessons back to back and is warned of.
   *
   * @return Issue[]
   */
  protected function checkTutorialFollowOns(ProjectWorkspace $workspace): array
  {
    $followOns = [];
    foreach ($workspace->getRecordDatabase(\Ichiloto\Editor\Progression\TutorialFields::CATEGORY)?->getRecords() ?? [] as $record) {
      $cinematic = $record->get('onFinish');
      if (is_string($cinematic) && $cinematic !== '') {
        $followOns['cinematic ' . $cinematic][] = [strval($record->get('id')), $cinematic];
      }
    }
    if ($followOns === []) {
      return [];
    }

    $issues = [];
    \Ichiloto\Editor\Events\ScriptCommandUses::visitCommands($workspace, $workspace->cutscenes?->assets(CutsceneType::CINEMATIC) ?? [],
      'start_tutorial', static function (array $command, string $where) use ($followOns, &$issues): void {
        foreach ($followOns[$where] ?? [] as [$tutorial, $cinematic]) {
          $issues[] = Issue::warning('assets/' . \Ichiloto\Engine\Progression\TutorialCatalog::FILE,
            sprintf('Tutorial %s follows on with cinematic %s, which starts tutorial %s straight after it.', $tutorial, $cinematic,
              is_string($command['tutorial'] ?? null) ? $command['tutorial'] : '(unnamed)'),
            'Teach one concept at a time: give that tutorial its own trigger for when its concept comes into play.');
        }
      });

    return $issues;
  }

  /**
   * Validates the project's Super Moves against the same skill and state identities the runtime consumes, and
   * reports a project that holds both the current and the earlier catalogue, which the Engine refuses.
   *
   * @return Issue[]
   */
  private function checkSuperMoves(ProjectWorkspace $workspace): array
  {
    $issues = [];
    if (is_file($workspace->projectRoot . '/' . SuperMoveFields::CATALOGUE)
      && is_file($workspace->projectRoot . '/' . SuperMoveFields::LEGACY_CATALOGUE)) {
      $issues[] = Issue::error(SuperMoveFields::CATALOGUE,
        sprintf('Both %s and %s declare Super Moves. The game refuses a project with both.',
          SuperMoveFields::CATALOGUE, SuperMoveFields::LEGACY_CATALOGUE),
        sprintf('Keep one of them. %s is the file the Editor writes.', SuperMoveFields::CATALOGUE),
        self::SUPER_MOVE_CATALOGUES_AMBIGUOUS);
    }
    $database = $workspace->getRecordDatabase(SuperMoveFields::CATEGORY);
    try {
      $entries = array_map(static fn($record): array => (array) $record->toArray(), $database?->getRecords() ?? []);
      $catalog = new \Ichiloto\Engine\Battle\CrisisAbilityCatalog($entries);
      $catalog->validateVariantConditions();
      $states = new ReferenceCatalog($workspace)->valuesFor('states');
      foreach ($catalog->getAbilities() as $id => $ability) {
        $ability->validateSkills($workspace->loadSkillCatalog());
        foreach ($ability->states as $state) {
          if (!in_array($state, $states, true)) {
            throw new InvalidArgumentException(sprintf('Super Move "%s" references unknown activation state "%s".', $id, $state));
          }
        }
      }
    } catch (InvalidArgumentException $error) {
      $issues[] = Issue::error($database?->schema->resolveRelativePath($workspace->projectRoot) ?? SuperMoveFields::CATALOGUE,
        $error->getMessage(), 'Correct the activation, variant conditions or resource references in Super Moves.');
    }

    return $issues;
  }

  /**
   * Reports an actor's Super Move reference as the Engine reads it: one that is not an id, one the project does not
   * declare, or the current and earlier actor keys naming different Super Moves.
   *
   * @param list<string> $superMoves The project's Super Move ids.
   * @return Issue[]
   */
  private function checkActorSuperMove(ProjectActor $actor, string $where, array $superMoves): array
  {
    try {
      $superMove = $actor->getSuperMove();
    } catch (InvalidArgumentException) {
      $data = $actor->getData();
      $named = array_map(static function (string $key) use ($data): ?string {
        try {
          return \Ichiloto\Engine\Battle\CrisisAbilityCatalog::requireReference($data[$key] ?? null, $key);
        } catch (InvalidArgumentException) {
          return null;
        }
      }, [SuperMoveFields::ACTOR_KEY, SuperMoveFields::LEGACY_ACTOR_KEY]);
      $disagree = array_key_exists(SuperMoveFields::ACTOR_KEY, $data) && array_key_exists(SuperMoveFields::LEGACY_ACTOR_KEY, $data)
        && ($named[0] !== null || $data[SuperMoveFields::ACTOR_KEY] === null)
        && ($named[1] !== null || $data[SuperMoveFields::LEGACY_ACTOR_KEY] === null);

      return [$disagree
        ? Issue::error($where, sprintf('Its %s and %s keys name different Super Moves (%s and %s).',
            SuperMoveFields::ACTOR_KEY, SuperMoveFields::LEGACY_ACTOR_KEY, $named[0] ?? 'none', $named[1] ?? 'none'),
            'Choose its Super Move on the actor page, which keeps only the superMove key.', self::ACTOR_SUPER_MOVE_KEYS_DISAGREE)
        : Issue::error($where, 'Its Super Move reference is not a Super Move id.',
            'Choose a current Super Move on the actor page.')];
    }
    if ($superMove !== null && !in_array($superMove, $superMoves, true)) {
      return [Issue::error($where, sprintf('Its Super Move "%s" is not one the project declares.', $superMove),
        'Choose a current Super Move on the actor page.')];
    }

    return [];
  }

  /**
   * Reports the inventory records the Engine's item catalogue cannot read.
   *
   * The engine's own constructors enforce a definition's bounds (a sell rate
   * outside 0 through 10000, a modifier outside -100 through 100, an
   * affinity that is not a factor) by refusing to build it. The game then
   * leaves that one record out, so it is reported against its own file in
   * the engine's own words; a reference to it is still a reference to the
   * definition the author meant, and is not reported again.
   *
   * @return Issue[]
   */
  protected function checkItemCatalog(ProjectWorkspace $workspace): array
  {
    return array_map(
      static fn(string $problem): Issue => Issue::error(
        'assets/Data/' . strstr($problem, ':', true),
        ltrim((string) strstr($problem, ':'), ': '),
        'Each item, weapon and armor is one record file; correct the file named in Database > Items, Weapons or Armors.',
      ),
      $workspace->catalogs->listItemRecordProblems(),
    );
  }

  /**
   * Checks authored summon gates, wielder policies, linked actions, and
   * actor starting assignments without imposing any game-specific names.
   *
   * @return Issue[]
   */
  protected function checkSummons(ProjectWorkspace $workspace): array
  {
    $paths = $workspace->catalogs->listSummonDataPaths();

    if ($paths === []) {
      return $this->checkActorSummonAssignments($workspace, []);
    }

    $catalog = new ReferenceCatalog($workspace);
    $known = [
      'quests' => $catalog->valuesFor('quests'),
      'inventory' => $catalog->valuesFor('inventory'),
    ];
    $skillNames = $workspace->getSkillNames();

    $definitions = [];
    $issues = [];

    foreach ($paths as $path) {
      $data = ($workspace->readCurrentData($path) ?? ['payload' => ProjectDirectoryContext::run(
        $workspace->projectRoot,
        static fn(): PhpDataFile => PhpDataFile::load($path),
      )->payload])['payload'];
      $fallbackId = basename(dirname($path));

      if (! is_array($data)) {
        $issues[] = Issue::error(
          'summon ' . $fallbackId,
          'Its definition is malformed.',
          'The summon data file must return an array.',
        );
        continue;
      }

      $idValue = $data['id'] ?? $fallbackId;
      $id = is_string($idValue) ? trim($idValue) : '';
      $where = 'summon ' . ($id !== '' ? $id : $fallbackId);
      $definitions[strtolower($id)] = $data;
      $linkedActionValue = $data['linkedActionId'] ?? '';
      $linkedAction = is_string($linkedActionValue) ? trim($linkedActionValue) : '';

      if ($id === '') {
        $issues[] = Issue::error($where, 'Its id is empty or malformed.', 'Use a stable non-empty string summon id.');
      }

      if ($linkedAction === '') {
        $issues[] = Issue::error($where, 'It has no linkedActionId.', 'Link the summon to an authored battle action.');
      } elseif (! in_array($linkedAction, $skillNames, true)) {
        $issues[] = Issue::error(
          $where,
          sprintf('It links to action "%s", which does not exist.', $linkedAction),
          'Choose one of the skills under assets/Data/Skills.',
        );
      }

      $issues = [
        ...$issues,
        ...$this->checkSummonAvailability($data, $where, $known),
        ...$this->checkSummonWielders($data, $where),
      ];
    }

    return [
      ...$issues,
      ...$this->checkActorSummonAssignments($workspace, $definitions),
    ];
  }

  /** @return Issue[] */
  protected function checkSummonAvailability(array $data, string $where, array $known): array
  {
    if (! array_key_exists('availability', $data)) {
      return [];
    }

    $availability = $data['availability'];

    if (! is_array($availability)) {
      return [Issue::error($where, 'Its availability block is malformed.', 'Use an array with a non-empty conditions list.')];
    }

    $conditions = $availability['conditions'] ?? null;

    if (! is_array($conditions) || ! array_is_list($conditions) || $conditions === []) {
      return [Issue::error(
        $where,
        'Its availability conditions are malformed or empty.',
        'Declare a non-empty list using the shared world-condition vocabulary.',
      )];
    }

    $issues = [];

    foreach ($conditions as $index => $condition) {
      if (! is_array($condition)) {
        $issues[] = Issue::error(
          $where,
          sprintf('Availability condition %d is malformed.', $index + 1),
          'Each condition must be an array.',
        );
        continue;
      }

      $type = $condition['type'] ?? null;
      $name = $condition['name'] ?? null;

      if (! is_string($type) || trim($type) === '') {
        $issues[] = Issue::error(
          $where,
          sprintf('Availability condition %d has a malformed type.', $index + 1),
          'Use a type from the shared world-condition vocabulary.',
        );
      }

      if (! is_string($name) || trim($name) === '') {
        $issues[] = Issue::error(
          $where,
          sprintf('Availability condition %d has no name.', $index + 1),
          'Name the world value this condition reads.',
        );
      }
    }

    return [...$issues, ...$this->checkConditions($conditions, $where, $known)];
  }

  /**
   * The wielder policy's shape. Which actors it names is checked with every
   * other actor reference, by stable id, by ActorReferenceValidator.
   *
   * @return Issue[]
   */
  protected function checkSummonWielders(array $data, string $where): array
  {
    if (! array_key_exists('wielders', $data)) {
      return [];
    }

    $wielders = $data['wielders'];

    if (! is_array($wielders)) {
      return [Issue::error($where, 'Its wielder policy is malformed.', 'Use an array with a valid mode and tenancy.')];
    }

    $issues = [];
    $modeValue = $wielders['mode'] ?? 'all';
    $tenancyValue = $wielders['tenancy'] ?? 'shared';
    $mode = is_string($modeValue) ? strtolower(trim($modeValue)) : '';
    $tenancy = is_string($tenancyValue) ? strtolower(trim($tenancyValue)) : '';

    if (! in_array($mode, ['all', 'roles', 'characters'], true)) {
      $issues[] = Issue::error($where, sprintf('It uses invalid wielder mode "%s".', $mode), 'Choose all, roles, or characters.');
    }

    if (! in_array($tenancy, ['shared', 'exclusive'], true)) {
      $issues[] = Issue::error($where, sprintf('It uses invalid tenancy "%s".', $tenancy), 'Choose shared or exclusive.');
    }

    if ($mode === 'characters') {
      $characters = $wielders['characters'] ?? null;

      if (! is_array($characters) || $characters === []) {
        $issues[] = Issue::error($where, 'Its character eligibility list is empty or malformed.', 'Name at least one project actor.');
      }
    }

    if ($mode === 'roles') {
      $roles = $wielders['roles'] ?? null;
      $validRoles = is_array($roles) && array_is_list($roles) && $roles !== [];

      if ($validRoles) {
        foreach ($roles as $role) {
          if (! is_string($role) || trim($role) === '') {
            $validRoles = false;
            break;
          }
        }
      }

      if (! $validRoles) {
        $issues[] = Issue::error($where, 'Its role eligibility list is empty or malformed.', 'Name at least one project class or role.');
      }
    }

    return $issues;
  }

  /**
   * @param array<string, array<string, mixed>> $definitions
   * @return Issue[]
   */
  protected function checkActorSummonAssignments(ProjectWorkspace $workspace, array $definitions): array
  {
    $diagnostics = new SummonAssignmentDiagnostics($definitions);
    $issues = [];
    $holders = [];

    foreach ($workspace->actorDatabase->getActors() as $actor) {
      $where = 'actor ' . $actor->getName();
      $reported = [];

      foreach ($diagnostics->forActor($actor->getRuntimeId(), $actor->getClassName(), $actor->getSummons()) as $row) {
        foreach ($row['problems'] as $problem) {
          // One assignment list reports duplicates once, as before.
          if (str_starts_with($problem['message'], 'Its summon assignments contain duplicate ids') && isset($reported['duplicates'])) {
            continue;
          }

          if (str_starts_with($problem['message'], 'Its summon assignments contain duplicate ids')) {
            $reported['duplicates'] = true;
          }

          $issues[] = Issue::error($where, $problem['message'], $problem['hint']);
        }

        if ($row['id'] !== '' && isset($definitions[strtolower($row['id'])])) {
          $holders[strtolower($row['id'])][] = $actor->getName();
        }
      }
    }

    foreach ($diagnostics->exclusiveConflicts($holders) as $summonId => $actorNames) {
      $issues[] = Issue::error(
        'summon ' . $summonId,
        sprintf('Exclusive starting ownership is duplicated across %s.', implode(', ', $actorNames)),
        'An exclusive summon may have at most one starting holder.',
      );
    }

    return $issues;
  }

  /**
   * Checks every map.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues found.
   */
  protected function checkMaps(ProjectWorkspace $workspace): array
  {
    $issues = [];
    $troops = $this->labelsOf($workspace, 'troops');
    $mapsById = array_column(array_map(static fn(ProjectMap $map): array => ['id' => $map->mapId, 'map' => $map], $workspace->maps), 'map', 'id');
    $checkMapCoverage = MapGraphicsValidator::createCoverageCheck();

    foreach ($workspace->maps as $map) {
      if (($sourceIssue = $map->getGridSourceIssue()) !== null) {
        $issues[] = new Issue(Severity::ERROR,
          $map->mapId,
          "Map source is read-only: {$sourceIssue}",
          'Repair the source by hand, then reopen the project. Other maps remain editable.',
          map: $map->mapId,
        );
        continue;
      }

      $issues = [
        ...$issues,
        ...Issue::attributeToMap([
          ...$this->checkLayers($map),
          ...MapGraphicsValidator::validate($map),
          ...$checkMapCoverage($map),
          ...BrokenPieceCheck::validate($map),
          ...SavePointAgreementCheck::validate($map),
          ...SavePointLimitCheck::validate($map, $workspace->config),
          ...PassageAgreementCheck::validate($map),
          ...$this->checkRetiredMapData($map),
          ...MapCompletenessCheck::validate($map, $this->inventoryCatalog),
          ...$this->checkDoors($map, $workspace->mapIds),
          ...MapRoleCheck::validate($map, $mapsById),
          ...PlaceIconCheck::validate($map, $mapsById),
          ...$this->checkEncounters($map, $troops),
          ...$this->checkNpcs($map, $workspace),
          ...$this->checkDuplicateKeys($map),
          ...$this->checkMapSource($map),
        ], $map->mapId),
      ];
    }

    return $issues;
  }

  /**
   * Checks that a map's layers describe the same grid.
   *
   * @param ProjectMap $map The map.
   * @return Issue[] The issues found.
   */
  protected function checkLayers(ProjectMap $map): array
  {
    if (! $map->isLegacyMap()) {
      try {
        $map->validateLayerContracts();
      } catch (\Throwable $error) {
        return [Issue::error($map->mapId, $error->getMessage(), 'Repair the authored layer or the collision dictionary before saving.')];
      }
      return [];
    }
    $tileRows = count($map->tileLines);
    $eventRows = count($map->eventLines);

    if ($tileRows === $eventRows) {
      return [];
    }

    return [Issue::error(
      $map->mapId,
      sprintf('The tile layer has %d rows and the event layer has %d.', $tileRows, $eventRows),
      'The engine refuses to load a map whose layers disagree. Pad the shorter file.'
    )];
  }

  /**
   * Checks for map data the Engine no longer reads.
   *
   * @param ProjectMap $map The map.
   * @return Issue[] The issues found.
   */
  protected function checkRetiredMapData(ProjectMap $map): array
  {
    if (! array_key_exists('tiles2d', $map->getEditableData())) {
      return [];
    }

    return [Issue::warning(
      $map->mapId,
      'Its tiles2d crop table is no longer read.',
      'Glyph-keyed crops are retired; the map shows its terminal glyphs until it has a tileset. Remove the tiles2d key.'
    )];
  }


  /**
   * Checks that doors lead somewhere.
   *
   * @param ProjectMap $map The map.
   * @param string[] $mapIds Every map in the project.
   * @return Issue[] The issues found.
   */
  protected function checkDoors(ProjectMap $map, array $mapIds): array
  {
    $issues = [];

    foreach ((array) ($map->getEditableData()['events'] ?? []) as $marker => $event) {
      if (! is_array($event)) {
        continue;
      }

      $class = strval($event['class'] ?? '');
      $destination = trim(strval($event['data']['destinationMap'] ?? ''));

      if ($destination === '') {
        if (str_contains($class, self::TRANSFER_TRIGGER)) {
          $issues[] = Issue::error(
            $map->mapId,
            sprintf('Marker "%s" transfers the player but names no destinationMap.', $marker),
            'Add data.destinationMap.'
          );
        }

        continue;
      }

      if (! in_array($destination, $mapIds, true)) {
        $issues[] = Issue::error(
          $map->mapId,
          sprintf('Marker "%s" leads to "%s", which is not a map in this project.', $marker, $destination),
          'Walking through this door crashes the game. Check the map id.'
        );
      }
    }

    // Edge triggers lead off the map the same way doors do.
    foreach (array_values((array) ($map->getEditableData()['triggers'] ?? [])) as $index => $trigger) {
      $destination = is_array($trigger) ? trim(strval($trigger['destinationMap'] ?? '')) : '';

      if ($destination === '') {
        $issues[] = Issue::error($map->mapId, sprintf('Edge trigger %d names no destinationMap.', $index + 1),
          'Add destinationMap, or remove the trigger.');
      } elseif (! in_array($destination, $mapIds, true)) {
        $issues[] = Issue::error(
          $map->mapId,
          sprintf('Edge trigger %d leads to "%s", which is not a map in this project.', $index + 1, $destination),
          'Walking off this edge crashes the game. Check the map id.'
        );
      }
    }

    return $issues;
  }

  /**
   * Checks that a map's encounters can actually happen.
   *
   * `EncounterManager::configure()` reads the block loosely: it drops a
   * troop whose weight is not a positive number, treats any `tiles` value
   * but `any` as danger tiles only, clamps `rate` to at least one step, and
   * falls back to fifteen steps when there is no rate at all. Each check
   * here follows one of those, with an error where the authored intent
   * cannot happen and a warning where it happens differently than written.
   *
   * @param ProjectMap $map The map.
   * @param string[] $troops The troop names the project defines.
   * @return Issue[] The issues found.
   */
  protected function checkEncounters(ProjectMap $map, array $troops): array
  {
    $authored = $map->getEditableData()['encounters'] ?? null;

    if ($authored === null) {
      return [];
    }

    $encounters = MapEncounters::of($authored);

    if (! $encounters->isSupported()) {
      return [Issue::error(
        $map->mapId,
        sprintf('The encounters block cannot be read: %s.', $encounters->unsupportedReason()),
        "Expected ['troops' => ['Troop Name' => weight, ...], 'rate' => steps, 'tiles' => 'encounter'|'any']."
      )];
    }

    if (! is_array($authored) || $authored === []) {
      return [Issue::warning(
        $map->mapId,
        'The map declares encounters but the list is empty.',
        'Remove the key, or fill it in.'
      )];
    }

    $rows = $encounters->rows();

    if ($rows === [] && $encounters->pools === []) {
      return [Issue::error(
        $map->mapId,
        'The map declares encounters but names no troops the engine can read.',
        "Expected ['troops' => ['Troop Name' => weight, ...], 'rate' => steps]."
      )];
    }

    $issues = [];

    foreach ($rows as $row) {
      $troop = $row['name'];
      $weight = $row['weight'];

      if ($troops !== [] && ! in_array($troop, $troops, true)) {
        $issues[] = Issue::error(
          $map->mapId,
          sprintf('Encounters name the troop "%s", which the project does not define.', $troop),
          'Check assets/Data/troops.php.'
        );
      }

      if (! is_numeric($weight) || intval($weight) < 1) {
        $issues[] = Issue::warning(
          $map->mapId,
          sprintf('The troop "%s" has a weight of %s, so it can never be picked.', $troop, var_export($weight, true)),
          'Weights are whole numbers of 1 or more.'
        );

        continue;
      }

      if (floatval($weight) !== floatval(intval($weight))) {
        $issues[] = Issue::warning(
          $map->mapId,
          sprintf('The troop "%s" has a weight of %s, which the engine reads as %d.', $troop, var_export($weight, true), intval($weight)),
          'Weights are whole numbers; write the one you mean.'
        );
      }
    }

    $issues = [...$issues, ...$this->checkEncounterAreas($map, $rows), ...$this->checkEncounterTerrains($map, $rows)];
    $issues = [...$issues, ...$this->checkBattleArena($encounters->mapArena(), $map->mapId, 'The encounters')];

    foreach ($rows as $row) {
      $issues = [...$issues, ...$this->checkBattleArena($row['arena'], $map->mapId, sprintf('The encounter with "%s"', $row['name']))];
      $issues = [...$issues, ...$this->checkEncounterHabitats($map, $row['name'], $row['arena'] ?? $encounters->mapArena())];
    }

    foreach ($encounters->pools as $index => $pool) {
      $entries = $pool['troops'] ?? null;
      if (! is_array($entries)) {
        continue; // The shared table reports the invalid pool below.
      }
      foreach ($entries as $name => $entry) {
        if (! is_string($name)) {
          continue;
        }
        $context = sprintf('Encounter pool %d troop "%s"', $index + 1, $name);
        if ($troops !== [] && ! in_array($name, $troops, true)) {
          $issues[] = Issue::error($map->mapId, "{$context} is not a project troop.", 'Check assets/Data/troops.php.');
        }
        $arena = is_array($entry) ? ($entry[MapEncounters::ARENA_KEY] ?? null) : null;
        if (is_string($arena)) {
          $issues = [...$issues, ...$this->checkBattleArena($arena, $map->mapId, $context)];
        }
      }
    }

    $issues = [...$issues, ...$this->checkEncounterArenaCoverage($map, $encounters)];

    return [...$issues, ...$this->checkEncounterRate($map, $encounters), ...$this->checkEncounterTiles($map, $encounters), ...$this->checkEncounterTroopDuplicates($map)];
  }

  /**
   * Checks the map's battle arena rules and which arena art covers every
   * random battle the map can start. The Engine reads the rules and draws
   * the battles ({@see EncounterTable}, {@see EncounterArenaCoverage}); this
   * reports what it leaves out and every arena and encounter terrain pair a
   * battle is drawn on without a variant for, which falls back to the arena's
   * own background. Every encounter cell counts, reached or not.
   *
   * @return Issue[] The issues found.
   */
  protected function checkEncounterArenaCoverage(ProjectMap $map, MapEncounters $encounters): array
  {
    $issues = [];

    foreach ($encounters->arenaRules() as $index => $rule) {
      $issues = [...$issues, ...$this->checkBattleArena($rule['arena'], $map->mapId, sprintf('Battle arena rule %d', $index + 1))];
    }

    try {
      $block = $map->getEditableData()[MapEncounters::KEY] ?? null;
      $table = EncounterTable::readBlock(is_array($block) ? $block : null, MapAreaAuthoring::readCatalog($map), $map->resolveEncounterTerrain());
      $collisions = $map->getResolvedCollisionMap();
    } catch (Throwable) {
      // A map the Engine cannot read is reported by the checks that read it.
      return $issues;
    }

    foreach ($table->ignored as $ignored) {
      if (str_starts_with($ignored, 'Encounter pool')) {
        $issues[] = Issue::error($map->mapId, $ignored,
          'Use a declared area, an encounter terrain, or both and a weighted troop roster.');
      }
      if (str_starts_with($ignored, 'Battle arena rule') || str_contains($ignored, MapEncounters::ARENA_RULES_KEY)) {
        $issues[] = Issue::error($map->mapId, $ignored,
          'A rule names one of the map\'s areas, an encounter terrain its kinds meet, or both, and the arena it picks.');
      }
    }

    foreach ($table->findUnusedPoolNumbers($collisions) as $number) {
      $issues[] = Issue::warning($map->mapId,
        sprintf('Encounter pool %d supplies no encounter-eligible cell.', $number),
        'Check the area, terrain, encounter tiles and priority of earlier pools.');
    }

    if ($this->arenaCatalog === null) {
      return $issues;
    }

    $coverage = EncounterArenaCoverage::measure($table, $collisions, $this->arenaCatalog);
    foreach ($coverage->findMissingVariants() as $missing) {
      $issues[] = Issue::warning($map->mapId,
        sprintf('Battles on the arena "%s" start on %s (%s, %d %s), which it has no variant for, so they are drawn on its own background.',
          $missing['arena'], $missing['terrain'], implode('; ', $missing['scopes']), $missing['cells'], $missing['cells'] === 1 ? 'cell' : 'cells'),
        sprintf('Add a %s variant to "%s" on its Battle Arenas page, naming the arena itself if its picture already shows %s, or give this map an arena rule for it.',
          $missing['terrain'], $missing['arena'], $missing['terrain']));
    }

    // A troop drawn on a variant or a rule's arena still needs somewhere there for its members to stand;
    // the arena it is named on is checked with its row.
    $named = array_column(array_map(fn(array $row): array => [$row['name'], $row['arena'] ?? $encounters->mapArena() ?? $this->defaultArena],
      $encounters->rows()), 1, 0);
    $habitats = [];
    foreach ($coverage->rows as $row) {
      foreach ($row['drawn'] === null ? [] : $row['troops'] as $troop) {
        if (($named[$troop] ?? null) === $row['drawn']) {
          continue;
        }
        foreach ($this->checkEncounterHabitats($map, $troop, $row['drawn']) as $issue) {
          $habitats[$issue->message] = $issue;
        }
      }
    }

    return [...$issues, ...array_values($habitats)];
  }

  /**
   * Checks that every encounter terrain a troop is limited to is one the
   * map's terrain kinds meet, in a scope the engine reads: the engine never
   * meets such a troop rather than meeting it on any terrain.
   *
   * @param array<int, array{name: string, terrains: list<string>}> $rows
   * @return Issue[] The issues found.
   */
  protected function checkEncounterTerrains(ProjectMap $map, array $rows): array
  {
    $scoped = array_filter($rows, static fn(array $row): bool => $row['terrains'] !== []);

    if ($scoped === []) {
      return [];
    }

    try {
      $known = $map->loadTerrainKinds()?->getEncounterTerrains();
    } catch (InvalidArgumentException) {
      // The kinds themselves are reported with the map's completeness.
      return [];
    }

    $issues = [];

    foreach ($scoped as $row) {
      if (EncounterEntry::getFromValue(['weight' => 1, MapEncounters::TERRAINS_KEY => $row['terrains']]) === null) {
        $issues[] = Issue::error($map->mapId,
          sprintf('The troop "%s" is limited to terrains the engine cannot read (%s), so it is never met.', $row['name'], implode(', ', $row['terrains'])),
          'List each encounter terrain id once.');

        continue;
      }

      foreach (array_diff($row['terrains'], $known ?? []) as $terrain) {
        $issues[] = Issue::error($map->mapId,
          sprintf('The troop "%s" is limited to the encounter terrain "%s", which no terrain kind of this map meets, so it is never met.', $row['name'], $terrain),
          $known === null ? 'Paint the map in terrain kinds first.' : sprintf('This map\'s kinds meet %s.', $known === [] ? 'no encounter terrain' : implode(', ', $known)));
      }
    }

    return $issues;
  }

  /**
   * Checks that every area an encounter troop is limited to is one the map
   * declares, and that its scope is one the engine reads: the engine never
   * meets a troop whose scope it cannot place, rather than meeting it
   * map-wide.
   *
   * @param array<int, array{name: string, areas: list<string>}> $rows
   * @return Issue[] The issues found.
   */
  protected function checkEncounterAreas(ProjectMap $map, array $rows): array
  {
    $scoped = array_filter($rows, static fn(array $row): bool => $row['areas'] !== []);

    if ($scoped === []) {
      return [];
    }

    try {
      $declared = array_keys(MapAreaAuthoring::readCatalog($map)->areas);
    } catch (MapAreaRefusal) {
      // The areas themselves are reported where they are declared.
      return [];
    }

    $issues = [];

    foreach ($scoped as $row) {
      if (EncounterEntry::getFromValue(['weight' => 1, MapEncounters::AREAS_KEY => $row['areas']]) === null) {
        $issues[] = Issue::error($map->mapId,
          sprintf('The troop "%s" is limited to areas the engine cannot read (%s), so it is never met.', $row['name'], implode(', ', $row['areas'])),
          'List each of the map\'s area ids once.');

        continue;
      }

      foreach (array_diff($row['areas'], $declared) as $area) {
        $issues[] = Issue::error($map->mapId,
          sprintf('The troop "%s" is limited to the area "%s", which this map does not declare, so it is never met.', $row['name'], $area),
          $declared === [] ? 'Declare the area on the map first.' : sprintf('This map\'s areas are %s.', implode(', ', $declared)));
      }
    }

    return $issues;
  }

  /**
   * Reads the arena keys a battle may name, once per validation.
   */
  protected function readArenaKeys(ProjectWorkspace $workspace): void
  {
    $this->arenaKeys = null;
    $this->arenaCatalogProblem = null;
    $this->arenaFootings = [];
    $this->defaultArena = null;
    $this->arenaCatalog = null;

    try {
      $catalog = $workspace->catalogs->loadBattlePresentation();
      $this->arenaCatalog = $catalog;
      $this->arenaKeys = $catalog === null ? null : array_map(strval(...), array_keys($catalog->getArenaChoices()));
      $this->arenaFootings = array_map(static fn($arena): BattleFooting => $arena->footing, $catalog?->arenas ?? []);
      $this->defaultArena = $catalog?->defaultArena;
    } catch (Throwable $problem) {
      $this->arenaCatalogProblem = $problem->getMessage();
    }
  }

  /**
   * Each troop's members with where they live, from the troops and enemies
   * as they are now. An enemy the project does not define, or whose habitat
   * cannot be read, is reported where it is authored, so it is left out.
   *
   * @return array<string, list<array{enemy: string, habitat: EnemyHabitat}>>
   */
  protected function readTroopHabitats(ProjectWorkspace $workspace): array
  {
    $troops = $workspace->getRecordDatabase('troops');
    $enemies = $workspace->getRecordDatabase('enemies');

    if (! $troops instanceof ProjectRecordDatabase || ! $enemies instanceof ProjectRecordDatabase) {
      return [];
    }

    $habitats = [];

    foreach ($enemies->getRecords() as $record) {
      $habitat = $record->get('habitat');
      $habitats[strval($record->get('name'))] = $habitat === null ? EnemyHabitat::LAND : (is_string($habitat) ? EnemyHabitat::tryFrom($habitat) : null);
    }

    $members = [];

    foreach ($troops->getRecords() as $record) {
      foreach ($record->getSubList('enemies') as $member) {
        $enemy = is_array($member) && is_string($member['enemy'] ?? null) ? $member['enemy'] : null;

        if ($enemy !== null && ($habitats[$enemy] ?? null) !== null) {
          $members[strval($record->get('name'))][] = ['enemy' => $enemy, 'habitat' => $habitats[$enemy]];
        }
      }
    }

    return $members;
  }

  /**
   * Checks that every member of an encounter's troop has somewhere to stand
   * on the arena it is fought on: a water creature needs the arena's water,
   * a land beast its land. Graphical presentation only, so a battle still
   * starts; the member would stand wherever its side's area allows.
   *
   * @return Issue[] The issues found.
   */
  protected function checkEncounterHabitats(ProjectMap $map, string $troop, mixed $arena): array
  {
    $arena = is_string($arena) && $arena !== '' ? $arena : $this->defaultArena;
    $footing = $arena === null ? null : ($this->arenaFootings[$arena] ?? null);

    if ($footing === null) {
      return [];
    }

    $issues = [];

    foreach ($this->troopHabitats[$troop] ?? [] as ['enemy' => $enemy, 'habitat' => $habitat]) {
      if (! $footing->hasFootingFor($habitat)) {
        $issues[$enemy] = Issue::warning($map->mapId,
          sprintf('The encounter with "%s" is fought on the arena "%s", which has no %s for %s to stand on.',
            $troop, $arena, $habitat->value, $enemy),
          sprintf('Mark the arena\'s %s footing on its Battle Arenas page, fight this troop on another arena, or change %s\'s habitat.',
            $habitat->value, $enemy));
      }
    }

    return array_values($issues);
  }

  /**
   * Checks an arena a battle names: graphical presentation only, so it is
   * checked against what the battle presentation declares, and a battle
   * that names none takes the presentation's default.
   *
   * @return Issue[] The issues found.
   */
  protected function checkBattleArena(mixed $arena, string $where, string $subject): array
  {
    if ($arena === null) {
      return [];
    }

    if (! is_string($arena) || trim($arena) === '') {
      return [Issue::error($where, sprintf('%s names a battleArena that is not an arena key.', $subject),
        'Name one of the battle presentation\'s arenas, or remove it to use the default arena.')];
    }

    if ($this->arenaCatalogProblem !== null) {
      return [Issue::error($where, sprintf('%s names the arena "%s", but the battle presentation cannot be read: %s', $subject, $arena, $this->arenaCatalogProblem),
        sprintf('Correct assets/%s.', BattlePresentationCatalog::FILE))];
    }

    if ($this->arenaKeys === null) {
      return [Issue::error($where, sprintf('%s names the arena "%s", but the project declares no battle presentation to draw it in.', $subject, $arena),
        sprintf('Remove the battleArena, or declare arenas in assets/%s.', BattlePresentationCatalog::FILE))];
    }

    if (! in_array($arena, $this->arenaKeys, true)) {
      return [Issue::error($where, sprintf('%s names the arena "%s", which the battle presentation does not declare.', $subject, $arena),
        'Choose one of its arenas, or remove the battleArena to use the default arena.')];
    }

    return [];
  }

  /**
   * Checks the average number of steps between fights.
   *
   * @return Issue[] The issues found.
   */
  protected function checkEncounterRate(ProjectMap $map, MapEncounters $encounters): array
  {
    $rate = $encounters->rawRate();

    if ($rate === null) {
      return [Issue::warning(
        $map->mapId,
        sprintf('Encounters have no rate, so the engine uses its default of %d steps.', MapEncounters::DEFAULT_RATE),
        "Set 'rate' to the average number of steps between fights."
      )];
    }

    if (! is_numeric($rate)) {
      return [Issue::error(
        $map->mapId,
        sprintf('The encounter rate is %s, which is not a number of steps.', var_export($rate, true)),
        "Set 'rate' to a whole number of steps; the engine reads anything else as its default of " . MapEncounters::DEFAULT_RATE . '.'
      )];
    }

    if (intval($rate) < 1) {
      return [Issue::error(
        $map->mapId,
        sprintf('The encounter rate is %s, which the engine clamps to one step.', var_export($rate, true)),
        'A fight would start on almost every step. Set the average number of steps between fights.'
      )];
    }

    if (floatval($rate) !== floatval(intval($rate))) {
      return [Issue::warning(
        $map->mapId,
        sprintf('The encounter rate is %s, which the engine reads as %d steps.', var_export($rate, true), intval($rate)),
        'Rates are whole numbers of steps; write the one you mean.'
      )];
    }

    return [];
  }

  /**
   * Checks which tiles count towards the next fight.
   *
   * @return Issue[] The issues found.
   */
  protected function checkEncounterTiles(ProjectMap $map, MapEncounters $encounters): array
  {
    $tiles = $map->getEditableData()['encounters']['tiles'] ?? null;

    if ($tiles === null) {
      return [];
    }

    if (in_array($tiles, MapEncounters::TILE_MODES, true)) {
      return [];
    }

    return [Issue::error(
      $map->mapId,
      sprintf('Encounters count %s tiles, which the engine does not recognise.', var_export($tiles, true)),
      sprintf('Use %s. Anything else counts danger tiles only.', implode(' or ', array_map(static fn(string $mode): string => "'" . $mode . "'", MapEncounters::TILE_MODES)))
    )];
  }

  /**
   * Checks the encounter table's source for a troop written twice.
   *
   * Two rows for the same troop collapse into one PHP key when the file is
   * read, so the evaluated data cannot show it; only the source can.
   *
   * @return Issue[] The issues found.
   */
  protected function checkEncounterTroopDuplicates(ProjectMap $map): array
  {
    $issues = [];

    foreach ($this->duplicateKeysAt($map, ['encounters', 'troops']) as $troop => $lines) {
      $issues[] = Issue::error(
        $map->mapId,
        sprintf('The troop "%s" is listed %d times in the encounter table (lines %s).', $troop, count($lines), implode(', ', $lines)),
        'PHP keeps the last weight and discards the rest without a word.'
      );
    }

    return $issues;
  }

  /**
   * Checks a map's NPC block against what the runtime actually does with it.
   *
   * `NpcManager::configure()` skips an entry silently when it is not an
   * array, has no name, or has no coordinates; ignores a wander area or
   * directional map that is not an array; treats any movement but `wander`
   * as fixed; reads `directionFix` as set only when it is exactly true;
   * clamps wander dimensions to 1; and throws on a duplicate id.
   * `Player::interact()` turns the NPC on the faced tile toward the player
   * unless its direction is fixed, then talks to it, and
   * `MapManager::canMoveTo()` refuses a tile an NPC stands on. Every check
   * here follows from one of those, with an error where the authored
   * content cannot happen and a warning where it can but probably not as
   * meant.
   *
   * @param ProjectMap $map The map.
   * @param ProjectWorkspace $workspace The project, for spawns and collisions.
   * @return Issue[] The issues found.
   */
  protected function checkNpcs(ProjectMap $map, ProjectWorkspace $workspace): array
  {
    if (! array_key_exists('npcs', $map->getEditableData()) || $map->getEditableData()['npcs'] === null) {
      return [];
    }

    if (! is_array($map->getEditableData()['npcs'])) {
      return [Issue::error(
        $map->mapId,
        sprintf('The npcs block is %s, not a list of NPC entries.', get_debug_type($map->getEditableData()['npcs'])),
        'The game reads npcs as a list; every NPC on this map is dropped until it is one.'
      )];
    }

    $issues = $this->checkNpcIdentities($map);
    $width = $map->getWidth();
    $height = $map->getHeight();
    $anchors = [];

    foreach ($map->getEditableData()['npcs'] as $index => $entry) {
      $ordinal = is_int($index) ? $index + 1 : strval($index);

      if (! is_array($entry)) {
        $issues[] = Issue::error(
          $map->mapId,
          sprintf('NPC entry %s is %s, not a structured entry.', $ordinal, get_debug_type($entry)),
          'The game skips it. Write it as an array with at least name, x and y.'
        );
        continue;
      }

      $name = is_scalar($entry['name'] ?? null) ? trim(strval($entry['name'])) : '';
      $where = sprintf('%s NPC %s', $map->mapId, $name !== '' ? $name : sprintf('entry %s', $ordinal));

      if (array_key_exists('sprites2d', $entry)) {
        try {
          if (! is_array($entry['sprites2d'])) { throw new \RuntimeException('sprites2d must be a character sheet definition array.'); }
          \Ichiloto\Editor\Field\NpcCharacterSheet::validate($entry['sprites2d'], $workspace->projectRoot . '/assets');
        } catch (\Throwable $error) {
          $issues[] = Issue::warning($where, 'Invalid sprites2d: ' . $error->getMessage(),
            'The game keeps the terminal appearance and interaction. Name an RPG Maker character sheet (sheet, optional index and layer), or remove the optional sprites2d.');
        }
      }

      if ($name === '') {
        $issues[] = Issue::error(
          $where,
          isset($entry['name']) && ! is_scalar($entry['name'])
            ? 'Its name is not text.'
            : 'It has no name.',
          'The game skips an NPC without a name. Give it one.'
        );
      }

      $issues = [
        ...$issues,
        ...$this->checkNpcPlacement($entry, $where, $width, $height, $anchors, $name, $index),
        ...$this->checkNpcSprite($entry, $where, $width),
        ...$this->checkNpcMovement($entry, $where, $width, $height),
        ...$this->checkNpcDirectionalSprites($entry, $where),
        ...$this->checkNpcInteractionShapes($entry, $where),
        ...$this->checkNpcUnknownFields($entry, $where),
      ];
    }

    return [
      ...$issues,
      ...$this->checkNpcCollisions($map, $workspace, $anchors),
    ];
  }

  /**
   * Checks an NPC's coordinates and records its anchor for the collision
   * pass.
   *
   * @param array<string, mixed> $entry The NPC entry.
   * @param string $where Where it lives.
   * @param int $width The map width.
   * @param int $height The map height.
   * @param array<int, array{x: int, y: int, name: string, where: string, wanders: bool, width: int, conditions: array<int|string, mixed>, entry: array<string, mixed>}> $anchors Anchors seen so far, appended to.
   * @param string $name The NPC's name.
   * @param int|string $index The entry index.
   * @return Issue[] The issues found.
   */
  protected function checkNpcPlacement(array $entry, string $where, int $width, int $height, array &$anchors, string $name, int|string $index): array
  {
    if (! isset($entry['x'], $entry['y'])) {
      return [Issue::error(
        $where,
        'It has no coordinates.',
        'The game skips an NPC without both x and y. Place it on a tile.'
      )];
    }

    foreach (['x', 'y'] as $axis) {
      $value = $entry[$axis];

      if (! is_numeric($value)) {
        return [Issue::error(
          $where,
          sprintf('Its %s is %s, not a number.', $axis, get_debug_type($value)),
          'The game reads it as 0, which is almost never the tile you meant.'
        )];
      }

      if (intval($value) != $value) {
        return [Issue::error(
          $where,
          sprintf('Its %s is %s, not a whole tile.', $axis, strval($value)),
          'Tiles are whole numbers; the game truncates the fraction.'
        )];
      }
    }

    $x = intval($entry['x']);
    $y = intval($entry['y']);
    $sprite = is_scalar($entry['sprite'] ?? null) ? strval($entry['sprite']) : '@';
    $anchors[] = [
      'x' => $x,
      'y' => $y,
      'name' => $name !== '' ? $name : sprintf('entry %s', is_int($index) ? $index + 1 : $index),
      'where' => $where,
      'wanders' => strval($entry['movement'] ?? 'fixed') === 'wander',
      'width' => ProjectNpc::glyphWidth($sprite),
      'conditions' => is_array($entry['conditions'] ?? null) ? $entry['conditions'] : [],
      'entry' => $entry,
    ];

    if ($x < 0 || $y < 0 || $x >= $width || $y >= $height) {
      return [Issue::error(
        $where,
        sprintf('It stands at (%d, %d), outside the %d x %d map.', $x, $y, $width, $height),
        'The player can never reach it. Move it onto the map, or grow the map first.'
      )];
    }

    return [];
  }

  /**
   * Checks the base sprite: text and inside the map, with explicit empty
   * text reserved for an interaction whose appearance belongs to the map.
   *
   * @param array<string, mixed> $entry The NPC entry.
   * @param string $where Where it lives.
   * @param int $width The map width.
   * @return Issue[] The issues found.
   */
  protected function checkNpcSprite(array $entry, string $where, int $width): array
  {
    if (! array_key_exists('sprite', $entry)) {
      return [];
    }

    if (! is_scalar($entry['sprite'])) {
      return [Issue::error(
        $where,
        sprintf('Its sprite is %s, not text.', get_debug_type($entry['sprite'])),
        'Write the glyph as a string, with optional <fg=...> style tags.'
      )];
    }

    if ($entry['sprite'] === '') {
      return [];
    }

    $sprite = strval($entry['sprite']);

    if (trim(ProjectNpc::strippedGlyph($sprite)) === '') {
      return [Issue::warning(
        $where,
        'Its sprite draws nothing.',
        'The NPC is invisible but still blocks its tile and can be spoken to. Give it a glyph.'
      )];
    }

    $columns = ProjectNpc::glyphWidth($sprite);

    if ($columns > 1 && is_numeric($entry['x'] ?? null) && intval($entry['x']) + $columns > $width) {
      return [Issue::warning(
        $where,
        sprintf('Its %d-column sprite overhangs the right edge of the map.', $columns),
        'The game anchors a wide glyph at its tile and lets it spill right; part of it is drawn off the map.'
      )];
    }

    return [];
  }

  /**
   * Checks the movement mode, the direction fix and the wander area against
   * how the game moves: wandering only into tiles inside the area, never off
   * the map, and turning to the player unless the heading is fixed.
   *
   * @param array<string, mixed> $entry The NPC entry.
   * @param string $where Where it lives.
   * @param int $width The map width.
   * @param int $height The map height.
   * @return Issue[] The issues found.
   */
  protected function checkNpcMovement(array $entry, string $where, int $width, int $height): array
  {
    $issues = [];
    $movement = $entry['movement'] ?? null;

    if ($movement !== null && ! is_string($movement)) {
      $issues[] = Issue::error(
        $where,
        sprintf('Its movement is %s, not text.', get_debug_type($movement)),
        'Use fixed or wander.'
      );
      $movement = null;
    } elseif ($movement !== null && ! in_array($movement, ['fixed', 'wander'], true)) {
      $issues[] = Issue::error(
        $where,
        sprintf('Its movement "%s" is not one the game supports.', $movement),
        'The game knows fixed and wander, and treats anything else as fixed. Patrol routes are not supported.'
      );
    }

    $wanders = $movement === 'wander';

    if (array_key_exists('directionFix', $entry) && ! is_bool($entry['directionFix'])) {
      $issues[] = Issue::error(
        $where,
        sprintf('Its directionFix is %s, not true or false.', get_debug_type($entry['directionFix'])),
        'The game keeps its heading only for exactly true, so it turns to face the player. Write true or false.'
      );
    }

    if (array_key_exists('facing', $entry)
      && (! is_string($entry['facing']) || ! in_array(strtolower(trim($entry['facing'])), ProjectNpc::DIRECTIONS, true))) {
      $issues[] = Issue::warning(
        $where,
        sprintf('Its facing %s is not north, south, east or west.', is_string($entry['facing']) ? "\"{$entry['facing']}\"" : get_debug_type($entry['facing'])),
        'The game stands it facing south instead. Choose one of the four headings.'
      );
    }

    if (! array_key_exists('wanderArea', $entry)) {
      return $issues;
    }

    $area = $entry['wanderArea'];

    if (! is_array($area)) {
      $issues[] = Issue::warning(
        $where,
        sprintf('Its wander area is %s, not an area.', get_debug_type($area)),
        'The game ignores it and wanders unbounded. Write x, y, width and height, or remove it.'
      );

      return $issues;
    }

    if (! $wanders) {
      $issues[] = Issue::warning(
        $where,
        'It has a wander area but does not wander.',
        'The area is ignored while movement is fixed. Set movement to wander, or remove the area.'
      );
    }

    foreach (['x', 'y', 'width', 'height'] as $key) {
      if (array_key_exists($key, $area) && ! is_numeric($area[$key])) {
        $issues[] = Issue::error(
          $where,
          sprintf('Its wander area %s is %s, not a number.', $key, get_debug_type($area[$key])),
          'The game reads it as 0 (or 1 for a size). Write a whole number.'
        );

        return $issues;
      }
    }

    $areaX = intval($area['x'] ?? 0);
    $areaY = intval($area['y'] ?? 0);
    $areaWidth = intval($area['width'] ?? 1);
    $areaHeight = intval($area['height'] ?? 1);

    if ($areaWidth < 1 || $areaHeight < 1) {
      $issues[] = Issue::warning(
        $where,
        sprintf('Its wander area is %d x %d.', $areaWidth, $areaHeight),
        'The game clamps each side to at least 1 tile. Give it a positive size.'
      );
      $areaWidth = max(1, $areaWidth);
      $areaHeight = max(1, $areaHeight);
    }

    if ($areaX < 0 || $areaY < 0 || $areaX + $areaWidth > $width || $areaY + $areaHeight > $height) {
      $issues[] = Issue::warning(
        $where,
        sprintf(
          'Its wander area (%d, %d) %d x %d extends beyond the %d x %d map.',
          $areaX,
          $areaY,
          $areaWidth,
          $areaHeight,
          $width,
          $height
        ),
        'The game never steps off the map, so the area it actually roams is smaller than authored.'
      );
    }

    if ($wanders && is_numeric($entry['x'] ?? null) && is_numeric($entry['y'] ?? null)) {
      $x = intval($entry['x']);
      $y = intval($entry['y']);

      if ($x < $areaX || $y < $areaY || $x >= $areaX + $areaWidth || $y >= $areaY + $areaHeight) {
        $issues[] = Issue::warning(
          $where,
          sprintf('It starts at (%d, %d), outside its wander area (%d, %d) %d x %d.', $x, $y, $areaX, $areaY, $areaWidth, $areaHeight),
          'The game only steps into tiles inside the area, so it stays put unless a neighbouring tile is inside it.'
        );
      }
    }

    return $issues;
  }

  /**
   * Checks the optional directional sprite map.
   *
   * @param array<string, mixed> $entry The NPC entry.
   * @param string $where Where it lives.
   * @return Issue[] The issues found.
   */
  protected function checkNpcDirectionalSprites(array $entry, string $where): array
  {
    if (! array_key_exists('sprites', $entry)) {
      return [];
    }

    $sprites = $entry['sprites'];

    if (! is_array($sprites)) {
      return [Issue::warning(
        $where,
        sprintf('Its directional sprites are %s, not a map of headings to glyphs.', get_debug_type($sprites)),
        'The game ignores them and always draws the base sprite. Write north, south, east and west keys.'
      )];
    }

    $issues = [];

    foreach ($sprites as $heading => $glyph) {
      if (! is_string($heading) || ! in_array(strtolower($heading), ['north', 'south', 'east', 'west'], true)) {
        $issues[] = Issue::warning(
          $where,
          sprintf('Its directional sprite key "%s" is not a heading.', strval($heading)),
          'The game reads north, south, east and west (either case) and ignores anything else.'
        );
        continue;
      }

      if (! is_scalar($glyph)) {
        $issues[] = Issue::error(
          $where,
          sprintf('Its %s sprite is %s, not text.', strtolower($heading), get_debug_type($glyph)),
          'Write the glyph as a string.'
        );
      }
    }

    return $issues;
  }

  /**
   * Checks the shapes of dialogue, script, conditions and sets -- the
   * runtime filters anything that is not an array out of each, so a wrong
   * shape is content that silently never happens.
   *
   * @param array<string, mixed> $entry The NPC entry.
   * @param string $where Where it lives.
   * @return Issue[] The issues found.
   */
  protected function checkNpcInteractionShapes(array $entry, string $where): array
  {
    $issues = [];
    $shapes = [
      'dialogue' => 'The game drops it; the NPC has nothing to say.',
      'script' => 'The game ignores it and falls back to the dialogue.',
      'conditions' => 'The game drops it; the NPC is shown regardless.',
      'sets' => 'The game drops it; nothing is written after the conversation.',
    ];

    foreach ($shapes as $key => $consequence) {
      if (! array_key_exists($key, $entry)) {
        continue;
      }

      $value = $entry[$key];

      if (! is_array($value)) {
        $issues[] = Issue::error(
          $where,
          sprintf('Its %s is %s, not a list.', $key, get_debug_type($value)),
          $consequence
        );
        continue;
      }

      foreach ($value as $position => $item) {
        if (! is_array($item)) {
          $issues[] = Issue::error(
            $where,
            sprintf('%s entry %s is %s, not a structured entry.', ucfirst($key), is_int($position) ? $position + 1 : strval($position), get_debug_type($item)),
            'The game filters it out silently. Write it as an array.'
          );
        }
      }
    }

    $dialogue = is_array($entry['dialogue'] ?? null) ? $entry['dialogue'] : [];
    $script = is_array($entry['script'] ?? null) ? array_filter($entry['script'], 'is_array') : [];

    if ($script !== [] && array_filter($dialogue, 'is_array') !== []) {
      $issues[] = Issue::warning(
        $where,
        'It has both a script and dialogue.',
        'The game runs the script and never shows the dialogue. Remove one, or move the lines into the script.'
      );
    }

    // The Engine's own test, so the editor never disagrees with the game about which it is reading.
    $isVariantList = ConditionalDialogue::isVariantList($dialogue);
    $isPage = static fn(array $page): bool => array_intersect(array_keys($page), ConditionalDialogue::VARIANT_FIELDS) !== [];

    foreach ($dialogue as $position => $page) {
      if (! is_array($page)) {
        continue;
      }

      $ordinal = is_int($position) ? $position + 1 : strval($position);

      if ($isVariantList) {
        if (! $isPage($page)) {
          $issues[] = Issue::error(
            $where,
            sprintf('Dialogue entry %s is a plain page inside a list of variants.', $ordinal),
            'The game reads it as a variant with nothing to say. Move its text into a variant\'s lines.'
          );
          continue;
        }

        foreach (['lines', 'script', 'sets', 'conditions'] as $key) {
          if (array_key_exists($key, $page) && ! is_array($page[$key])) {
            $issues[] = Issue::error(
              $where,
              sprintf('Dialogue variant %s has %s that is %s, not a list.', $ordinal, $key, get_debug_type($page[$key])),
              'The game drops it.'
            );
          }
        }

        foreach ((array) ($page['lines'] ?? []) as $lineIndex => $line) {
          if (! is_array($line)) {
            $issues[] = Issue::error(
              $where,
              sprintf('Dialogue variant %s line %s is not a page.', $ordinal, is_int($lineIndex) ? $lineIndex + 1 : strval($lineIndex)),
              'The game filters it out. Write it as an array with text.'
            );
          } elseif (trim(strval(is_scalar($line['text'] ?? null) ? $line['text'] : '')) === '') {
            $issues[] = Issue::warning(
              $where,
              sprintf('Dialogue variant %s line %s has no text.', $ordinal, is_int($lineIndex) ? $lineIndex + 1 : strval($lineIndex)),
              'The game shows an empty box.'
            );
          }
        }

        $issues = [...$issues, ...$this->checkStateWrites((array) ($page['sets'] ?? []), $where)];
        continue;
      }

      if (trim(strval(is_scalar($page['text'] ?? null) ? $page['text'] : '')) === '') {
        $issues[] = Issue::warning(
          $where,
          sprintf('Dialogue page %s has no text.', $ordinal),
          'The game shows an empty box.'
        );
      }
    }

    return [...$issues, ...$this->checkStateWrites(is_array($entry['sets'] ?? null) ? $entry['sets'] : [], $where)];
  }

  /**
   * Returns each event marker's tiles on a map, keyed "x,y".
   *
   * @param ProjectMap $map The map.
   * @return array<string, array<string, true>> Tiles keyed by marker.
   */
  protected function eventAreaCells(ProjectMap $map): array
  {
    $cells = [];

    for ($y = 0; $y < $map->getHeight(); $y++) {
      for ($x = 0; $x < $map->getWidth(); $x++) {
        $marker = $map->getEventSymbol($x, $y);

        if (trim($marker) !== '') {
          $cells[$marker]["{$x},{$y}"] = true;
        }
      }
    }

    return $cells;
  }

  /**
   * Reports fields the runtime does not read. They are preserved by the
   * editor, so this is a warning, not a loss.
   *
   * @param array<string, mixed> $entry The NPC entry.
   * @param string $where Where it lives.
   * @return Issue[] The issue, if there is one.
   */
  protected function checkNpcUnknownFields(array $entry, string $where): array
  {
    $unknown = array_values(array_filter(
      array_keys($entry),
      static fn(string|int $key): bool => ! in_array($key, ProjectNpc::KNOWN_FIELDS, true)
    ));

    if ($unknown === []) {
      return [];
    }

    return [Issue::warning(
      $where,
      sprintf('It carries the field%s %s, which the game does not read.', count($unknown) === 1 ? '' : 's', implode(', ', array_map(strval(...), $unknown))),
      'The editor preserves them untouched. Remove them if they were meant to do something.'
    )];
  }

  /**
   * Checks where NPCs stand against each other, against event tiles and
   * spawn tiles.
   *
   * The game refuses to move onto a tile an NPC stands on. An NPC on one
   * tile of an event's area is fine while the area has another tile to step
   * onto (a shopkeeper behind the counter of a shop area, a guest inside a
   * celebration area). Only when fixed NPCs cover every tile of the area can
   * the event never fire; a wanderer, or an NPC its scenes move between
   * placements, only blocks it while there. Two NPCs on one tile: `npcAt`
   * finds the first, so the second can never be spoken to while both stand
   * still, unless they are never there together.
   *
   * Each NPC is judged on every placement its scenes can leave it on, with
   * what is true whenever it stands there ({@see NpcPlacementLifecycle}):
   * its default while no scene has moved it, each committed placement after.
   * Two placements share a tile only when their conditions together can
   * hold, as phases of one presence exclude each other, and as an arrival
   * whose scene walks it to another placement never rests on its default.
   *
   * @param ProjectMap $map The map.
   * @param ProjectWorkspace $workspace The project.
   * @param array<int, array{x: int, y: int, name: string, where: string, wanders: bool, width: int, conditions: array<int|string, mixed>, entry: array<string, mixed>}> $anchors The NPC anchors.
   * @return Issue[] The issues found.
   */
  protected function checkNpcCollisions(ProjectMap $map, ProjectWorkspace $workspace, array $anchors): array
  {
    $issues = [];
    $definitions = (array) ($map->getEditableData()['events'] ?? []);
    $spawns = $this->spawnTilesOn($map, $workspace);
    // Exclusion follows the project's current world abilities, never a catalogue installed for another project.
    $worldAbilities = $workspace->getWorldAbilities();
    $this->placementLifecycle ??= NpcPlacementLifecycle::read($workspace);
    $stances = [];

    foreach ($anchors as $index => $anchor) {
      $stances[$index] = $this->placementLifecycle->listVisibleStances($map->mapId, $anchor['entry'], $anchor, $worldAbilities->proveExclusive(...));
    }

    $occupiedBy = ['fixed' => [], 'any' => []];

    foreach ($stances as $index => $own) {
      foreach ($own as $stance) {
        $cell = $stance['x'] . ',' . $stance['y'];
        $occupiedBy['any'][$cell] = true;

        // An NPC its scenes move between placements blocks a tile only while there, as a wanderer does.
        if (! $anchors[$index]['wanders'] && count(array_unique(array_column($own, 'placement'))) === 1) {
          $occupiedBy['fixed'][$cell] = true;
        }
      }
    }

    $areaCells = $this->eventAreaCells($map);
    // One placement stood on in several stories is reported once.
    $report = static function (Issue $issue) use (&$issues): void {
      $issues[$issue->where . "\0" . $issue->message] = $issue;
    };
    $describe = static fn(array $stance, string $subject): string => $stance['placement'] === NpcPlacementSet::DEFAULT
      ? $subject : sprintf('%s at its %s placement', $subject, $stance['placement']);

    foreach ($anchors as $index => $anchor) {
      foreach ($anchors as $otherIndex => $other) {
        if ($otherIndex <= $index) {
          continue;
        }

        foreach ($stances[$index] ?? [] as $stance) {
          foreach ($stances[$otherIndex] ?? [] as $otherStance) {
            // Stances whose conditions exclude each other are never on the
            // field together, so they may share or overlap a tile.
            if ($worldAbilities->proveExclusive($stance['conditions'], $otherStance['conditions'])) {
              continue;
            }

            $it = $stance['placement'] === NpcPlacementSet::DEFAULT ? 'It' : sprintf('At its %s placement it', $stance['placement']);
            $neighbour = $describe($otherStance, 'NPC ' . $other['name']);

            if ($stance['x'] === $otherStance['x'] && $stance['y'] === $otherStance['y']) {
              $report($anchor['wanders'] || $other['wanders']
                ? Issue::warning(
                  $anchor['where'],
                  sprintf('%s starts on the same tile (%d, %d) as %s.', $it, $stance['x'], $stance['y'], $neighbour),
                  'Only one can be spoken to until the wanderer moves off.'
                )
                : Issue::error(
                  $anchor['where'],
                  sprintf('%s shares tile (%d, %d) with %s.', $it, $stance['x'], $stance['y'], $neighbour),
                  'The game finds the first NPC on a tile; the other can never be spoken to. Move one.'
                ));
            } elseif (
              $anchor['width'] > 1
              && $stance['y'] === $otherStance['y']
              && $otherStance['x'] > $stance['x']
              && $otherStance['x'] < $stance['x'] + $anchor['width']
            ) {
              $report(Issue::warning(
                $anchor['where'],
                sprintf('%s %d-column sprite covers the tile of %s at (%d, %d).',
                  $stance['placement'] === NpcPlacementSet::DEFAULT ? 'Its' : sprintf('At its %s placement its', $stance['placement']),
                  $anchor['width'], $neighbour, $otherStance['x'], $otherStance['y']),
                'The wide glyph is drawn over the neighbour. Leave a column between them.'
              ));
            }
          }
        }
      }

      foreach ($stances[$index] ?? [] as $stance) {
        $it = $stance['placement'] === NpcPlacementSet::DEFAULT ? 'It' : sprintf('At its %s placement it', $stance['placement']);
        $marker = $map->getEventSymbol($stance['x'], $stance['y']);

        $isAreaCovered = static fn(array $occupied): bool => array_diff_key($areaCells[$marker] ?? [], $occupied) === [];

        if (trim($marker) !== '' && isset($definitions[$marker]) && $isAreaCovered($occupiedBy['any'])) {
          $class = is_array($definitions[$marker]) ? strval($definitions[$marker]['class'] ?? '') : '';
          $classLabel = $class !== '' ? sprintf(' (%s)', basename(str_replace('\\', '/', $class))) : '';
          $report(! $isAreaCovered($occupiedBy['fixed'])
            ? Issue::warning(
              $anchor['where'],
              sprintf('%s starts on event marker %s%s at (%d, %d), and NPCs cover every tile of that event.', $it, $marker, $classLabel, $stance['x'], $stance['y']),
              'The player cannot step onto the event while they stand there, so it cannot fire until a wanderer moves off.'
            )
            : Issue::error(
              $anchor['where'],
              sprintf('%s stands on event marker %s%s at (%d, %d), and NPCs cover every tile of that event.', $it, $marker, $classLabel, $stance['x'], $stance['y']),
              'The player can never step onto the event, so it never fires. Move the NPC, or give the event a free tile.'
            ));
        }

        foreach ($spawns as $spawn) {
          if ($spawn['x'] === $stance['x'] && $spawn['y'] === $stance['y']) {
            $report(Issue::warning(
              $anchor['where'],
              sprintf('%s stands on %s at (%d, %d).', $it, $spawn['label'], $stance['x'], $stance['y']),
              'The player arrives on top of it and cannot speak to it until stepping off. Move one of them.'
            ));
          }
        }
      }
    }

    $issues = array_values($issues);

    // An NPC on a solid tile is not reported: the game refuses the tile
    // because the NPC stands there, and the player speaks to it from a
    // neighbour, exactly as on a floor tile -- an interactive sign placed
    // over the map's own sign glyph is the ordinary case, not a mistake.
    return $issues;
  }

  /**
   * Returns the tiles on a map where the player is placed: the game's
   * starting position and every transfer that arrives here.
   *
   * @param ProjectMap $map The map.
   * @param ProjectWorkspace $workspace The project.
   * @return array<int, array{x: int, y: int, label: string}> The tiles.
   */
  protected function spawnTilesOn(ProjectMap $map, ProjectWorkspace $workspace): array
  {
    $spawns = [];
    $positions = $workspace->getSystemField('startingPositions');
    $start = is_array($positions) ? ($positions['player'] ?? null) : null;

    if (
      is_array($start)
      && strval($start['destinationMap'] ?? '') === $map->mapId
      && is_array($start['spawnPoint'] ?? null)
      && is_numeric($start['spawnPoint']['x'] ?? null)
      && is_numeric($start['spawnPoint']['y'] ?? null)
    ) {
      $spawns[] = [
        'x' => intval($start['spawnPoint']['x']),
        'y' => intval($start['spawnPoint']['y']),
        'label' => "the player's starting tile",
      ];
    }

    foreach ($workspace->maps as $source) {
      foreach ((array) ($source->getEditableData()['events'] ?? []) as $marker => $definition) {
        if (! is_array($definition)) {
          continue;
        }

        $data = (array) ($definition['data'] ?? []);
        $spawnPoint = $data['spawnPoint'] ?? null;

        if (
          strval($data['destinationMap'] ?? '') !== $map->mapId
          || ! is_array($spawnPoint)
          || ! is_numeric($spawnPoint['x'] ?? null)
          || ! is_numeric($spawnPoint['y'] ?? null)
        ) {
          continue;
        }

        $spawns[] = [
          'x' => intval($spawnPoint['x']),
          'y' => intval($spawnPoint['y']),
          'label' => sprintf('the arrival tile of %s event %s', $source->mapId, strval($marker)),
        ];
      }
    }

    return $spawns;
  }

  /**
   * Checks stable NPC identities used by authored movement routes.
   *
   * NPC ids remain optional for existing definitions, but every non-empty id
   * must be unique within its map.
   *
   * @return Issue[] The issues found.
   */
  protected function checkNpcIdentities(ProjectMap $map): array
  {
    $seen = [];
    $issues = [];

    foreach ((array) ($map->getEditableData()['npcs'] ?? []) as $index => $npc) {
      if (! is_array($npc)) {
        continue;
      }

      $where = sprintf(
        '%s NPC %s',
        $map->mapId,
        is_scalar($npc['name'] ?? null) && trim(strval($npc['name'])) !== ''
          ? trim(strval($npc['name']))
          : sprintf('entry %s', is_int($index) ? $index + 1 : strval($index))
      );

      if (array_key_exists('id', $npc) && ! is_scalar($npc['id']) && $npc['id'] !== null) {
        $issues[] = Issue::error(
          $where,
          sprintf('Its id is %s, not text.', get_debug_type($npc['id'])),
          'A stable id is a short slug like gate-guard. Recreate it in the editor, which assigns one.'
        );
        continue;
      }

      $id = trim(strval($npc['id'] ?? ''));

      if ($id === '') {
        $issues[] = Issue::warning(
          $where,
          'It has no stable id, so a move_route cannot target it.',
          'Select it in NPC mode and press Enter on the "No stable id" row to assign one from its name.'
        );
        continue;
      }

      if ($id !== strval($npc['id'])) {
        $issues[] = Issue::warning(
          $where,
          sprintf('Its id "%s" has surrounding whitespace.', strval($npc['id'])),
          'The game trims it when matching; write it without the spaces so routes and diagnostics agree.'
        );
      }

      if (isset($seen[$id])) {
        $issues[] = Issue::error(
          $map->mapId,
          sprintf('NPC id "%s" is used more than once (entries %d and %d).', $id, $seen[$id] + 1, $index + 1),
          'NPC route targets must be unique within a map.'
        );
        continue;
      }

      $seen[$id] = $index;
    }

    return $issues;
  }

  /**
   * Checks for a key written twice in a map's data file.
   *
   * PHP keeps the last of a repeated key and says nothing, so an author can
   * write a block, write it again differently further down, and have the first
   * one silently discarded. That is exactly how a project ends up with
   * encounters that never fire.
   *
   * @param ProjectMap $map The map.
   * @return Issue[] The issues found.
   */
  protected function checkDuplicateKeys(ProjectMap $map): array
  {
    $issues = [];

    foreach ($this->duplicateKeysAt($map, []) as $key => $lines) {
      $issues[] = Issue::error(
        $map->mapId,
        sprintf('"%s" is declared %d times (lines %s).', $key, count($lines), implode(', ', $lines)),
        'PHP keeps the last one and discards the rest without a word.'
      );
    }

    foreach ($this->duplicateKeysAt($map, ['events']) as $marker => $lines) {
      $issues[] = Issue::error(
        $map->mapId,
        sprintf('The event marker "%s" is defined %d times (lines %s).', $marker, count($lines), implode(', ', $lines)),
        'PHP keeps the last definition and discards the rest without a word.'
      );
    }

    return $issues;
  }

  /**
   * Checks what the editor's source model makes of the map's data file.
   *
   * A data file whose source cannot be held for in-place rewriting keeps
   * every byte -- the editor refuses data edits on that map rather than
   * regenerate the file -- so the author should hear it here, not first at
   * a refused edit. Two id-less NPCs sharing one name are reported for the
   * same reason: a structural edit identifies a legacy NPC by its name, and
   * a name two rows carry identifies nothing.
   *
   * @param ProjectMap $map The map.
   * @return Issue[] The issues found.
   */
  protected function checkMapSource(ProjectMap $map): array
  {
    $issues = [];
    $issue = $map->dataSourceIssue();

    if ($issue !== null) {
      $issues[] = Issue::error(
        $map->mapId,
        sprintf('%s cannot be preserved for editing: %s.', basename($map->dataPath), $issue),
        'The editor refuses data edits on this map rather than rewrite the file; repair it by hand.'
      );
    }

    $names = [];

    foreach ((array) ($map->getEditableData()['npcs'] ?? []) as $npc) {
      if (! is_array($npc) || trim(strval($npc['id'] ?? '')) !== '') {
        continue;
      }

      $name = trim(strval($npc['name'] ?? ''));

      if ($name !== '') {
        $names[$name] = ($names[$name] ?? 0) + 1;
      }
    }

    foreach ($names as $name => $count) {
      if ($count > 1) {
        $issues[] = Issue::warning(
          $map->mapId,
          sprintf('%d NPCs named "%s" have no stable id.', $count, $name),
          'A structural edit identifies a legacy NPC by its unique name; give each an id.'
        );
      }
    }

    return $issues;
  }

  /**
   * Returns the keys written more than once inside one block of a map's
   * data source, with the lines they were written on.
   *
   * The evaluated file cannot show this: PHP keeps the last value for a
   * repeated key and discards the others while parsing, so the source is
   * the only place a second `'Bat x 2' => 3` still exists. Short array
   * syntax only, which is what the editor writes and what every project map
   * uses.
   *
   * @param array<int, string> $path The block to look inside; [] is the top level.
   * @return array<string, int[]> Duplicate keys to their line numbers.
   */
  protected function duplicateKeysAt(ProjectMap $map, array $path): array
  {
    if (! is_file($map->dataPath)) {
      return [];
    }

    $source = file_get_contents($map->dataPath);

    if ($source === false) {
      return [];
    }

    $tokens = token_get_all($source);
    $depth = 0;
    $keyOfArray = [];
    $pendingKey = null;
    $occurrences = [];
    // Whether each open bracket or parenthesis opened an array: `[...]`, or
    // `array(...)` as var_export writes it, beside the parentheses of calls.
    $opened = [];
    $previous = null;

    foreach ($tokens as $index => $token) {
      if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
        continue;
      }
      $after = $previous;
      $previous = $token;

      if (! is_array($token)) {
        $opens = $token === '[' || ($token === '(' && is_array($after) && $after[0] === T_ARRAY);
        if ($opens) {
          $opened[] = true;
          $depth++;
          // The key this array was written against, so a nested block knows
          // its own name.
          $keyOfArray[$depth] = $pendingKey;
          $pendingKey = null;

          continue;
        }

        if ($token === '(') {
          $opened[] = false;

          continue;
        }

        if ($token === ']' || $token === ')') {
          if (array_pop($opened) === true) {
            unset($keyOfArray[$depth]);
            $depth = max(0, $depth - 1);
            $pendingKey = null;
          }

          continue;
        }

        if ($token === ',') {
          $pendingKey = null;
        }

        continue;
      }

      if ($token[0] !== T_CONSTANT_ENCAPSED_STRING || ! $this->isFollowedByArrow($tokens, $index)) {
        continue;
      }

      $key = trim($token[1], "'\"");

      // The path of the block this key sits in: every array above it except
      // the outermost one, which is the returned data itself.
      $here = [];

      for ($level = 2; $level <= $depth; $level++) {
        $here[] = $keyOfArray[$level] ?? '';
      }

      if ($here === $path) {
        $occurrences[$key][] = $token[2];
      }

      $pendingKey = $key;
    }

    return array_filter($occurrences, static fn(array $lines): bool => count($lines) > 1);
  }

  /**
   * Determines whether a token is followed by a double arrow.
   *
   * @param array<int, array|string> $tokens The file's tokens.
   * @param int $index The token to look after.
   * @return bool True when the next meaningful token is `=>`.
   */
  protected function isFollowedByArrow(array $tokens, int $index): bool
  {
    for ($next = $index + 1; $next < count($tokens); $next++) {
      $token = $tokens[$next];

      if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
        continue;
      }

      return is_array($token) && $token[0] === T_DOUBLE_ARROW;
    }

    return false;
  }

  /**
   * Checks that quests ask for things that exist.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues found.
   */
  protected function checkQuests(ProjectWorkspace $workspace): array
  {
    $quests = $workspace->getQuests();

    if ($quests === []) {
      return [];
    }

    $issues = [];
    // Every inventory definition, not only the consumables: a quest may ask
    // for a weapon, and a prerequisite may name any of them.
    $items = $this->inventoryCatalog?->ids() ?? [];
    $foes = [...$this->labelsOf($workspace, 'troops'), ...$this->labelsOf($workspace, 'enemies')];
    $questIds = array_map(static fn(ProjectQuest $quest): string => $quest->getId(), $quests);
    $known = ['quests' => $questIds, 'inventory' => $items, 'maps' => $workspace->mapIds];

    foreach ($quests as $quest) {
      $questId = $quest->getId();
      $where = sprintf('quest %s', $questId !== '' ? $questId : '(unnamed)');

      if ($questId === '') {
        $issues[] = Issue::error($where, 'The quest has no id.', 'Every quest needs one; it is what triggers grant.');
      }

      $issues = [
        ...$issues,
        ...$this->checkObjectives($quest, $where, $workspace->mapIds, $items, $foes, $known, $workspace),
        ...$this->checkConditions($quest->getPrerequisites(), $where, $known, true),
        ...$this->checkWaymarks($quest->getStartWaymarks(), $where . ' start', $workspace->mapIds, $known, $workspace),
      ];
    }

    return $issues;
  }

  /**
   * Checks one quest's objectives.
   *
   * @param ProjectQuest $quest The quest.
   * @param string $where What to call it in a message.
   * @param string[] $mapIds Every map in the project.
   * @param string[] $items Every item.
   * @param string[] $foes Every troop and enemy.
   * @param array<string, string[]> $known Known project references.
   * @return Issue[] The issues found.
   */
  protected function checkObjectives(
    ProjectQuest $quest,
    string $where,
    array $mapIds,
    array $items,
    array $foes,
    array $known,
    ?ProjectWorkspace $workspace = null,
  ): array
  {
    $objectives = $quest->getObjectives();
    $issues = [];

    if ($objectives === []) {
      return [Issue::error($where, 'The quest has no objectives.', 'It could never be completed.')];
    }

    foreach ($objectives as $objective) {
      $type = strval($objective['type'] ?? '');
      $target = trim(strval($objective['target'] ?? ''));
      $rawRevealedDescription = $objective['revealedDescription'] ?? '';
      $revealedDescription = is_string($rawRevealedDescription) ? trim($rawRevealedDescription) : '';
      $revealConditions = $objective['revealConditions'] ?? [];

      if (! is_string($rawRevealedDescription)) {
        $issues[] = Issue::error($where, 'An objective has malformed revealed text.', 'Use a string for revealedDescription.');
      }

      if (! is_array($revealConditions)) {
        $issues[] = Issue::error($where, 'An objective has malformed reveal conditions.', 'Use a list of world conditions.');
      }

      if ($revealedDescription !== '' && (! is_array($revealConditions) || $revealConditions === [])) {
        $issues[] = Issue::error(
          $where,
          'An objective has revealed text but no reveal conditions.',
          'Add world conditions so the journal knows when that text is safe to show.'
        );
      }

      if (is_array($revealConditions) && $revealConditions !== [] && $revealedDescription === '') {
        $issues[] = Issue::error(
          $where,
          'An objective has reveal conditions but no revealed text.',
          'Add the more specific journal text, or remove the unused conditions.'
        );
      }

      if (is_array($revealConditions)) {
        $issues = [
          ...$issues,
          ...$this->checkConditions($revealConditions, $where . ' objective reveal', $known),
        ];
      }

      $issues = [...$issues, ...$this->checkWaymarks($objective['waymarks'] ?? [], $where, $mapIds, $known, $workspace)];

      if ($target === '') {
        $issues[] = Issue::error($where, sprintf('A "%s" objective names no target.', $type), 'It can never advance.');
        continue;
      }

      $missing = match ($type) {
        'reach_map' => ! in_array($target, $mapIds, true) ? 'map' : null,
        'collect' => $items !== [] && $this->inventoryCatalog?->has($target) === false ? 'item' : null,
        'defeat' => $foes !== [] && ! in_array($target, $foes, true) ? 'enemy or troop' : null,
        default => null,
      };

      if ($missing !== null) {
        $issues[] = Issue::error(
          $where,
          sprintf('The objective wants the %s "%s", which the project does not define.', $missing, $target),
          'The objective can never be satisfied.'
        );
      }
    }

    return $issues;
  }

  /**
   * Checks a list of quest waymarks (an objective's, or a quest's start
   * waymarks): the Engine's own shape rules, a map the project defines, a
   * subject that map still has, and their conditions.
   *
   * @param mixed $waymarks The authored list.
   * @param string[] $mapIds Every map in the project.
   * @param array<string, string[]> $known Known project references.
   * @return Issue[] The issues found.
   */
  protected function checkWaymarks(mixed $waymarks, string $where, array $mapIds, array $known, ?ProjectWorkspace $workspace): array
  {
    if (! is_array($waymarks) || ! array_is_list($waymarks)) {
      return [Issue::error($where, 'The waymarks are malformed.', 'Use a list of waymarks, each naming a map.')];
    }

    $issues = [];
    $categories = ['event' => 'event_markers', 'npc' => 'map_npcs', 'object' => 'map_world_objects', 'landmark' => 'map_landmarks'];

    foreach ($waymarks as $index => $entry) {
      $at = sprintf('%s waymark %d', $where, $index + 1);

      try {
        $waymark = QuestWaymark::fromArray($entry);
      } catch (InvalidArgumentException $exception) {
        $issues[] = Issue::error($at, 'The waymark cannot be read: ' . $exception->getMessage(), 'The quest is skipped until it is fixed.');
        continue;
      }

      if (! in_array($waymark->map, $mapIds, true)) {
        $issues[] = Issue::error($at, sprintf('The waymark names the map "%s", which the project does not define.', $waymark->map),
          'Choose one of the project\'s maps.');
        continue;
      }

      $map = $workspace === null ? null : (new ReferenceCatalog($workspace))->findMap($waymark->map);

      if ($waymark->subject !== null && $map !== null
        && ! in_array($waymark->subjectId, (new ReferenceCatalog($workspace, $map))->valuesFor($categories[$waymark->subject->value]), true)) {
        $issues[] = Issue::error($at, sprintf('The waymark points at %s "%s", which %s does not have.',
          $waymark->subject->value, $waymark->subjectId, $waymark->map), 'It would never be shown; choose what is on that map now.');
      }

      $issues = [...$issues, ...$this->checkConditions($waymark->conditions, $at, $known)];
    }

    return $issues;
  }

  /**
   * Returns the names a database category defines.
   *
   * @param ProjectWorkspace $workspace The project.
   * @param string $category The category key.
   * @return string[] The names.
   */
  protected function labelsOf(ProjectWorkspace $workspace, string $category): array
  {
    $database = $workspace->getRecordDatabase($category);

    if ($database === null) {
      return [];
    }

    $names = [];

    foreach ($database->getRecords() as $record) {
      $name = trim(strval($record->get('name') ?? ''));

      if ($name !== '') {
        $names[] = $name;
      }
    }

    return $names;
  }

  /**
   * The reference categories the validator's own checks name directly.
   * Registered script commands add theirs through
   * {@see collectKnownReferences()}, so a new command reference kind never
   * needs listing here.
   */
  protected const array DIRECT_REFERENCE_CATEGORIES = [
    'quests', 'maps', 'troops', 'inventory', 'bgm', 'sfx', 'common_events', 'cinematics', 'summons',
    'animations', 'effects', 'actors', 'income_schedules', SkitPlaybackFields::REFERENCE_CATEGORY,
    ReferenceCatalog::WORLD_ABILITIES,
  ];

  /**
   * What the project defines, for every category a reference check may
   * consult: the validator's direct categories and every category a
   * registered command's reference resolves to. Every reference check reads
   * this one map, so no check knows fewer kinds than the commands it walks.
   *
   * @return array<string, string[]> The values, by ReferenceCatalog category.
   */
  protected function collectKnownReferences(ProjectWorkspace $workspace): array
  {
    $categories = self::DIRECT_REFERENCE_CATEGORIES;

    foreach (ScriptCommandReference::cases() as $reference) {
      // Map-local and cinematic-local kinds are checked where the script runs, never against the whole project.
      $source = ScriptReferenceSource::forReference($reference);

      if ($source->scope === ScriptReferenceScope::PROJECT && $source->category !== null) {
        $categories[] = $source->category;
      }
    }

    $catalog = new ReferenceCatalog($workspace);
    $known = [];

    foreach (array_unique($categories) as $category) {
      $known[$category] = $catalog->valuesFor($category);
    }

    return $known;
  }

  /**
   * Checks everything that names another resource.
   *
   * The editor's pickers keep new references honest, but a project also
   * holds hand-written condition lines, scripts authored in an editor of the
   * author's choosing, and data that predates the picker. A name that
   * matches nothing fails silently at runtime -- a skit that never plays, a
   * command that gives no item -- so it is worth saying here.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues found.
   */
  protected function checkReferences(ProjectWorkspace $workspace): array
  {
    $known = $this->collectKnownReferences($workspace);

    return [
      ...$this->checkConfigReferences($workspace, $known),
      ...$this->checkDashConditionReferences($workspace, $known),
      ...$this->checkWorldAbilityConditionReferences($workspace, $known),
      ...$this->checkSkitReferences($workspace, $known),
      ...$this->checkMapReferences($workspace, $known),
      ...$this->checkScriptReferences($workspace, $known),
      ...$this->checkTroopEventReferences($workspace, $known),
      ...$this->checkAchievementReferences($workspace, $known),
    ];
  }

  /**
   * Checks what the dash's unlock conditions name: the quests, items and
   * world powers it waits on. Their shape is the DashValidator's.
   *
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  protected function checkDashConditionReferences(ProjectWorkspace $workspace, array $known): array
  {
    $dash = $workspace->getSystemField(DashSettings::KEY);
    $conditions = is_array($dash) ? ($dash[DashSettings::CONDITIONS] ?? null) : null;

    return is_array($conditions) && array_is_list($conditions)
      ? $this->checkConditions($conditions, 'assets/Data/system.php: dash conditions', $known)
      : [];
  }

  /**
   * Checks what each world power's unlock conditions name: the quests and
   * items it waits on. The powers it depends on are the Engine catalogue's
   * own to check, with its dependency cycles.
   *
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  protected function checkWorldAbilityConditionReferences(ProjectWorkspace $workspace, array $known): array
  {
    $issues = [];
    foreach ($workspace->getWorldAbilities()->catalog?->getAbilities() ?? [] as $ability) {
      $issues = [...$issues, ...$this->checkConditions($ability->conditions,
        sprintf('%s: world power %s conditions', ProjectWorldAbilities::RELATIVE_PATH, $ability->id), $known)];
    }

    return $issues;
  }

  /**
   * Checks the config.php settings that name another resource, where this
   * validation knows the resources of that kind.
   *
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  protected function checkConfigReferences(ProjectWorkspace $workspace, array $known): array
  {
    $issues = [];
    foreach (ProjectConfig::ENGINE_REFERENCES as $path => $category) {
      $value = $workspace->config?->getRecord($path)->get('value');
      if (is_string($value) && isset($known[$category])) {
        $issues = [...$issues, ...$this->checkReference($value, $category, 'setting ' . $path, 'config.php: ' . $path, $known)];
      }
    }
    return $issues;
  }

  /**
   * Checks what achievement conditions name, as every other condition list
   * is checked. Database > Achievements authors them; a hand-written file
   * is checked the same way.
   *
   * @param ProjectWorkspace $workspace The project.
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  protected function checkAchievementReferences(ProjectWorkspace $workspace, array $known): array
  {
    $path = $workspace->projectRoot . '/' . \Ichiloto\Editor\Progression\AchievementFields::RELATIVE_PATH;
    $file = ProjectDirectoryContext::run(
      $workspace->projectRoot,
      static fn(): PhpDataFile => PhpDataFile::load($path),
    );

    if (! is_array($file->payload)) {
      return [];
    }

    $issues = [];

    foreach ($file->payload as $achievement) {
      if (! is_array($achievement)) {
        continue;
      }

      $where = sprintf('achievement %s', strval($achievement['id'] ?? '(unnamed)'));
      $issues = [
        ...$issues,
        ...$this->checkConditions((array) ($achievement['conditions'] ?? []), $where, $known),
      ];
    }

    return $issues;
  }

  /**
   * Checks a command that plays a selected Skit: it must name a current
   * Skit, and one gated to a map must be played on that map, as the runtime
   * fails a Skit its map gate refuses. Story conditions are runtime state,
   * so they are not judged here.
   *
   * @param array<string, mixed> $command
   * @param array<string, string[]> $known
   * @return Issue[]
   */
  protected function checkSkitPlayback(array $command, string $where, array $known, ScriptMapState $map): array
  {
    $skit = trim(strval($command[SkitPlaybackFields::getReferenceField()] ?? ''));
    if ($skit === '') {
      return [Issue::error($where, 'It plays no skit.', 'Choose a skit from the picker.')];
    }
    $issues = $this->checkReference($skit, SkitPlaybackFields::REFERENCE_CATEGORY, 'skit', $where, $known);
    $gate = $this->skitMaps[$skit] ?? [];
    if ($issues === [] && $gate !== [] && $map->mapIds !== null
      && array_intersect($gate, array_map(strtolower(...), $map->mapIds)) === []) {
      $location = count($gate) === 1 ? sprintf('the map "%s"', $gate[0])
        : sprintf('these maps: %s', implode(', ', $gate));
      $issues[] = Issue::error(
        $where,
        sprintf('It plays the skit "%s", which plays only on %s, from %s.', $skit, $location, $map->description),
        'The runtime fails this command. Play the skit on its map, or change the skit\'s Where.'
      );
    }

    return $issues;
  }

  /**
   * The maps each location-bound Skit plays on, by Skit ID.
   *
   * @return array<string, list<string>>
   */
  protected function readSkitMaps(ProjectWorkspace $workspace): array
  {
    $maps = [];
    foreach ($workspace->getRecordDatabase(SkitPlaybackFields::REFERENCE_CATEGORY)?->getRecords() ?? [] as $record) {
      $skit = (array) $record->toArray();
      $id = trim(strval($skit['id'] ?? ''));
      if ($id === '') { continue; }
      try {
        $definition = SkitPlaybackFields::readSkitPlayback($skit, "Skit {$id}");
      } catch (InvalidArgumentException) {
        continue; // The record check reports invalid playback definitions.
      }
      $maps[$id] = $definition['mapIds'];
    }

    return $maps;
  }

  /**
   * Checks the skits' map and conditions.
   *
   * @param ProjectWorkspace $workspace The project.
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  protected function checkSkitReferences(ProjectWorkspace $workspace, array $known): array
  {
    $database = $workspace->getRecordDatabase('skits');

    if (! $database instanceof ProjectRecordDatabase) {
      return [];
    }

    $issues = [];
    try {
      $actors = $workspace->actorDatabase->createActorStore();
    } catch (InvalidArgumentException|\RuntimeException $exception) {
      $actors = null;
      $issues[] = Issue::error('skit actors', $exception->getMessage(), 'Repair the actor registry before validating skit actor references.');
    }

    $knownMaps = array_map(strtolower(...), $known['maps']);
    foreach ($database->getRecords() as $record) {
      $skit = (array) $record->toArray();
      $where = sprintf('skit %s', strval($skit['id'] ?? '(unnamed)'));

      $issues = [...$issues, ...$this->checkConditions((array) ($skit['conditions'] ?? []), $where, $known)];
      try {
        $definition = SkitPlaybackFields::readSkitPlayback($skit, ucfirst($where));
        foreach (array_diff($definition['mapIds'], $knownMaps) as $map) {
          $issues[] = Issue::error($where, sprintf('It names the map "%s", which does not exist.', $map),
            'Choose its locations from the map picker.');
        }
        foreach ($definition['sounds'] as $cue => $sound) {
          $issues = [...$issues, ...$this->checkReference($sound, 'sfx', sprintf('%s sound', $cue), $where, $known)];
        }
      } catch (InvalidArgumentException $exception) {
        $issues[] = Issue::error($where, $exception->getMessage(), 'Choose the skit’s locations, trigger and sounds from their pickers.');
      }
      foreach ($skit['beats'] ?? [] as $index => $beat) {
        if (! is_array($beat)) {
          $issues[] = Issue::error($where, 'Each skit beat must be a data record.');
          continue;
        }
        if ($actors === null) { continue; }
        $speaker = SkitSpeaker::getFromBeat($beat, $actors);
        $beatLocation = sprintf('%s beat %d', $where, $index + 1);
        foreach ($speaker->notices as $notice) {
          $issues[] = Issue::warning($beatLocation, $notice, 'Choose the Actor picker to persist the stable actor id.');
        }
        foreach ($speaker->errors as $error) {
          $hint = array_key_exists('actor', $beat) && array_key_exists('speaker', $beat)
            ? 'Choose an Actor, or enter a non-actor speaker, not both.'
            : (array_key_exists('actor', $beat)
              ? 'Choose an existing actor from the Actor picker; the reference must use its stable id, not its display name.'
              : 'Enter plain display text for a non-actor speaker.');
          $issues[] = Issue::error($beatLocation, $error, $hint);
        }
      }
    }

    return $issues;
  }

  /**
   * Checks the event scripts' commands.
   *
   * @param ProjectWorkspace $workspace The project.
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  /**
   * Checks what each troop event page's commands name (items, sounds,
   * Common Events, switches) as a script's commands are checked.
   *
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[]
   */
  protected function checkTroopEventReferences(ProjectWorkspace $workspace, array $known): array
  {
    $database = $workspace->getRecordDatabase('troops');
    $issues = [];

    foreach ($database instanceof ProjectRecordDatabase ? $database->getRecords() : [] as $record) {
      $name = trim(strval($record->get('name') ?? '')) ?: '(unnamed)';
      $pages = $record->get('events');

      foreach (is_array($pages) ? $pages : [] as $page => $entry) {
        if (is_array($entry) && is_array($entry['commands'] ?? null)) {
          // The Engine's battle page reader judges where a page's commands run.
          $issues = [...$issues, ...$this->checkCommands($entry['commands'],
            sprintf('troop %s event page %d', $name, intval($page) + 1), $known, scriptContext: null)];
        }
      }
    }

    return $issues;
  }

  protected function checkScriptReferences(ProjectWorkspace $workspace, array $known): array
  {
    $database = $workspace->getRecordDatabase('common_events');

    if (! $database instanceof ProjectRecordDatabase) {
      return [];
    }

    $issues = [];

    foreach ($database->getRecords() as $record) {
      $script = (array) $record->toArray();
      $scriptId = trim(strval($script['__scriptId'] ?? ''));
      $where = sprintf('event script %s', $scriptId !== '' ? $scriptId : '(unnamed)');

      if ($scriptId !== '') {
        if (isset($this->legacyCommonEventIds[$scriptId])) {
          // Already checked from each real legacy entry point, with the map
          // and NPC context that invocation actually receives.
          continue;
        }

        if (isset($this->cinematicCommonEventIds[$scriptId])) {
          // Cinematic-only Common Events are checked while walking their
          // owner, where cast, stage and current-map context exist.
          continue;
        }

        // With no cinematic owner or legacy caller, retain the conservative
        // standalone contract used before context-aware validation.
        $this->legacyCommonEventIds[$scriptId] = true;
      }

      $issues = [...$issues, ...$this->checkCommands(
        (array) ($script['commands'] ?? []),
        $where,
        $known,
        commonEventStack: $scriptId !== '' ? [$scriptId] : [],
        // Nothing runs it yet: it is judged as a reusable script awaiting its caller.
        scriptContext: EventScriptContext::REUSABLE,
      )];
    }

    return $issues;
  }

  /**
   * Checks a command list, following the arms a command branches into.
   *
   * @param array<int, mixed> $commands The commands.
   * @param string $where Where they live.
   * @param array<string, string[]> $known What the project defines.
   * @param EventScriptContext|null $scriptContext Where the Engine runs the script: a map's events and NPCs run
   *   theirs on the field. Null where another Engine reader judges the context (a troop's battle pages).
   * @return Issue[] The issues found.
   */
  protected function checkCommands(
    array $commands,
    string $where,
    array $known,
    ?array $npcIds = null,
    ?string $mapId = null,
    array $npcIdsByMap = [],
    array $commonEventStack = [],
    ?EventScriptContext $scriptContext = EventScriptContext::FIELD,
  ): array
  {
    $context = ['map' => ScriptMapState::startOn($mapId, $npcIds), 'npcIdsByMap' => $npcIdsByMap];

    return [
      ...($scriptContext === null ? [] : $this->checkScriptContext($commands, $scriptContext, $where)),
      ...$this->walkEventCommands($commands, $where, $known, $context, $commonEventStack),
    ];
  }

  /**
   * Has the Engine judge where a script's commands may run
   * ({@see EventCommandRequirements}): the script itself and, through the
   * project's reusable event scripts, every script it calls, in the context
   * its caller gives them. A command that needs an active cinematic (a
   * framing phase) is refused in a field script and in the scripts a field
   * script runs, and a reusable script's framing phases select subjects
   * directly, never a caller's bound keys.
   *
   * @param array<int, mixed> $commands The script's commands.
   * @param CinematicFramingDefinition|null $framing The subjects a cinematic binds, for its own script.
   * @param string $path What the Engine's command path starts from.
   * @return Issue[] The Engine's refusal, with its command path.
   */
  protected function checkScriptContext(array $commands, EventScriptContext $scriptContext, string $where,
    ?CinematicFramingDefinition $framing = null, string $path = 'script'): array
  {
    try {
      // A script that does not exist has no commands to judge; the reference check reports it.
      EventCommandRequirements::validate($commands, $scriptContext,
        fn(string $id): array => array_values($this->commonEventScripts[$id] ?? []), $framing, $path,
        $this->getScriptCommandCatalog());
    } catch (InvalidArgumentException $refusal) {
      return [Issue::error($where, $refusal->getMessage(),
        'The Engine refuses this script where it runs; the message names the command path, through the reusable event scripts it calls.')];
    }

    return [];
  }

  /**
   * Nested sequences and Common Events share the caller's current map.
   * Independent entry points receive a fresh context through checkCommands().
   * @param array<int, mixed> $commands
   * @param array<string, string[]> $known
   * @param array{map: ScriptMapState, npcIdsByMap: array<string, string[]>} $context
   * @param string[] $commonEventStack
   * @return Issue[]
   */
  protected function walkEventCommands(array $commands, string $where, array $known, array &$context, array $commonEventStack = []): array
  {
    $issues = [];

    foreach ($commands as $command) {
      if (! is_array($command)) {
        continue;
      }

      $type = strval($command['type'] ?? '');

      $registered = $this->getScriptCommandCatalog()->findDefinition($type);

      if ($registered !== null) {
        // Outside a cinematic there is no conversation to select a group of.
        $issues = [...$issues, ...$this->checkRegisteredCommand($registered, $command, $where, $known, $context['map'], null)];
      } elseif (! in_array($type, EventInterpreter::COMMAND_TYPES, true)) {
        $issues[] = Issue::error(
          $where,
          sprintf('It uses the unknown event command type "%s".', $type !== '' ? $type : '(empty)'),
          'Choose a command built into the runtime, or one the Engine or the project registers.'
        );
      }

      $issues = [...$issues, ...$this->checkSharedCommandSemantics($command, $where, $context['map']->npcIds, $context['map']->description)];

      $named = match ($type) {
        'give_item' => ['inventory', 'item', 'item'],
        'play_music' => ['bgm', 'music', 'track'],
        'play_sound' => ['sfx', 'sound', 'sound'],
        'accept_quest' => ['quests', 'id', 'quest'],
        'transfer', 'transfer_through_door' => ['maps', 'map', 'map'],
        'start_battle' => ['troops', 'troop', 'troop'],
        default => null,
      };

      $issues = [...$issues, ...$this->checkDoorTransfer($command, $where, $known)];

      if (is_array($named)) {
        [$category, $key, $noun] = $named;
        $issues = [
          ...$issues,
          ...$this->checkReference(strval($command[$key] ?? ''), $category, $noun, $where, $known),
        ];
      }

      if ($type === SkitPlaybackFields::getCommandType()) {
        $issues = [...$issues, ...$this->checkSkitPlayback($command, $where, $known, $context['map'])];
      }

      if ($type === StorybookPlaybackFields::getCommandType()) {
        $issues = [...$issues, ...$this->storybooks->checkPlayback($command, $where)];
        $finish = StorybookPlaybackFields::getFinishField();
        if ($finish !== null && array_key_exists($finish, $command)) {
          try {
            CinematicScriptValidator::validateStorybookPlayback($command, $where, 'command');
          } catch (InvalidArgumentException $error) {
            $issues[] = Issue::error($where, $error->getMessage(), 'Correct the After Reading command list.');
          }
        }
      }

      if ($type === 'field_animation') {
        // An event script runs the same command a cinematic does, and the
        // runtime holds it to the same contract.
        try {
          CinematicScriptValidator::validateFieldAnimation($command, $where, 'command');
          $issues = [...$issues, ...$this->checkFieldAnimationReference($command, $where, $known)];
        } catch (InvalidArgumentException $exception) {
          $issues[] = Issue::error($where, $exception->getMessage(), 'The runtime stops the script at this command.');
        }
      }

      if ($type === 'common_event') {
        $eventId = trim(strval($command['id'] ?? ''));

        if ($eventId === '' || preg_match('/^[a-zA-Z0-9._-]+$/', $eventId) !== 1) {
          $issues[] = Issue::error(
            $where,
            'A common_event command requires a safe stable id.',
            'Choose an existing Common Event from the picker.'
          );
        } else {
          $issues = [
            ...$issues,
            ...$this->checkReference($eventId, 'common_events', 'common event', $where, $known),
          ];

          if (isset($this->commonEventScripts[$eventId])) {
            $this->legacyCommonEventIds[$eventId] = true;

            if (in_array($eventId, $commonEventStack, true)) {
              $issues[] = $this->getCommonEventCycleIssue($where, [...$commonEventStack, $eventId]);
            } else {
              $issues = [...$issues, ...$this->walkEventCommands(
                $this->commonEventScripts[$eventId],
                sprintf('%s common event %s', $where, $eventId),
                $known,
                $context,
                [...$commonEventStack, $eventId],
              )];
            }
          }
        }
      }

      $issues = [...$issues, ...$this->checkConditions((array) ($command['conditions'] ?? []), $where, $known)];

      foreach (CommandMapContext::getBodies($command) as $body) {
        $issues = [...$issues, ...$this->walkEventCommands(
          $body['commands'],
          $where,
          $known,
          $context,
          $commonEventStack,
        )];
      }

      if ($type === 'parallel') {
        [$laneIssues, $context['map']] = $this->walkParallelLanes(
          $command,
          $context['map'],
          $context['npcIdsByMap'],
          $commonEventStack,
          function (array $laneCommands, ScriptMapState $laneStart) use (&$context, $where, $known, $commonEventStack): array {
            $context['map'] = $laneStart;
            $laneIssues = $this->walkEventCommands($laneCommands, $where, $known, $context, $commonEventStack);

            return [$laneIssues, $context['map']];
          },
        );
        $issues = [...$issues, ...$laneIssues];
      }

      // Alternative arms start on the same map, not at the end of a sibling arm.
      $branchContexts = [];
      foreach (CommandMapContext::getArms($command) as $arm) {
        $branchContext = $context;
        $issues = [...$issues, ...$this->walkEventCommands(
          $arm['commands'],
          $where,
          $known,
          $branchContext,
          $commonEventStack,
        )];
        $branchContexts[] = $branchContext;
      }

      if ($branchContexts !== []) {
        // An omitted alternative can leave the current map unchanged.
        if (CommandMapContext::canSkipArms($command)) {
          $branchContexts[] = $context;
        }
        // A command after a branch can address only NPCs present on every possible map.
        $context['map'] = ScriptMapState::mergeStates(array_column($branchContexts, 'map'));
      }

      $destination = CommandMapContext::findDestinationMap($command, $this->doors?->createDestinationResolver());
      if ($destination !== null) {
        $context['map'] = $context['map']->transferTo($destination, $context['npcIdsByMap']);
      }
    }

    return $issues;
  }

  /**
   * Walks a parallel command's lanes as the Engine runs them
   * ({@see ScriptMapState::walkParallelLanes()}), gathering each lane's issues.
   *
   * @param array<string, mixed> $command The parallel command.
   * @param array<string, string[]> $npcIdsByMap Each known map's NPCs.
   * @param string[] $commonEventStack Reusable event scripts being followed.
   * @param callable(array<int, mixed>, ScriptMapState): array{Issue[], ScriptMapState} $walkLane Walks one lane from its start state, returning its issues and end state.
   * @return array{Issue[], ScriptMapState} The lanes' issues and the state after the block.
   */
  protected function walkParallelLanes(
    array $command,
    ScriptMapState $start,
    array $npcIdsByMap,
    array $commonEventStack,
    callable $walkLane,
  ): array
  {
    $issues = [];
    $end = $start->walkParallelLanes(
      $command,
      $npcIdsByMap,
      fn(string $id): ?array => $this->commonEventScripts[$id] ?? null,
      array_values($commonEventStack),
      static function (array $lane, ScriptMapState $laneStart) use ($walkLane, &$issues): ScriptMapState {
        [$laneIssues, $laneEnd] = $walkLane($lane['commands'], $laneStart);
        $issues = [...$issues, ...$laneIssues];

        return $laneEnd;
      },
      $this->doors?->createDestinationResolver(),
    );

    return [$issues, $end];
  }

  /**
   * Shared project/runtime checks used by both event ownership paths.
   * @param array<string, mixed> $command
   * @param string[]|null $npcIds
   * @return Issue[]
   */
  protected function checkSharedCommandSemantics(array $command, string $where, ?array $npcIds, ?string $mapId, bool $cinematic = false): array
  {
    return match ($command['type'] ?? '') {
      'knowledge' => $this->checkKnowledgeCommand($command, $where),
      'start_battle' => $this->checkBattleContinuation($command, $where),
      'move_route' => $this->checkMovementRoute($command, $where, $npcIds, $mapId, $cinematic),
      'stage_actor' => $this->checkStagedActorBinding($command, $where),
      default => [],
    };
  }

  /**
   * Reports what the Engine's stage manager would refuse about one staged
   * actor, at the script that owns the command. The Engine owns the staging
   * contract; the entry is selected as the interpreter selects it, so the
   * flat and the wrapped `actor` form are judged alike and the source is
   * left as authored.
   *
   * @param array<string, mixed> $command The stage_actor command.
   * @return Issue[] The issue found, if any.
   */
  protected function checkStagedActorBinding(array $command, string $where): array
  {
    try {
      CinematicStageManager::validateBinding(is_array($command['actor'] ?? null) ? $command['actor'] : $command);
    } catch (Throwable $throwable) {
      return [Issue::error($where, $throwable->getMessage(), 'Correct the staged actor as the Engine\'s cinematic stage requires.')];
    }

    return [];
  }

  /**
   * Checks one deterministic, awaited movement route in its owning lifecycle.
   *
   * @param array<string, mixed> $command The route command.
   * @param string[]|null $npcIds Current-map NPC ids, or null without map context.
   * @return Issue[] The issues found.
   */
  protected function checkMovementRoute(array $command, string $where, ?array $npcIds, ?string $mapId, bool $cinematic = false): array
  {
    $issues = [];

    try {
      MovementRouteRunner::validatePathOptions($command);
    } catch (Throwable $throwable) {
      $issues[] = Issue::error(
        $where,
        $throwable->getMessage(),
        'Use exactly one valid steps, waypoints, or retrace route definition.'
      );
    }

    $subject = strtolower(trim(strval($command['subject'] ?? 'player')));

    $subjects = $cinematic ? ['player', 'npc', 'staged_actor'] : ['player', 'npc'];

    if (! in_array($subject, $subjects, true)) {
      $issues[] = Issue::error(
        $where,
        sprintf('A movement route uses unsupported subject "%s".', $subject !== '' ? $subject : '(empty)'),
        'Choose ' . implode(', ', $subjects) . '.'
      );
    }

    if (! $cinematic && (array_key_exists('remember', $command) || array_key_exists('retrace', $command))) {
      $issues[] = Issue::error(
        $where,
        'Recorded movement routes require an active cinematic session.',
        'Use remember and retrace only from a first-class cinematic or one of its Common Events.'
      );
    }

    $npcId = trim(strval($command['npcId'] ?? ''));

    if ($subject === 'npc' && $npcId === '') {
      $issues[] = Issue::error($where, 'An NPC movement route has no npcId.', 'Choose a stable current-map NPC id.');
    } elseif (! $cinematic && $subject === 'npc' && $npcIds !== null && ! in_array($npcId, $npcIds, true)) {
      $issues[] = Issue::error(
        $where,
        sprintf('The route targets NPC id "%s", which is not on map "%s".', $npcId, $mapId ?? '(unknown)'),
        'Add that stable id to the map NPC or choose an id that exists.'
      );
    }

    foreach ((array) ($command['waypoints'] ?? []) as $waypoint) {
      $at = is_array($waypoint) && is_array($waypoint['at'] ?? null) ? $waypoint['at'] : null;
      $atNpc = $at !== null && ($at['kind'] ?? null) === 'npc' ? trim(strval($at['id'] ?? '')) : '';
      if (! $cinematic && $atNpc !== '' && $npcIds !== null && ! in_array($atNpc, $npcIds, true)) {
        $issues[] = Issue::error(
          $where,
          sprintf('A route waypoint is relative to NPC id "%s", which is not on map "%s".', $atNpc, $mapId ?? '(unknown)'),
          'Choose an NPC on the map the route runs on.'
        );
      }
    }

    $wait = $command['wait'] ?? true;

    if (! is_bool($wait) || ! $wait) {
      $issues[] = Issue::error(
        $where,
        'A movement route has an invalid wait value.',
        'Parallel routes are not resumable in this extension; routes must be awaited.'
      );
    }

    foreach (['secondsPerStep' => false, 'speed' => true] as $key => $mustBePositive) {
      if (! array_key_exists($key, $command)) {
        continue;
      }

      $value = $command[$key];
      $valid = is_numeric($value) && ($mustBePositive ? floatval($value) > 0.0 : floatval($value) >= 0.0);

      if (! $valid) {
        $issues[] = Issue::error(
          $where,
          sprintf('Movement-route %s must be %s.', $key, $mustBePositive ? 'greater than zero' : 'zero or greater'),
          'Use a valid numeric route timing value.'
        );
      }
    }

    if (! array_key_exists('steps', $command)) {
      return $issues;
    }

    $steps = $command['steps'];

    if (! is_array($steps) || $steps === []) {
      $issues[] = Issue::error($where, 'A movement route has no steps.', 'Add at least one structured route step.');

      return $issues;
    }

    foreach ($steps as $index => $step) {
      if (! is_array($step)) {
        $issues[] = Issue::error($where, sprintf('Movement-route step %d is malformed.', $index + 1), 'Each step must be an array.');
        continue;
      }

      $direction = strtolower(trim(strval($step['direction'] ?? '')));

      if (! in_array($direction, MovementRouteRunner::DIRECTIONS, true)) {
        $issues[] = Issue::error(
          $where,
          sprintf('Movement-route step %d uses unsupported direction "%s".', $index + 1, $direction !== '' ? $direction : '(empty)'),
          'Choose up, down, left, or right.'
        );
      }

      $count = $step['count'] ?? 1;

      if (! is_numeric($count) || intval($count) < 0 || floatval($count) !== floatval(intval($count))) {
        $issues[] = Issue::error(
          $where,
          sprintf('Movement-route step %d has an invalid count.', $index + 1),
          'Step counts must be whole numbers of zero or more.'
        );
      }

      if (array_key_exists('seconds', $step) && (! is_numeric($step['seconds']) || floatval($step['seconds']) < 0.0)) {
        $issues[] = Issue::error(
          $where,
          sprintf('Movement-route step %d has invalid timing.', $index + 1),
          'Per-step seconds must be zero or greater.'
        );
      }

      if (array_key_exists('faceOnly', $step) && ! is_bool($step['faceOnly'])) {
        $issues[] = Issue::error(
          $where,
          sprintf('Movement-route step %d has an invalid faceOnly value.', $index + 1),
          'Facing-only must be a boolean value.'
        );
      }
    }

    return $issues;
  }

  /** @param string[] $stack */
  protected function getCommonEventCycleIssue(string $where, array $stack): Issue
  {
    return Issue::error(
      $where,
      sprintf('Common Event references contain a cycle: %s.', implode(' -> ', $stack)),
      'Break the cycle so every Common Event invocation eventually returns.'
    );
  }

  /** @return Issue[] Invalid optional start_battle continuation fields. */
  protected function checkBattleContinuation(array $command, string $where): array
  {
    $issues = [];

    if (trim(strval($command['troop'] ?? '')) === '') {
      $issues[] = Issue::error($where, 'A start_battle command names no troop.', 'Choose a configured troop.');
    }

    if (array_key_exists(MapEncounters::ARENA_KEY, $command)) {
      $issues = [...$issues, ...$this->checkBattleArena($command[MapEncounters::ARENA_KEY] ?? '', $where, 'A start_battle command')];
    }

    if (
      array_key_exists('resultVariable', $command)
      && (! is_string($command['resultVariable']) || trim($command['resultVariable']) === '')
    ) {
      $issues[] = Issue::error(
        $where,
        'A start_battle resultVariable is empty or malformed.',
        'Remove the optional field or name the world variable that receives the result.'
      );
    }

    $defeatPolicy = strval($command['defeatPolicy'] ?? 'game_over');

    if (! in_array($defeatPolicy, ['game_over', 'continue'], true)) {
      $issues[] = Issue::error(
        $where,
        sprintf('A start_battle command uses invalid defeatPolicy "%s".', $defeatPolicy),
        'Choose game_over or continue.'
      );
    }

    if (
      array_key_exists('reservePolicy', $command)
      && ! in_array($command['reservePolicy'], ['none', 'replace_after_wipeout'], true)
    ) {
      $reservePolicy = $command['reservePolicy'];
      $issues[] = Issue::error(
        $where,
        sprintf('A start_battle command uses invalid reservePolicy "%s".', is_scalar($reservePolicy) ? strval($reservePolicy) : get_debug_type($reservePolicy)),
        'Choose none or replace_after_wipeout, or remove it: by default a wiped-out frontline loses the battle.'
      );
    }

    if (array_key_exists('escapePolicy', $command)) {
      $escapePolicy = $command['escapePolicy'];

      if (! is_string($escapePolicy) || ! in_array(strtolower(trim($escapePolicy)), ['allowed', 'forbidden'], true)) {
        $issues[] = Issue::error(
          $where,
          sprintf('A start_battle command uses invalid escapePolicy "%s".', is_scalar($escapePolicy) ? strval($escapePolicy) : get_debug_type($escapePolicy)),
          'Choose allowed or forbidden, or remove the override to inherit the troop and default policy.'
        );
      }
    }

    return $issues;
  }

  /**
   * Checks the maps' audio, conditions and shop stock.
   *
   * @param ProjectWorkspace $workspace The project.
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  protected function checkMapReferences(ProjectWorkspace $workspace, array $known): array
  {
    $issues = [];
    $npcIdsByMap = $this->npcIdsByMap($workspace);
    $eventScripts = $this->commonEventScripts;

    foreach ($workspace->maps as $map) {
      $issues = [...$issues, ...Issue::attributeToMap([
        ...$this->checkMapContentReferences($map, $known, $npcIdsByMap, $eventScripts),
        ...MapVisitConditionValidator::validateMapMetadata($map, $workspace->mapIds),
      ], $map->mapId)];
    }

    return $issues;
  }

  /**
   * Checks what one map's music, events and NPCs name.
   *
   * @param array<string, string[]> $known The known reference values.
   * @param array<string, string[]> $npcIdsByMap Stable NPC ids by map id.
   * @param array<string, array<int, mixed>> $eventScripts Script payloads by id.
   * @return Issue[] The issues found.
   */
  protected function checkMapContentReferences(ProjectMap $map, array $known, array $npcIdsByMap, array $eventScripts): array
  {
    $issues = [
      ...$this->checkReference(strval($map->getEditableData()['bgm'] ?? ''), 'bgm', 'track', $map->mapId, $known),
      ...$this->checkBgmVariants($map, $known),
    ];

    foreach ((array) ($map->getEditableData()['events'] ?? []) as $marker => $definition) {
      if (! is_array($definition)) {
        continue;
      }

      $where = sprintf('%s event %s', $map->mapId, strval($marker));
      $data = (array) ($definition['data'] ?? []);
      $class = strval($definition['class'] ?? '');
      $currentNpcIds = $npcIdsByMap[$map->mapId] ?? [];

      $issues = [
        ...$issues,
        ...$this->checkEventCue($definition['cue'] ?? null, $where, $known),
        ...$this->checkConditions((array) ($definition['conditions'] ?? []), $where, $known),
        ...$this->checkDialogueVariants((array) ($data['dialogue'] ?? []), $where, $known),
        ...$this->checkCommands(
          (array) ($data['script'] ?? []),
          $where,
          $known,
          $currentNpcIds,
          $map->mapId,
          $npcIdsByMap,
        ),
        ...$this->checkReference(strval($data['bgm'] ?? ''), 'bgm', 'track', $where, $known),
        ...$this->checkReference(strval($data['sfx'] ?? ''), 'sfx', 'sound', $where, $known),
      ];

      if (str_contains($class, 'CinematicEventTrigger')) {
        $issues = [...$issues, ...$this->checkCinematicTrigger($definition, $where, $known)];
      }

      if (is_a($class, ScriptEventTrigger::class, true)) {
        $issues = [
          ...$issues,
          ...$this->checkScriptTrigger(
            $definition,
            $where,
            $known,
            $eventScripts,
            $currentNpcIds,
            $map->mapId,
            $npcIdsByMap,
          ),
        ];
      }

      foreach ((array) ($data['items'] ?? []) as $stock) {
        if (is_array($stock)) {
          $issues = [
            ...$issues,
            ...$this->checkReference(strval($stock['item'] ?? ''), 'inventory', 'item', $where, $known),
          ];
        }
      }
    }

    foreach ((array) ($map->getEditableData()['npcs'] ?? []) as $npc) {
      if (! is_array($npc)) {
        continue;
      }

      $where = sprintf('%s NPC %s', $map->mapId, strval($npc['name'] ?? '(unnamed)'));
      $issues = [
        ...$issues,
        ...$this->checkConditions((array) ($npc['conditions'] ?? []), $where, $known),
        // An NPC's cue is the same contract as an event's, checked the same way.
        ...$this->checkEventCue($npc['cue'] ?? null, $where, $known),
        ...$this->checkDialogueVariants((array) ($npc['dialogue'] ?? []), $where, $known),
        ...$this->checkNpcPageReferences((array) ($npc['dialogue'] ?? []), $where, $known),
        ...$this->checkCommands(
          (array) ($npc['script'] ?? []),
          $where,
          $known,
          $npcIdsByMap[$map->mapId] ?? [],
          $map->mapId,
          $npcIdsByMap,
        ),
        ...$this->checkStateWrites((array) ($npc['sets'] ?? []), $where),
      ];
    }

    return $issues;
  }

  /**
   * Checks a map's conditional music the way the engine reads it: an
   * ordered list whose first matching variant selects the track.
   *
   * The engine silently skips a variant it cannot read - no track, or
   * conditions that are not a list - so every silently-skipped shape is a
   * finding here. An empty conditions list is an unconditional match, which
   * is why one placed before later variants makes them unreachable.
   *
   * @param array<string, string[]> $known The known reference values.
   * @return Issue[] The issues.
   */
  protected function checkBgmVariants(ProjectMap $map, array $known): array
  {
    if (! array_key_exists('bgmVariants', $map->getEditableData())) {
      return [];
    }

    $variants = $map->getEditableData()['bgmVariants'];
    $where = $map->mapId;

    if (! is_array($variants) || ! array_is_list($variants)) {
      return [Issue::error(
        $where,
        sprintf(
          'Its bgmVariants block is %s, not an ordered list.',
          is_array($variants) ? 'a keyed array' : get_debug_type($variants)
        ),
        'The engine reads an ordered list of variants; the first whose conditions hold selects the track.'
      )];
    }

    $issues = [];
    $unconditionalAt = null;
    $shadowed = [];

    foreach (array_values($variants) as $index => $variant) {
      $label = sprintf('%s bgmVariants variant %d', $where, $index + 1);

      if (! is_array($variant)) {
        $issues[] = Issue::error(
          $label,
          sprintf('It is %s, not an array.', get_debug_type($variant)),
          'The engine skips it silently; author a track and optional conditions.'
        );

        continue;
      }

      $track = $variant['track'] ?? null;
      $playable = false;

      if (! is_string($track)) {
        $issues[] = Issue::error(
          $label,
          $track === null
            ? 'It has no track.'
            : sprintf('Its track is %s, not a track name.', get_debug_type($track)),
          'The engine skips a variant without a track; pick one in the Inspector.'
        );
      } elseif (trim($track) === '') {
        $issues[] = Issue::error(
          $label,
          'Its track is empty.',
          'The engine skips a variant without a track; pick one in the Inspector.'
        );
      } else {
        $playable = true;
        $issues = [
          ...$issues,
          ...$this->checkReference(trim($track), 'bgm', 'track', $label, $known),
        ];
      }

      $conditions = $variant['conditions'] ?? [];

      if (! is_array($conditions) || ! array_is_list($conditions)) {
        $issues[] = Issue::error(
          $label,
          sprintf(
            'Its conditions are %s, not a list.',
            is_array($conditions) ? 'a keyed array' : get_debug_type($conditions)
          ),
          'The engine skips the variant; use a list of shared world conditions, or none for an unconditional match.'
        );

        continue;
      }

      $issues = [...$issues, ...$this->checkConditions($conditions, $label, $known)];

      if ($unconditionalAt !== null) {
        $shadowed[] = $index + 1;

        continue;
      }

      if ($playable && $conditions === []) {
        $unconditionalAt = $index + 1;
      }
    }

    if ($unconditionalAt !== null && $shadowed !== []) {
      $issues[] = Issue::warning(
        $where,
        sprintf(
          'bgmVariants variant %d always matches, so variant%s %s can never play.',
          $unconditionalAt,
          count($shadowed) === 1 ? '' : 's',
          implode(', ', $shadowed)
        ),
        'The first matching variant wins. Move the unconditional variant last, or give it conditions.'
      );
    }

    return $issues;
  }


  /**
   * Checks ScriptEventTrigger's runtime-recognized fields and script picker.
   *
   * @param array<string, mixed> $definition The map event definition.
   * @param array<string, string[]> $known Known project references.
   * @param array<string, array<int, mixed>> $eventScripts Script payloads by id.
   * @param string[] $npcIds Current-map NPC ids.
   * @param array<string, string[]> $npcIdsByMap NPC ids by map.
   * @return Issue[] The issues found.
   */
  protected function checkScriptTrigger(
    array $definition,
    string $where,
    array $known,
    array $eventScripts,
    array $npcIds,
    string $mapId,
    array $npcIdsByMap,
  ): array {
    $issues = [];
    // The Engine owns both vocabularies: the envelope every map event shares
    // (whose combinations MapEventResolver checks) and this trigger's data.
    foreach (array_diff(array_keys($definition), MapEventDefinition::ROOT_FIELDS) as $field) {
      $issues[] = Issue::error(
        $where,
        sprintf('ScriptEventTrigger uses unsupported root field "%s".', $field),
        sprintf('Use %s.', implode(', ', MapEventDefinition::ROOT_FIELDS))
      );
    }

    $data = $definition['data'] ?? null;

    if (! is_array($data)) {
      return [...$issues, Issue::error($where, 'ScriptEventTrigger data is malformed.', 'Store its settings in a data array.')];
    }

    foreach (array_diff(array_keys($data), ScriptEventTrigger::DATA_FIELDS) as $field) {
      $issues[] = Issue::error(
        $where,
        sprintf('ScriptEventTrigger uses unsupported data field "%s".', $field),
        sprintf('Use %s.', implode(', ', ScriptEventTrigger::DATA_FIELDS))
      );
    }

    $scriptId = trim(strval($data['scriptId'] ?? ''));
    $inlineScript = $data['script'] ?? [];

    if ($scriptId === '' && (! is_array($inlineScript) || $inlineScript === [])
      && !is_a($definition['class'] ?? '', \Ichiloto\Engine\Events\Triggers\PassageEventTrigger::class, true)) {
      $issues[] = Issue::error(
        $where,
        'ScriptEventTrigger names no scriptId and has no inline script.',
        'Choose an event script from the script-id picker.'
      );
    }

    if ($scriptId !== '') {
      $issues = [
        ...$issues,
        ...$this->checkReference($scriptId, 'common_events', 'event script', $where, $known),
      ];

      if (isset($eventScripts[$scriptId])) {
        $this->legacyCommonEventIds[$scriptId] = true;
        $issues = [
          ...$issues,
          ...$this->checkCommands(
            $eventScripts[$scriptId],
            $where,
            $known,
            $npcIds,
            $mapId,
            $npcIdsByMap,
            [$scriptId],
          ),
        ];
      }
    }

    $mode = strval($data['mode'] ?? ScriptEventTrigger::MODE_ACTION);

    if (! in_array($mode, ScriptEventTrigger::MODES, true)) {
      $issues[] = Issue::error(
        $where,
        sprintf('ScriptEventTrigger uses unsupported mode "%s".', $mode),
        sprintf('Choose %s.', implode(' or ', ScriptEventTrigger::MODES))
      );
    }

    if (array_key_exists('reusable', $data) && ! is_bool($data['reusable'])) {
      $issues[] = Issue::error($where, 'ScriptEventTrigger reusable must be boolean.', 'Choose true or false.');
    }

    $issues = [
      ...$issues,
      ...$this->checkStateWrites((array) ($definition['sets'] ?? []), $where),
    ];

    return $issues;
  }

  /**
   * Checks optional player-visible event guidance without conflating it with
   * the event-layer marker used by map data.
   *
   * @return Issue[] The issues found.
   */


  protected function checkEventCue(mixed $cue, string $where, array $known): array
  {
    if ($cue === null) {
      return [];
    }

    if (! is_array($cue)) {
      return [Issue::error($where, 'Its event cue is malformed.', 'Store cue symbol and color in a cue array.')];
    }

    $issues = [];
    foreach (array_diff(array_keys($cue), ['symbol', 'color', 'conditions', 'kind', 'maxDistance']) as $field) {
      $issues[] = Issue::error($where, sprintf('Its event cue uses unsupported field "%s".', $field), 'Use symbol, color, conditions, kind or maxDistance.');
    }
    if (array_key_exists('maxDistance', $cue) && (!is_int($cue['maxDistance']) || $cue['maxDistance'] < 0 || $cue['maxDistance'] > EventCue::MAX_DISTANCE)) {
      $issues[] = Issue::error($where, 'Its cue maxDistance must be an integer from 0 to 64 steps.', 'Choose a range or clear it for unlimited range.');
    }

    // Kind is a contract even for a cue whose blank symbol disables display.
    if (array_key_exists('kind', $cue)
      && (! is_string($cue['kind']) || EventCueKind::tryFrom($cue['kind']) === null)) {
      $issues[] = Issue::error($where, 'Its authored event cue kind must be story or route.', 'Choose story or route, or omit kind for an unclassified cue.');
    }

    $issues = [
      ...$issues,
      ...$this->checkConditions((array) ($cue['conditions'] ?? []), $where . ' cue', $known),
    ];

    $rawSymbol = $cue['symbol'] ?? '';
    if (! is_string($rawSymbol)) {
      return [...$issues, Issue::error($where, 'Its event cue symbol is malformed.', 'Use a string containing one terminal cell.')];
    }

    $symbol = trim($rawSymbol);
    if ($symbol === '') {
      return $issues;
    }

    if (TerminalText::symbolCount($symbol) !== 1 || TerminalText::displayWidth($symbol) !== 1) {
      $issues[] = Issue::error($where, 'Its event cue does not occupy exactly one terminal cell.', 'Choose one single-cell symbol.');
    }

    $rawColor = $cue['color'] ?? 'bright-yellow';
    if (! is_string($rawColor)) {
      return [...$issues, Issue::error($where, 'Its event cue color is malformed.', 'Use a Symfony Console color string.')];
    }

    $color = trim($rawColor);
    try {
      new OutputFormatterStyle($color);
    } catch (InvalidArgumentException) {
      $issues[] = Issue::error(
        $where,
        sprintf('Its event cue uses invalid Symfony Console color "%s".', $color),
        'Use a supported Console color name or color value.'
      );
    }

    return $issues;
  }

  /** @return array<string, string[]> Stable non-empty NPC ids by map id. */
  protected function npcIdsByMap(ProjectWorkspace $workspace): array
  {
    $idsByMap = [];

    foreach ($workspace->maps as $map) {
      $idsByMap[$map->mapId] = [];

      foreach ((array) ($map->getEditableData()['npcs'] ?? []) as $npc) {
        if (! is_array($npc)) {
          continue;
        }

        $id = trim(strval($npc['id'] ?? ''));

        if ($id !== '') {
          $idsByMap[$map->mapId][] = $id;
        }
      }
    }

    return $idsByMap;
  }

  /** @return array<string, array<int, mixed>> Event command payloads by script id. */
  protected function eventScriptsById(ProjectWorkspace $workspace): array
  {
    $database = $workspace->getRecordDatabase('common_events');
    $scripts = [];

    if (! $database instanceof ProjectRecordDatabase) {
      return $scripts;
    }

    foreach ($database->getRecords() as $record) {
      $payload = (array) $record->toArray();
      $id = trim(strval($payload['__scriptId'] ?? ''));

      if ($id !== '') {
        $scripts[$id] = (array) ($payload['commands'] ?? []);
      }
    }

    return $scripts;
  }

  /** @return Issue[] Invalid completion writes. */
  protected function checkStateWrites(array $writes, string $where): array
  {
    $issues = [];

    foreach ($writes as $write) {
      if (! is_array($write)) {
        $issues[] = Issue::error($where, 'A completion write is malformed.', 'Each write must be a structured array.');
        continue;
      }

      $type = strval($write['type'] ?? '');

      if (! in_array($type, ['switch', 'variable', 'event', 'quest'], true)) {
        $issues[] = Issue::error(
          $where,
          sprintf('A completion write uses unsupported type "%s".', $type !== '' ? $type : '(empty)'),
          'Choose switch, variable, event, or quest.'
        );
      }

      if (trim(strval($write['name'] ?? '')) === '') {
        $issues[] = Issue::error($where, 'A completion write names no state.', 'Name the switch, variable, event, or quest.');
      }
    }

    return $issues;
  }

  /**
   * Checks conditional dialogue variants and their event-command scripts.
   *
   * Plain dialogue pages contain neither key and therefore pass through.
   *
   * @param array<int, mixed> $dialogue The authored dialogue entry.
   * @param string $where Where the dialogue lives.
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  /**
   * Checks what an NPC's pages name beyond their lines: the event script or
   * Cinematic a page runs, and its cue. Their shape is the Engine's
   * `npc.page` rule, reported with the map's completeness.
   *
   * @param array<int, mixed> $dialogue The NPC's dialogue as authored.
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  protected function checkNpcPageReferences(array $dialogue, string $where, array $known): array
  {
    if (! ConditionalDialogue::isVariantList(array_values(array_filter($dialogue, is_array(...))))) {
      return [];
    }

    $issues = [];

    foreach ($dialogue as $index => $page) {
      if (! is_array($page)) {
        continue;
      }

      $here = sprintf('%s page %d', $where, intval($index) + 1);

      if (is_string($page['scriptId'] ?? null) && trim($page['scriptId']) !== '') {
        $issues = [...$issues, ...$this->checkReference(trim($page['scriptId']), 'common_events', 'event script', $here, $known)];
      }

      if (is_string($page['cinematicId'] ?? null) && trim($page['cinematicId']) !== '') {
        $issues = [...$issues, ...$this->checkReference(trim($page['cinematicId']), 'cinematics', 'Cinematic', $here, $known)];
      }

      if (array_key_exists('cue', $page)) {
        $issues = [...$issues, ...$this->checkEventCue($page['cue'], $here, $known)];
      }
    }

    return $issues;
  }

  protected function checkDialogueVariants(array $dialogue, string $where, array $known): array
  {
    $issues = [];

    foreach ($dialogue as $variant) {
      if (! is_array($variant)) {
        continue;
      }

      $issues = [
        ...$issues,
        ...$this->checkConditions((array) ($variant['conditions'] ?? []), $where, $known),
        ...$this->checkCommands((array) ($variant['script'] ?? []), $where, $known),
        ...$this->checkStateWrites((array) ($variant['sets'] ?? []), $where),
      ];
    }

    return $issues;
  }

  /**
   * Checks the conditions the engine's evaluator will read.
   *
   * Only the types naming a record are checked: a switch, story event or
   * variable is a name the author invents, and nothing in the project
   * declares it up front.
   *
   * @param array<int, mixed> $conditions The conditions.
   * @param string $where Where they live.
   * @param array<string, string[]> $known What the project defines.
   * @param bool $questPrerequisites Whether quest references are acceptance prerequisites.
   * @return Issue[] The issues found.
   */
  protected function checkConditions(
    array $conditions,
    string $where,
    array $known,
    bool $questPrerequisites = false
  ): array
  {
    $issues = [];

    foreach ($conditions as $condition) {
      if (! is_array($condition)) {
        continue;
      }

      $typeValue = $condition['type'] ?? null;

      if (! is_string($typeValue)) {
        $issues[] = Issue::error(
          $where,
          'It has a malformed condition type.',
          'Use a string from the shared world-condition vocabulary.'
        );
        continue;
      }

      $type = $typeValue;

      if (! WorldConditionType::tryFrom($type) instanceof WorldConditionType) {
        $issues[] = Issue::error(
          $where,
          sprintf('It uses the unknown condition type "%s".', $type !== '' ? $type : '(empty)'),
          'The runtime fails unknown conditions closed, so this guarded content is inaccessible.'
        );
        continue;
      }

      // An any-of group holds conditions rather than naming one: the Engine judges its shape,
      // and each member is checked here as any condition in this list would be.
      if ($type === WorldConditionType::ANY->value) {
        try {
          \Ichiloto\Engine\Core\WorldConditionEvaluator::validateAll([$condition], 'condition');
        } catch (\InvalidArgumentException $refusal) {
          $issues[] = Issue::error($where, sprintf('It has a malformed any-of condition group: %s', $refusal->getMessage()),
            'Write the group as any(condition; condition) with one to the Engine\'s limit of members.');
          continue;
        }
        array_push($issues, ...$this->checkConditions((array) $condition['conditions'], $where, $known, $questPrerequisites));
        continue;
      }

      if ($type === MapVisitConditionValidator::TYPE) {
        array_push($issues, ...MapVisitConditionValidator::validateCondition(
          $condition, $where, $this->validatedWorkspace?->mapIds ?? $known['maps'] ?? []));
        continue;
      }

      $nameValue = $condition['name'] ?? null;

      if (! is_string($nameValue)) {
        $issues[] = Issue::error(
          $where,
          'It has a malformed condition name.',
          'Use a non-empty string world-state identity.'
        );
        continue;
      }

      $name = $nameValue;

      if ($type === WorldConditionType::MAP_EVENT->value) {
        array_push($issues, ...$this->checkMapEventCondition($condition, $where));
        continue;
      }

      if ($questPrerequisites && $type === WorldConditionType::QUEST->value) {
        $trimmedName = trim($name);

        if ($trimmedName !== '' && ! in_array($trimmedName, $known['quests'] ?? [], true)) {
          $issues[] = Issue::error(
            $where,
            sprintf('It waits on the quest "%s", which does not exist.', $trimmedName),
            'The quest can never be accepted. Check the id.'
          );
        }

        continue;
      }

      $issues = [...$issues, ...match ($type) {
        'quest' => $this->checkReference($name, 'quests', 'quest', $where, $known),
        'item', 'key_item' => $this->checkReference($name, 'inventory', 'item', $where, $known),
        'world_ability' => $this->checkReference($name, ReferenceCatalog::WORLD_ABILITIES, 'world power', $where, $known),
        default => [],
      }];
    }

    return $issues;
  }

  /** @return list<Issue> */
  private function checkMapEventCondition(array $condition, string $where): array
  {
    try {
      WorldConditionEvaluator::validateAll([$condition], 'condition');
    } catch (InvalidArgumentException $refusal) {
      return [Issue::error($where, $refusal->getMessage(), 'Choose the map and completion from the condition picker.')];
    }

    if ($this->validatedWorkspace === null) {
      return [];
    }

    $catalog = new ReferenceCatalog($this->validatedWorkspace);
    $mapId = trim($condition['name']);
    $marker = trim($condition['marker']);

    if ($catalog->findMap($mapId) === null) {
      return [Issue::error($where, sprintf('Its condition names the map "%s", which does not exist.', $mapId),
        'Choose the map that records the completion.')];
    }

    return in_array($marker, $catalog->listMapEventMarkers($mapId)['values'], true) ? [] : [
      Issue::error($where, sprintf('Its condition names completion "%s", which %s does not record.', $marker, $mapId),
        'Choose an event or one-shot NPC page from that map.'),
    ];
  }

  /**
   * Checks one name against what the project defines.
   *
   * @param string $value The name as authored.
   * @param string $category What kind of thing it names.
   * @param string $noun What to call it.
   * @param string $where Where it was written.
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issue, if there is one.
   */
  /**
   * Checks what a `field_animation` command plays: a legacy animation by
   * name, or an effect timeline that exists and plays once on the field.
   *
   * @param array<string, mixed> $command The command.
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  protected function checkFieldAnimationReference(array $command, string $where, array $known): array
  {
    if (! array_key_exists('effect', $command)) {
      return $this->checkReference(strval($command['animation'] ?? ''), 'animations', 'animation', $where, $known);
    }

    $effect = is_string($command['effect']) ? $command['effect'] : '';
    $issues = $this->checkReference($effect, 'effects', 'effect', $where, $known);

    if ($issues !== [] || $effect === '') {
      return $issues;
    }

    return $this->validatedWorkspace === null ? [] : EffectValidator::checkOneShotFieldEffect($this->validatedWorkspace->catalogs, $effect, $where);
  }

  /**
   * Reports a world-abilities source the Engine refuses, as the game's boot
   * would refuse it.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues found.
   */
  protected function checkWorldAbilitySource(ProjectWorkspace $workspace): array
  {
    $abilities = $workspace->getWorldAbilities();
    $problem = $abilities->loadProblem;
    if ($problem !== null) {
      return [Issue::error(
        ProjectWorldAbilities::RELATIVE_PATH,
        sprintf('The project\'s world abilities could not be read: %s', $problem),
        'The game will not start until it is fixed. Until then every world power reference is reported as undeclared and reachability is not checked.'
      )];
    }
    $issues = [];
    // A first-use effect plays once in a finite field effect session, as a field_animation's does.
    foreach ($abilities->catalog?->getAbilities() ?? [] as $ability) {
      if ($ability->firstUse?->effect !== null) {
        $issues = [...$issues, ...EffectValidator::checkOneShotFieldEffect($workspace->catalogs, $ability->firstUse->effect,
          sprintf('%s: world power %s first-use effect', ProjectWorldAbilities::RELATIVE_PATH, $ability->id))];
      }
    }

    return $issues;
  }

  /**
   * Reports a project's command declarations the game would refuse to start
   * with.
   *
   * @param ProjectWorkspace $workspace The project.
   * @return Issue[] The issues found.
   */
  protected function checkScriptCommandDeclarations(ProjectWorkspace $workspace): array
  {
    $problem = $workspace->scriptCommands->declarationProblem;

    return $problem === null ? [] : [Issue::error(
      'assets/' . ScriptCommandRegistry::PROJECT_FILE,
      sprintf('The project\'s script commands could not be read: %s', $problem),
      'The game will not start until it is fixed, and scripts using these commands are reported as unknown.'
    )];
  }

  /**
   * Checks a registered command against its declaration: everything the
   * runtime would refuse it for, and every resource it names.
   *
   * @param array<string, mixed> $command The authored command.
   * @param array<string, string[]> $known What the project defines.
   * @return Issue[] The issues found.
   */
  protected function checkRegisteredCommand(
    ScriptCommandDefinition $definition,
    array $command,
    string $where,
    array $known,
    ?ScriptMapState $map = null,
    ?array $conversationGroups = null,
  ): array
  {
    $issues = array_map(
      static fn(string $problem): Issue => Issue::error(
        $where,
        sprintf('Its %s command cannot run: %s', $definition->type, $problem),
        'The runtime stops the script at this command.'
      ),
      $definition->findProblems($command),
    );

    return [...$issues, ...$this->checkRegisteredReferences($definition, $command, $where, $known, $map, $conversationGroups)];
  }

  /**
   * Checks every resource a registered command names, in its list entries
   * too, where the command runs: a project resource against the project, an
   * NPC against the map the script is on at that point, a conversation group
   * against the cinematic running it. A reference kind this Editor does not
   * know is reported on each command that declares one, never thrown.
   *
   * @param array<string, mixed> $command The authored command.
   * @param array<string, string[]> $known What the project defines.
   * @param ScriptMapState|null $map Where the script is, when known.
   * @param list<string>|null $conversationGroups The running cinematic's conversation groups; null outside a cinematic.
   * @return Issue[] The issues found.
   */
  protected function checkRegisteredReferences(
    ScriptCommandDefinition $definition,
    array $command,
    string $where,
    array $known,
    ?ScriptMapState $map = null,
    ?array $conversationGroups = null,
  ): array
  {
    $check = function (ScriptCommandField $field, array $data, array $siblings) use (&$check, $definition, $where, $known, $map, $conversationGroups): array {
      $value = ScriptCommandField::readPath($data, $field->key);

      if ($field->kind === ScriptCommandFieldKind::REFERENCE && $field->reference !== null) {
        $source = ScriptReferenceSource::forReference($field->reference);
        $text = is_string($value) ? trim($value) : '';

        return match ($source->scope) {
          ScriptReferenceScope::PROJECT => $text === '' ? [] : $this->checkReference($text, $source->category ?? '', strtolower($field->label), $where, $known),
          // The Engine's troop page validation checks a member against its troop.
          ScriptReferenceScope::OWNING_TROOP => [],
          ScriptReferenceScope::CURRENT_MAP => $text === '' || $map?->npcIds === null || in_array($text, $map->npcIds, true) ? [] : [Issue::error(
            $where,
            sprintf('Its %s command names NPC "%s", which is not on %s.', $definition->type, $text, $map->description ?? '(unknown map)'),
            'The runtime stops the script at this command. Choose an NPC on the map the script is on at that point.'
          )],
          ScriptReferenceScope::CURRENT_CINEMATIC => match (true) {
            $conversationGroups === null => [Issue::error(
              $where,
              sprintf('Its %s command selects conversation group "%s" outside a cinematic.', $definition->type, $text),
              'The runtime stops the script at this command. Only a cinematic declares conversation groups; run it from one.'
            )],
            $text === '' || in_array($text, $conversationGroups, true) => [],
            default => [Issue::error(
              $where,
              sprintf('Its %s command selects conversation group "%s", which this cinematic does not declare.', $definition->type, $text),
              'The runtime stops the cinematic at this command. Choose a group its conversation declares, or declare it.'
            )],
          },
          ScriptReferenceScope::SELECTED_NPC => $this->checkNpcPlacementReference($definition, $field, $siblings, $data, $text, $where, $map),
          ScriptReferenceScope::UNSUPPORTED => [Issue::error(
            $where,
            sprintf('Its %s command\'s %s is an Engine "%s" reference this Editor does not know.', $definition->type, strtolower($field->label), $source->reference->value),
            $source->describeUnsupported()
          )],
        };
      }

      if ($field->kind !== ScriptCommandFieldKind::LIST || ! is_array($value)) {
        return [];
      }

      $issues = [];

      foreach (array_filter($value, is_array(...)) as $entry) {
        foreach ($field->fields as $entryField) {
          $issues = [...$issues, ...$check($entryField, $entry, $field->fields)];
        }
      }

      return $issues;
    };
    $issues = [];

    foreach ($definition->fields as $field) {
      $issues = [...$issues, ...$check($field, $command, $definition->fields)];
    }

    return $issues;
  }

  /**
   * Checks a named NPC placement against the NPC its command's NPC field
   * selects, on every map the script can be on at that point: that NPC must
   * declare named placements through the Engine's reader, and this one among
   * them or `default`. A declaration naming no single NPC beside the field
   * is reported, as its value cannot be chosen. Unknown maps, and NPCs the
   * NPC check already reports missing, are not judged here; a map whose
   * placements the Engine refuses is reported by the map's own preflight.
   *
   * @param list<ScriptCommandField> $siblings The fields declared beside it.
   * @param array<string, mixed> $data The object the fields live in.
   * @return Issue[] The issues found.
   */
  protected function checkNpcPlacementReference(ScriptCommandDefinition $definition, ScriptCommandField $field, array $siblings,
    array $data, string $placement, string $where, ?ScriptMapState $map): array
  {
    $npcField = ScriptReferenceSource::findSelectingNpcField($field, $siblings);
    if ($npcField === null) {
      return [Issue::error($where, sprintf('Its %s command\'s %s cannot be chosen.', $definition->type, strtolower($field->label)),
        ScriptReferenceSource::describeUnselectedNpc($field))];
    }
    $npcValue = ScriptCommandField::readPath($data, $npcField->key);
    $npcId = is_string($npcValue) ? trim($npcValue) : '';
    if ($placement === '' || $npcId === '' || $map?->mapIds === null || $this->validatedWorkspace === null) {
      return [];
    }
    $issues = [];
    foreach ($this->validatedWorkspace->maps as $candidate) {
      if (! in_array($candidate->mapId, $map->mapIds, true)) {
        continue;
      }
      foreach ($candidate->getNpcs()->all() as $npc) {
        $entry = $npc->toArray();
        if ($npc->getId() !== $npcId) {
          continue;
        }
        if (! array_key_exists('placements', $entry)) {
          $issues[] = Issue::error($where,
            sprintf('Its %s command commits NPC "%s" to placement "%s", but that NPC declares no placements on %s.', $definition->type, $npcId, $placement, $candidate->mapId),
            'The runtime stops the script at this command. Give the NPC named placements on its Placement rows, or remove the command.');
          continue;
        }
        try {
          $declared = array_map(strval(...), array_keys(NpcPlacementSet::fromEntry($entry)->placements));
        } catch (\InvalidArgumentException) {
          continue;
        }
        if (! in_array($placement, $declared, true)) {
          $issues[] = Issue::error($where,
            sprintf('Its %s command commits NPC "%s" to placement "%s", which that NPC does not declare on %s.', $definition->type, $npcId, $placement, $candidate->mapId),
            sprintf('The runtime stops the script at this command. Choose one of: %s.', implode(', ', $declared)));
        }
      }
    }

    return $issues;
  }

  /**
   * A `transfer_through_door` leaves through a door the Engine's resolver can
   * read on the maps as they stand: the door owns where it leads, so a
   * marker that is no door, or a malformed command, leads nowhere. A map the
   * project lacks is reported as a missing map instead.
   *
   * @param array<string, mixed> $command
   * @param array<string, string[]> $known
   * @return Issue[]
   */
  protected function checkDoorTransfer(array $command, string $where, array $known): array
  {
    $map = trim(strval($command['map'] ?? ''));
    if (($command['type'] ?? null) !== MapDoorReference::COMMAND || $this->doors === null
      || ($map !== '' && ! in_array($map, $known['maps'] ?? [], true))) {
      return [];
    }
    $door = $this->doors->resolve($command);

    return is_string($door) ? [Issue::error($where, sprintf('It leaves through a door the game cannot use: %s', $door),
      'Choose the door from the picker, which lists the doors on the named map.')] : [];
  }

  protected function checkReference(string $value, string $category, string $noun, string $where, array $known): array
  {
    $value = trim($value);

    if ($value === '') {
      return [];
    }

    if ($category === 'inventory' && $this->inventoryCatalog instanceof InventoryCatalog) {
      // An inventory reference is whatever the runtime will resolve: a
      // stable id, the current display name, or a declared alias. Only
      // something that names nothing -- or names two things -- is wrong.
      if ($this->inventoryCatalog->has($value)) {
        return [];
      }

      if ($this->inventoryCatalog->isAmbiguous($value)) {
        return [Issue::error(
          $where,
          sprintf('It names the %s "%s", which more than one definition answers to.', $noun, $value),
          'The runtime refuses an ambiguous reference. Give one of them a distinct name or alias.'
        )];
      }

      return [Issue::error(
        $where,
        sprintf('It names the %s "%s", which does not exist.', $noun, $value),
        'It will silently do nothing at runtime. Choose it from the picker, which stores the stable id.'
      )];
    }

    if (in_array($value, $known[$category] ?? [], true)) {
      return [];
    }

    if ($category === ReferenceCatalog::WORLD_ABILITIES) {
      return [Issue::error(
        $where,
        sprintf('It names the %s "%s", which %s does not declare.', $noun, $value, ProjectWorldAbilities::RELATIVE_PATH),
        'The game raises an error when it evaluates it. Choose the power from the picker, or declare it.'
      )];
    }

    if (in_array($category, ['bgm', 'sfx'], true)) {
      if (str_contains($value, '/')) {
        // The engine also takes a path relative to assets, which this has no
        // business second-guessing.
        return [];
      }

      return [Issue::warning(
        $where,
        sprintf('It plays the %s "%s", which the project has no file for.', $noun, $value),
        'Nothing will be heard. Check the name, or add the file.'
      )];
    }

    return [Issue::error(
      $where,
      sprintf('It names the %s "%s", which does not exist.', $noun, $value),
      'It will silently do nothing at runtime. Check the name.'
    )];
  }
}
